<?php
/**
 * The amount check before the PaymentIntent is created (ASP_Product_Item::validate_total_amount).
 *
 * The create PaymentIntent request (asp_pp_create_pi) sends the amount in cents from the browser, and the PaymentIntent
 * is created with that amount. This check recalculates the total on the server from the product settings and the
 * buyer's choices (quantity, coupon, variations, address), and rejects the request when the amounts don't match.
 * The arguments are passed the same way handle_create_pi() passes them (the amount and quantity are strings from $_POST).
 */
class Test_Amount_Validation extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		ASP_Test_Factory::update_settings( array( 'coupons_enabled' => 1 ) );
	}

	private function validate( $product_id, $amount, $quantity = '', $custom_inputs = array() ) {
		$item   = new ASP_Product_Item( $product_id );
		$result = $item->validate_total_amount( $amount, $quantity, ASP_Test_Factory::custom_inputs( $custom_inputs ) );
		return array( $result, $item->get_last_error() );
	}

	public function test_the_correct_amount_is_accepted() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_product_tax'      => '10',
				'asp_product_shipping' => '5',
			)
		);

		list( $valid, $error ) = $this->validate( $product_id, '1600' );

		$this->assertTrue( $valid, $error );
	}

	public function test_a_lower_amount_is_rejected() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_product_tax'      => '10',
				'asp_product_shipping' => '5',
			)
		);

		list( $valid, $error ) = $this->validate( $product_id, '100' );

		$this->assertFalse( $valid, 'A tampered (lower) amount was accepted.' );
		$this->assertStringContainsString( 'Price validation failed', $error );
		$this->assertStringContainsString( 'Expected: 16, Submitted: 1', $error );
	}

	public function test_a_higher_amount_is_rejected() {
		list( $valid ) = $this->validate( ASP_Test_Factory::create_product( '10' ), '1001' );

		$this->assertFalse( $valid );
	}

	public function test_the_product_quantity_is_used_when_the_buyer_sends_none() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_quantity' => '3' ) );

		list( $valid, $error ) = $this->validate( $product_id, '3000', '' );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '1000', '' );
		$this->assertFalse( $valid, 'The price of one item was accepted for a product sold in a quantity of 3.' );
	}

	public function test_the_amount_must_match_the_buyer_quantity() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_custom_quantity' => '1' ) );

		list( $valid, $error ) = $this->validate( $product_id, '4000', '4' );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '1000', '4' );
		$this->assertFalse( $valid, 'The price of one item was accepted for 4 items.' );
	}

	public function test_a_valid_coupon_lowers_the_expected_amount() {
		$product_id = ASP_Test_Factory::create_product( '10' );
		ASP_Test_Factory::create_coupon( 'SAVE20', '20', 'perc' );

		list( $valid, $error ) = $this->validate( $product_id, '800', '', array( 'coupon_code' => 'SAVE20' ) );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '800' );
		$this->assertFalse( $valid, 'The discounted amount was accepted without a coupon.' );
	}

	public function test_an_invalid_coupon_is_rejected() {
		$product_id = ASP_Test_Factory::create_product( '10' );
		ASP_Test_Factory::create_coupon( 'OLD20', '20', 'perc', array( 'exp_date' => gmdate( 'Y-m-d', strtotime( '-2 days' ) ) ) );

		list( $valid, $error ) = $this->validate( $product_id, '800', '', array( 'coupon_code' => 'NOSUCHCODE' ) );
		$this->assertFalse( $valid );
		$this->assertSame( 'Coupon not found.', $error );

		list( $valid, $error ) = $this->validate( $product_id, '800', '', array( 'coupon_code' => 'OLD20' ) );
		$this->assertFalse( $valid );
		$this->assertSame( 'Coupon has expired.', $error );
	}

	/**
	 * The coupon's product rules are checked before the payment too, not only by the payment processing after the card is charged.
	 */
	public function test_a_coupon_only_for_other_products_is_rejected() {
		$product_id       = ASP_Test_Factory::create_product( '10' );
		$other_product_id = ASP_Test_Factory::create_product( '10' );
		ASP_Test_Factory::create_coupon(
			'ONLYOTHER',
			'20',
			'perc',
			array(
				'only_for_allowed_products' => 1,
				'allowed_products'          => array( (string) $other_product_id ),
			)
		);

		list( $valid, $error ) = $this->validate( $product_id, '800', '', array( 'coupon_code' => 'ONLYOTHER' ) );

		$this->assertFalse( $valid, 'The discounted amount was accepted with a coupon that is only for another product.' );
		$this->assertSame( 'Coupon is not allowed for this product.', $error );
	}

	public function test_a_coupon_is_rejected_when_coupons_are_turned_off_for_the_product() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_coupons_setting' => '0' ) );
		ASP_Test_Factory::create_coupon( 'SAVE20', '20', 'perc' );

		list( $valid, $error ) = $this->validate( $product_id, '800', '', array( 'coupon_code' => 'SAVE20' ) );

		$this->assertFalse( $valid, 'The discounted amount was accepted for a product with coupons turned off.' );
		$this->assertSame( 'Applying coupon is not allowed for this product.', $error );
	}

	/**
	 * The order quantity (security report of November 2026): only the product's quantity when the buyer can't change it,
	 * and only a whole number of 1 or more when the buyer can.
	 */
	public function test_the_order_quantity() {
		$fixed = new ASP_Product_Item( ASP_Test_Factory::create_product( '50', array( 'asp_product_quantity' => '2' ) ) );
		$this->assertSame( 2, $fixed->get_order_quantity( '1' ), 'The buyer can\'t change a fixed quantity.' );
		$this->assertSame( 2, $fixed->get_order_quantity( '-1' ) );
		$this->assertSame( 2, $fixed->get_order_quantity( '' ) );

		$default = new ASP_Product_Item( ASP_Test_Factory::create_product( '10' ) );
		$this->assertSame( 1, $default->get_order_quantity( '5' ), 'A product without a quantity setting is sold one at a time.' );

		$custom = new ASP_Product_Item( ASP_Test_Factory::create_product( '10', array( 'asp_product_custom_quantity' => '1' ) ) );
		$this->assertSame( 3, $custom->get_order_quantity( '3' ) );
		$this->assertSame( 1, $custom->get_order_quantity( '' ), 'No quantity sent: the product\'s quantity.' );
		foreach ( array( '-1', '0', '1.5', 'abc', '-0' ) as $invalid ) {
			$this->assertFalse( $custom->get_order_quantity( $invalid ), "The quantity '{$invalid}' must be rejected." );
		}
	}

	/**
	 * The type used for the amount check (the create PaymentIntent request only checks the amount of 'one_time' products).
	 */
	public function test_the_type_for_the_amount_check() {
		$product_id = ASP_Test_Factory::create_product( '10' );
		$this->assertSame( 'one_time', ( new ASP_Product_Item( $product_id ) )->get_type_for_amount_check() );

		$product_id = ASP_Test_Factory::create_product( '0', array( 'asp_product_type' => 'donation' ) );
		$this->assertSame( 'donation', ( new ASP_Product_Item( $product_id ) )->get_type_for_amount_check(), 'A saved type must be kept.' );

		//No saved type, like products saved before the product type option and the [accept_stripe_payment] products.
		$product_id = ASP_Test_Factory::create_product( '10' );
		delete_post_meta( $product_id, 'asp_product_type' );
		$this->assertSame( 'one_time', ( new ASP_Product_Item( $product_id ) )->get_type_for_amount_check(), 'A product with a price and no saved type must be checked as one_time.' );

		$product_id = ASP_Test_Factory::create_product( '0' );
		delete_post_meta( $product_id, 'asp_product_type' );
		$this->assertSame( 'donation', ( new ASP_Product_Item( $product_id ) )->get_type_for_amount_check(), 'A product without a price (the buyer enters the amount) must not be checked as one_time.' );

		$product_id = ASP_Test_Factory::create_product( '0', array( 'asp_product_hide_amount_input' => '1' ) );
		delete_post_meta( $product_id, 'asp_product_type' );
		$this->assertSame( 'one_time', ( new ASP_Product_Item( $product_id ) )->get_type_for_amount_check(), 'Variations that make up the price must be checked as one_time.' );

		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_sub_plan_id' => 'plan_test' ) );
		delete_post_meta( $product_id, 'asp_product_type' );
		$this->assertSame( '', ( new ASP_Product_Item( $product_id ) )->get_type_for_amount_check(), 'A subscription product keeps its saved type (the Subscriptions add-on checks it).' );
	}

	public function test_price_variations_are_added_to_the_price() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_variations_groups' => array( 'Size', 'Gift_Wrap' ),
				'asp_variations_names'  => array( array( 'Small', 'Large' ), array( 'No', 'Yes' ) ),
				'asp_variations_prices' => array( array( '0', '5' ), array( '0', '2.5' ) ),
			)
		);

		// Legacy popups send "<group name>_<option index>"; a group name can contain "_".
		list( $valid, $error ) = $this->validate( $product_id, '1750', '', array( 'price_variation' => 'Size_1,Gift_Wrap_1' ) );
		$this->assertTrue( $valid, $error );

		list( $valid, $error ) = $this->validate( $product_id, '1000', '', array( 'price_variation' => 'Size_0,Gift_Wrap_0' ) );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '1000', '', array( 'price_variation' => 'Size_1,Gift_Wrap_1' ) );
		$this->assertFalse( $valid, 'The base price was accepted for the more expensive options.' );
	}

	public function test_price_variations_can_make_up_the_whole_price() {
		$product_id = ASP_Test_Factory::create_product(
			'0',
			array(
				//"Use variations only to construct the final price" option.
				'asp_product_hide_amount_input' => '1',
				'asp_variations_groups'         => array( 'Plan' ),
				'asp_variations_names'          => array( array( 'Basic', 'Pro' ) ),
				'asp_variations_prices'         => array( array( '8', '12' ) ),
			)
		);

		list( $valid, $error ) = $this->validate( $product_id, '1200', '', array( 'price_variation' => 'Plan_1' ) );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '800', '', array( 'price_variation' => 'Plan_1' ) );
		$this->assertFalse( $valid );
	}

	/**
	 * Variations only (Plan dropdown: Basic $10, Pro $50) and checkboxes (Extras: Loyalty discount - $5, Gift wrap + $2).
	 */
	private function variations_product() {
		return ASP_Test_Factory::create_product(
			'0',
			array(
				'asp_product_hide_amount_input' => '1',
				'asp_variations_groups'         => array( 'Plan', 'Extras' ),
				'asp_variations_names'          => array( array( 'Basic', 'Pro' ), array( 'Loyalty discount', 'Gift wrap' ) ),
				'asp_variations_prices'         => array( array( '10', '50' ), array( '-5', '2' ) ),
				'asp_variations_opts'           => array( array( 'type' => '0' ), array( 'type' => '2' ) ),
			)
		);
	}

	public function test_checkbox_variations_and_a_negative_option_chosen_once_are_accepted() {
		$product_id = $this->variations_product();

		list( $valid, $error ) = $this->validate( $product_id, '4700', '', array( 'price_variation' => 'Plan_1,Extras_0,Extras_1' ) );
		$this->assertTrue( $valid, $error );

		list( $valid, $error ) = $this->validate( $product_id, '4500', '', array( 'price_variation' => 'Plan_1,Extras_0' ) );
		$this->assertTrue( $valid, $error );
	}

	/**
	 * The security report of December 2026 (fixed after 2.1.8, ASP-014): a negative option repeated to stack its discount.
	 */
	public function test_each_required_group_needs_a_selection_even_when_its_option_is_free() {
		$id = $this->variations_product();
		update_post_meta( $id, 'asp_variations_groups', array( 'Plan', 'Extras', 'Delivery' ) );
		update_post_meta( $id, 'asp_variations_names', array( array( 'Basic' ), array( 'Gift wrap' ), array( 'Standard' ) ) );
		update_post_meta( $id, 'asp_variations_opts', array( '0', '2', '1' ) );
		update_post_meta( $id, 'asp_variations_prices', array( array( '10' ), array( '2' ), array( '0' ) ) );

		foreach ( array( '', 'Plan_0', 'Delivery_0' ) as $partial ) {
			list( $valid, $error ) = $this->validate( $id, '1000', '', array( 'price_variation' => $partial ) );
			$this->assertFalse( $valid );
			$this->assertSame( 'Invalid variation selected.', $error );
		}
		list( $valid, $error ) = $this->validate( $id, '1000', '', array( 'price_variation' => 'Plan_0,Delivery_0' ) );
		$this->assertTrue( $valid, $error );
	}

	public function test_checkbox_only_product_accepts_no_selections() {
		$id = $this->variations_product();
		update_post_meta( $id, 'asp_variations_opts', array( '2', '2' ) );
		update_post_meta( $id, 'asp_product_shipping', '5' );
		list( $valid, $error ) = $this->validate( $id, '500' );
		$this->assertTrue( $valid, $error );
	}

	public function test_a_repeated_variation_option_is_rejected() {
		$product_id = $this->variations_product();

		list( $valid, $error ) = $this->validate( $product_id, '1000', '', array( 'price_variation' => 'Plan_1' . str_repeat( ',Extras_0', 8 ) ) );
		$this->assertFalse( $valid, 'Pro ($50) with the - $5 option 8 times was accepted for $10.' );
		$this->assertSame( 'Invalid variation selected.', $error );

		list( $valid ) = $this->validate( $product_id, '2000', '', array( 'price_variation' => 'Plan_0,Plan_0' ) );
		$this->assertFalse( $valid, 'The same dropdown option twice.' );
	}

	public function test_two_options_of_a_dropdown_or_radio_group_are_rejected() {
		$product_id = $this->variations_product();

		list( $valid ) = $this->validate( $product_id, '6000', '', array( 'price_variation' => 'Plan_0,Plan_1' ) );
		$this->assertFalse( $valid );

		update_post_meta( $product_id, 'asp_variations_opts', array( array( 'type' => '1' ), array( 'type' => '2' ) ) );
		list( $valid ) = $this->validate( $product_id, '6000', '', array( 'price_variation' => 'Plan_0,Plan_1' ) );
		$this->assertFalse( $valid, 'Radio group.' );
	}

	public function test_a_variation_that_does_not_exist_is_rejected() {
		$product_id = $this->variations_product();

		foreach ( array( 'Plan_7', 'Size_0', 'Plan_x', 'Plan', 'Plan_-1' ) as $price_variation ) {
			list( $valid, $error ) = $this->validate( $product_id, '1000', '', array( 'price_variation' => $price_variation ) );
			$this->assertFalse( $valid, $price_variation );
			$this->assertSame( 'Invalid variation selected.', $error, $price_variation );
		}
	}

	/**
	 * Legacy popups can send "Color_1,Color_1" for two groups with the same name.
	 */
	public function test_two_groups_with_the_same_name_still_work() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_variations_groups' => array( 'Color', 'Color' ),
				'asp_variations_names'  => array( array( 'Red', 'Blue' ), array( 'Matte', 'Glossy' ) ),
				'asp_variations_prices' => array( array( '0', '1' ), array( '0', '3' ) ),
			)
		);

		list( $valid, $error ) = $this->validate( $product_id, '1400', '', array( 'price_variation' => 'Color_1,Color_1' ) );
		$this->assertTrue( $valid, $error );
	}

	public function test_group_ids_distinguish_optional_and_required_groups_with_the_same_name() {
		$id = $this->variations_product();
		update_post_meta( $id, 'asp_variations_groups', array( 'Size', 'Size' ) );
		update_post_meta( $id, 'asp_variations_opts', array( '2', '0' ) );
		$inputs = array( 'variation_group_ids' => true, 'price_variation' => '1_1' );
		list( $valid, $error ) = $this->validate( $id, '200', '', $inputs );
		$this->assertTrue( $valid, $error );
		$inputs['price_variation'] = '0_1';
		list( $valid ) = $this->validate( $id, '5000', '', $inputs );
		$this->assertFalse( $valid );
	}

	public function test_missing_display_type_keeps_checkboxes_optional() {
		$id = $this->variations_product();
		delete_post_meta( $id, 'asp_variations_opts' );
		$variations = new ASPVariations( $id );
		$this->assertSame( '2', $variations->get_group( 0 )['type'] );
		$this->assertSame( array(), $variations->resolve_popup_selections( '', true ) );
		$this->assertCount( 2, $variations->resolve_popup_selections( '0_0,0_1', true ) );
	}

	public function test_tax_by_billing_country() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_product_collect_billing_addr' => '1',
				'asp_product_tax_variations_type'  => 'b',
				'asp_product_tax_variations'       => array(
					array( 'type' => '0', 'loc' => 'US', 'amount' => '10' ),
				),
			)
		);
		$us_buyer = array( 'billing_details' => ASP_Test_Factory::address_details( 'US', 'TX', 'Austin' ) );
		$de_buyer = array( 'billing_details' => ASP_Test_Factory::address_details( 'DE', '', 'Berlin' ) );

		list( $valid, $error ) = $this->validate( $product_id, '1100', '', $us_buyer );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '1000', '', $us_buyer );
		$this->assertFalse( $valid, 'The amount without the US tax was accepted for a US buyer.' );

		list( $valid, $error ) = $this->validate( $product_id, '1000', '', $de_buyer );
		$this->assertTrue( $valid, $error );
	}

	/**
	 * The tax of the [asp_product tax="20"] shortcode comes with the request as a signed token (fixed after 2.1.9).
	 */
	private function validate_with_tax_token( $product_id, $token, $amount, $custom_inputs = array() ) {
		$item = new ASP_Product_Item( $product_id );
		$item->apply_tax_override_token( $token );
		return $item->validate_total_amount( $amount, '', ASP_Test_Factory::custom_inputs( $custom_inputs ) );
	}

	public function test_the_shortcode_tax_is_used_for_the_amount() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_tax' => '10' ) );
		$item       = new ASP_Product_Item( $product_id );
		$token      = $item->get_tax_override_token( '20' );

		$this->assertTrue( $this->validate_with_tax_token( $product_id, $token, '1200' ) );
		$this->assertFalse( $this->validate_with_tax_token( $product_id, $token, '1100' ), 'The product\'s tax was accepted with the shortcode\'s tax.' );
		$this->assertTrue( $this->validate_with_tax_token( $product_id, $item->get_tax_override_token( '0' ), '1000' ), 'The shortcode can turn the tax off.' );
	}

	public function test_an_invalid_shortcode_tax_is_ignored() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_tax' => '10' ) );
		$item       = new ASP_Product_Item( $product_id );
		$signature  = substr( $item->get_tax_override_token( '20' ), 3 );

		foreach ( array( '', null, false, array( '0' ), '0', '0_', '0_' . $signature ) as $token ) {
			$this->assertFalse( $this->validate_with_tax_token( $product_id, $token, '1000' ), 'No tax was accepted with: ' . wp_json_encode( $token ) );
			$this->assertTrue( $this->validate_with_tax_token( $product_id, $token, '1100' ), 'The product\'s tax was rejected with: ' . wp_json_encode( $token ) );
		}
	}

	/**
	 * The popup uses the shortcode's tax until the buyer's country has its own tax.
	 */
	public function test_the_tax_by_country_replaces_the_shortcode_tax() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_product_collect_billing_addr' => '1',
				'asp_product_tax_variations_type'  => 'b',
				'asp_product_tax_variations'       => array(
					array( 'type' => '0', 'loc' => 'US', 'amount' => '10' ),
				),
			)
		);
		$item       = new ASP_Product_Item( $product_id );
		$token      = $item->get_tax_override_token( '20' );
		$us_buyer   = array( 'billing_details' => ASP_Test_Factory::address_details( 'US', 'TX', 'Austin' ) );
		$de_buyer   = array( 'billing_details' => ASP_Test_Factory::address_details( 'DE', '', 'Berlin' ) );

		$this->assertTrue( $this->validate_with_tax_token( $product_id, $token, '1100', $us_buyer ) );
		$this->assertTrue( $this->validate_with_tax_token( $product_id, $token, '1200', $de_buyer ) );
	}

	public function test_shipping_by_country() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_product_shipping'              => '3',
				'asp_product_collect_shipping_addr' => '1',
				'asp_product_shipping_variations'   => array(
					array( 'type' => '0', 'loc' => 'US', 'amount' => '7' ),
				),
			)
		);

		//$10 + $3 base shipping + $7 for the US.
		list( $valid, $error ) = $this->validate( $product_id, '2000', '', array( 'shipping_details' => ASP_Test_Factory::address_details( 'US' ) ) );
		$this->assertTrue( $valid, $error );

		list( $valid, $error ) = $this->validate( $product_id, '1300', '', array( 'shipping_details' => ASP_Test_Factory::address_details( 'DE' ) ) );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '1300', '', array( 'shipping_details' => ASP_Test_Factory::address_details( 'US' ) ) );
		$this->assertFalse( $valid, 'The amount without the US shipping was accepted.' );
	}

	public function test_the_surcharge_is_added() {
		$product_id = ASP_Test_Factory::create_product(
			'10',
			array(
				'asp_surcharge_amount' => '2.5',
				'asp_surcharge_type'   => 'flat',
			)
		);

		list( $valid, $error ) = $this->validate( $product_id, '1250' );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '1000' );
		$this->assertFalse( $valid, 'The amount without the surcharge was accepted.' );
	}

	public function test_zero_decimal_currency_amount() {
		$product_id = ASP_Test_Factory::create_product( '1000', array( 'asp_product_currency' => 'JPY' ) );

		list( $valid, $error ) = $this->validate( $product_id, '1000' );
		$this->assertTrue( $valid, $error );

		list( $valid ) = $this->validate( $product_id, '100000' );
		$this->assertFalse( $valid );
	}
}
