<?php
/**
 * The buyer's session (ASP_Session) and the tax of the [asp_product] shortcode, which was saved in it.
 *
 * Fixed after 2.1.9: with the "Don't Use Cookie" setting on, all visitors shared one session. The setting is gone; the session
 * starts when a checkout starts, and a visitor without the cookie has no session.
 */
class Test_Session extends WP_UnitTestCase {

	const ID = '0123456789abcdef0123456789abcdef';

	private $saved_cookie;
	private $saved_get;

	public function set_up() {
		parent::set_up();
		$this->saved_cookie = $_COOKIE;
		$this->saved_get    = $_GET;
		unset( $_COOKIE['asp_transient_id'], $_GET['btn_uniq_id'] );
	}

	public function tear_down() {
		$_COOKIE = $this->saved_cookie;
		$_GET    = $this->saved_get;
		//The session object is a singleton: the other tests get a new one.
		new ASP_Session();
		parent::tear_down();
	}

	/** A request of a visitor with this cookie (null: no cookie). */
	private function visitor( $cookie = null ) {
		unset( $_COOKIE['asp_transient_id'] );
		if ( null !== $cookie ) {
			$_COOKIE['asp_transient_id'] = $cookie;
		}
		return new ASP_Session();
	}

	public function test_data_is_kept_for_the_same_cookie() {
		$this->visitor( self::ID )->set_transient_data( 'asp_data', array( 'txn_id' => 'ch_1' ) );

		$this->assertSame( array( 'txn_id' => 'ch_1' ), $this->visitor( self::ID )->get_transient_data( 'asp_data' ) );
	}

	public function test_other_visitors_dont_get_the_data() {
		$this->visitor( self::ID )->set_transient_data( 'asp_data', array( 'txn_id' => 'ch_1' ) );

		$this->assertFalse( $this->visitor()->get_transient_data( 'asp_data' ) );
		$this->assertSame( 'none', $this->visitor()->get_transient_data( 'asp_data', 'none' ) );
		$this->assertFalse( $this->visitor( str_repeat( 'a', 32 ) )->get_transient_data( 'asp_data' ) );
	}

	/**
	 * The saved "Don't Use Cookie" setting of an older version must not bring the shared session back.
	 */
	public function test_the_old_dont_use_cookie_setting_is_ignored() {
		ASP_Test_Factory::update_settings( array( 'dont_use_cookie' => 1 ) );
		$this->visitor()->set_transient_data( 'asp_data', array( 'txn_id' => 'ch_1' ) );

		$this->assertFalse( $this->visitor()->get_transient_data( 'asp_data' ) );
		$this->assertFalse( get_transient( '' ), 'The transient without a name was the shared session.' );
		$this->assertFalse( get_transient( 'asp_session_data_' ) );
	}

	public function test_data_saved_without_a_cookie_is_available_in_the_same_request() {
		$session = $this->visitor();
		$session->set_transient_data( 'first', 1 );
		$session->set_transient_data( 'second', 2 );

		$this->assertSame( 1, $session->get_transient_data( 'first' ) );
		$this->assertSame( 2, $session->get_transient_data( 'second' ) );
	}

	public function test_only_an_id_in_the_plugins_format_is_accepted() {
		foreach ( array( '', 'x', strtoupper( self::ID ), self::ID . "\n", self::ID . '0', array( self::ID ) ) as $cookie ) {
			$this->visitor( $cookie )->set_transient_data( 'asp_data', 'saved' );

			$this->assertFalse( $this->visitor( $cookie )->get_transient_data( 'asp_data' ), 'Cookie: ' . wp_json_encode( $cookie ) );
		}
	}

	private function popup_tax( $product_id, $token ) {
		$_GET['btn_uniq_id'] = $token;
		$item                = new ASP_Product_Item( $product_id );
		return $item->get_tax();
	}

	public function test_the_shortcode_tax_is_used_in_the_popup() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_tax' => '10' ) );
		$item       = new ASP_Product_Item( $product_id );

		$this->assertSame( '20', $this->popup_tax( $product_id, $item->get_tax_override_token( '20' ) ) );
		$this->assertSame( '8.5', $this->popup_tax( $product_id, $item->get_tax_override_token( '8.50' ) ) );
		$this->assertSame( '0', $this->popup_tax( $product_id, $item->get_tax_override_token( '0' ) ), 'The shortcode can turn the tax off.' );
	}

	public function test_a_changed_shortcode_tax_is_ignored() {
		$product_id = ASP_Test_Factory::create_product( '10', array( 'asp_product_tax' => '10' ) );
		$other_id   = ASP_Test_Factory::create_product( '10', array( 'asp_product_tax' => '10' ) );
		$item       = new ASP_Product_Item( $product_id );
		$token      = $item->get_tax_override_token( '20' );
		$signature  = substr( $token, 3 );

		$this->assertSame( '10', $this->popup_tax( $product_id, '0_' . $signature ) );
		$this->assertSame( '10', $this->popup_tax( $product_id, '20_' ) );
		$this->assertSame( '10', $this->popup_tax( $product_id, '20' ) );
		$this->assertSame( '10', $this->popup_tax( $product_id, 'asp_button693d5f0a1b2c34.12345678' ), 'The ID from a page cached before the update.' );
		$this->assertSame( '10', $this->popup_tax( $other_id, $token ), 'The tax of another product.' );
	}

	public function test_showing_a_button_with_a_tax_saves_nothing_in_the_session() {
		$product_id = ASP_Test_Factory::create_product( '10' );
		$session    = $this->visitor();

		$html = do_shortcode( '[asp_product id="' . $product_id . '" tax="20"]' );

		$this->assertStringContainsString( 'btn_uniq_id=20_', $html );
		$id = new ReflectionProperty( 'ASP_Session', 'transient_id' );
		if ( PHP_VERSION_ID < 80100 ) {
			$id->setAccessible( true );
		}
		$this->assertSame( '', $id->getValue( $session ), 'The session must not start.' );
	}

	public function test_the_checkout_result_page_is_recognized() {
		$shortcodes = AcceptStripePaymentsShortcode::get_instance();
		$pages      = array();
		foreach ( array( 'result' => '[accept_stripe_payment_checkout]', 'error' => '[accept_stripe_payment_checkout_error]{error_msg}[/accept_stripe_payment_checkout_error]', 'other' => 'Hello' ) as $name => $content ) {
			$pages[ $name ] = self::factory()->post->create(
				array(
					'post_type'    => 'page',
					'post_content' => $content,
				)
			);
		}

		$this->go_to( get_permalink( $pages['result'] ) );
		$this->assertTrue( $shortcodes->is_checkout_result_page() );
		$this->go_to( get_permalink( $pages['error'] ) );
		$this->assertTrue( $shortcodes->is_checkout_result_page() );
		$this->go_to( get_permalink( $pages['other'] ) );
		$this->assertFalse( $shortcodes->is_checkout_result_page() );

		//The page from the settings, with the shortcode outside of the post content (a page builder).
		ASP_Test_Factory::update_settings( array( 'checkout_url' => get_permalink( $pages['other'] ) ) );
		$this->assertTrue( $shortcodes->is_checkout_result_page() );
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( $shortcodes->is_checkout_result_page() );
	}
}
