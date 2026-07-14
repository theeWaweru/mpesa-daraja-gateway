<?php
/**
 * Plugin Name: M-Pesa Gateway for WooCommerce
 * Plugin URI:  https://theewaweru.dev
 * Description: M-Pesa payments via Safaricom Daraja — STK Push with cancellation feedback and resend, manual Paybill fallback with C2B auto-confirmation, hardened callbacks, debug logging, and a payments analytics dashboard with CSV exports.
 * Version:     0.7.1
 * Author:      Waweru
 * Author URI:  https://theewaweru.dev
 * Text Domain: mpesa-daraja
 * Requires Plugins: woocommerce
 * Update URI:  https://github.com/theewaweru/mpesa-daraja-gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Developed by Waweru — https://theewaweru.dev
 */

define( 'MPESA_DARAJA_VERSION', '0.7.1' );
define( 'MPESA_DARAJA_DB_VERSION', '0.6.1' );

require_once __DIR__ . '/includes/class-events.php';
require_once __DIR__ . '/includes/class-recovery.php'; // Runs via cron, so loaded on every request.

// GitHub-powered updates: new releases on the repo surface as normal
// WordPress plugin updates on every site running this plugin.
require_once __DIR__ . '/includes/class-updater.php';
new Mpesa_Daraja_Updater( __FILE__, MPESA_DARAJA_VERSION );

if ( is_admin() ) {
	require_once __DIR__ . '/includes/admin-analytics.php';
	require_once __DIR__ . '/includes/admin-reports.php';
	require_once __DIR__ . '/includes/class-ops.php';
}

// Versioned settings/schema migrations: runs once per upgrade, keeps updates clean.
add_action( 'plugins_loaded', function () {
	if ( get_option( 'mpesa_daraja_db_version' ) !== MPESA_DARAJA_DB_VERSION ) {
		Mpesa_Daraja_Events::maybe_install();
		update_option( 'mpesa_daraja_db_version', MPESA_DARAJA_DB_VERSION, false );
	}
}, 5 );

// HPOS (WooCommerce custom order tables) compatibility.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', 'mpesa_daraja_init', 11 );

