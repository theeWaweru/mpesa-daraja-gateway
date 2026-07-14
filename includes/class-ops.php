<?php
/**
 * M-Pesa operations: health check, alerting, daily digest, settings audit.
 * Developed by Waweru — https://theewaweru.dev
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mpesa_Daraja_Ops {

	public static function init() {
		// Health check submenu + AJAX runner.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 61 );
		add_action( 'wp_ajax_mpesa_daraja_healthcheck', array( __CLASS__, 'ajax_healthcheck' ) );

		// Settings-change audit: snapshot before, compare after WooCommerce saves.
		add_action( 'woocommerce_settings_start', array( __CLASS__, 'snapshot_settings' ) );
		add_action( 'woocommerce_update_options_payment_gateways_mpesa_daraja', array( __CLASS__, 'audit_settings' ), 20 );
	}

	private static function settings() {
		return get_option( 'woocommerce_mpesa_daraja_settings', array() );
	}

	/* ===============================================================
	 * Health check
	 * ============================================================= */
	public static function menu() {
		add_submenu_page(
			Mpesa_Daraja_Analytics::PAGE_SLUG,
			'M-Pesa Health Check',
			'Health Check',
			'manage_woocommerce',
			'mpesa-daraja-health',
			array( __CLASS__, 'render_health' )
		);
	}

	public static function render_health() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = wp_create_nonce( 'mpesa_daraja_admin' );
		?>
		<div class="wrap">
			<h1>M-Pesa Health Check</h1>
			<p>Run a live diagnostic of the gateway's connection to Safaricom and this site's configuration.</p>
			<p><button id="mpsa-run-health" class="button button-primary">Run health check</button></p>
			<table class="widefat striped" style="max-width:820px;">
				<thead><tr><th style="width:220px;">Check</th><th>Result</th></tr></thead>
				<tbody id="mpsa-health-rows">
					<tr><td colspan="2" style="color:#646970;">Click "Run health check" to begin.</td></tr>
				</tbody>
			</table>
			<p style="color:#9aa0a6;margin-top:16px;">Developed by <a href="https://theewaweru.dev" target="_blank" rel="noopener">Waweru</a></p>
		</div>
		<script>
		document.getElementById('mpsa-run-health').addEventListener('click', function () {
			var btn = this, tbody = document.getElementById('mpsa-health-rows');
			btn.disabled = true; btn.textContent = 'Running\u2026';
			tbody.innerHTML = '<tr><td colspan="2">Running checks\u2026</td></tr>';
			fetch('<?php echo esc_url_raw( admin_url( 'admin-ajax.php' ) ); ?>', {
				method: 'POST',
				body: new URLSearchParams({ action: 'mpesa_daraja_healthcheck', nonce: '<?php echo esc_js( $nonce ); ?>' })
			}).then(function(r){ return r.json(); }).then(function(d){
				btn.disabled = false; btn.textContent = 'Run health check';
				if (!d.checks) { tbody.innerHTML = '<tr><td colspan="2">Error running checks.</td></tr>'; return; }
				tbody.innerHTML = d.checks.map(function(c){
					var icon = c.ok === true ? '\u2705' : (c.ok === false ? '\u274c' : '\u26a0\ufe0f');
					return '<tr><td><strong>' + c.label + '</strong></td><td>' + icon + ' ' + c.message + '</td></tr>';
				}).join('');
			}).catch(function(){
				btn.disabled = false; btn.textContent = 'Run health check';
				tbody.innerHTML = '<tr><td colspan="2">Request failed.</td></tr>';
			});
		});
		</script>
		<?php
	}

	public static function ajax_healthcheck() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_ajax_referer( 'mpesa_daraja_admin', 'nonce', false ) ) {
			wp_send_json( array( 'checks' => null ), 403 );
		}

		$s      = self::settings();
		$checks = array();

		// 1. HTTPS / SSL.
		$checks[] = array(
			'label'   => 'Site uses HTTPS',
			'ok'      => is_ssl() || 0 === strpos( home_url(), 'https' ),
			'message' => ( is_ssl() || 0 === strpos( home_url(), 'https' ) )
				? 'Site is served over HTTPS. Daraja callbacks require this.'
				: 'Site is not HTTPS. Safaricom will not deliver callbacks to an insecure URL.',
		);

		// 2. Credentials present.
		$has_creds = ( defined( 'MPESA_DARAJA_CONSUMER_KEY' ) || ! empty( $s['consumer_key'] ) )
			&& ( defined( 'MPESA_DARAJA_CONSUMER_SECRET' ) || ! empty( $s['consumer_secret'] ) )
			&& ( defined( 'MPESA_DARAJA_PASSKEY' ) || ! empty( $s['passkey'] ) );
		$checks[] = array(
			'label'   => 'Credentials configured',
			'ok'      => $has_creds,
			'message' => $has_creds ? 'Consumer key, secret and passkey are all set.' : 'One or more of consumer key, secret, or passkey is missing.',
		);

		// 3. Live OAuth.
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gw       = $gateways['mpesa_daraja'] ?? null;
		if ( $gw && $has_creds ) {
			$token = $gw->public_get_token();
			$ok    = ! is_wp_error( $token ) && $token;
			$checks[] = array(
				'label'   => 'Daraja authentication (' . ( $s['env'] ?? 'sandbox' ) . ')',
				'ok'      => (bool) $ok,
				'message' => $ok ? 'Successfully obtained an access token from Safaricom.' : ( 'Failed: ' . ( is_wp_error( $token ) ? $token->get_error_message() : 'no token returned' ) . '. Check keys and Environment.' ),
			);
		} else {
			$checks[] = array( 'label' => 'Daraja authentication', 'ok' => null, 'message' => 'Skipped — credentials missing.' );
		}

		// 4. Callback URL reachable (fire a real tokened request at ourselves).
		$cb_url = add_query_arg( 'token', WC_Gateway_Mpesa_Daraja::webhook_token(), WC()->api_request_url( 'mpesa_daraja' ) );
		$resp   = wp_remote_post( $cb_url, array(
			'timeout' => 20,
			'body'    => wp_json_encode( array( 'Body' => array( 'stkCallback' => array( 'CheckoutRequestID' => 'healthcheck-ping' ) ) ) ),
			'headers' => array( 'Content-Type' => 'application/json' ),
		) );
		if ( is_wp_error( $resp ) ) {
			$cb_ok = false;
			$cb_msg = 'Could not reach own callback URL: ' . $resp->get_error_message() . '. A firewall, Cloudflare rule, or security plugin may be blocking it.';
		} else {
			$code   = wp_remote_retrieve_response_code( $resp );
			$cb_ok  = in_array( $code, array( 200, 400 ), true ); // 200 accepted / 400 "order not found" both mean it arrived.
			$cb_msg = $cb_ok ? 'Callback endpoint is publicly reachable and responding.' : 'Callback URL returned HTTP ' . $code . ' — Safaricom may not be able to deliver payment confirmations.';
		}
		$checks[] = array( 'label' => 'Callback URL reachable', 'ok' => $cb_ok, 'message' => $cb_msg );

		// 5. WP-Cron alive (background recheck + prune depend on it).
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$next          = wp_next_scheduled( 'mpesa_daraja_recheck' );
		$checks[] = array(
			'label'   => 'Background tasks scheduled',
			'ok'      => $next ? true : null,
			'message' => $next
				? ( $cron_disabled
					? 'Scheduled, but WP_CRON is disabled — ensure a real system cron hits wp-cron.php, or recheck/prune/digest will not run.'
					: 'Recheck and prune jobs are scheduled and WP-Cron is active.' )
				: 'No scheduled job found. Deactivate and reactivate the plugin to restore it.',
		);

		// 6. Mode reminder.
		$sandbox = 'live' !== ( $s['env'] ?? 'sandbox' );
		$checks[] = array(
			'label'   => 'Environment',
			'ok'      => $sandbox ? null : true,
			'message' => $sandbox ? 'SANDBOX mode — no real money moves. Switch to Live when ready.' : 'LIVE mode — real payments are being processed.',
		);

		wp_send_json( array( 'checks' => $checks ) );
	}

	/* ===============================================================
	 * Webhook-failure alerting
	 * ============================================================= */

	/**
	 * Called whenever a callback is rejected. Counts consecutive rejections
	 * and emails the admin once a threshold is crossed (then backs off 6h).
	 */
	public static function note_callback_rejected() {
		$s         = self::settings();
		$threshold = max( 1, (int) ( $s['alert_threshold'] ?? 5 ) );

		$count = (int) get_transient( 'mpesa_daraja_reject_streak' );
		$count++;
		set_transient( 'mpesa_daraja_reject_streak', $count, DAY_IN_SECONDS );

		if ( $count < $threshold ) {
			return;
		}
		if ( get_transient( 'mpesa_daraja_alert_sent' ) ) {
			return; // Already alerted recently.
		}
		set_transient( 'mpesa_daraja_alert_sent', 1, 6 * HOUR_IN_SECONDS );

		$to      = get_option( 'admin_email' );
		$site    = get_bloginfo( 'name' );
		$subject = '[' . $site . '] M-Pesa: repeated callback rejections';
		$body    = "The M-Pesa gateway has rejected {$count} payment callbacks in a row.\n\n"
			. "This usually means Safaricom is calling an outdated or wrong callback URL, or a security layer is interfering. "
			. "If C2B is in use, re-register the confirmation/validation URLs from the gateway settings.\n\n"
			. "Review: " . admin_url( 'admin.php?page=mpesa-daraja-transactions&status=failed' ) . "\n"
			. "Run a health check: " . admin_url( 'admin.php?page=mpesa-daraja-health' ) . "\n";
		@wp_mail( $to, $subject, $body );
	}

	public static function note_callback_ok() {
		delete_transient( 'mpesa_daraja_reject_streak' );
		delete_transient( 'mpesa_daraja_alert_sent' );
	}

	/* ===============================================================
	 * Daily digest of items needing a human
	 * ============================================================= */
	public static function send_digest() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$s = self::settings();
		if ( 'yes' !== ( $s['daily_digest'] ?? 'yes' ) ) {
			return;
		}

		$verified = wc_get_orders( array(
			'limit'          => -1,
			'payment_method' => 'mpesa_daraja',
			'status'         => 'on-hold',
			'meta_key'       => '_mpesa_daraja_verified_unapplied',
			'meta_compare'   => 'EXISTS',
			'return'         => 'ids',
		) );

		$stalled = wc_get_orders( array(
			'limit'          => -1,
			'payment_method' => 'mpesa_daraja',
			'status'         => 'pending',
			'date_created'   => '<' . ( time() - 30 * MINUTE_IN_SECONDS ),
			'return'         => 'ids',
		) );

		if ( empty( $verified ) && empty( $stalled ) ) {
			return; // Nothing to report — stay quiet.
		}

		$site = get_bloginfo( 'name' );
		$body = "Daily M-Pesa review for {$site}:\n\n"
			. '• ' . count( $verified ) . " payment(s) verified by Daraja but NOT yet applied (awaiting your approval).\n"
			. '• ' . count( $stalled ) . " payment(s) stalled (prompt sent, no result after 30 min).\n\n"
			. "Review and act here:\n" . admin_url( 'admin.php?page=mpesa-daraja-transactions&status=stalled' ) . "\n\n"
			. "Payments are never auto-completed — each needs your click.";
		wp_mail( get_option( 'admin_email' ), '[' . $site . '] M-Pesa: ' . ( count( $verified ) + count( $stalled ) ) . ' item(s) need review', $body );
	}

	/* ===============================================================
	 * Settings-change audit (esp. Live <-> Sandbox)
	 * ============================================================= */
	private static $snapshot = null;

	public static function snapshot_settings() {
		self::$snapshot = self::settings();
	}

	public static function audit_settings() {
		try {
			$before = self::$snapshot;
			if ( null === $before ) {
				$before = array(); // No snapshot captured — treat as first save, audit what we can.
			}
			$after = self::settings();
			$user  = wp_get_current_user();
			$watch = array(
				'env'             => 'Environment',
				'enabled'         => 'Gateway enabled',
				'shortcode'       => 'Business shortcode',
				'identifier_type' => 'Identifier type',
				'c2b_enabled'     => 'C2B auto-confirmation',
			);

			foreach ( $watch as $key => $label ) {
				$old = $before[ $key ] ?? '';
				$new = $after[ $key ] ?? '';
				if ( $old !== $new ) {
					$msg = sprintf( 'M-Pesa setting changed by %s: %s "%s" → "%s"', $user->user_login, $label, $old, $new );
					wc_get_logger()->notice( $msg, array( 'source' => 'mpesa-daraja' ) );
					if ( 'env' === $key && '' !== $old ) {
						// Mode flips are high-stakes — also email the admin. Never let mail failure bubble up.
						@wp_mail(
							get_option( 'admin_email' ),
							'[' . get_bloginfo( 'name' ) . '] M-Pesa environment switched to ' . strtoupper( $new ),
							sprintf( "%s switched the M-Pesa gateway from %s to %s at %s.\n\nIf this was not expected, review immediately.", $user->user_login, strtoupper( $old ?: 'unset' ), strtoupper( $new ), wp_date( 'j M Y H:i' ) )
						);
					}
				}
			}
		} catch ( \Throwable $e ) {
			// Auditing must never block a settings save.
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'M-Pesa audit error: ' . $e->getMessage(), array( 'source' => 'mpesa-daraja' ) );
			}
		}
	}
}

Mpesa_Daraja_Ops::init();
