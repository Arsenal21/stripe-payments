<?php

class ASPOrder {

	/**
	 * Instance of this class.
	 *
	 * @since    1.0.0
	 *
	 * @var      object
	 */
	protected static $instance = null;
	private $order_status_tpl  = '<span class="asp-order-status%s">%s</span>';
	public $AcceptStripePayments;


	public function __construct() {
		self::$instance = $this;

		$this->AcceptStripePayments = AcceptStripePayments::get_instance();

		if ( is_admin() ) {
			//products meta boxes handler
			require_once WP_ASP_PLUGIN_PATH . 'admin/includes/class-asp-admin-order-meta-boxes.php';

			$show_incomplete = $this->AcceptStripePayments->get_setting( 'show_incomplete_orders' );

			if ( ! $show_incomplete ) {
				add_filter( 'pre_get_posts', array( $this, 'filter_posts' ) );
				add_filter( 'views_edit-stripe_order', array( $this, 'remove_views' ) );
			}
		}
	}

	public function register_post_type() {
		$labels = array(
			'name'               => _x( 'Orders', 'Post Type General Name', 'stripe-payments' ),
			'singular_name'      => _x( 'Order', 'Post Type Singular Name', 'stripe-payments' ),
			'parent_item_colon'  => __( 'Parent Order:', 'stripe-payments' ),
			'all_items'          => __( 'Orders', 'stripe-payments' ),
			'view_item'          => __( 'View Order', 'stripe-payments' ),
			'add_new_item'       => __( 'Add New Order', 'stripe-payments' ),
			'add_new'            => __( 'Add New', 'stripe-payments' ),
			'edit_item'          => __( 'Edit Order', 'stripe-payments' ),
			'update_item'        => __( 'Update Order', 'stripe-payments' ),
			'search_items'       => __( 'Search Order', 'stripe-payments' ),
			'not_found'          => __( 'Not found', 'stripe-payments' ),
			'not_found_in_trash' => __( 'Not found in Trash', 'stripe-payments' ),
		);
		$args   = array(
			'label'               => __( 'orders', 'stripe-payments' ),
			'description'         => __( 'Stripe Orders', 'stripe-payments' ),
			'labels'              => $labels,
			'supports'            => array( 'title', 'editor', 'excerpt', 'revisions', 'custom-fields' ),
			'hierarchical'        => false,
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => 'edit.php?post_type=' . ASPMain::$products_slug,
			'can_export'          => true,
			'has_archive'         => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'capability_type'     => 'post',
			'capabilities'        => array(
				'create_posts' => false, // Removes support for the "Add New" function
			),
			'map_meta_cap'        => true,
		);

		$args = apply_filters( 'asp_stripe_order_register_post_type_args', $args );

		register_post_type( 'stripe_order', $args );

		add_filter( 'manage_stripe_order_posts_columns', array( $this, 'manage_columns' ) );
		add_action( 'manage_stripe_order_posts_custom_column', array( $this, 'manage_custom_columns' ), 10, 2 );
		//set custom columns sortable
		//      add_filter( 'manage_edit-stripe_order_sortable_columns', array( $this, 'manage_sortable_columns' ) );

		if ( wp_doing_ajax() ) {
			add_action( 'wp_ajax_asp_order_capture_confirm', array( $this, 'order_capture_confirm' ) );
			add_action( 'wp_ajax_asp_order_capture_cancel', array( $this, 'order_capture_cancel' ) );
			add_action( 'wp_ajax_asp_order_accept', array( $this, 'order_accept' ) );
		}

	}