function mpesa_daraja_init() {

	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	class WC_Gateway_Mpesa_Daraja extends WC_Payment_Gateway {

		public function __construct() {
			$this->id                 = 'mpesa_daraja';
			$this->method_title       = 'M-Pesa (Daraja)';
			$this->method_description = '<img src="' . esc_url( plugins_url( 'assets/mpesa.png', __FILE__ ) ) . '" alt="M-Pesa" style="height:28px;vertical-align:middle;margin-right:8px;" />Accept M-Pesa via STK Push with an optional manual Paybill/Till fallback and C2B auto-confirmation. Developed by <a href="https://theewaweru.dev" target="_blank" rel="noopener">Waweru</a>.';
			$this->has_fields         = true;
			$this->icon               = plugins_url( 'assets/mpesa.png', __FILE__ );

			$this->init_form_fields();
			$this->init_settings();

			$this->title           = $this->get_option( 'title', 'M-Pesa' );
			$this->description     = $this->get_option( 'description' );
			$this->env             = $this->get_option( 'env', 'sandbox' );
			if ( 'sandbox' === $this->env ) {
				$this->title .= ' (Test mode)';
			}
			// Credentials: wp-config.php constants override the database when defined.
			$this->consumer_key    = defined( 'MPESA_DARAJA_CONSUMER_KEY' ) ? MPESA_DARAJA_CONSUMER_KEY : $this->get_option( 'consumer_key' );
			$this->consumer_secret = defined( 'MPESA_DARAJA_CONSUMER_SECRET' ) ? MPESA_DARAJA_CONSUMER_SECRET : $this->get_option( 'consumer_secret' );
			$this->identifier      = $this->get_option( 'identifier_type', 'paybill' );
			$this->shortcode       = $this->get_option( 'shortcode' );
			$this->till_number     = $this->get_option( 'till_number' );
			$this->passkey         = defined( 'MPESA_DARAJA_PASSKEY' ) ? MPESA_DARAJA_PASSKEY : $this->get_option( 'passkey' );
			$this->account_prefix  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $this->get_option( 'account_prefix', 'ORDER' ) ) );
			$this->paid_status     = $this->get_option( 'paid_status', 'processing' );
			$this->enable_fallback = 'yes' === $this->get_option( 'enable_fallback', 'yes' );
			$this->c2b_enabled     = 'yes' === $this->get_option( 'c2b_enabled', 'no' );
			$this->debug           = 'yes' === $this->get_option( 'debug', 'no' );

			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

			// Daraja endpoints.
			add_action( 'woocommerce_api_mpesa_daraja', array( $this, 'handle_callback' ) );          // STK callback.
			add_action( 'woocommerce_api_mpesa_daraja_confirm', array( $this, 'handle_c2b_confirm' ) ); // C2B confirmation.
			add_action( 'woocommerce_api_mpesa_daraja_validate', array( $this, 'handle_c2b_validate' ) ); // C2B validation.

			// AJAX: status poll + resend STK.
			add_action( 'wp_ajax_mpesa_daraja_status', array( $this, 'ajax_order_status' ) );
			add_action( 'wp_ajax_nopriv_mpesa_daraja_status', array( $this, 'ajax_order_status' ) );
			add_action( 'wp_ajax_mpesa_daraja_resend', array( $this, 'ajax_resend_stk' ) );
			add_action( 'wp_ajax_nopriv_mpesa_daraja_resend', array( $this, 'ajax_resend_stk' ) );

			// Admin: register C2B URLs button handler + notices.
			add_action( 'admin_post_mpesa_daraja_register_c2b', array( $this, 'register_c2b_urls' ) );
			add_action( 'wp_ajax_mpesa_daraja_admin_recheck', array( $this, 'ajax_admin_recheck' ) );
			add_action( 'wp_ajax_mpesa_daraja_admin_apply_paid', array( $this, 'ajax_admin_apply_paid' ) );
			add_action( 'admin_notices', array( $this, 'admin_notices' ) );

			add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		}

		/**
		 * Only offer M-Pesa when the order currency is KES.
		 * Multi-currency stores: gateway auto-hides for USD/EUR etc.
		 */
		public function is_available() {
			if ( 'KES' !== get_woocommerce_currency() ) {
				return false;
			}
			return parent::is_available();
		}

		/* ---------------------------------------------------------------
		 * Admin settings
		 * ------------------------------------------------------------- */
		public function init_form_fields() {
			$c2b_register_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=mpesa_daraja_register_c2b' ),
				'mpesa_daraja_register_c2b'
			);

			$this->form_fields = array(
				'enabled' => array(
					'title'   => 'Enable/Disable',
					'type'    => 'checkbox',
					'label'   => 'Enable M-Pesa',
					'default' => 'no',
				),
				'title' => array(
					'title'   => 'Title',
					'type'    => 'text',
					'default' => 'M-Pesa',
				),
				'description' => array(
					'title'   => 'Description',
					'type'    => 'textarea',
					'default' => 'Pay securely with M-Pesa. You will receive a prompt on your phone.',
				),
				'env' => array(
					'title'   => 'Environment',
					'type'    => 'select',
					'options' => array(
						'sandbox' => 'Sandbox (testing)',
						'live'    => 'Live (production)',
					),
					'default' => 'sandbox',
				),
				'consumer_key' => array(
					'title' => 'Daraja Consumer Key',
					'type'  => 'text',
				),
				'consumer_secret' => array(
					'title' => 'Daraja Consumer Secret',
					'type'  => 'password',
				),
				'identifier_type' => array(
					'title'       => 'Identifier Type',
					'type'        => 'select',
					'options'     => array(
						'paybill' => 'Paybill Number',
						'till'    => 'Till Number (Buy Goods)',
					),
					'default'     => 'paybill',
					'description' => 'Paybill uses CustomerPayBillOnline; Till uses CustomerBuyGoodsOnline.',
				),
				'shortcode' => array(
					'title'       => 'Business Shortcode',
					'type'        => 'text',
					'description' => 'Sandbox test shortcode: 174379. Live: your Paybill number, or for Till payments your Store number.',
				),
				'till_number' => array(
					'title'       => 'Till Number',
					'type'        => 'text',
					'description' => 'Only for Till (Buy Goods): the Till number that receives funds. Leave empty to use the Business Shortcode.',
				),
				'passkey' => array(
					'title'       => 'Lipa na M-Pesa Online Passkey',
					'type'        => 'password',
					'description' => 'Sandbox passkey is on the Daraja "Test Credentials" page. Live passkey is issued when you Go Live.',
				),
				'account_prefix' => array(
					'title'       => 'Account Reference Prefix',
					'type'        => 'text',
					'default'     => 'ORDER',
					'description' => 'Shown on M-Pesa statements, e.g. prefix SHOP gives SHOP1234. Letters/numbers only; combined with the order number it is trimmed to 12 characters (Daraja limit).',
				),
				'paid_status' => array(
					'title'       => 'Order Status on Payment',
					'type'        => 'select',
					'options'     => array(
						'processing' => 'Mark order as Processing',
						'completed'  => 'Mark order as Completed',
					),
					'default'     => 'processing',
					'description' => 'Use Completed for virtual products/bookings that need no fulfilment step.',
				),
				'enable_fallback' => array(
					'title'   => 'Manual Paybill/Till fallback',
					'type'    => 'checkbox',
					'label'   => 'Let customers choose to pay manually (order goes On Hold until confirmed).',
					'default' => 'yes',
				),
				'c2b_enabled' => array(
					'title'       => 'C2B Auto-confirmation',
					'type'        => 'checkbox',
					'label'       => 'Auto-confirm manual payments via the C2B API.',
					'default'     => 'no',
					'description' => 'Requires C2B activation on your shortcode (email apisupport@safaricom.co.ke or request via the Daraja portal). Once active, <a href="' . esc_url( $c2b_register_url ) . '">click here to register the confirmation &amp; validation URLs</a> with Daraja.',
				),
				'debug' => array(
					'title'       => 'Debug Mode',
					'type'        => 'checkbox',
					'label'       => 'Log Daraja requests/responses to WooCommerce &rarr; Status &rarr; Logs (source: mpesa-daraja).',
					'default'     => 'no',
				),
				'retention_months' => array(
					'title'             => 'Event Retention (months)',
					'type'              => 'number',
					'default'           => '12',
					'custom_attributes' => array( 'min' => '1', 'max' => '60' ),
					'description'       => 'M-Pesa events older than this are pruned automatically (gentle daily batches). Keeps the database lean.',
				),
				'daily_digest' => array(
					'title'   => 'Daily review email',
					'type'    => 'checkbox',
					'label'   => 'Email the admin each morning when payments need review (verified-unapplied or stalled). Silent when there is nothing to report.',
					'default' => 'yes',
				),
				'recovery_enabled' => array(
					'title'       => 'Payment recovery email',
					'type'        => 'checkbox',
					'label'       => 'Email customers whose STK payment failed or stalled, with a one-click link to complete the payment.',
					'default'     => 'no',
					'description' => 'One email per order, ever. Skips customers who chose manual Paybill. Recovered payments are tracked in Transactions.',
				),
				'recovery_delay' => array(
					'title'             => 'Recovery email delay (minutes)',
					'type'              => 'number',
					'default'           => '60',
					'custom_attributes' => array( 'min' => '15', 'max' => '1440' ),
					'description'       => 'How long to wait after the failed/stalled attempt before emailing. Give the on-page resend button its chance first.',
				),
				'alert_threshold' => array(
					'title'             => 'Webhook alert threshold',
					'type'              => 'number',
					'default'           => '5',
					'custom_attributes' => array( 'min' => '1', 'max' => '100' ),
					'description'       => 'Email the admin after this many callbacks are rejected in a row (possible misconfiguration or attack).',
				),
			);

			// Screenshot-safe credentials: mask in the UI, show only the last 4 once saved.
			$this->form_fields['consumer_key']['type'] = 'password';
			foreach ( array( 'consumer_key' => 'MPESA_DARAJA_CONSUMER_KEY', 'consumer_secret' => 'MPESA_DARAJA_CONSUMER_SECRET', 'passkey' => 'MPESA_DARAJA_PASSKEY' ) as $field => $constant ) {
				$hint = '';
				if ( defined( $constant ) ) {
					$hint = 'Defined in wp-config.php as ' . $constant . ' (overrides this field).';
				} else {
					$saved = $this->get_option( $field );
					if ( $saved ) {
						$hint = 'Currently saved: &bull;&bull;&bull;&bull;' . esc_html( substr( $saved, -4 ) ) . '. Leave unchanged to keep it.';
					}
				}
				if ( $hint ) {
					$this->form_fields[ $field ]['description'] = trim( ( $this->form_fields[ $field ]['description'] ?? '' ) . ' ' . $hint );
				}
			}

			if ( 'sandbox' === $this->get_option( 'env', 'sandbox' ) ) {
				$this->form_fields['env']['description'] = '<span style="background:#d63638;color:#fff;padding:2px 10px;border-radius:4px;font-weight:600;">SANDBOX MODE — no real money moves; checkout shows "(Test mode)"</span>';
			}
		}

		/* ---------------------------------------------------------------
		 * Logging
		 * ------------------------------------------------------------- */
		private function log( $message, $data = null ) {
			if ( ! $this->debug ) {
				return;
			}
			if ( is_array( $data ) ) {
				unset( $data['Password'] ); // Never log credentials material.
				$message .= ' ' . wp_json_encode( $data );
			} elseif ( null !== $data ) {
				$message .= ' ' . (string) $data;
			}
			// Mask customer phone numbers (PII) in logs: 254712345678 -> 2547******78.
			$message = preg_replace( '/254([17])\d{6}(\d{2})/', '254$1******$2', $message );
			wc_get_logger()->info( $message, array( 'source' => 'mpesa-daraja' ) );
		}

		/* ---------------------------------------------------------------
		 * Webhook security: secret token in callback URLs
		 * ------------------------------------------------------------- */
		public static function webhook_token() {
			$token = get_option( 'mpesa_daraja_webhook_token' );
			if ( ! $token ) {
				$token = wp_generate_password( 32, false, false );
				update_option( 'mpesa_daraja_webhook_token', $token, false );
			}
			return $token;
		}

		private function callback_url( $endpoint ) {
			return add_query_arg( 'token', self::webhook_token(), WC()->api_request_url( $endpoint ) );
		}

		/**
		 * Reject webhook calls that don't carry our secret token.
		 */
		private function verify_webhook_token() {
			$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
			if ( ! hash_equals( self::webhook_token(), $token ) ) {
				$this->log( 'Webhook rejected: bad or missing token.' );
				Mpesa_Daraja_Events::log( 'callback_rejected', 0, 0, '', '', 'token', 'Bad or missing webhook token' );
				if ( class_exists( 'Mpesa_Daraja_Ops' ) ) { Mpesa_Daraja_Ops::note_callback_rejected(); }
				status_header( 403 );
				echo wp_json_encode( array( 'ResultCode' => 1, 'ResultDesc' => 'Forbidden' ) );
				exit;
			}
		}

		/**
		 * Human-friendly explanation for Daraja STK failure codes.
		 */
		public static function failure_message( $code, $fallback = '' ) {
			switch ( (string) $code ) {
				case '1032':
					return 'You cancelled the M-Pesa prompt.';
				case '1037':
					return 'The prompt timed out — no PIN was entered, or the phone was unreachable.';
				case '2001':
					return 'A wrong M-Pesa PIN was entered.';
				case '1':
					return 'Insufficient M-Pesa balance for this payment.';
				case '1019':
				case '1025':
					return 'The payment request could not be processed by M-Pesa.';
				default:
					return $fallback ?: 'The payment was not completed.';
			}
		}

		/* ---------------------------------------------------------------
		 * Checkout fields
		 * ------------------------------------------------------------- */
		public function payment_fields() {
			if ( $this->description ) {
				echo '<p>' . wp_kses_post( $this->description ) . '</p>';
			}
			$phone = WC()->customer ? WC()->customer->get_billing_phone() : '';
			$label = 'till' === $this->identifier ? 'Till' : 'Paybill';
			?>
			<fieldset style="padding:0;border:0;">
				<p class="form-row form-row-wide">
					<label for="mpesa_daraja_phone">M-Pesa phone number <span class="required">*</span></label>
					<input type="tel" id="mpesa_daraja_phone" name="mpesa_daraja_phone"
						value="<?php echo esc_attr( $phone ); ?>"
						placeholder="07XX XXX XXX" autocomplete="tel" />
				</p>
				<?php if ( $this->enable_fallback ) : ?>
				<p class="form-row form-row-wide">
					<label><input type="radio" name="mpesa_daraja_mode" value="stk" checked />
						Send payment prompt to my phone (recommended)</label><br/>
					<label><input type="radio" name="mpesa_daraja_mode" value="manual" />
						I'll pay manually via <?php echo esc_html( $label ); ?></label>
				</p>
				<?php endif; ?>
			</fieldset>
			<?php
		}

		public function validate_fields() {
			$mode  = isset( $_POST['mpesa_daraja_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mpesa_daraja_mode'] ) ) : 'stk';
			$phone = isset( $_POST['mpesa_daraja_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['mpesa_daraja_phone'] ) ) : '';

			if ( 'stk' === $mode && ! self::normalize_phone( $phone ) ) {
				wc_add_notice( 'Please enter a valid Safaricom number (e.g. 0712 345 678).', 'error' );
				return false;
			}
			return true;
		}

		/* ---------------------------------------------------------------
		 * Payment processing
		 * ------------------------------------------------------------- */
		public function account_reference( $order ) {
			$ref = $this->account_prefix . $order->get_order_number();
			return substr( $ref, 0, 12 );
		}

		public function process_payment( $order_id ) {
			$order = wc_get_order( $order_id );
			$mode  = isset( $_POST['mpesa_daraja_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mpesa_daraja_mode'] ) ) : 'stk';

			// ----- Manual fallback -----
			if ( 'manual' === $mode && $this->enable_fallback ) {
				$order->update_status( 'on-hold', 'Awaiting manual M-Pesa payment (ref: ' . $this->account_reference( $order ) . ').' );
				$order->update_meta_data( '_mpesa_daraja_mode', 'manual' );
				$order->save();
				Mpesa_Daraja_Events::log( 'manual_selected', $order_id, $order->get_total() );
				wc_reduce_stock_levels( $order_id );
				WC()->cart->empty_cart();
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			// ----- STK Push -----
			$phone = self::normalize_phone( sanitize_text_field( wp_unslash( $_POST['mpesa_daraja_phone'] ?? '' ) ) );
			if ( ! $phone ) {
				wc_add_notice( 'Invalid phone number.', 'error' );
				return array( 'result' => 'failure' );
			}

			$resp = $this->stk_push( $order, $phone );

			if ( is_wp_error( $resp ) ) {
				wc_add_notice( 'M-Pesa error: ' . $resp->get_error_message(), 'error' );
				return array( 'result' => 'failure' );
			}

			$order->update_status( 'pending', 'STK Push sent to ' . $phone . '. Awaiting confirmation.' );
			$order->update_meta_data( '_mpesa_daraja_mode', 'stk' );
			$order->update_meta_data( '_mpesa_daraja_phone', $phone );
			$order->update_meta_data( '_mpesa_daraja_checkout_request_id', $resp['CheckoutRequestID'] );
			$order->update_meta_data( '_mpesa_daraja_merchant_request_id', $resp['MerchantRequestID'] );
			$order->save();

			Mpesa_Daraja_Events::log( 'push_sent', $order_id, $order->get_total(), $phone );

			wc_reduce_stock_levels( $order_id );
			WC()->cart->empty_cart();

			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		private function mark_paid( $order, $receipt = '' ) {
			if ( $order->is_paid() ) {
				return;
			}
			// Replay protection: one M-Pesa receipt can only ever complete one order.
			if ( $receipt && Mpesa_Daraja_Events::receipt_used( $receipt, $order->get_id() ) ) {
				$order->update_status( 'on-hold', 'Blocked: M-Pesa receipt ' . $receipt . ' was already used to pay a different order. Manual review required.' );
				Mpesa_Daraja_Events::log( 'callback_rejected', $order->get_id(), $order->get_total(), '', $receipt, 'replay', 'Receipt reuse blocked' );
				return;
			}
			$order->payment_complete( $receipt );
			if ( 'completed' === $this->paid_status && 'completed' !== $order->get_status() ) {
				$order->update_status( 'completed' );
			}
			Mpesa_Daraja_Events::log( 'paid', $order->get_id(), $order->get_total(), $order->get_meta( '_mpesa_daraja_phone' ), $receipt );
		}

		/* ---------------------------------------------------------------
		 * Daraja API
		 * ------------------------------------------------------------- */
		private function api_base() {
			return 'live' === $this->env
				? 'https://api.safaricom.co.ke'
				: 'https://sandbox.safaricom.co.ke';
		}

		private function get_token() {
			$cached = get_transient( 'mpesa_daraja_token_' . $this->env );
			if ( $cached ) {
				return $cached;
			}

			$resp = wp_remote_get(
				$this->api_base() . '/oauth/v1/generate?grant_type=client_credentials',
				array(
					'headers' => array(
						'Authorization' => 'Basic ' . base64_encode( $this->consumer_key . ':' . $this->consumer_secret ),
					),
					'timeout' => 30,
				)
			);

			if ( is_wp_error( $resp ) ) {
				$this->log( 'OAuth transport error', $resp->get_error_message() );
				return $resp;
			}

			$body = json_decode( wp_remote_retrieve_body( $resp ), true );
			if ( empty( $body['access_token'] ) ) {
				$this->log( 'OAuth rejected', $body );
				return new WP_Error( 'mpesa_auth', 'Could not authenticate with Daraja. Check Consumer Key/Secret and Environment.' );
			}

			set_transient( 'mpesa_daraja_token_' . $this->env, $body['access_token'], 50 * MINUTE_IN_SECONDS );
			return $body['access_token'];
		}

		public function public_get_token() {
			return $this->get_token();
		}

		private function api_post( $path, array $payload ) {
			$token = $this->get_token();
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$this->log( 'POST ' . $path, $payload );

			$resp = wp_remote_post(
				$this->api_base() . $path,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( $payload ),
					'timeout' => 45,
				)
			);

			if ( is_wp_error( $resp ) ) {
				$this->log( 'Transport error ' . $path, $resp->get_error_message() );
				return $resp;
			}

			$body = json_decode( wp_remote_retrieve_body( $resp ), true );
			$this->log( 'Response ' . $path, is_array( $body ) ? $body : array( 'raw' => wp_remote_retrieve_body( $resp ) ) );
			return $body;
		}

		private function stk_credentials() {
			$timestamp = gmdate( 'YmdHis', time() + 3 * HOUR_IN_SECONDS ); // EAT.
			$password  = base64_encode( $this->shortcode . $this->passkey . $timestamp );
			return array( $timestamp, $password );
		}

		public function stk_push( $order, $phone ) {
			list( $timestamp, $password ) = $this->stk_credentials();

			$is_till = 'till' === $this->identifier;
			$amount  = max( 1, (int) ceil( (float) $order->get_total() ) );

			$body = $this->api_post(
				'/mpesa/stkpush/v1/processrequest',
				array(
					'BusinessShortCode' => $this->shortcode,
					'Password'          => $password,
					'Timestamp'         => $timestamp,
					'TransactionType'   => $is_till ? 'CustomerBuyGoodsOnline' : 'CustomerPayBillOnline',
					'Amount'            => $amount,
					'PartyA'            => $phone,
					'PartyB'            => ( $is_till && $this->till_number ) ? $this->till_number : $this->shortcode,
					'PhoneNumber'       => $phone,
					'CallBackURL'       => $this->callback_url( 'mpesa_daraja' ),
					'AccountReference'  => $this->account_reference( $order ),
					'TransactionDesc'   => 'Order ' . $order->get_order_number(),
				)
			);

			if ( is_wp_error( $body ) ) {
				return $body;
			}

			if ( isset( $body['ResponseCode'] ) && '0' === (string) $body['ResponseCode'] ) {
				return $body;
			}

			$msg = $body['errorMessage'] ?? ( $body['ResponseDescription'] ?? 'STK Push failed.' );
			return new WP_Error( 'mpesa_stk', $msg );
		}

		public function stk_query( $order ) {
			$checkout_id = $order->get_meta( '_mpesa_daraja_checkout_request_id' );
			if ( ! $checkout_id ) {
				return new WP_Error( 'mpesa_query', 'No CheckoutRequestID on order.' );
			}
			list( $timestamp, $password ) = $this->stk_credentials();

			return $this->api_post(
				'/mpesa/stkpushquery/v1/query',
				array(
					'BusinessShortCode' => $this->shortcode,
					'Password'          => $password,
					'Timestamp'         => $timestamp,
					'CheckoutRequestID' => $checkout_id,
				)
			);
		}

		/* ---------------------------------------------------------------
		 * STK callback
		 * ------------------------------------------------------------- */
		public function handle_callback() {
			$this->verify_webhook_token();

			$raw  = file_get_contents( 'php://input' );
			$data = json_decode( $raw, true );
			$this->log( 'STK callback', is_array( $data ) ? $data : array( 'raw' => $raw ) );

			if ( class_exists( 'Mpesa_Daraja_Ops' ) ) { Mpesa_Daraja_Ops::note_callback_ok(); }

			$cb = $data['Body']['stkCallback'] ?? null;
			if ( ! $cb || empty( $cb['CheckoutRequestID'] ) ) {
				status_header( 400 );
				echo wp_json_encode( array( 'ResultCode' => 1, 'ResultDesc' => 'Invalid payload' ) );
				exit;
			}

			$order = $this->find_order_by_meta( '_mpesa_daraja_checkout_request_id', $cb['CheckoutRequestID'] );
			if ( ! $order ) {
				status_header( 200 );
				echo wp_json_encode( array( 'ResultCode' => 0, 'ResultDesc' => 'Order not found' ) );
				exit;
			}

			if ( 0 === (int) $cb['ResultCode'] ) {
				$receipt = '';
				$paid    = 0;
				foreach ( ( $cb['CallbackMetadata']['Item'] ?? array() ) as $item ) {
					if ( 'MpesaReceiptNumber' === $item['Name'] ) {
						$receipt = $item['Value'];
					}
					if ( 'Amount' === $item['Name'] ) {
						$paid = (float) $item['Value'];
					}
				}

				// Verify-before-trust: never take a webhook's word for a payment.
				// Confirm directly with Daraja before completing the order.
				$q        = $this->stk_query( $order );
				$verified = is_array( $q ) && isset( $q['ResultCode'] ) && '0' === (string) $q['ResultCode'];

				if ( ! $verified ) {
					// Could be a transient "still processing" response — the poller and
					// the 5-minute recheck will reconcile. A forged callback dies here.
					$order->add_order_note( 'STK success callback received but not yet verified with Daraja; awaiting reconciliation.' );
					$order->save();
				} elseif ( $paid + 0.01 < (float) $order->get_total() ) {
					$order->update_status( 'on-hold', sprintf( 'M-Pesa amount mismatch: confirmed KES %s for an order of KES %s (receipt %s). Review before fulfilling.', $paid, $order->get_total(), $receipt ) );
				} else {
					$order->add_order_note( sprintf( 'M-Pesa payment received and verified. Receipt: %s, Amount: KES %s.', $receipt, $paid ) );
					$this->mark_paid( $order, $receipt );
				}
			} else {
				$this->record_failure( $order, $cb['ResultCode'], $cb['ResultDesc'] ?? '' );
			}

			status_header( 200 );
			echo wp_json_encode( array( 'ResultCode' => 0, 'ResultDesc' => 'Accepted' ) );
			exit;
		}

		private function record_failure( $order, $code, $desc ) {
			$order->update_meta_data( '_mpesa_daraja_result_code', (string) $code );
			$order->update_meta_data( '_mpesa_daraja_result_desc', $desc );
			$order->update_status( 'failed', 'M-Pesa STK (' . $code . '): ' . ( $desc ?: self::failure_message( $code ) ) );

			$map  = array( '1032' => 'cancelled', '1037' => 'timeout', '2001' => 'wrong_pin', '1' => 'insufficient' );
			$type = $map[ (string) $code ] ?? 'failed_other';
			Mpesa_Daraja_Events::log( $type, $order->get_id(), $order->get_total(), $order->get_meta( '_mpesa_daraja_phone' ), '', (string) $code, $desc );
		}

		/* ---------------------------------------------------------------
		 * C2B: registration, validation, confirmation
		 * ------------------------------------------------------------- */
		public function register_c2b_urls() {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'mpesa_daraja_register_c2b' ) ) {
				wp_die( 'Not allowed.' );
			}

			$body = $this->api_post(
				'/mpesa/c2b/v2/registerurl',
				array(
					'ShortCode'       => $this->shortcode,
					'ResponseType'    => 'Completed',
					'ConfirmationURL' => $this->callback_url( 'mpesa_daraja_confirm' ),
					'ValidationURL'   => $this->callback_url( 'mpesa_daraja_validate' ),
				)
			);

			if ( is_wp_error( $body ) ) {
				$notice = array( 'type' => 'error', 'msg' => 'C2B URL registration failed: ' . $body->get_error_message() );
			} elseif ( isset( $body['ResponseDescription'] ) || ( isset( $body['ResponseCode'] ) && '0' === (string) $body['ResponseCode'] ) ) {
				$notice = array( 'type' => 'success', 'msg' => 'C2B URLs registered: ' . ( $body['ResponseDescription'] ?? 'Success' ) );
			} else {
				$notice = array( 'type' => 'error', 'msg' => 'C2B URL registration response: ' . wp_json_encode( $body ) . ' — if C2B is not yet activated on the shortcode, request activation first.' );
			}

			set_transient( 'mpesa_daraja_admin_notice_' . get_current_user_id(), $notice, 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=mpesa_daraja' ) );
			exit;
		}

		public function admin_notices() {
			// Warn if debug logging (which records masked customer data) is left on too long.
			if ( $this->debug ) {
				$since = (int) get_option( 'mpesa_daraja_debug_since' );
				if ( ! $since ) {
					update_option( 'mpesa_daraja_debug_since', time(), false );
				} elseif ( ( time() - $since ) > 7 * DAY_IN_SECONDS && current_user_can( 'manage_woocommerce' ) ) {
					echo '<div class="notice notice-warning"><p><strong>M-Pesa Gateway:</strong> Debug Mode has been on for over a week. Turn it off in the gateway settings unless you are actively troubleshooting.</p></div>';
				}
			} else {
				delete_option( 'mpesa_daraja_debug_since' );
			}

			$notice = get_transient( 'mpesa_daraja_admin_notice_' . get_current_user_id() );
			if ( ! $notice ) {
				return;
			}
			delete_transient( 'mpesa_daraja_admin_notice_' . get_current_user_id() );
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $notice['type'] ),
				wp_kses_post( $notice['msg'] )
			);
		}

		/**
		 * Validation: always accept. The shortcode may receive non-store payments
		 * (rent, walk-ins, other invoices) — rejecting unknown references would block those.
		 */
		public function handle_c2b_validate() {
			$this->verify_webhook_token();
			$raw = file_get_contents( 'php://input' );
			$this->log( 'C2B validation', array( 'raw' => $raw ) );
			status_header( 200 );
			echo wp_json_encode( array( 'ResultCode' => 0, 'ResultDesc' => 'Accepted' ) );
			exit;
		}

		public function handle_c2b_confirm() {
			$this->verify_webhook_token();
			$raw  = file_get_contents( 'php://input' );
			$data = json_decode( $raw, true );
			$this->log( 'C2B confirmation', is_array( $data ) ? $data : array( 'raw' => $raw ) );

			$ref     = isset( $data['BillRefNumber'] ) ? strtoupper( sanitize_text_field( $data['BillRefNumber'] ) ) : '';
			$trans   = $data['TransID'] ?? '';
			$amount  = isset( $data['TransAmount'] ) ? (float) $data['TransAmount'] : 0;
			$msisdn  = $data['MSISDN'] ?? '';

			$order_number = preg_replace( '/^' . preg_quote( $this->account_prefix, '/' ) . '/', '', $ref );
			$order_number = preg_replace( '/\D/', '', $order_number );
			$order        = $order_number ? wc_get_order( (int) $order_number ) : false;

			if ( $order && 'mpesa_daraja' === $order->get_payment_method() && ! $order->is_paid() ) {
				if ( $amount + 0.01 >= (float) $order->get_total() ) {
					$order->add_order_note( sprintf( 'M-Pesa C2B payment received. Receipt: %s, Amount: KES %s, Phone: %s.', $trans, $amount, $msisdn ) );
					$order->update_meta_data( '_mpesa_daraja_phone', $msisdn );
					$order->save();
					Mpesa_Daraja_Events::log( 'c2b_received', $order->get_id(), $amount, $msisdn, $trans );
					$this->mark_paid( $order, $trans );
				} else {
					$order->add_order_note( sprintf( 'Partial M-Pesa C2B payment: KES %s of %s. Receipt: %s, Phone: %s. Order left on hold.', $amount, $order->get_total(), $trans, $msisdn ) );
					Mpesa_Daraja_Events::log( 'c2b_partial', $order->get_id(), $amount, $msisdn, $trans );
				}
			}

			status_header( 200 );
			echo wp_json_encode( array( 'ResultCode' => 0, 'ResultDesc' => 'Accepted' ) );
			exit;
		}

		/* ---------------------------------------------------------------
		 * Thank-you page: poller + resend, or manual instructions
		 * ------------------------------------------------------------- */
		public function thankyou_page( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$mode = $order->get_meta( '_mpesa_daraja_mode' );

			if ( 'manual' === $mode && ! $order->is_paid() ) {
				$is_till = 'till' === $this->identifier;
				echo '<section class="mpesa-daraja-instructions" style="border:1px solid #ddd;padding:16px;border-radius:8px;margin:16px 0;">';
				echo '<h3>Complete your payment via M-Pesa</h3><ol>';
				if ( $is_till ) {
					printf(
						'<li>Go to <strong>M-Pesa &rarr; Lipa na M-Pesa &rarr; Buy Goods and Services</strong></li>
						<li>Till number: <strong>%1$s</strong></li>
						<li>Amount: <strong>KES %2$s</strong></li>',
						esc_html( $this->till_number ?: $this->shortcode ),
						esc_html( $order->get_total() )
					);
				} else {
					printf(
						'<li>Go to <strong>M-Pesa &rarr; Lipa na M-Pesa &rarr; Pay Bill</strong></li>
						<li>Business number: <strong>%1$s</strong></li>
						<li>Account number: <strong>%2$s</strong></li>
						<li>Amount: <strong>KES %3$s</strong></li>',
						esc_html( $this->shortcode ),
						esc_html( $this->account_reference( $order ) ),
						esc_html( $order->get_total() )
					);
				}
				echo '</ol><p>Your order will be confirmed once payment is received.</p></section>';

				if ( $this->c2b_enabled ) {
					$this->render_poller( $order, 'Waiting for your payment&hellip; this page will update automatically once it lands.' );
				}
				return;
			}

			if ( 'stk' === $mode && ! $order->is_paid() ) {
				$this->render_poller(
					$order,
					'An M-Pesa prompt was sent to <strong>' . esc_html( $order->get_meta( '_mpesa_daraja_phone' ) ) . '</strong>. Enter your PIN to complete payment.',
					true
				);
			}
		}

		private function render_poller( $order, $message, $with_resend = false ) {
			$order_id = $order->get_id();
			$ajax     = admin_url( 'admin-ajax.php' );
			$nonce    = wp_create_nonce( 'mpesa_daraja_front_' . $order_id );
			?>
			<section id="mpsa-wait" style="border:1px solid #ddd;padding:16px;border-radius:8px;margin:16px 0;">
				<h3>Check your phone 📲</h3>
				<p id="mpsa-msg"><?php echo wp_kses_post( $message ); ?></p>
				<?php if ( $with_resend ) : ?>
					<button type="button" id="mpsa-resend" class="button" style="display:none;">Resend M-Pesa prompt</button>
					<span id="mpsa-resend-note" style="display:none;color:#666;margin-left:8px;">Prompt didn't arrive or expired? Resend it.</span>
				<?php endif; ?>
			</section>
			<script>
			(function(){
				var tries = 0, max = 60;
				var msg = document.getElementById('mpsa-msg');
				var btn = document.getElementById('mpsa-resend');
				var note = document.getElementById('mpsa-resend-note');
				var base = '<?php echo esc_url_raw( $ajax ); ?>?order_id=<?php echo (int) $order_id; ?>&nonce=<?php echo esc_js( $nonce ); ?>';

				function showResend(){ if (btn) { btn.style.display='inline-block'; if (note) note.style.display='inline'; } }

				function poll(){
					tries++;
					fetch(base + '&action=mpesa_daraja_status')
						.then(function(r){ return r.json(); })
						.then(function(d){
							if (d.status === 'paid') {
								msg.innerHTML = '✅ Payment received! Receipt: <strong>' + (d.receipt || '') + '</strong>. Thank you.';
								if (btn) btn.style.display = 'none';
								if (note) note.style.display = 'none';
							} else if (d.status === 'failed') {
								msg.innerHTML = '❌ ' + (d.message || 'The payment was not completed.') + ' Want to try again?';
								showResend();
							} else if (tries < max) {
								if (tries > 5) showResend();
								setTimeout(poll, 3000);
							} else {
								msg.innerHTML = 'Still waiting for confirmation. If you completed payment, this page will update shortly — or contact us with your M-Pesa receipt.';
								showResend();
							}
						})
						.catch(function(){ if (tries < max) setTimeout(poll, 5000); });
				}

				if (btn) {
					btn.addEventListener('click', function(){
						btn.disabled = true;
						btn.textContent = 'Sending\u2026';
						fetch(base + '&action=mpesa_daraja_resend', { method: 'POST' })
							.then(function(r){ return r.json(); })
							.then(function(d){
								btn.disabled = false;
								btn.textContent = 'Resend M-Pesa prompt';
								if (d.ok) {
									msg.innerHTML = '📲 New prompt sent to <strong>' + d.phone + '</strong>. Enter your PIN.';
									tries = 0;
									setTimeout(poll, 4000);
								} else {
									msg.innerHTML = '⚠️ ' + (d.message || 'Could not resend. Try again shortly.');
								}
							})
							.catch(function(){ btn.disabled = false; btn.textContent = 'Resend M-Pesa prompt'; });
					});
				}

				setTimeout(poll, 4000);
			})();
			</script>
			<?php
		}

		public function ajax_order_status() {
			$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
			$nonce    = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

			if ( ! wp_verify_nonce( $nonce, 'mpesa_daraja_front_' . $order_id ) ) {
				wp_send_json( array( 'status' => 'error' ), 403 );
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wp_send_json( array( 'status' => 'error' ), 404 );
			}

			// If callback hasn't landed, query Daraja directly (STK orders only).
			if ( ! $order->is_paid() && 'failed' !== $order->get_status() && 'stk' === $order->get_meta( '_mpesa_daraja_mode' ) ) {
				$this->reconcile_pending( $order, true );
			}

			if ( $order->is_paid() ) {
				wp_send_json( array( 'status' => 'paid', 'receipt' => $order->get_transaction_id() ) );
			}
			if ( 'failed' === $order->get_status() ) {
				wp_send_json(
					array(
						'status'  => 'failed',
						'message' => self::failure_message(
							$order->get_meta( '_mpesa_daraja_result_code' ),
							$order->get_meta( '_mpesa_daraja_result_desc' )
						),
					)
				);
			}
			wp_send_json( array( 'status' => 'pending' ) );
		}

		public function ajax_resend_stk() {
			$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
			$nonce    = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

			if ( ! wp_verify_nonce( $nonce, 'mpesa_daraja_front_' . $order_id ) ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Session expired. Refresh the page.' ), 403 );
			}

			$order = wc_get_order( $order_id );
			if ( ! $order || $order->is_paid() ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Order not found or already paid.' ) );
			}

			$phone = $order->get_meta( '_mpesa_daraja_phone' ) ?: self::normalize_phone( $order->get_billing_phone() );
			if ( ! $phone ) {
				wp_send_json( array( 'ok' => false, 'message' => 'No valid phone on this order.' ) );
			}

			// Throttle: one resend per 30 seconds, maximum 5 per order.
			$count = (int) $order->get_meta( '_mpesa_daraja_resend_count' );
			if ( $count >= 5 ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Resend limit reached for this order. Please contact us if you are having trouble paying.' ) );
			}
			$last = (int) $order->get_meta( '_mpesa_daraja_last_resend' );
			if ( $last && ( time() - $last ) < 30 ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Please wait a moment before resending.' ) );
			}

			$resp = $this->stk_push( $order, $phone );
			if ( is_wp_error( $resp ) ) {
				wp_send_json( array( 'ok' => false, 'message' => $resp->get_error_message() ) );
			}

			$order->update_meta_data( '_mpesa_daraja_checkout_request_id', $resp['CheckoutRequestID'] );
			$order->update_meta_data( '_mpesa_daraja_merchant_request_id', $resp['MerchantRequestID'] );
			$order->update_meta_data( '_mpesa_daraja_last_resend', time() );
			$order->update_meta_data( '_mpesa_daraja_resend_count', $count + 1 );
			Mpesa_Daraja_Events::log( 'push_resent', $order->get_id(), $order->get_total(), $phone );
			if ( 'failed' === $order->get_status() ) {
				$order->update_status( 'pending', 'STK Push resent by customer.' );
			} else {
				$order->add_order_note( 'STK Push resent by customer.' );
			}
			$order->save();

			wp_send_json( array( 'ok' => true, 'phone' => $phone ) );
		}

		/* ---------------------------------------------------------------
		 * Reconciliation (shared by poller + background cron)
		 * ------------------------------------------------------------- */
		public function reconcile_pending( $order, $auto = false ) {
			$q = $this->stk_query( $order );
			if ( ! is_array( $q ) || ! isset( $q['ResultCode'] ) ) {
				return;
			}
			if ( '0' === (string) $q['ResultCode'] && ! $order->is_paid() ) {
				if ( $auto ) {
					// Active payment flow (customer on the waiting page right now).
					$order->add_order_note( 'M-Pesa payment confirmed via STK status query.' );
					$this->mark_paid( $order );
				} elseif ( ! $order->get_meta( '_mpesa_daraja_verified_unapplied' ) ) {
					// Background discovery: flag for a human, never self-complete.
					$order->update_meta_data( '_mpesa_daraja_verified_unapplied', time() );
					$order->update_status( 'on-hold', 'Daraja reports this payment SUCCEEDED but it has not been applied. Review it under M-Pesa &rarr; Transactions and click "Apply — mark as paid".' );
					Mpesa_Daraja_Events::log( 'verified_unapplied', $order->get_id(), $order->get_total(), $order->get_meta( '_mpesa_daraja_phone' ) );
				}
			} elseif ( in_array( (string) $q['ResultCode'], array( '1032', '1037', '2001', '1', '1019', '1025' ), true ) ) {
				$this->record_failure( $order, $q['ResultCode'], $q['ResultDesc'] ?? '' );
			}
		}

		/* ---------------------------------------------------------------
		 * Admin: manual re-check and human-approved apply
		 * ------------------------------------------------------------- */
		public function ajax_admin_recheck() {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'mpesa_daraja_admin', 'nonce', false ) ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Not allowed.' ), 403 );
			}
			$order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
			if ( ! $order ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Order not found.' ) );
			}
			if ( $order->is_paid() ) {
				wp_send_json( array( 'ok' => true, 'state' => 'paid', 'message' => 'Order is already paid.' ) );
			}

			$q = $this->stk_query( $order );
			if ( ! is_array( $q ) || ! isset( $q['ResultCode'] ) ) {
				$err = is_wp_error( $q ) ? $q->get_error_message() : ( $q['errorMessage'] ?? 'No conclusive answer from Daraja yet.' );
				wp_send_json( array( 'ok' => true, 'state' => 'unknown', 'message' => $err ) );
			}

			if ( '0' === (string) $q['ResultCode'] ) {
				if ( ! $order->get_meta( '_mpesa_daraja_verified_unapplied' ) ) {
					$order->update_meta_data( '_mpesa_daraja_verified_unapplied', time() );
					$order->save();
					Mpesa_Daraja_Events::log( 'verified_unapplied', $order->get_id(), $order->get_total(), $order->get_meta( '_mpesa_daraja_phone' ) );
				}
				wp_send_json( array( 'ok' => true, 'state' => 'verified', 'message' => 'Daraja confirms this payment SUCCEEDED. It has NOT been applied — click Apply to mark the order as paid.' ) );
			}

			$this->record_failure( $order, $q['ResultCode'], $q['ResultDesc'] ?? '' );
			wp_send_json( array( 'ok' => true, 'state' => 'failed', 'message' => 'Daraja result: ' . self::failure_message( $q['ResultCode'], $q['ResultDesc'] ?? '' ) ) );
		}

		public function ajax_admin_apply_paid() {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'mpesa_daraja_admin', 'nonce', false ) ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Not allowed.' ), 403 );
			}
			$order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
			if ( ! $order ) {
				wp_send_json( array( 'ok' => false, 'message' => 'Order not found.' ) );
			}
			if ( $order->is_paid() ) {
				wp_send_json( array( 'ok' => true, 'message' => 'Order was already paid.' ) );
			}
			if ( ! $order->get_meta( '_mpesa_daraja_verified_unapplied' ) ) {
				wp_send_json( array( 'ok' => false, 'message' => 'This order has no verified-unapplied payment. Run Re-check first.' ) );
			}

			$user = wp_get_current_user();
			$order->delete_meta_data( '_mpesa_daraja_verified_unapplied' );
			$order->add_order_note( 'M-Pesa payment applied manually by ' . $user->user_login . ' after Daraja verification.' );
			$order->save();
			$this->mark_paid( $order );
			wp_send_json( array( 'ok' => true, 'message' => 'Order marked as paid.' ) );
		}

		/* ---------------------------------------------------------------
		 * Utils
		 * ------------------------------------------------------------- */
		public function find_order_by_meta( $key, $value ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_key'   => $key,
					'meta_value' => $value,
				)
			);
			return $orders ? $orders[0] : false;
		}

		public static function normalize_phone( $phone ) {
			$phone = preg_replace( '/\D+/', '', (string) $phone );

			if ( preg_match( '/^0(7|1)\d{8}$/', $phone ) ) {
				return '254' . substr( $phone, 1 );
			}
			if ( preg_match( '/^254(7|1)\d{8}$/', $phone ) ) {
				return $phone;
			}
			if ( preg_match( '/^(7|1)\d{8}$/', $phone ) ) {
				return '254' . $phone;
			}
			return false;
		}
	}

	add_filter(
		'woocommerce_payment_gateways',
		function ( $gateways ) {
			$gateways[] = 'WC_Gateway_Mpesa_Daraja';
			return $gateways;
		}
	);
}

