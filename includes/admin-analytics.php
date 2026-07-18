<?php
/**
 * M-Pesa admin: Dashboard, Transactions, Configure link, exports.
 * Developed by Waweru — https://theewaweru.dev
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mpesa_Daraja_Analytics {

	const GATEWAY_ID = 'mpesa_daraja';
	const PAGE_SLUG  = 'mpesa-daraja-analytics';
	const TX_SLUG    = 'mpesa-daraja-transactions';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_menu', array( __CLASS__, 'configure_link' ), 99 );
		add_action( 'admin_post_mpesa_daraja_export', array( __CLASS__, 'export_csv' ) );
		add_action( 'admin_post_mpesa_daraja_export_events', array( __CLASS__, 'export_events_csv' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		// Top-level item directly below the WooCommerce group (WC = 55.5, Products = 55.6).
		add_menu_page( 'M-Pesa', 'M-Pesa', 'manage_woocommerce', self::PAGE_SLUG, array( __CLASS__, 'render_dashboard' ), 'dashicons-chart-area', '55.8' );
		add_submenu_page( self::PAGE_SLUG, 'M-Pesa Dashboard', 'Dashboard', 'manage_woocommerce', self::PAGE_SLUG, array( __CLASS__, 'render_dashboard' ) );
		add_submenu_page( self::PAGE_SLUG, 'M-Pesa Transactions', 'Transactions', 'manage_woocommerce', self::TX_SLUG, array( __CLASS__, 'render_transactions' ) );
	}

	public static function configure_link() {
		global $submenu;
		if ( isset( $submenu[ self::PAGE_SLUG ] ) ) {
			$submenu[ self::PAGE_SLUG ][] = array(
				'Configure M-Pesa',
				'manage_woocommerce',
				admin_url( 'admin.php?page=wc-settings&tab=checkout&section=mpesa_daraja' ),
			);
		}
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'mpesa-daraja' ) ) {
			return;
		}
		wp_enqueue_script(
			'mpesa-daraja-chartjs',
			'https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js',
			array(),
			'4.4.1',
			true
		);
	}

	/* ---------------------------------------------------------------
	 * Shared helpers
	 * ------------------------------------------------------------- */
	private static function is_sandbox() {
		$settings = get_option( 'woocommerce_mpesa_daraja_settings', array() );
		return 'live' !== ( $settings['env'] ?? 'sandbox' );
	}

	private static function sandbox_badge() {
		if ( self::is_sandbox() ) {
			echo '<span style="background:#d97706;color:#fff;padding:4px 12px;border-radius:6px;font-size:13px;font-weight:700;letter-spacing:.05em;vertical-align:middle;">SANDBOX MODE</span>';
		}
	}

	public static function resolve_range() {
		$range = isset( $_GET['range'] ) ? sanitize_key( $_GET['range'] ) : 'month';
		$tz    = wp_timezone();
		$now   = new DateTimeImmutable( 'now', $tz );

		switch ( $range ) {
			case 'week':
				$from = $now->modify( 'monday this week' )->setTime( 0, 0 );
				break;
			case 'quarter':
				$q_start_month = (int) ( floor( ( (int) $now->format( 'n' ) - 1 ) / 3 ) * 3 ) + 1;
				$from          = $now->setDate( (int) $now->format( 'Y' ), $q_start_month, 1 )->setTime( 0, 0 );
				break;
			case 'year':
				$from = $now->setDate( (int) $now->format( 'Y' ), 1, 1 )->setTime( 0, 0 );
				break;
			case 'custom':
				$from_raw = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
				$to_raw   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
				$from     = $from_raw ? new DateTimeImmutable( $from_raw, $tz ) : $now->modify( 'first day of this month' )->setTime( 0, 0 );
				$to       = $to_raw ? ( new DateTimeImmutable( $to_raw, $tz ) )->setTime( 23, 59, 59 ) : $now;
				return array( $range, $from, $to );
			case 'month':
			default:
				$range = 'month';
				$from  = $now->modify( 'first day of this month' )->setTime( 0, 0 );
				break;
		}

		return array( $range, $from, $now );
	}

	public static function get_orders( DateTimeImmutable $from, DateTimeImmutable $to ) {
		return wc_get_orders(
			array(
				'limit'          => -1,
				'payment_method' => self::GATEWAY_ID,
				'status'         => array( 'processing', 'completed', 'on-hold', 'pending', 'failed', 'cancelled', 'refunded' ),
				'date_created'   => $from->getTimestamp() . '...' . $to->getTimestamp(),
				'orderby'        => 'date',
				'order'          => 'ASC',
			)
		);
	}

	public static function summarize( array $orders ) {
		$s = array(
			'paid_count'    => 0,
			'paid_total'    => 0.0,
			'failed_count'  => 0,
			'failed_total'  => 0.0,
			'pending_count' => 0,
			'stalled_count' => 0,
			'onhold_count'  => 0,
			'onhold_total'  => 0.0,
			'by_day'        => array(),
			'by_hour'       => array_fill( 0, 24, 0 ),
			'fail_reasons'  => array( 'cancelled' => 0, 'timeout' => 0, 'wrong_pin' => 0, 'insufficient' => 0, 'other' => 0 ),
		);

		$reason_map = array( '1032' => 'cancelled', '1037' => 'timeout', '2001' => 'wrong_pin', '1' => 'insufficient' );

		foreach ( $orders as $order ) {
			$day  = $order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y-m-d' ) : '';
			$hour = $order->get_date_created() ? (int) $order->get_date_created()->date_i18n( 'G' ) : 0;
			if ( ! isset( $s['by_day'][ $day ] ) ) {
				$s['by_day'][ $day ] = array( 'paid' => 0.0, 'count' => 0, 'failed' => 0 );
			}

			$total  = (float) $order->get_total();
			$status = $order->get_status();

			if ( in_array( $status, array( 'processing', 'completed' ), true ) ) {
				$s['paid_count']++;
				$s['paid_total']             += $total;
				$s['by_day'][ $day ]['paid'] += $total;
				$s['by_day'][ $day ]['count']++;
				$s['by_hour'][ $hour ]++;
			} elseif ( 'failed' === $status ) {
				$s['failed_count']++;
				$s['failed_total'] += $total;
				$s['by_day'][ $day ]['failed']++;
				$code = (string) $order->get_meta( '_mpesa_daraja_result_code' );
				$key  = $reason_map[ $code ] ?? 'other';
				$s['fail_reasons'][ $key ]++;
			} elseif ( 'pending' === $status ) {
				$s['pending_count']++;
				$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
				if ( ( time() - $created ) > 30 * MINUTE_IN_SECONDS ) {
					$s['stalled_count']++;
				}
			} elseif ( 'on-hold' === $status ) {
				$s['onhold_count']++;
				$s['onhold_total'] += $total;
			}
		}

		$attempts          = $s['paid_count'] + $s['failed_count'];
		$s['success_rate'] = $attempts ? round( ( $s['paid_count'] / $attempts ) * 100, 1 ) : 0;
		$s['avg_order']    = $s['paid_count'] ? round( $s['paid_total'] / $s['paid_count'], 2 ) : 0;

		return $s;
	}

	private static function print_styles_and_header( $title, $range_label ) {
		?>
		<style>
			.mpsa-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:12px 0 20px;}
			.mpsa-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px 16px;}
			.mpsa-card .lbl{color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:.04em;}
			.mpsa-card .val{font-size:22px;font-weight:600;margin-top:4px;}
			.mpsa-card .sub{color:#646970;font-size:12px;margin-top:2px;}
			.mpsa-panel{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;margin-bottom:20px;}
			.mpsa-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:20px;}
			@media (max-width:960px){.mpsa-grid-2{grid-template-columns:1fr;}}
			.mpsa-print-header{display:none;}
			@media print {
				#adminmenumain,#adminmenuback,#adminmenuwrap,#wpadminbar,#wpfooter,.notice,#screen-meta,#screen-meta-links,
				.mpsa-no-print,.page-title-action,form.mpsa-filters{display:none !important;}
				#wpcontent,#wpbody-content{margin:0 !important;padding:0 !important;}
				html.wp-toolbar{padding-top:0 !important;}
				.mpsa-panel,.mpsa-card{border:1px solid #bbb;break-inside:avoid;}
				.mpsa-print-header{display:block;border-bottom:3px solid #0f6b3f;margin-bottom:18px;padding-bottom:10px;}
				.mpsa-print-header h1{margin:0;font-size:22px;}
				.mpsa-print-header p{margin:4px 0 0;color:#555;}
			}
		</style>
		<div class="mpsa-print-header">
			<h1><?php echo esc_html( get_bloginfo( 'name' ) ); ?> — <?php echo esc_html( $title ); ?></h1>
			<p><?php echo esc_html( $range_label ); ?> &middot; Generated <?php echo esc_html( wp_date( 'j M Y, H:i' ) ); ?><?php echo self::is_sandbox() ? ' · SANDBOX DATA' : ''; ?> &middot; M-Pesa Gateway by Waweru (theewaweru.dev)</p>
		</div>
		<?php
	}

	/**
	 * Small colored change badge comparing a metric to the previous period.
	 */
	private static function delta_badge( $current, $previous, $lower_is_better = false ) {
		if ( $previous <= 0 ) {
			return '<span style="color:#9aa0a6;font-size:11px;">no prior data</span>';
		}
		$pct = round( ( ( $current - $previous ) / $previous ) * 100, 1 );
		if ( 0.0 === (float) $pct ) {
			return '<span style="color:#646970;font-size:11px;">unchanged vs prev</span>';
		}
		$up    = $pct > 0;
		$good  = $lower_is_better ? ! $up : $up;
		$arrow = $up ? '&#9650;' : '&#9660;';
		$color = $good ? '#0f6b3f' : '#d63638';
		return '<span style="color:' . esc_attr( $color ) . ';font-size:11px;font-weight:600;">' . $arrow . ' ' . abs( $pct ) . '% vs prev</span>';
	}

	/* ---------------------------------------------------------------
	 * Dashboard
	 * ------------------------------------------------------------- */
	public static function render_dashboard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		list( $range, $from, $to ) = self::resolve_range();
		$orders = self::get_orders( $from, $to );
		$s      = self::summarize( $orders );

		// Previous equal-length window, ending right before this one starts.
		$span       = max( DAY_IN_SECONDS, $to->getTimestamp() - $from->getTimestamp() );
		$prev_to    = $from->modify( '-1 second' );
		$prev_from  = $prev_to->modify( '-' . $span . ' seconds' );
		$p          = self::summarize( self::get_orders( $prev_from, $prev_to ) );
		$prev_label = $prev_from->format( 'j M' ) . ' – ' . $prev_to->format( 'j M Y' );

		// STK conversion funnel for the current window.
		$funnel = Mpesa_Daraja_Events::funnel( $from->format( 'Y-m-d H:i:s' ), $to->format( 'Y-m-d H:i:s' ) );

		$base_url    = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$presets     = array( 'week' => 'This week', 'month' => 'This month', 'quarter' => 'This quarter', 'year' => 'This year' );
		$range_label = $from->format( 'j M Y' ) . ' – ' . $to->format( 'j M Y' );

		$labels = array(); $paid_series = array(); $count_series = array(); $failed_series = array();
		$cursor = $from;
		while ( $cursor <= $to ) {
			$key             = $cursor->format( 'Y-m-d' );
			$labels[]        = $cursor->format( 'j M' );
			$paid_series[]   = isset( $s['by_day'][ $key ] ) ? round( $s['by_day'][ $key ]['paid'], 2 ) : 0;
			$count_series[]  = isset( $s['by_day'][ $key ] ) ? $s['by_day'][ $key ]['count'] : 0;
			$failed_series[] = isset( $s['by_day'][ $key ] ) ? $s['by_day'][ $key ]['failed'] : 0;
			$cursor          = $cursor->modify( '+1 day' );
		}

		// Previous-period revenue, aligned day-for-day with the current window.
		$prev_paid_series = array();
		$day_count        = count( $labels );
		for ( $i = 0; $i < $day_count; $i++ ) {
			$key                = $prev_from->modify( '+' . $i . ' day' )->format( 'Y-m-d' );
			$prev_paid_series[] = isset( $p['by_day'][ $key ] ) ? round( $p['by_day'][ $key ]['paid'], 2 ) : 0;
		}

		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=mpesa_daraja_export&range=' . $range . '&from=' . $from->format( 'Y-m-d' ) . '&to=' . $to->format( 'Y-m-d' ) ),
			'mpesa_daraja_export'
		);
		?>
		<div class="wrap">
			<?php self::print_styles_and_header( 'M-Pesa Payments Report', $range_label ); ?>

			<h1 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">M-Pesa Dashboard
				<?php self::sandbox_badge(); ?>
				<span class="mpsa-no-print">
					<a href="<?php echo esc_url( $export_url ); ?>" class="button button-primary">Export CSV</a>
					<button type="button" class="button" onclick="window.print()">Export PDF</button>
				</span>
			</h1>

			<p class="mpsa-no-print">
				<?php foreach ( $presets as $key => $label ) : ?>
					<a class="button <?php echo $range === $key ? 'button-primary' : ''; ?>"
					   href="<?php echo esc_url( add_query_arg( 'range', $key, $base_url ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</p>

			<form method="get" class="mpsa-filters" style="margin:8px 0 16px;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<input type="hidden" name="range" value="custom" />
				<label>From <input type="date" name="from" value="<?php echo esc_attr( $from->format( 'Y-m-d' ) ); ?>" /></label>
				<label>To <input type="date" name="to" value="<?php echo esc_attr( $to->format( 'Y-m-d' ) ); ?>" /></label>
				<button class="button">Apply</button>
				<span style="color:#666;margin-left:8px;">Showing <?php echo esc_html( $range_label ); ?></span>
			</form>

			<p style="color:#646970;margin:4px 0 0;">Change badges compare with the previous period (<?php echo esc_html( $prev_label ); ?>).</p>

			<div class="mpsa-cards">
				<div class="mpsa-card"><div class="lbl">Successful payments</div>
					<div class="val"><?php echo wp_kses_post( wc_price( $s['paid_total'] ) ); ?></div>
					<div class="sub"><?php echo (int) $s['paid_count']; ?> payments &middot; avg <?php echo wp_kses_post( wc_price( $s['avg_order'] ) ); ?></div>
					<div class="sub"><?php echo wp_kses_post( self::delta_badge( $s['paid_total'], $p['paid_total'] ) ); ?></div></div>
				<div class="mpsa-card"><div class="lbl">Failed / cancelled</div>
					<div class="val"><?php echo (int) $s['failed_count']; ?></div>
					<div class="sub">worth <?php echo wp_kses_post( wc_price( $s['failed_total'] ) ); ?> (not collected)</div>
					<div class="sub"><?php echo wp_kses_post( self::delta_badge( $s['failed_count'], $p['failed_count'], true ) ); ?></div></div>
				<div class="mpsa-card"><div class="lbl">Success rate</div>
					<div class="val"><?php echo esc_html( $s['success_rate'] ); ?>%</div>
					<div class="sub">of completed STK attempts</div>
					<div class="sub"><?php echo wp_kses_post( self::delta_badge( $s['success_rate'], $p['success_rate'] ) ); ?></div></div>
				<div class="mpsa-card"><div class="lbl">Stalled</div>
					<div class="val"><?php echo (int) $s['stalled_count']; ?></div>
					<div class="sub">pending &gt;30 min &middot; see Transactions</div></div>
				<div class="mpsa-card"><div class="lbl">On hold</div>
					<div class="val"><?php echo (int) $s['onhold_count']; ?></div>
					<div class="sub">worth <?php echo wp_kses_post( wc_price( $s['onhold_total'] ) ); ?> (manual/review)</div></div>
			</div>

			<div class="mpsa-panel">
				<h2 style="margin-top:0;">STK conversion funnel</h2>
				<?php if ( $funnel['pushed'] < 1 ) : ?>
					<p style="color:#646970;">No STK prompts were sent in this period.</p>
				<?php else :
					$fn = max( 1, (int) $funnel['pushed'] );
					$stages = array(
						array( 'Prompts sent', $funnel['pushed'], '#2271b1' ),
						array( 'Prompt answered', $funnel['answered'], '#d97706' ),
						array( 'Paid', $funnel['paid'], '#0f6b3f' ),
					);
					foreach ( $stages as $st ) :
						$pct = round( ( $st[1] / $fn ) * 100 );
						?>
						<div style="display:flex;align-items:center;gap:12px;margin:8px 0;">
							<div style="width:140px;color:#1d2327;font-weight:600;"><?php echo esc_html( $st[0] ); ?></div>
							<div style="flex:1;background:#f0f0f1;border-radius:6px;overflow:hidden;">
								<div style="width:<?php echo (int) max( 2, $pct ); ?>%;background:<?php echo esc_attr( $st[2] ); ?>;color:#fff;padding:6px 10px;font-weight:600;white-space:nowrap;">
									<?php echo (int) $st[1]; ?> (<?php echo (int) $pct; ?>%)
								</div>
							</div>
						</div>
					<?php endforeach; ?>
					<p style="color:#646970;margin-top:12px;">
						<?php echo (int) $funnel['timeout']; ?> prompt(s) timed out with no answer.
						<?php if ( $funnel['recovery_sent'] ) : ?>
							&middot; <?php echo (int) $funnel['recovery_sent']; ?> recovery email(s) sent, <?php echo (int) $funnel['recovered']; ?> order(s) paid after the email.
						<?php endif; ?>
						Orders on the manual Paybill path are not part of this funnel.
					</p>
				<?php endif; ?>
			</div>

			<div class="mpsa-panel">
				<h2 style="margin-top:0;">Revenue &amp; payments by day</h2>
				<canvas id="mpsaByDay" height="90"></canvas>
			</div>

			<div class="mpsa-grid-2">
				<div class="mpsa-panel">
					<h2 style="margin-top:0;">Outcomes</h2>
					<canvas id="mpsaDonut" height="220"></canvas>
				</div>
				<div class="mpsa-panel">
					<h2 style="margin-top:0;">Why payments fail</h2>
					<canvas id="mpsaFailReasons" height="220"></canvas>
					<p style="color:#646970;">Cancellations and timeouts are recoverable — the checkout offers a resend. Watch this chart to spot conversion leaks.</p>
				</div>
			</div>

			<div class="mpsa-panel">
				<h2 style="margin-top:0;">Successful payments by hour of day</h2>
				<canvas id="mpsaByHour" height="70"></canvas>
			</div>

			<p style="color:#9aa0a6;">M-Pesa Gateway for WooCommerce &middot; developed by <a href="https://theewaweru.dev" target="_blank" rel="noopener">Waweru</a></p>
		</div>

		<script>
		document.addEventListener('DOMContentLoaded', function () {
			if (typeof Chart === 'undefined') return;
			new Chart(document.getElementById('mpsaByDay'), {
				data: {
					labels: <?php echo wp_json_encode( $labels ); ?>,
					datasets: [
						{ type: 'line', label: 'Net paid (KES)', data: <?php echo wp_json_encode( $paid_series ); ?>, yAxisID: 'y', tension: .3, borderColor: '#0f6b3f', backgroundColor: 'rgba(15,107,63,.12)', fill: true },
						{ type: 'line', label: 'Previous period (KES)', data: <?php echo wp_json_encode( $prev_paid_series ); ?>, yAxisID: 'y', tension: .3, borderColor: '#9aa0a6', borderDash: [6, 4], pointRadius: 0, fill: false },
						{ type: 'bar', label: 'Paid orders', data: <?php echo wp_json_encode( $count_series ); ?>, yAxisID: 'y1', backgroundColor: 'rgba(34,113,177,.45)' },
						{ type: 'bar', label: 'Failed', data: <?php echo wp_json_encode( $failed_series ); ?>, yAxisID: 'y1', backgroundColor: 'rgba(214,54,56,.5)' }
					]
				},
				options: {
					responsive: true, animation: false,
					interaction: { mode: 'index', intersect: false },
					scales: {
						y:  { position: 'left', title: { display: true, text: 'KES' } },
						y1: { position: 'right', grid: { drawOnChartArea: false }, ticks: { precision: 0 }, title: { display: true, text: 'Orders' } }
					}
				}
			});
			new Chart(document.getElementById('mpsaDonut'), {
				type: 'doughnut',
				data: {
					labels: ['Paid', 'Failed', 'Stalled', 'On hold'],
					datasets: [{ data: [<?php echo (int) $s['paid_count']; ?>, <?php echo (int) $s['failed_count']; ?>, <?php echo (int) $s['stalled_count']; ?>, <?php echo (int) $s['onhold_count']; ?>],
						backgroundColor: ['#0f6b3f', '#d63638', '#d97706', '#2271b1'] }]
				},
				options: { responsive: true, animation: false, plugins: { legend: { position: 'bottom' } } }
			});
			new Chart(document.getElementById('mpsaFailReasons'), {
				type: 'bar',
				data: {
					labels: ['Cancelled by customer', 'Timed out (no PIN)', 'Wrong PIN', 'Insufficient balance', 'Other'],
					datasets: [{ label: 'Failed attempts', data: <?php echo wp_json_encode( array_values( $s['fail_reasons'] ) ); ?>, backgroundColor: ['#d63638', '#d97706', '#8c5cf6', '#2271b1', '#787c82'] }]
				},
				options: { responsive: true, animation: false, indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { ticks: { precision: 0 } } } }
			});
			new Chart(document.getElementById('mpsaByHour'), {
				type: 'bar',
				data: {
					labels: Array.from({length: 24}, (_, h) => h + ':00'),
					datasets: [{ label: 'Successful payments', data: <?php echo wp_json_encode( array_values( $s['by_hour'] ) ); ?>, backgroundColor: 'rgba(15,107,63,.55)' }]
				},
				options: { responsive: true, animation: false, scales: { y: { ticks: { precision: 0 } } } }
			});
		});
		</script>
		<?php
	}

	/* ---------------------------------------------------------------
	 * Transactions (events list)
	 * ------------------------------------------------------------- */
	private static function tx_args_from_request() {
		list( , $from, $to ) = self::resolve_range();
		return array(
			'from'    => $from->format( 'Y-m-d H:i:s' ),
			'to'      => $to->format( 'Y-m-d H:i:s' ),
			'status'  => isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all',
			'mode'    => isset( $_GET['mode'] ) ? sanitize_key( $_GET['mode'] ) : 'all',
			'search'  => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'orderby' => isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'date',
			'order'   => isset( $_GET['order'] ) ? sanitize_key( $_GET['order'] ) : 'desc',
			'page'    => isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1,
			'per_page'=> 25,
		);
	}

	private static function type_label( $type ) {
		$map = array(
			'push_sent'          => array( 'STK push sent', '#2271b1' ),
			'push_resent'        => array( 'STK push resent', '#2271b1' ),
			'paid'               => array( 'Paid', '#0f6b3f' ),
			'c2b_received'       => array( 'Paybill payment received', '#0f6b3f' ),
			'c2b_partial'        => array( 'Partial Paybill payment', '#d97706' ),
			'manual_selected'    => array( 'Manual Paybill chosen', '#787c82' ),
			'cancelled'          => array( 'Cancelled by customer', '#d63638' ),
			'timeout'            => array( 'Timed out (no PIN)', '#d63638' ),
			'wrong_pin'          => array( 'Wrong PIN', '#d63638' ),
			'insufficient'       => array( 'Insufficient balance', '#d63638' ),
			'failed_other'       => array( 'Failed', '#d63638' ),
			'callback_rejected'  => array( 'Webhook rejected', '#8c5cf6' ),
			'verified_unapplied' => array( 'Verified — needs apply', '#d97706' ),
			'recovery_sent'      => array( 'Recovery email sent', '#2271b1' ),
			'recovered'          => array( 'Recovered after email', '#0f6b3f' ),
		);
		return $map[ $type ] ?? array( $type, '#787c82' );
	}

	public static function render_transactions() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		list( $range, $from, $to ) = self::resolve_range();
		$args                      = self::tx_args_from_request();
		list( $rows, $total )      = Mpesa_Daraja_Events::query( $args );

		$base_url    = admin_url( 'admin.php?page=' . self::TX_SLUG );
		$presets     = array( 'week' => 'This week', 'month' => 'This month', 'quarter' => 'This quarter', 'year' => 'This year' );
		$range_label = $from->format( 'j M Y' ) . ' – ' . $to->format( 'j M Y' );
		$pages       = max( 1, (int) ceil( $total / $args['per_page'] ) );
		$nonce       = wp_create_nonce( 'mpesa_daraja_admin' );

		$export_url = wp_nonce_url(
			add_query_arg(
				array_merge( array( 'action' => 'mpesa_daraja_export_events', 'range' => $range, 'from' => $from->format( 'Y-m-d' ), 'to' => $to->format( 'Y-m-d' ) ),
					array( 'status' => $args['status'], 'mode' => $args['mode'], 's' => $args['search'], 'orderby' => $args['orderby'], 'order' => $args['order'] ) ),
				admin_url( 'admin-post.php' )
			),
			'mpesa_daraja_export_events'
		);

		$sort_link = function ( $col ) use ( $args ) {
			$dir = ( $args['orderby'] === $col && 'desc' === $args['order'] ) ? 'asc' : 'desc';
			return esc_url( add_query_arg( array_merge( $_GET, array( 'orderby' => $col, 'order' => $dir ) ) ) );
		};
		?>
		<div class="wrap">
			<?php self::print_styles_and_header( 'M-Pesa Transactions', $range_label ); ?>

			<h1 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">M-Pesa Transactions
				<?php self::sandbox_badge(); ?>
				<span class="mpsa-no-print">
					<a href="<?php echo esc_url( $export_url ); ?>" class="button button-primary">Export CSV (filtered)</a>
					<button type="button" class="button" onclick="window.print()">Export PDF</button>
				</span>
			</h1>

			<p class="mpsa-no-print">
				<?php foreach ( $presets as $key => $label ) : ?>
					<a class="button <?php echo $range === $key ? 'button-primary' : ''; ?>"
					   href="<?php echo esc_url( add_query_arg( array( 'range' => $key ), $base_url ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</p>

			<form method="get" class="mpsa-filters" style="margin:8px 0 16px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::TX_SLUG ); ?>" />
				<input type="hidden" name="range" value="custom" />
				<label>From <input type="date" name="from" value="<?php echo esc_attr( $from->format( 'Y-m-d' ) ); ?>" /></label>
				<label>To <input type="date" name="to" value="<?php echo esc_attr( $to->format( 'Y-m-d' ) ); ?>" /></label>
				<select name="status">
					<?php foreach ( array( 'all' => 'All statuses', 'success' => 'Successful', 'failed' => 'Failed', 'stalled' => 'Stalled / needs action', 'onhold' => 'On hold / manual' ) as $k => $v ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $args['status'], $k ); ?>><?php echo esc_html( $v ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="mode">
					<?php foreach ( array( 'all' => 'All modes', 'stk' => 'STK Push', 'manual' => 'Manual', 'c2b' => 'C2B / Paybill' ) as $k => $v ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $args['mode'], $k ); ?>><?php echo esc_html( $v ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="search" name="s" placeholder="Search name, phone, receipt, order #" value="<?php echo esc_attr( $args['search'] ); ?>" style="min-width:240px;" />
				<button class="button button-primary">Filter</button>
				<a class="button" href="<?php echo esc_url( $base_url ); ?>">Reset</a>
				<span style="color:#666;"><?php echo (int) $total; ?> events</span>
			</form>

			<table class="widefat striped">
				<thead><tr>
					<th><a href="<?php echo $sort_link( 'date' ); ?>">Date/Time</a></th>
					<th>Event</th>
					<th>Order</th>
					<th>Customer</th>
					<th>Phone</th>
					<th>Receipt</th>
					<th style="text-align:right;"><a href="<?php echo $sort_link( 'amount' ); ?>">Amount</a></th>
					<th class="mpsa-no-print">Actions</th>
				</tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="8">No M-Pesa events match these filters. (Events are recorded from v0.5 onward.)</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) :
					$order   = $row->order_id ? wc_get_order( $row->order_id ) : false;
					$label   = self::type_label( $row->event_type );
					$unpaid  = $order && ! $order->is_paid() && ! in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true );
					$can_act = $unpaid && in_array( $row->event_type, array( 'push_sent', 'push_resent', 'verified_unapplied', 'timeout', 'failed_other' ), true );
					?>
					<tr data-order="<?php echo (int) $row->order_id; ?>">
						<td><?php echo esc_html( mysql2date( 'j M Y H:i', $row->event_time ) ); ?></td>
						<td><span style="color:<?php echo esc_attr( $label[1] ); ?>;font-weight:600;"><?php echo esc_html( $label[0] ); ?></span>
							<?php if ( $row->detail ) : ?><br/><small style="color:#646970;"><?php echo esc_html( wp_trim_words( $row->detail, 12 ) ); ?></small><?php endif; ?></td>
						<td><?php echo $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '—'; ?></td>
						<td><?php echo $order ? esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ) : '—'; ?></td>
						<td><?php echo esc_html( $row->phone ?: '—' ); ?></td>
						<td><?php echo esc_html( $row->receipt ?: '—' ); ?></td>
						<td style="text-align:right;"><?php echo $row->amount > 0 ? wp_kses_post( wc_price( $row->amount ) ) : '—'; ?></td>
						<td class="mpsa-no-print">
							<?php if ( $can_act ) : ?>
								<button type="button" class="button button-small mpsa-recheck" data-order="<?php echo (int) $row->order_id; ?>">Re-check status</button>
								<button type="button" class="button button-small button-primary mpsa-apply" data-order="<?php echo (int) $row->order_id; ?>"
									style="<?php echo 'verified_unapplied' === $row->event_type ? '' : 'display:none;'; ?>">Apply — mark as paid</button>
								<span class="mpsa-result" style="display:block;color:#646970;font-size:12px;margin-top:4px;"></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
			<p class="mpsa-no-print" style="margin-top:12px;">
				<?php for ( $i = 1; $i <= $pages; $i++ ) : ?>
					<a class="button <?php echo $i === $args['page'] ? 'button-primary' : ''; ?>"
					   href="<?php echo esc_url( add_query_arg( array_merge( $_GET, array( 'paged' => $i ) ) ) ); ?>"><?php echo (int) $i; ?></a>
				<?php endfor; ?>
			</p>
			<?php endif; ?>

			<p style="color:#9aa0a6;">Payments are never auto-completed by background checks — "Apply" is always a human decision. &middot; Developed by <a href="https://theewaweru.dev" target="_blank" rel="noopener">Waweru</a></p>
		</div>

		<script>
		document.addEventListener('DOMContentLoaded', function () {
			var ajax = '<?php echo esc_url_raw( admin_url( 'admin-ajax.php' ) ); ?>';
			var nonce = '<?php echo esc_js( $nonce ); ?>';

			function post(action, orderId) {
				var body = new URLSearchParams({ action: action, order_id: orderId, nonce: nonce });
				return fetch(ajax, { method: 'POST', body: body }).then(function(r){ return r.json(); });
			}

			document.querySelectorAll('.mpsa-recheck').forEach(function (btn) {
				btn.addEventListener('click', function () {
					var row = btn.closest('tr'), out = row.querySelector('.mpsa-result'), apply = row.querySelector('.mpsa-apply');
					btn.disabled = true; out.textContent = 'Checking with Daraja\u2026';
					post('mpesa_daraja_admin_recheck', btn.dataset.order).then(function (d) {
						btn.disabled = false;
						out.textContent = d.message || '';
						if (d.state === 'verified' && apply) apply.style.display = 'inline-block';
						if (d.state === 'paid' && apply) apply.style.display = 'none';
					}).catch(function(){ btn.disabled = false; out.textContent = 'Request failed \u2014 try again.'; });
				});
			});

			document.querySelectorAll('.mpsa-apply').forEach(function (btn) {
				btn.addEventListener('click', function () {
					if (!window.confirm('Mark order #' + btn.dataset.order + ' as PAID? This fulfils the order.')) return;
					var out = btn.closest('tr').querySelector('.mpsa-result');
					btn.disabled = true;
					post('mpesa_daraja_admin_apply_paid', btn.dataset.order).then(function (d) {
						out.textContent = d.message || '';
						if (d.ok) { btn.textContent = 'Paid \u2713'; } else { btn.disabled = false; }
					}).catch(function(){ btn.disabled = false; out.textContent = 'Request failed \u2014 try again.'; });
				});
			});
		});
		</script>
		<?php
	}

	/* ---------------------------------------------------------------
	 * CSV exports
	 * ------------------------------------------------------------- */
	public static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'mpesa_daraja_export' ) ) {
			wp_die( 'Not allowed.' );
		}

		list( $range, $from, $to ) = self::resolve_range();
		$orders = self::get_orders( $from, $to );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . sprintf( 'mpesa-report-%s-%s_to_%s.csv', $range, $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) ) );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Order', 'Date', 'Status', 'Mode', 'Customer', 'Phone', 'M-Pesa Receipt', 'Amount (KES)', 'Order Total (KES)' ) );

		$sum_paid = 0;
		foreach ( $orders as $o ) {
			$is_paid = in_array( $o->get_status(), array( 'processing', 'completed' ), true );
			if ( $is_paid ) {
				$sum_paid += (float) $o->get_total();
			}
			fputcsv(
				$out,
				array(
					'#' . $o->get_order_number(),
					$o->get_date_created() ? $o->get_date_created()->date_i18n( 'Y-m-d H:i' ) : '',
					wc_get_order_status_name( $o->get_status() ),
					'manual' === $o->get_meta( '_mpesa_daraja_mode' ) ? 'Paybill (manual)' : 'STK Push',
					trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
					$o->get_meta( '_mpesa_daraja_phone' ) ?: $o->get_billing_phone(),
					$o->get_transaction_id(),
					$is_paid ? $o->get_total() : '0',
					$o->get_total(),
				)
			);
		}

		fputcsv( $out, array() );
		fputcsv( $out, array( 'TOTAL COLLECTED', '', '', '', '', '', '', $sum_paid, '' ) );
		fclose( $out );
		exit;
	}

	public static function export_events_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'mpesa_daraja_export_events' ) ) {
			wp_die( 'Not allowed.' );
		}

		$args             = self::tx_args_from_request();
		$args['per_page'] = 5000;
		$args['page']     = 1;
		list( $rows, )    = Mpesa_Daraja_Events::query( $args );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=mpesa-transactions-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Date/Time', 'Event', 'Order', 'Customer', 'Phone', 'Receipt', 'Code', 'Amount (KES)', 'Detail' ) );
		foreach ( $rows as $row ) {
			$order = $row->order_id ? wc_get_order( $row->order_id ) : false;
			$label = self::type_label( $row->event_type );
			fputcsv(
				$out,
				array(
					$row->event_time,
					$label[0],
					$order ? '#' . $order->get_order_number() : '',
					$order ? trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) : '',
					$row->phone,
					$row->receipt,
					$row->code,
					$row->amount,
					$row->detail,
				)
			);
		}
		fclose( $out );
		exit;
	}
}

Mpesa_Daraja_Analytics::init();
