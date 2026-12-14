<?php

/**
 * The buyer's session: checkout data (the form data, the captcha result, the order for the checkout result page) saved in a
 * transient, whose key is in the buyer's asp_transient_id cookie.
 *
 * The cookie is only set when a checkout starts (the payment popup is loaded) or when there is data to save, not on every page.
 * A visitor without the cookie has no session and reads nothing; a transient is never shared between visitors.
 */
class ASP_Session {

	const COOKIE_NAME = 'asp_transient_id';

	protected static $instance = null;
	private $transient_id      = '';

	public function __construct() {
		self::$instance = $this;
		$this->init();
	}

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Uses the session of the visitor's cookie, if there is one. Doesn't start a session.
	 */
	public function init() {
		$cookie_id = isset( $_COOKIE[ self::COOKIE_NAME ] ) ? $_COOKIE[ self::COOKIE_NAME ] : '';
		//Only an ID in the format the plugin creates is accepted.
		$this->transient_id = is_string( $cookie_id ) && preg_match( '/^[0-9a-f]{32}$/D', $cookie_id ) ? $cookie_id : '';
	}

	/**
	 * Starts a session for a visitor who doesn't have one: creates the ID and sets the cookie.
	 * Call it before the page output. After the output started, the session only lasts for the current request.
	 */
	public function start() {
		if ( '' !== $this->transient_id ) {
			return;
		}
		$this->transient_id = bin2hex( random_bytes( 16 ) );
		if ( ! headers_sent() ) {
			$cookiepath    = ! defined( 'COOKIEPATH' ) ? '/' : COOKIEPATH;
			$cookie_domain = ! defined( 'COOKIE_DOMAIN' ) ? '' : (string) COOKIE_DOMAIN;
			//Secure on HTTPS sites. HttpOnly: no script needs to read it.
			setcookie( self::COOKIE_NAME, $this->transient_id, time() + 604800, $cookiepath, $cookie_domain, is_ssl(), true );
		}
	}

	private function get_transient_name() {
		return 'asp_session_data_' . $this->transient_id;
	}

	public function set_transient_data( $name, $data ) {
		$this->start();
		$curr_data = get_transient( $this->get_transient_name() );
		if ( empty( $curr_data ) ) {
			$curr_data = array();
		}
		$curr_data[ $name ] = wp_json_encode( $data );
		delete_transient( $this->get_transient_name() );
		set_transient( $this->get_transient_name(), $curr_data, 3600 );
	}

	public function get_transient_data( $name, $default = false ) {
		if ( '' === $this->transient_id ) {
			return $default;
		}
		$curr_data = get_transient( $this->get_transient_name() );
		if ( empty( $curr_data ) ) {
			return $default;
		}
		if ( ! isset( $curr_data[ $name ] ) ) {
			return $default;
		}
		return json_decode( $curr_data[ $name ], true );
	}

}

ASP_Session::get_instance();