/* -------------------------------------------------------------------
 * Background recheck of stuck pending STK orders (every 5 minutes).
 * Catches payments whose callback was missed and whose customer
 * closed the waiting page.
 * ----------------------------------------------------------------- */
add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['mpesa_daraja_5min'] = array(
		'interval' => 300,
		'display'  => 'Every 5 minutes (M-Pesa recheck)',
	);
	return $schedules;
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'mpesa_daraja_recheck' ) ) {
		wp_schedule_event( time() + 300, 'mpesa_daraja_5min', 'mpesa_daraja_recheck' );
	}
	if ( ! wp_next_scheduled( 'mpesa_daraja_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mpesa_daraja_prune' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'mpesa_daraja_recheck' );
	wp_clear_scheduled_hook( 'mpesa_daraja_prune' );
	wp_clear_scheduled_hook( 'mpesa_daraja_recovery' );
} );

add_action( 'mpesa_daraja_prune', function () {
	$settings = get_option( 'woocommerce_mpesa_daraja_settings', array() );
	Mpesa_Daraja_Events::prune( (int) ( $settings['retention_months'] ?? 12 ) );
} );

// Daily digest cron — registered here so it fires during front-end WP-Cron runs,
// independent of the admin-only Ops UI class.
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'mpesa_daraja_daily_digest' ) ) {
		wp_schedule_event( strtotime( 'tomorrow 08:00', current_time( 'timestamp' ) ), 'daily', 'mpesa_daraja_daily_digest' );
	}
} );