	/**
	 * Return an instance of this class.
	 *
	 * @since     1.0.0
	 *
	 * @return    object    A single instance of this class.
	 */
	public static function get_instance() {

		// If the single instance hasn't been set, set it now.
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function filter_posts( $wp_query ) {
		global $pagenow;

		if ( 'edit.php' !== $pagenow ) {
			return;
		}

		if ( ! is_admin() ) {
			return;
		}

		if ( $wp_query->is_main_query() && 'stripe_order' === $wp_query->query['post_type'] ) {
			if ( empty( $wp_query->query_vars['post_status'] ) ) {
				$wp_query->query_vars['post_status'] = array(
					'publish',
					'private',
					'trash',
				);
			}
		}
	}

	public function remove_views( $views ) {
		if ( ! current_user_can( ASP_MANAGEMENT_PERMISSION ) ) {
			return $views;
		}

		$remove_views = array( 'mine', 'pending', 'draft' );

		foreach ( (array) $remove_views as $view ) {
			if ( isset( $views[ $view ] ) ) {
				unset( $views[ $view ] );
			}
		}
		return $views;
	}

	public function manage_columns( $columns ) {
		$custom_columns = array(
			'total'  => __( 'Total', 'stripe-payments' ),
			'status' => __( 'Status', 'stripe-payments' ),
		);
		$columns        = array_merge( $columns, $custom_columns );
		return $columns;
	}

	public function manage_custom_columns( $column, $post_id ) {
		switch ( $column ) {
			case 'status':
				$data   = get_post_meta( $post_id, 'order_data', true );
				$status = get_post_meta( $post_id, 'asp_order_status', true );

				if ( empty( $status ) ) {

					if ( ! isset( $data['charge']->paid ) ||
					( isset( $data['charge']->paid ) && $data['charge']->paid &&
					$data['charge']->captured ) ) {
						echo sprintf( $this->order_status_tpl, ' paid', __( 'Paid', 'stripe-payments' ) );
					} else {
						if ( isset( $data['charge']->captured ) && false === $data['charge']->captured &&
						empty( $data['charge']->amount_refunded ) ) {
							echo sprintf( $this->order_status_tpl, ' authorized', __( 'Authorized', 'stripe-payments' ) );
							$action_nonce = wp_create_nonce( 'asp-order-actions-' . $post_id );
							echo '<div class="asp-order-actions-cont">';
							echo sprintf( '<a class="asp-order-action" data-action="confirm" href="#" data-order-id="%d" data-nonce="%s">' . __( 'Capture', 'stripe-payments' ) . '</a> | ', $post_id, $action_nonce );
							echo sprintf( '<a class= "asp-order-action" data-action="cancel" style="color:#a00;" href="#" data-order-id="%d" data-nonce="%s">' . __( 'Cancel', 'stripe-payments' ) . '</a>', $post_id, $action_nonce );
							echo '</div>';
						} else {
							echo sprintf( $this->order_status_tpl, ' canceled', __( 'Canceled', 'stripe-payments' ) );
						}
					}
				} else {
					//we have status set
					switch ( $status ) {
						case 'stock_review':
							echo sprintf( $this->order_status_tpl, ' stock_review', self::get_status_str( $status ) );
							if ( current_user_can( ASP_MANAGEMENT_PERMISSION ) && current_user_can( 'edit_post', $post_id ) ) {
								echo '<div class="asp-order-actions-cont">';
								echo sprintf( '<a class="asp-order-action" data-action="accept" href="#" data-order-id="%d" data-nonce="%s">%s</a>', $post_id, esc_attr( wp_create_nonce( 'asp-order-actions-' . $post_id ) ), esc_html__( 'Accept and fulfill', 'stripe-payments' ) );
								echo '</div>';
							}
							break;
						case 'authorized':
							echo sprintf( $this->order_status_tpl, ' ' . $status, self::get_status_str( $status ) );
							$action_nonce = wp_create_nonce( 'asp-order-actions-' . $post_id );
							echo '<div class="asp-order-actions-cont">';
							echo sprintf( '<a class="asp-order-action" data-action="confirm" href="#" data-order-id="%d" data-nonce="%s">' . __( 'Capture', 'stripe-payments' ) . '</a> | ', $post_id, $action_nonce );
							echo sprintf( '<a class= "asp-order-action" data-action="cancel" style="color:#a00;" href="#" data-order-id="%d" data-nonce="%s">' . __( 'Cancel', 'stripe-payments' ) . '</a>', $post_id, $action_nonce );
							echo '</div>';
							break;
						case 'error':
							$order_events = get_post_meta( $post_id, 'asp_order_events', false );
							if ( ! empty( $order_events ) && is_array( $order_events ) ) {
								echo sprintf( '<span class="asp-order-status%s" data-balloon-length="medium" data-balloon-pos="up" aria-label="%s">%s</span>', ' ' . $status, esc_attr( end( $order_events[0] )['comment'] ), self::get_status_str( $status ) );
							} else {
								echo sprintf( $this->order_status_tpl, ' ' . $status, self::get_status_str( $status ) );
							}
							break;
						default:
							echo sprintf( $this->order_status_tpl, ' ' . $status, self::get_status_str( $status ) );
							break;
					}
				}
				break;
			case 'total':
				$data = get_post_meta( $post_id, 'order_data', true );
				if ( $data ) {
					echo ASP_Utils::formatted_price( $data['paid_amount'], $data['currency_code'] );
				} else {
					echo '—';
				}
				break;
		}
	}

	private function protect_stock_review_download( $url, $product_id ) {
		if ( empty( $url ) ) {
			return '';
		}
		$protected_url = apply_filters( 'asp_stock_review_protect_download_url', $url, $product_id );
		if ( ! is_string( $protected_url ) || '' === $protected_url || $url === $protected_url ) {
			throw new RuntimeException( __( 'A protected download link could not be created. Review this order before sending it to the buyer.', 'stripe-payments' ) );
		}
		return $protected_url;
	}

	/**
	 * Fulfill a stock shortage explicitly accepted by a merchant.
	 * An interrupted delivery is deliberately kept for manual reconciliation:
	 * its hooks or email may already have run, so repeating them could deliver twice.
	 */
	public function order_accept() {
		$id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! current_user_can( ASP_MANAGEMENT_PERMISSION ) || ! current_user_can( 'edit_post', $id ) || 'stripe_order' !== get_post_type( $id ) ) {
			wp_send_json( array( 'success' => false, 'err_msg' => __( 'You cannot fulfill this order.', 'stripe-payments' ) ) );
		}
		check_ajax_referer( 'asp-order-actions-' . $id, 'nonce' );
		$order = new ASP_Order_Item();
		$order->set_id( $id );
		if ( 'stock_review' !== $order->get_status() ) {
			wp_send_json( array( 'success' => false, 'err_msg' => __( 'This order is no longer awaiting stock review. Refresh the orders page.', 'stripe-payments' ) ) );
		}

		// Load SDK classes before deserializing the saved charge and verifying the payment.
		ASP_Utils::load_stripe_lib();
		$data = get_post_meta( $id, 'order_data', true );
		$pi = get_post_meta( $id, 'pi_id', true );
		$stock = null;
		try {
			if ( ! is_array( $data ) || empty( $data['product_id'] ) || empty( $data['item_quantity'] ) || ! $pi ) {
				throw new RuntimeException( __( 'The saved order details are incomplete.', 'stripe-payments' ) );
			}
			$item = new ASP_Product_Item( $data['product_id'] );
			if ( $item->get_last_error() ) {
				throw new RuntimeException( $item->get_last_error() );
			}

			// Dashboard refunds are not synchronized locally. Fetch the current payment
			// before touching inventory or delivery, and stop if Stripe cannot be checked.
			$charge = isset( $data['charge'] ) ? $data['charge'] : null;
			if ( 0 !== strpos( $pi, 'free_' ) ) {
				$asp = AcceptStripePayments::get_instance();
				do_action( 'asp_ng_product_mode_keys', $data['product_id'] );
				$key = ! empty( $data['is_live'] ) ? $asp->APISecKey : $asp->APISecKeyTest;
				$api = ASP_Stripe_API::get_instance();
				$api->set_api_key( $key );
				if ( ASP_Utils::use_internal_api() ) {
					$intent = $api->get( 'payment_intents/' . $pi );
				} else {
					\Stripe\Stripe::setApiKey( $key );
					$intent = \Stripe\PaymentIntent::retrieve( $pi );
				}
				$charge = $intent ? $this->get_intent_charge( $intent, $api ) : false;
				if ( ! $intent || ! isset( $intent->status ) || 'succeeded' !== $intent->status || ! $charge || empty( $charge->paid ) ) {
					throw new RuntimeException( __( 'Unable to verify a successfully captured payment in Stripe. Fulfillment was stopped.', 'stripe-payments' ) );
				}
				// Preserve the latest charge so future local inspections also show the refund.
				$data['charge'] = $charge;
				update_post_meta( $id, 'order_data', $data );
				update_post_meta( $id, 'charge_data', $charge );
			}
			if ( ! is_object( $charge ) || ! empty( $charge->failure_code ) || ! empty( $charge->amount_refunded ) || ! empty( $charge->refunded ) ) {
				throw new RuntimeException( __( 'This payment is failed or refunded, or its record is missing. Fulfillment was stopped.', 'stripe-payments' ) );
			}

			// Resolve only the recorded choices. Stop if the product has changed enough that
			// its saved variation IDs no longer identify the purchased options.
			$variations = new ASPVariations( $data['product_id'] );
			if ( ! empty( $data['var_applied'] ) ) {
				foreach ( $data['var_applied'] as &$variation ) {
					$current = $variations->get_variation( $variation['grp_id'], $variation['id'] );
					if ( ! $current || $current['name'] !== $variation['name'] || $current['group_name'] !== $variation['group_name'] ) {
						throw new RuntimeException( __( 'The purchased variations have changed. Review this order manually.', 'stripe-payments' ) );
					}
					$variation['url'] = $current['url'];
				}
				unset( $variation );
			}

			// Older held orders have no trustworthy membership snapshot. Require manual review
			// for membership products rather than assigning the merchant's account.
			foreach ( array( 'swpm', 'emember' ) as $integration ) {
				$field = 'buyer_' . $integration . '_member_id';
				if ( ! isset( $data[ $field ] ) && get_post_meta( $data['product_id'], 'asp_product_' . $integration . '_level', true ) ) {
					throw new RuntimeException( __( 'This older order has no saved buyer membership identity. Please reconcile its membership manually before fulfillment.', 'stripe-payments' ) );
				}
				$data[ $field ] = isset( $data[ $field ] ) ? (int) $data[ $field ] : 0;
			}
			// Deactivation leaves sd_enable saved. Require the loaded add-on as well as its setting.
			$secure_downloads = class_exists( 'ASPSD_main', false )
				&& (bool) AcceptStripePayments::get_instance()->get_setting( 'sd_enable' );
			
			if ( $secure_downloads && ! has_filter( 'asp_stock_review_protect_download_url' ) ) {
				throw new RuntimeException( __( 'Please update the Secure Downloads add-on before fulfilling this order.', 'stripe-payments' ) );
			}

			$without_stock = isset( $_POST['without_stock'] ) && '1' === (string) $_POST['without_stock'];
			$stock = new ASP_Stock( $pi );
			$decision = $stock->claim( $data['product_id'], (int) $data['item_quantity'], true, $without_stock );
			if ( 'insufficient' === $decision ) {
				$stock->unlock();
				wp_send_json( array( 'success' => false, 'confirm_without_stock' => true ) );
			}
			if ( 'completed' === $decision ) {
				$stock->unlock();
				wp_send_json( array( 'success' => true, 'order_status' => sprintf( $this->order_status_tpl, ' paid', self::get_status_str( 'paid' ) ) ) );
			}
			if ( 'interrupted' === $decision ) {
				throw new RuntimeException( __( 'This order has an interrupted fulfillment attempt. Stock or delivery may already have been processed. Reconcile it manually before sending another confirmation.', 'stripe-payments' ) );
			}
			if ( ! in_array( $decision, array( 'ready', 'ready_without_stock', 'ready_stock_disabled' ), true ) ) {
				throw new RuntimeException( __( 'The order could not be allocated safely. It may be processing in another request. Please refresh and review it.', 'stripe-payments' ) );
			}

			$stock->watch_fulfillment( $data );
			if ( 'ready_stock_disabled' === $decision ) {
				$note = __( 'Merchant accepted this order for fulfillment with stock control disabled. No stock was deducted.', 'stripe-payments' );
			} elseif ( 'ready_without_stock' === $decision ) {
				$note = __( 'Merchant accepted and fulfilled this order despite insufficient stock. No stock was deducted.', 'stripe-payments' );
			} else {
				$note = __( 'Merchant accepted this order for fulfillment and deducted its stock quantity.', 'stripe-payments' );
			}
			// Record the override and actor before any external fulfillment action.
			$order->change_status( 'stock_review', $note . ' ' . sprintf( __( 'Merchant User ID: %d', 'stripe-payments' ), get_current_user_id() ) );
			$data['order_post_id'] = $id;
			$data['stock_items'] = (int) get_post_meta( $data['product_id'], 'asp_product_stock_items', true );
			$data['item_url'] = $secure_downloads ? $item->get_meta( 'asp_product_upload' ) : $item->get_download_url();
			if ( ! empty( $data['var_applied'] ) ) {
				foreach ( $data['var_applied'] as &$variation ) {
					if ( ! $secure_downloads && ! empty( $variation['url'] ) ) {
						$variation = apply_filters( 'asp_variation_url_process', $variation, $data );
					}
				}
				unset( $variation );
			}
			$data = apply_filters( 'asp_ng_payment_completed', $data, $data['product_id'] );
			if ( $secure_downloads ) {
				// Protect the final files, including any PDF generated by a completion filter.
				$data['item_url'] = $this->protect_stock_review_download( $data['item_url'] ?? '', $data['product_id'] );
				if ( ! empty( $data['var_applied'] ) ) {
					foreach ( $data['var_applied'] as &$variation ) {
						$variation['url'] = $this->protect_stock_review_download( $variation['url'] ?? '', $data['product_id'] );
					}
					unset( $variation );
				}
			}
			ASP_Process_IPN_NG::redeem_order_coupon( $data );
			$order->update_legacy( $data, $data['charge'] );
			update_post_meta( $id, 'order_data', $data );
			update_post_meta( $id, 'charge_data', $data['charge'] );
			$order->change_status( 'paid', $note );
			do_action( 'asp_stripe_payment_completed', $data, $data['charge'] );
			ASP_Process_IPN_NG::send_buyer_notification_email( $data );
			ASP_Process_IPN_NG::send_seller_notification_email( $data );
			if ( ! $stock->complete() ) {
				throw new RuntimeException( __( 'Fulfillment ran but its completion could not be recorded. Review this order before trying again.', 'stripe-payments' ) );
			}
			ASP_Debug_Logger::log( 'Merchant fulfillment completed for order ' . $id . ', transaction ' . $pi );
			wp_send_json( array( 'success' => true, 'order_status' => sprintf( $this->order_status_tpl, ' paid', self::get_status_str( 'paid' ) ) ) );
		} catch ( Throwable $e ) {
			if ( $stock ) {
				$stock->finish_request();
			}
			ASP_Debug_Logger::log( 'Merchant fulfillment failed for order ' . $id . ': ' . $e->getMessage(), false );
			wp_send_json( array( 'success' => false, 'err_msg' => wp_strip_all_tags( $e->getMessage() ) ) );
		}
	}

