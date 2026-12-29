<?php
/**
 * Durable stock decisions, independent of order posts and transient expiration.
 *
 * A conditional stock update alone can prevent overselling, but cannot identify
 * a repeated payment or recover an interrupted fulfillment. The published-order
 * check cannot help when orders are disabled, and the existing site-wide processing
 * option is not an atomic, per-payment lock.
 *
 * A payment-scoped connection lock prevents concurrent fulfillment. The stock
 * row lock serializes allocations for different payments, and the InnoDB
 * transaction commits the inventory change and decision together.
 *
 * This does not reserve stock before payment. An allocation error may occur
 * before a decision can be saved, and a hard process termination may prevent
 * the shutdown review notification. Both cases can require manual reconciliation.
 */
class ASP_Stock {
	private $key;
	private $lock;
	private $locked = false;
	private $review_data = null;
	private $transaction_id;

	/**
	 * @param string $transaction_id PaymentIntent ID or the validated free-order transaction ID.
	 */
	public function __construct( $transaction_id ) {
		global $wpdb;
		$this->transaction_id = $transaction_id;
		$this->key = 'asp_stock_' . hash( 'sha256', $transaction_id );
		$this->lock = 'asp_stock_' . substr( hash( 'sha256', $wpdb->prefix . $transaction_id ), 0, 48 );
		register_shutdown_function( array( $this, 'finish_request' ) );
	}