add_action( 'mpesa_daraja_daily_digest', function () {
	if ( is_admin() || class_exists( 'Mpesa_Daraja_Ops' ) ) {
		// During real cron, load the Ops class on demand to reuse its digest builder.
		if ( ! class_exists( 'Mpesa_Daraja_Ops' ) ) {
			require_once __DIR__ . '/includes/class-ops.php';
		}
		Mpesa_Daraja_Ops::send_digest();
	} else {
		require_once __DIR__ . '/includes/class-ops.php';
		Mpesa_Daraja_Ops::send_digest();
	}
} );

add_action( 'mpesa_daraja_recheck', function () {
	if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'WC' ) ) {
		return;
	}
	$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
	if ( empty( $gateways['mpesa_daraja'] ) || 'yes' !== $gateways['mpesa_daraja']->enabled ) {
		return;
	}
	$gateway = $gateways['mpesa_daraja'];

	$orders = wc_get_orders(
		array(
			'limit'          => 10,
			'payment_method' => 'mpesa_daraja',
			'status'         => array( 'pending' ),
			'date_created'   => ( time() - DAY_IN_SECONDS ) . '...' . ( time() - 120 ),
			'meta_key'       => '_mpesa_daraja_checkout_request_id',
			'meta_compare'   => 'EXISTS',
		)
	);

	foreach ( $orders as $order ) {
		$gateway->reconcile_pending( $order );
	}
} );