	public function order_capture_confirm() {
		$post_id = filter_input( INPUT_POST, 'order_id', FILTER_SANITIZE_NUMBER_INT );
		if ( empty( $post_id ) ) {
			wp_send_json(
				array(
					'success' => false,
					'err_msg' => __( 'Invalid order ID', 'stripe-payments' ),
				)
			);
		}

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( stripslashes ( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || false === wp_verify_nonce( $nonce, 'asp-order-actions-' . $post_id ) ) {
			wp_send_json(
				array(
					'success' => false,
					'err_msg' => __( 'Nonce check failed', 'stripe-payments' ),
				)
			);
		}

		$order = new ASP_Order_Item();
		$order->set_id( $post_id );

		//Load the Stripe SDK classes before the order data is read: the saved charge is a Stripe SDK object (also with the
		//"Don't use Stripe PHP SDK" option, because the payment processing gets the charge with the SDK).
		ASP_Utils::load_stripe_lib();
		$data = get_post_meta( $post_id, 'order_data', true );

		$asp_main = AcceptStripePayments::get_instance();

		try {
			$key = $data['is_live'] ? $asp_main->APISecKey : $asp_main->APISecKeyTest;
			\Stripe\Stripe::setApiKey( $key );

			$api = ASP_Stripe_API::get_instance();
			$api->set_api_key( $key );

			if ( ASP_Utils::use_internal_api() ) {
				$intent = $api->get( 'payment_intents/' . $data['charge']->payment_intent );
			} else {
				$intent = \Stripe\PaymentIntent::retrieve( $data['charge']->payment_intent );
			}

			if ( 'requires_capture' !== $intent->status ) {
				//already captured or canceled
				$this->update_order_charge( $post_id, $data, $intent, $api );

				if ( 'canceled' === $intent->status ) {
					$order->change_status( 'canceled' );
				}

				if ( 'succeeded' === $intent->status ) {
					$order->change_status( 'paid' );
				}

				wp_send_json(
					array(
						'success'      => false,
						'err_msg'      => __( 'Funds already captured or refunded', 'stripe-payments' ),
						'order_status' => sprintf( $this->order_status_tpl, ' ' . $order->get_status(), self::get_status_str( $order->get_status() ) ),
					)
				);
			}

			if ( ASP_Utils::use_internal_api() ) {
				$intent = $api->post( 'payment_intents/' . $data['charge']->payment_intent . '/capture' );
			} else {
				$intent->capture();
			}
		} catch ( \Exception $e ) {
			wp_send_json(
				array(
					'success' => false,
					'err_msg' => $e->getMessage(),
				)
			);
		}

		$this->update_order_charge( $post_id, $data, $intent, $api );

		$order->change_status( 'paid' );

		wp_send_json(
			array(
				'success'      => true,
				'order_status' => sprintf( $this->order_status_tpl, ' ' . $order->get_status(), self::get_status_str( $order->get_status() ) ),
			)
		);
	}

	public function order_capture_cancel() {
		$post_id = filter_input( INPUT_POST, 'order_id', FILTER_SANITIZE_NUMBER_INT );
		if ( empty( $post_id ) ) {
			wp_send_json(
				array(
					'success' => false,
					'err_msg' => __( 'Invalid order ID', 'stripe-payments' ),
				)
			);
		}

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( stripslashes ( $_POST['nonce'] ) ) : '';
		if ( empty( $nonce ) || false === wp_verify_nonce( $nonce, 'asp-order-actions-' . $post_id ) ) {
			wp_send_json(
				array(
					'success' => false,
					'err_msg' => __( 'Nonce check failed', 'stripe-payments' ),
				)
			);
		}

		$order = new ASP_Order_Item();
		$order->set_id( $post_id );

		//Load the Stripe SDK classes before the order data is read (see order_capture_confirm()).
		ASP_Utils::load_stripe_lib();
		$data = get_post_meta( $post_id, 'order_data', true );

		$asp_main = AcceptStripePayments::get_instance();

		try {
			$key = $data['is_live'] ? $asp_main->APISecKey : $asp_main->APISecKeyTest;
			\Stripe\Stripe::setApiKey( $key );

			$api = ASP_Stripe_API::get_instance();
			$api->set_api_key( $key );

			if ( ASP_Utils::use_internal_api() ) {
				$intent = $api->get( 'payment_intents/' . $data['charge']->payment_intent );
			} else {
				$intent = \Stripe\PaymentIntent::retrieve( $data['charge']->payment_intent );
			}

			if ( 'requires_capture' !== $intent->status ) {
				//already captured or canceled
				$this->update_order_charge( $post_id, $data, $intent, $api );

				if ( 'canceled' === $intent->status ) {
					$order->change_status( 'canceled' );
				}

				if ( 'succeeded' === $intent->status ) {
					$order->change_status( 'paid' );
				}

				wp_send_json(
					array(
						'success'      => false,
						'err_msg'      => __( 'Funds already captured or refunded', 'stripe-payments' ),
						'order_status' => sprintf( $this->order_status_tpl, ' ' . $order->get_status(), self::get_status_str( $order->get_status() ) ),
					)
				);
			}

			if ( ASP_Utils::use_internal_api() ) {
				$intent = $api->post( 'payment_intents/' . $data['charge']->payment_intent . '/cancel' );
			} else {
				$intent->cancel();
			}
		} catch ( \Exception $e ) {
			wp_send_json(
				array(
					'success' => false,
					'err_msg' => $e->getMessage(),
				)
			);
		}

		$this->update_order_charge( $post_id, $data, $intent, $api );

		$order->change_status( 'canceled' );

		wp_send_json(
			array(
				'success'      => true,
				'order_status' => sprintf( $this->order_status_tpl, ' ' . $order->get_status(), self::get_status_str( $order->get_status() ) ),
			)
		);
	}

	/**
	 * Saves the PaymentIntent's latest charge (after a capture or cancel) in the order data.
	 * The order keeps its current charge data if the charge can't be retrieved.
	 *
	 * @param int    $post_id The order ID.
	 * @param array  $data    The order data (order_data post meta).
	 * @param object $intent  The PaymentIntent (Stripe SDK object, or plain object with the "Don't use Stripe PHP SDK" option).
	 * @param object $api     The plugin's own API client (ASP_Stripe_API).
	 */
	private function update_order_charge( $post_id, $data, $intent, $api ) {
		$charge = $this->get_intent_charge( $intent, $api );
		if ( empty( $charge ) ) {
			return;
		}
		$data['charge'] = $charge;
		update_post_meta( $post_id, 'order_data', $data );
	}

	/**
	 * Returns the latest charge of a PaymentIntent, or false.
	 * Older Stripe API versions include it in $intent->charges; the API version the plugin uses (since 2022-11-15) only has
	 * the charge ID in $intent->latest_charge, so the charge is retrieved.
	 */
	private function get_intent_charge( $intent, $api ) {
		if ( ! is_object( $intent ) ) {
			return false;
		}
		if ( isset( $intent->charges ) && isset( $intent->charges->data[0] ) ) {
			return $intent->charges->data[0];
		}
		$charge_id = isset( $intent->latest_charge ) ? $intent->latest_charge : '';
		if ( is_object( $charge_id ) ) {
			//Expanded charge.
			return $charge_id;
		}
		if ( empty( $charge_id ) ) {
			return false;
		}
		try {
			if ( ASP_Utils::use_internal_api() ) {
				return $api->get( 'charges/' . $charge_id );
			}
			return \Stripe\Charge::retrieve( $charge_id );
		} catch ( \Exception $e ) {
			ASP_Debug_Logger::log( 'Could not retrieve the charge ' . $charge_id . ' of the PaymentIntent: ' . $e->getMessage(), false );
			return false;
		}
	}

	public static function get_status_str( $status ) {
		$status_str = array(
			'incomplete' => __( 'Incomplete', 'stripe-payments' ),
			'processing' => __( 'Processing', 'stripe-payments' ),
			'stock_review' => __( 'Stock review', 'stripe-payments' ),
			'paid'       => __( 'Paid', 'stripe-payments' ),
			'authorized' => __( 'Authorized', 'stripe-payments' ),
			'canceled'   => __( 'Canceled', 'stripe-payments' ),
			'error'      => __( 'Error', 'stripe-payments' ),
		);
		if ( isset( $status_str[ $status ] ) ) {
			return $status_str[ $status ];
		}
		return false;
	}

}