	/**
	 * Whether the admin pages show the database warning: a product uses stock control and the database fails the checks.
	 * The result is saved for a day (saving a product clears it), so the admin pages don't run the checks on every page load.
	 *
	 * @return bool
	 */
	public static function needs_database_warning() {
		$saved = get_transient( 'asp_stock_db_warning' );
		if ( 'yes' === $saved || 'no' === $saved ) {
			return 'yes' === $saved;
		}
		global $wpdb;
		$uses_stock = (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM $wpdb->postmeta pm INNER JOIN $wpdb->posts p ON p.ID = pm.post_id
			WHERE pm.meta_key = 'asp_product_enable_stock' AND pm.meta_value = '1' AND p.post_type = %s AND p.post_status <> 'trash' LIMIT 1",
			ASPMain::$products_slug
		) );
		$warning = $uses_stock && ! self::database_supported();
		set_transient( 'asp_stock_db_warning', $warning ? 'yes' : 'no', DAY_IN_SECONDS );
		return $warning;
	}

	/** Probe the same database capabilities required for safe stock allocation. */
	public static function database_supported() {
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		$lock = 'asp_stock_check_' . substr( hash( 'sha256', $wpdb->prefix ), 0, 32 );
		try {
			foreach ( array( $wpdb->postmeta, $wpdb->options ) as $table ) {
				$engine = $wpdb->get_var( $wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table
				) );
				if ( 'INNODB' !== strtoupper( (string) $engine ) ) {
					return false;
				}
			}
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
			if ( 1 === (int) $acquired ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
			// A busy probe lock still proves the function is available.
			return null !== $acquired && ! $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Check the database directly so an existing decision survives settings changes
	 * and cannot be hidden by a stale WordPress option cache.
	 *
	 * @param string $transaction_id Transaction whose stock decision is being checked.
	 * @return bool Whether a persistent decision exists.
	 */
	public static function has_decision( $transaction_id ) {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM $wpdb->options WHERE option_name = %s",
			'asp_stock_' . hash( 'sha256', $transaction_id )
		) );
	}

	/**
	 * Arm the shutdown check after allocation and before running delivery hooks.
	 * complete() disarms it only after the completed decision has been saved.
	 *
	 * @param array $data Validated payment details used to create a review order.
	 */
	public function watch_fulfillment( $data ) {
		$this->review_data = $data;
	}

	/**
	 * Flag interrupted fulfillment when PHP runs shutdown callbacks.
	 * A hard process termination may skip this callback, but the persistent
	 * processing decision still prevents automatic delivery on a later retry.
	 */
	public function finish_request() {
		if ( null !== $this->review_data ) {
			// A fatal error or early exit after allocation needs reconciliation, not a second delivery attempt.
			self::hold( $this->transaction_id, $this->review_data );
		}
		$this->unlock();
	}

	/** Release this request's connection lock without deleting its permanent decision. */
	public function unlock() {
		global $wpdb;
		if ( $this->locked ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock ) );
			$this->locked = false;
		}
	}

	/**
	 * Only ready, ready_without_stock, or ready_stock_disabled may fulfill.
	 * A previous processing decision requires merchant reconciliation because
	 * delivery hooks may already have run before that request was interrupted.
	 *
	 * @param int $product_id Product whose inventory is being allocated.
	 * @param int $quantity Validated whole-number quantity for the complete order.
	 * @param bool $accept_held Whether an authorized merchant is accepting a held order.
	 * @param bool $without_stock Whether that merchant explicitly confirmed the shortage override.
	 * @return string Admin acceptance additionally returns insufficient for a second confirmation,
	 *                ready_without_stock for an approved override, ready_stock_disabled when stock
	 *                control is disabled, or interrupted for manual reconciliation.
	 *                ready permits delivery, completed skips repeat delivery,
	 *                busy means the lock could not be acquired, held requires review,
	 *                and error means allocation could not be safely completed.
	 */
	public function claim( $product_id, $quantity, $accept_held = false, $without_stock = false ) {
		global $wpdb;
		// Keep the lock through fulfillment. A duplicate callback must not run delivery hooks concurrently.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock ) ) ) {
			return 'busy';
		}
		$this->locked = true;
		// Transactions must cover both inventory and the durable decision.
		foreach ( array( $wpdb->postmeta, $wpdb->options ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table
			) );
			if ( 'INNODB' !== strtoupper( (string) $engine ) ) {
				return 'error';
			}
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return 'error';
		}
		try {
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT option_value FROM $wpdb->options WHERE option_name = %s FOR UPDATE", $this->key
			) );
			if ( $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}
			if ( null !== $existing && ! ( $accept_held && 'held' === $existing ) ) {
				$wpdb->query( 'ROLLBACK' );
				return 'completed' === $existing ? 'completed' : ( $accept_held ? 'interrupted' : 'held' );
			}
			if ( $accept_held && $quantity < 1 ) {
				throw new RuntimeException( 'Invalid stock quantity.' );
			}
			$stock_disabled = false;
			if ( $accept_held ) {
				$enabled = $wpdb->get_var( $wpdb->prepare(
					"SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d
					AND meta_key = 'asp_product_enable_stock' ORDER BY meta_id LIMIT 1 FOR UPDATE", $product_id
				) );
				if ( $wpdb->last_error ) {
					throw new RuntimeException( $wpdb->last_error );
				}
				$stock_disabled = ! $enabled;
			}
			$stock = null;
			if ( ! $stock_disabled ) {
				// Lock inventory so different payments for the same product serialize their deductions.
				$stock = $wpdb->get_row( $wpdb->prepare(
					"SELECT meta_id, meta_value FROM $wpdb->postmeta WHERE post_id = %d
					AND meta_key = 'asp_product_stock_items' ORDER BY meta_id LIMIT 1 FOR UPDATE", $product_id
				) );
				if ( $wpdb->last_error ) {
					throw new RuntimeException( $wpdb->last_error );
				}
			}
			$available = $stock && $quantity > 0 && is_numeric( $stock->meta_value ) && (int) $stock->meta_value >= $quantity;
			if ( $available && 1 !== $wpdb->query( $wpdb->prepare(
				"UPDATE $wpdb->postmeta SET meta_value = CAST(meta_value AS SIGNED) - %d WHERE meta_id = %d",
				$quantity, $stock->meta_id
			) ) ) {
				throw new RuntimeException( 'Stock update failed.' );
			}
			// Persist shortages too. Restocking must not automatically fulfill an already held payment.
			// This record and the inventory deduction are committed as one transaction.
			// A normal admin acceptance can ask for an explicit second confirmation.
			// The second request rechecks inventory and deducts it if stock has since become available.
			if ( $accept_held && ! $stock_disabled && ! $available && ! $without_stock ) {
				$wpdb->query( 'ROLLBACK' );
				return 'insufficient';
			}
			$override = $accept_held && ! $stock_disabled && ! $available && $without_stock;
			$state = ( $available || $override || $stock_disabled ) ? 'processing' : 'held';
			if ( null === $existing ) {
				$recorded = $wpdb->query( $wpdb->prepare(
					"INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $this->key, $state
				) );
			} else {
				$recorded = $wpdb->query( $wpdb->prepare(
					"UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = 'held'", $state, $this->key
				) );
			}
			if ( 1 !== $recorded || false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Stock decision could not be saved.' );
			}
			// Invalidate metadata only after the committed SQL update is visible to other requests.
			wp_cache_delete( $product_id, 'post_meta' );
			if ( $stock_disabled ) {
				return 'ready_stock_disabled';
			}
			return $override ? 'ready_without_stock' : ( $available ? 'ready' : 'held' );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			ASP_Debug_Logger::log( 'Stock transaction failed: ' . $e->getMessage(), false );
			return 'error';
		}
	}

	/** Record successful fulfillment after delivery hooks and notification handling return. */
	public function complete() {
		global $wpdb;
		// Raw reads/writes avoid stale option caches on concurrent requests.
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE $wpdb->options SET option_value = 'completed' WHERE option_name = %s AND option_value = 'processing'", $this->key
		) );
		$review_data = $this->review_data;
		// Handle the failure here so shutdown cannot replace the delivery-specific review reason.
		$this->review_data = null;
		try {
			if ( 1 !== $updated ) {
				$message = __( 'Fulfillment already ran, but its completion could not be recorded. Verify the order and delivery history before taking any action. Do not fulfill this order or send its confirmation again.', 'stripe-payments' );
				if ( null !== $review_data ) {
					self::hold( $this->transaction_id, $review_data, $message );
				} else {
					ASP_Debug_Logger::log( $message . ' ' . $this->transaction_id, false );
				}
			}
		} finally {
			$this->unlock();
		}
		return 1 === $updated;
	}

	/**
	 * Save a private review order when order creation is allowed.
	 * Notify the merchant even when there is no local order to edit.
	 * A previously flagged order does not send another administrator notification.
	 * This method does not refund a captured payment or restore allocated stock.
	 *
	 * @param string $transaction_id Transaction associated with the exception.
	 * @param array  $data Validated product and payment details.
	 * @param string|null $message Specific reconciliation instructions for the merchant.
	 * @return string Buyer-facing review message.
	 */
	public static function hold( $transaction_id, $data, $message = null ) {
		$order = new ASP_Order_Item();
		$id = $order->find( 'pi_id', $transaction_id );
		if ( ! $id && $order->can_create() ) {
			$id = $order->create( $data['product_id'], $transaction_id );
		}
		$message = $message ?? __( 'Stock allocation or interrupted fulfillment requires review. Verify the payment and inventory before fulfilling this order. If you cannot fulfill it, issue any required refund from the Stripe Dashboard. Stripe refunds do not automatically update this local order.', 'stripe-payments' );
		if ( $id ) {
			$already_held = 'stock_review' === $order->get_status();
			if ( $already_held ) {
				// Fill missing fields on older review orders without replacing their original recorded choices.
				$saved_data = get_post_meta( $id, 'order_data', true );
				$data = array_replace( $data, is_array( $saved_data ) ? $saved_data : array() );
			}
			unset( $data['item_url'] );
			if ( ! empty( $data['var_applied'] ) ) {
				foreach ( $data['var_applied'] as &$variation ) {
					// Keep IDs, names and prices for manual fulfillment, but never store delivery URLs here.
					unset( $variation['url'] );
				}
				unset( $variation );
			}
			update_post_meta( $id, 'order_data', $data );
			update_post_meta( $id, 'charge_data', $data['charge'] );
			// Render the normal order details in the editor while keeping the post private throughout.
			$order->update_legacy( $data, $data['charge'], 'private' );
			if ( ! $already_held ) {
				$order->change_status( 'stock_review', $message );
			}
		}
		// Without a review post, use a payment-specific marker to avoid repeat notifications.
		if ( $id ? ! $already_held : add_option( 'asp_stock_notice_' . hash( 'sha256', $transaction_id ), '1', '', false ) ) {
			$email_body = $message . "\n" . $transaction_id;
			if ( $id ) {
				$email_body .= "\n" . admin_url( 'post.php?post=' . $id . '&action=edit' );
			}
			$email_sent = wp_mail( get_option( 'admin_email' ), __( 'Stripe payment requires stock review', 'stripe-payments' ), $email_body );
			// wp_mail() reports mailer acceptance, which does not guarantee inbox delivery.
			$email_log = $email_sent ? 'Stock review notification accepted by mailer for transaction: ' : 'Stock review notification could not be sent for transaction: ';
			ASP_Debug_Logger::log( $email_log . $transaction_id, (bool) $email_sent );
		}
		ASP_Debug_Logger::log( $message . ' ' . $transaction_id, false );
		return __( 'This order needs seller review before delivery. Please contact the seller before attempting another payment.', 'stripe-payments' );
	}
}
