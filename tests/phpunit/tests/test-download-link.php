<?php
/**
 * The download link of a product: where it comes from (ASP_Product_Item::get_download_url(), used by the payment processing)
 * and how it is shown (the checkout result page and [asp_show_my_transactions]).
 *
 * The security report of December 2026 (stored XSS, fixed after 2.1.7): the payment form's asp_item_url (base64) was used as
 * the order's download link, and the checkout result page put it in href="{item_url}" without escaping.
 */
class Test_Download_Link extends WP_UnitTestCase {

	const PRODUCT_LINK = 'https://example.com/downloads/file.pdf?a=1&b=2';
	const BAD_LINK     = 'javascript:alert(document.domain)//" onmouseover="alert(1)" x="';

	private $saved_post;

	public function set_up() {
		parent::set_up();
		$this->saved_post = $_POST;
	}

	public function tear_down() {
		$_POST = $this->saved_post;
		remove_all_filters( 'asp_item_url_process' );
		$sess = ASP_Session::get_instance();
		$sess->set_transient_data( 'asp_data', array() );
		$sess->set_transient_data( 'asp_checkout_data_tags', array() );
		$sess->set_transient_data( 'asp_checkout_data_vals', array() );
		parent::tear_down();
	}

	private function download_url( $product_id, $posted = null ) {
		$_POST = array();
		if ( null !== $posted ) {
			$_POST['asp_item_url'] = $posted;
		}
		$item = new ASP_Product_Item( $product_id );
		return $item->get_download_url();
	}

	private function assert_no_injected_html( $html ) {
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringNotContainsString( 'onmouseover', $html );
		$this->assertStringNotContainsString( 'attacker.example', $html );
	}

	public function test_the_product_link_is_used() {
		$product_id = ASP_Test_Factory::create_product( '1', array( 'asp_product_upload' => self::PRODUCT_LINK ) );

		$this->assertSame( self::PRODUCT_LINK, $this->download_url( $product_id ) );
	}

	public function test_a_link_sent_in_the_payment_form_is_ignored() {
		$product_id = ASP_Test_Factory::create_product( '1', array( 'asp_product_upload' => self::PRODUCT_LINK ) );

		$this->assertSame( self::PRODUCT_LINK, $this->download_url( $product_id, base64_encode( self::BAD_LINK ) ), 'The reported request.' );
		$this->assertSame( self::PRODUCT_LINK, $this->download_url( $product_id, base64_encode( 'https://attacker.example/file.exe' ) ) );
		$this->assertSame( self::PRODUCT_LINK, $this->download_url( $product_id, array( 'x' ) ), 'An array must not cause a PHP error.' );
	}

	public function test_a_product_without_a_link_has_no_download_link() {
		$product_id = ASP_Test_Factory::create_product( '1' );

		$this->assertSame( '', $this->download_url( $product_id ) );
		$this->assertSame( '', $this->download_url( $product_id, base64_encode( 'https://attacker.example/file.exe' ) ), 'A link sent for a product without a download must be ignored.' );
		$this->assertSame( '', $this->download_url( $product_id, 'asp-sd-process' ) );
	}

	/**
	 * The Secure Downloads add-on puts 'asp-sd-process' in the payment form and swaps it for a protected link
	 * in its asp_item_url_process filter (the link is base64, like the filter's input).
	 */
	public function test_the_secure_downloads_placeholder_still_works() {
		$product_id = ASP_Test_Factory::create_product( '1', array( 'asp_product_upload' => self::PRODUCT_LINK ) );
		add_filter(
			'asp_item_url_process',
			function ( $item_url ) {
				return 'asp-sd-process' === $item_url ? base64_encode( 'https://example.com/?asp_sd_download=token123' ) : $item_url;
			}
		);

		$this->assertSame( 'https://example.com/?asp_sd_download=token123', $this->download_url( $product_id, 'asp-sd-process' ) );
	}

	/**
	 * Without the add-on (or when its saved link has expired), nothing replaces the placeholder: no link instead of a broken one.
	 */
	public function test_the_placeholder_without_the_add_on_gives_no_link() {
		$product_id = ASP_Test_Factory::create_product( '1', array( 'asp_product_upload' => self::PRODUCT_LINK ) );

		$this->assertSame( '', $this->download_url( $product_id, 'asp-sd-process' ) );
	}

	/**
	 * Orders saved before the fix can have a bad link, so the checkout result page escapes it too.
	 */
	public function test_the_checkout_result_page_escapes_the_link() {
		$product_id = ASP_Test_Factory::create_product( '1' );
		$data       = ASP_Test_Factory::order_data( $product_id, array( 'item_url' => self::BAD_LINK ) );
		unset( $data['charge'] );
		ASP_Session::get_instance()->set_transient_data( 'asp_data', $data );

		$html = do_shortcode( '[accept_stripe_payment_checkout]' );

		$this->assertStringContainsString( 'Thank you for your payment.', $html );
		$this->assert_no_injected_html( $html );
	}

	public function test_the_checkout_result_page_shows_a_good_link() {
		$product_id = ASP_Test_Factory::create_product( '1' );
		$data       = ASP_Test_Factory::order_data( $product_id, array( 'item_url' => self::PRODUCT_LINK ) );
		unset( $data['charge'] );
		ASP_Session::get_instance()->set_transient_data( 'asp_data', $data );

		$html = do_shortcode( '[accept_stripe_payment_checkout]' );

		$this->assertStringContainsString( 'href="https://example.com/downloads/file.pdf?a=1&#038;b=2"', $html );
	}

	/**
	 * A customized result page ([accept_stripe_payment_checkout]...[/accept_stripe_payment_checkout]) with the {item_url} tag
	 * and the {download_url} email tag (it comes from the email tags saved in the session).
	 */
	public function test_the_customized_checkout_result_page_escapes_the_link() {
		$product_id = ASP_Test_Factory::create_product( '1' );
		$data       = ASP_Test_Factory::order_data( $product_id, array( 'item_url' => self::BAD_LINK ) );
		unset( $data['charge'] );
		$sess = ASP_Session::get_instance();
		$sess->set_transient_data( 'asp_data', $data );
		$sess->set_transient_data( 'asp_checkout_data_tags', array( '{download_url}' ) );
		$sess->set_transient_data( 'asp_checkout_data_vals', array( self::BAD_LINK ) );

		$html = do_shortcode( '[accept_stripe_payment_checkout]<a href="{item_url}">One</a> <a href="{download_url}">Two</a>[/accept_stripe_payment_checkout]' );

		$this->assertStringContainsString( '<a href="">One</a>', $html );
		$this->assertStringContainsString( '<a href="">Two</a>', $html );
		$this->assert_no_injected_html( $html );
	}

	public function test_my_transactions_escapes_the_link() {
		$user_id    = self::factory()->user->create();
		$product_id = ASP_Test_Factory::create_product( '1' );
		$order_id   = wp_insert_post(
			array(
				'post_type'   => 'stripe_order',
				'post_title'  => 'Test order',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $order_id, 'asp_user_id', $user_id );
		update_post_meta( $order_id, 'order_data', ASP_Test_Factory::order_data( $product_id, array( 'item_url' => self::BAD_LINK ) ) );
		wp_set_current_user( $user_id );

		$html = do_shortcode( '[asp_show_my_transactions]' );

		$this->assertStringContainsString( 'Click here to download', $html );
		$this->assert_no_injected_html( $html );
	}
}
