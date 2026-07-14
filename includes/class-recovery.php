<?php
/**
 * Payment recovery: emails customers whose M-Pesa payment failed or stalled,
 * with a link back to WooCommerce's built-in customer payment page so they
 * can complete the order. One email per order, ever. Opt-in via settings.
 *
 * Developed by Waweru | https://theewaweru.dev
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mpesa_Daraja_Recovery {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'mpesa_daraja_recovery', array( __CLASS__, 'run' ) );
		// When a previously-emailed order gets paid, record the win.
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'maybe_log_recovered' ) );
	}

	private static function settings() {
		return get_option( 'woocommerce_mpesa_daraja_settings', array() );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'mpesa_daraja_recovery' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'mpesa_daraja_recovery' );
		}
	}

	/* ---------------------------------------------------------------
	 * Hourly sweep
	 * ------------------------------------------------------------- */
	public static function run() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$s = self::settings();
		if ( 'yes' !== ( $s['recovery_enabled'] ?? 'no' ) ) {
			return;
		}

		// Wait at least this long after the attempt before emailing.
		$delay = max( 15, min( 1440, (int) ( $s['recovery_delay'] ?? 60 ) ) ) * MINUTE_IN_SECONDS;

		$orders = wc_get_orders(
			array(
				'limit'          => 20,
				'payment_method' => 'mpesa_daraja',
				'status'         => array( 'failed', 'pending' ),
				'date_created'   => ( time() - DAY_IN_SECONDS ) . '...' . ( time() - $delay ),
			)
		);

		foreach ( $orders as $order ) {
			if ( ! $order->needs_payment() ) {
				continue; // Paid or no longer payable.
			}
			if ( $order->get_meta( '_mpesa_daraja_recovery_sent' ) ) {
				continue; // Already emailed once. Never nag.
			}
			if ( 'manual' === $order->get_meta( '_mpesa_daraja_mode' ) ) {
				continue; // Customer chose manual Paybill; the digest covers these.
			}
			$email = $order->get_billing_email();
			if ( ! $email || ! is_email( $email ) ) {
				continue;
			}
			self::send( $order, $email );
		}
	}

	/* ---------------------------------------------------------------
	 * The email
	 * ------------------------------------------------------------- */
	private static function send( $order, $email ) {
		$site    = get_bloginfo( 'name' );
		$number  = $order->get_order_number();
		$total   = wp_strip_all_tags( wc_price( $order->get_total() ) );
		$pay_url = $order->get_checkout_payment_url();
		$name    = $order->get_billing_first_name() ?: 'there';

		// Friendly reason, when we know it.
		$reason = 'your M-Pesa payment was not completed';
		if ( class_exists( 'WC_Gateway_Mpesa_Daraja' ) ) {
			$code = (string) $order->get_meta( '_mpesa_daraja_result_code' );
			if ( $code ) {
				$msg    = WC_Gateway_Mpesa_Daraja::failure_message( $code, '' );
				$reason = $msg ? lcfirst( rtrim( $msg, '.' ) ) : $reason;
			}
		}

		$heading = 'Complete your order at ' . $site;
		$subject = sprintf( '[%s] Your order #%s is waiting — %s', $site, $number, $total );

		$body = '<p>Hi ' . esc_html( $name ) . ',</p>'
			. '<p>Your order <strong>#' . esc_html( $number ) . '</strong> (' . esc_html( $total ) . ') is still reserved for you, but ' . esc_html( $reason ) . '.</p>'
			. '<p>You can finish the payment in one step. Click below and a new M-Pesa prompt will be sent to your phone:</p>'
			. '<p style="text-align:center;margin:28px 0;">'
			. '<a href="' . esc_url( $pay_url ) . '" style="background:#0f6b3f;color:#ffffff;padding:14px 28px;border-radius:6px;text-decoration:none;font-weight:700;display:inline-block;">Complete my payment</a>'
			. '</p>'
			. '<p>If you have already paid via Paybill, you can ignore this email; your order will be confirmed shortly.</p>'
			. '<p>Thank you,<br/>' . esc_html( $site ) . '</p>';

		$mailer  = WC()->mailer();
		$message = $mailer->wrap_message( $heading, $body );
		$sent    = $mailer->send( $email, $subject, $message );

		// Record regardless of transport result to avoid retry spam on flaky mail;
		// the order note tells the admin what happened.
		$order->update_meta_data( '_mpesa_daraja_recovery_sent', time() );
		$order->add_order_note( $sent ? 'Recovery email sent to ' . $email . '.' : 'Recovery email to ' . $email . ' could not be sent (mail transport failed).' );
		$order->save();

		Mpesa_Daraja_Events::log( 'recovery_sent', $order->get_id(), $order->get_total(), $order->get_meta( '_mpesa_daraja_phone' ), '', '', 'Sent to ' . $email );
	}

	/* ---------------------------------------------------------------
	 * Attribution: order paid after we emailed = recovered revenue
	 * ------------------------------------------------------------- */
	public static function maybe_log_recovered( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'mpesa_daraja' !== $order->get_payment_method() ) {
			return;
		}
		if ( ! $order->get_meta( '_mpesa_daraja_recovery_sent' ) || $order->get_meta( '_mpesa_daraja_recovered' ) ) {
			return;
		}
		$order->update_meta_data( '_mpesa_daraja_recovered', time() );
		$order->add_order_note( 'Payment completed after the recovery email. Revenue recovered.' );
		$order->save();
		Mpesa_Daraja_Events::log( 'recovered', $order->get_id(), $order->get_total(), $order->get_meta( '_mpesa_daraja_phone' ) );
	}
}

Mpesa_Daraja_Recovery::init();
