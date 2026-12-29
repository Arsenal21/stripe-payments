<?php
/**
 * Requires transactional WordPress tables. Stock decisions outlive order posts.
 */
class Test_Stock extends WP_UnitTestCase {
	private $products = array();
	private $transactions = array();
	private $claims = array();

	private function product( $quantity ) {
		$id = ASP_Test_Factory::create_product( '10', array(
			'asp_product_enable_stock' => '1',
			'asp_product_stock_items' => $quantity,
		) );
		$this->products[] = $id;
		return $id;
	}

	private function claim( $transaction ) {
		$this->transactions[] = $transaction;
		$stock = new ASP_Stock( $transaction );
		$this->claims[] = $stock;
		return $stock;
	}

	public function tear_down() {
		global $wpdb;
		foreach ( $this->claims as $stock ) {
			$stock->unlock();
		}
		// claim() commits a real transaction, so explicitly clean up its fixtures.
		foreach ( $this->transactions as $id ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => 'asp_stock_' . hash( 'sha256', $id ) ) );
		}
		foreach ( $this->products as $id ) {
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	public function test_completed_payment_is_deducted_once_without_an_order_post() {
		$id = $this->product( 3 );
		$txn = wp_generate_uuid4();
		$first = $this->claim( $txn );
		$this->assertSame( 'ready', $first->claim( $id, 2 ) );
		$first->complete();
		$this->assertSame( 'completed', $this->claim( $txn )->claim( $id, 2 ) );
		$this->assertSame( 1, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
	}

	public function test_shortage_preserves_inventory_and_stays_held_after_restock() {
		$id = $this->product( 1 );
		$txn = wp_generate_uuid4();
		$first = $this->claim( $txn );
		$this->assertSame( 'held', $first->claim( $id, 2 ) );
		$this->assertSame( 1, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
		$first->unlock();
		update_post_meta( $id, 'asp_product_stock_items', 5 );
		$this->assertSame( 'held', $this->claim( $txn )->claim( $id, 2 ) );
		$this->assertSame( 5, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
	}

	public function test_only_one_payment_can_allocate_the_last_unit() {
		$id = $this->product( 1 );
		$first = $this->claim( wp_generate_uuid4() );
		$this->assertSame( 'ready', $first->claim( $id, 1 ) );
		$first->complete();
		$this->assertSame( 'held', $this->claim( wp_generate_uuid4() )->claim( $id, 1 ) );
		$this->assertSame( 0, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
	}

	public function test_interrupted_fulfillment_requires_review_without_another_deduction() {
		$id = $this->product( 2 );
		$txn = wp_generate_uuid4();
		$first = $this->claim( $txn );
		$this->assertSame( 'ready', $first->claim( $id, 1 ) );
		$first->unlock();
		$this->assertSame( 'held', $this->claim( $txn )->claim( $id, 1 ) );
		$this->assertSame( 1, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
	}

	public function test_missing_stock_and_zero_quantity_cannot_fulfill() {
		$id = $this->product( 2 );
		$this->assertSame( 'held', $this->claim( wp_generate_uuid4() )->claim( $id, 0 ) );
		delete_post_meta( $id, 'asp_product_stock_items' );
		$this->assertSame( 'held', $this->claim( wp_generate_uuid4() )->claim( $id, 1 ) );
	}
	public function test_review_order_keeps_fulfillment_details_without_download_urls() {
		$id = $this->product( 1 );
		$txn = wp_generate_uuid4();
		$data = ASP_Test_Factory::order_data( $id, array(
			'billing_address' => '1 Billing Street',
			'shipping_address' => '2 Shipping Street',
			'custom_fields' => array( array( 'name' => 'Engraving', 'value' => 'Hello' ) ),
			'additional_items' => array( 'Size - Large' => 5 ),
			'var_applied' => array( array( 'grp_id' => 0, 'id' => 1, 'group_name' => 'Size', 'name' => 'Large', 'price' => 5, 'url' => 'https://example.test/private.pdf' ) ),
			'item_url' => 'https://example.test/base.pdf',
		) );
		$mail_count = 0;
		$intercept_mail = function () use ( &$mail_count ) {
			$mail_count++;
			return true;
		};
		add_filter( 'pre_wp_mail', $intercept_mail );
		$order_id = false;
		try {
			ASP_Stock::hold( $txn, $data );
			$order = new ASP_Order_Item();
			$order_id = $order->find( 'pi_id', $txn );
			$saved = get_post_meta( $order_id, 'order_data', true );
			$this->assertSame( 'private', get_post_status( $order_id ) );
			$this->assertSame( 'stock_review', $order->get_status() );
			foreach ( array( '1 Billing Street', '2 Shipping Street', 'Engraving', 'Hello', 'Size - Large' ) as $detail ) {
				$this->assertStringContainsString( $detail, get_post( $order_id )->post_content );
			}
			$this->assertSame( 1, $saved['var_applied'][0]['id'] );
			$this->assertArrayNotHasKey( 'url', $saved['var_applied'][0] );
			$this->assertArrayNotHasKey( 'item_url', $saved );
			$data['shipping_address'] = 'Changed address';
			ASP_Stock::hold( $txn, $data );
			$this->assertSame( '2 Shipping Street', get_post_meta( $order_id, 'order_data', true )['shipping_address'] );
			$this->assertSame( 1, $mail_count );
		} finally {
			remove_filter( 'pre_wp_mail', $intercept_mail );
			if ( $order_id ) {
				wp_delete_post( $order_id, true );
			}
		}
	}

	public function test_admin_acceptance_requires_explicit_shortage_override() {
		$id = $this->product( 1 );
		$txn = wp_generate_uuid4();
		$stock = $this->claim( $txn );
		$this->assertSame( 'held', $stock->claim( $id, 2 ) );
		$stock->unlock();
		$stock = $this->claim( $txn );
		$this->assertSame( 'insufficient', $stock->claim( $id, 2, true ) );
		$stock->unlock();
		$stock = $this->claim( $txn );
		$this->assertSame( 'ready_without_stock', $stock->claim( $id, 2, true, true ) );
		$this->assertSame( 1, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
		$this->assertTrue( $stock->complete() );
		$this->assertSame( 'completed', $this->claim( $txn )->claim( $id, 2, true, true ) );
	}

	public function test_admin_override_rechecks_stock_after_restock() {
		$id = $this->product( 1 );
		$txn = wp_generate_uuid4();
		$stock = $this->claim( $txn );
		$this->assertSame( 'held', $stock->claim( $id, 2 ) );
		$stock->unlock();
		update_post_meta( $id, 'asp_product_stock_items', 5 );
		$stock = $this->claim( $txn );
		$this->assertSame( 'ready', $stock->claim( $id, 2, true, true ) );
		$this->assertSame( 3, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
		$stock->complete();
	}

	public function test_admin_acceptance_skips_stock_after_stock_control_is_disabled() {
		$id = $this->product( 1 );
		$txn = wp_generate_uuid4();
		$stock = $this->claim( $txn );
		$this->assertSame( 'held', $stock->claim( $id, 2 ) );
		$stock->unlock();
		update_post_meta( $id, 'asp_product_stock_items', 5 );
		update_post_meta( $id, 'asp_product_enable_stock', '0' );
		$stock = $this->claim( $txn );
		$this->assertSame( 'ready_stock_disabled', $stock->claim( $id, 2, true ) );
		$this->assertSame( 5, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
		$this->assertTrue( $stock->complete() );
		$this->assertSame( 'completed', $this->claim( $txn )->claim( $id, 2, true ) );
	}

	public function test_disabling_stock_control_after_shortage_skips_override_confirmation() {
		$id = $this->product( 1 );
		$txn = wp_generate_uuid4();
		$stock = $this->claim( $txn );
		$this->assertSame( 'held', $stock->claim( $id, 2 ) );
		$stock->unlock();
		$stock = $this->claim( $txn );
		$this->assertSame( 'insufficient', $stock->claim( $id, 2, true ) );
		$stock->unlock();
		update_post_meta( $id, 'asp_product_enable_stock', '0' );
		$stock = $this->claim( $txn );
		$this->assertSame( 'ready_stock_disabled', $stock->claim( $id, 2, true ) );
		$this->assertSame( 1, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
		$this->assertTrue( $stock->complete() );
	}

	public function test_admin_cannot_repeat_interrupted_fulfillment() {
		$id = $this->product( 2 );
		$txn = wp_generate_uuid4();
		$stock = $this->claim( $txn );
		$this->assertSame( 'ready', $stock->claim( $id, 1 ) );
		$stock->unlock();
		update_post_meta( $id, 'asp_product_enable_stock', '0' );
		$this->assertSame( 'interrupted', $this->claim( $txn )->claim( $id, 1, true, true ) );
		$this->assertSame( 1, (int) get_post_meta( $id, 'asp_product_stock_items', true ) );
	}

	public function test_database_warning_is_not_shown_on_a_supported_database_and_is_saved() {
		//The test database (InnoDB) passes the checks, so a product with stock control gives no warning.
		$this->product( 1 );
		delete_transient( 'asp_stock_db_warning' );
		$this->assertTrue( ASP_Stock::database_supported() );
		$this->assertFalse( ASP_Stock::needs_database_warning() );
		$this->assertSame( 'no', get_transient( 'asp_stock_db_warning' ) );
	}

	public function test_saved_database_warning_is_used_until_it_is_cleared() {
		$this->product( 1 );
		//The saved result is used without checking the database again (the admin pages don't run the checks each time).
		set_transient( 'asp_stock_db_warning', 'yes', DAY_IN_SECONDS );
		$this->assertTrue( ASP_Stock::needs_database_warning() );
		//Saving a product clears it, and the next check finds the supported database.
		delete_transient( 'asp_stock_db_warning' );
		$this->assertFalse( ASP_Stock::needs_database_warning() );
	}

}
