<?php
/**
 * Reconciliation reports: paid orders matched to M-Pesa receipts with daily
 * subtotals, plus a discrepancies section. Built for handing to an accountant.
 *
 * Developed by Waweru | https://theewaweru.dev
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mpesa_Daraja_Reports {

	const SLUG = 'mpesa-daraja-reports';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 62 );
		add_action( 'admin_post_mpesa_daraja_export_recon', array( __CLASS__, 'export_csv' ) );
	}

	public static function menu() {
		add_submenu_page(
			Mpesa_Daraja_Analytics::PAGE_SLUG,
			'M-Pesa Reconciliation',
			'Reports',
			'manage_woocommerce',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/* ---------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------- */

	/**
	 * Returns array( paid_rows_by_day, issues, totals ).
	 * paid_rows_by_day: day => rows( time, order, customer, phone, receipt, amount )
	 */
	public static function collect( DateTimeImmutable $from, DateTimeImmutable $to ) {
		$orders = Mpesa_Daraja_Analytics::get_orders( $from, $to );

		$by_day = array();
		$issues = array();
		$totals = array( 'amount' => 0.0, 'count' => 0, 'issues' => 0 );

		foreach ( $orders as $o ) {
			$status = $o->get_status();
			$day    = $o->get_date_created() ? $o->get_date_created()->date_i18n( 'Y-m-d' ) : '';

			if ( in_array( $status, array( 'processing', 'completed' ), true ) ) {
				$by_day[ $day ][] = array(
					'time'      => $o->get_date_created() ? $o->get_date_created()->date_i18n( 'H:i' ) : '',
					'order'     => $o,
					'number'    => $o->get_order_number(),
					'customer'  => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
					'phone'     => $o->get_meta( '_mpesa_daraja_phone' ) ?: $o->get_billing_phone(),
					'receipt'   => $o->get_transaction_id(),
					'amount'    => (float) $o->get_total(),
					'recovered' => (bool) $o->get_meta( '_mpesa_daraja_recovered' ),
				);
				$totals['amount'] += (float) $o->get_total();
				$totals['count']++;
			} elseif ( in_array( $status, array( 'on-hold', 'refunded' ), true ) ) {
				if ( 'refunded' === $status ) {
					$reason = 'Refunded';
				} elseif ( $o->get_meta( '_mpesa_daraja_verified_unapplied' ) ) {
					$reason = 'Daraja verified, awaiting "Apply" decision';
				} elseif ( 'manual' === $o->get_meta( '_mpesa_daraja_mode' ) ) {
					$reason = 'Manual Paybill, payment not yet received';
				} else {
					$reason = 'On hold (possible amount mismatch or receipt reuse), review order notes';
				}
				$issues[] = array(
					'date'   => $o->get_date_created() ? $o->get_date_created()->date_i18n( 'Y-m-d H:i' ) : '',
					'number' => $o->get_order_number(),
					'order'  => $o,
					'amount' => (float) $o->get_total(),
					'reason' => $reason,
				);
				$totals['issues']++;
			}
		}

		ksort( $by_day );
		return array( $by_day, $issues, $totals );
	}

	/* ---------------------------------------------------------------
	 * Screen
	 * ------------------------------------------------------------- */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		list( $range, $from, $to )        = Mpesa_Daraja_Analytics::resolve_range();
		list( $by_day, $issues, $totals ) = self::collect( $from, $to );

		$base_url    = admin_url( 'admin.php?page=' . self::SLUG );
		$presets     = array( 'week' => 'This week', 'month' => 'This month', 'quarter' => 'This quarter', 'year' => 'This year' );
		$range_label = $from->format( 'j M Y' ) . ' – ' . $to->format( 'j M Y' );

		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=mpesa_daraja_export_recon&range=' . $range . '&from=' . $from->format( 'Y-m-d' ) . '&to=' . $to->format( 'Y-m-d' ) ),
			'mpesa_daraja_export_recon'
		);
		?>
		<div class="wrap">
			<style>
				.mpsa-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:12px 0 20px;}
				.mpsa-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px 16px;}
				.mpsa-card .lbl{color:#646970;font-size:12px;text-transform:uppercase;letter-spacing:.04em;}
				.mpsa-card .val{font-size:22px;font-weight:600;margin-top:4px;}
				.mpsa-day-row td{background:#f0f6f2 !important;font-weight:600;}
				@media print {
					#adminmenumain,#adminmenuback,#adminmenuwrap,#wpadminbar,#wpfooter,.notice,#screen-meta,#screen-meta-links,.mpsa-no-print,form.mpsa-filters{display:none !important;}
					#wpcontent,#wpbody-content{margin:0 !important;padding:0 !important;}
					html.wp-toolbar{padding-top:0 !important;}
				}
			</style>

			<h1 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">M-Pesa Reconciliation
				<span class="mpsa-no-print">
					<a href="<?php echo esc_url( $export_url ); ?>" class="button button-primary">Export CSV</a>
					<button type="button" class="button" onclick="window.print()">Export PDF</button>
				</span>
			</h1>
			<p style="color:#646970;">Every shilling collected via M-Pesa in the period, matched to its receipt. Hand the CSV straight to your accountant.</p>

			<p class="mpsa-no-print">
				<?php foreach ( $presets as $key => $label ) : ?>
					<a class="button <?php echo $range === $key ? 'button-primary' : ''; ?>"
					   href="<?php echo esc_url( add_query_arg( 'range', $key, $base_url ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</p>

			<form method="get" class="mpsa-filters" style="margin:8px 0 16px;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<input type="hidden" name="range" value="custom" />
				<label>From <input type="date" name="from" value="<?php echo esc_attr( $from->format( 'Y-m-d' ) ); ?>" /></label>
				<label>To <input type="date" name="to" value="<?php echo esc_attr( $to->format( 'Y-m-d' ) ); ?>" /></label>
				<button class="button">Apply</button>
				<span style="color:#666;margin-left:8px;">Showing <?php echo esc_html( $range_label ); ?></span>
			</form>

			<div class="mpsa-cards">
				<div class="mpsa-card"><div class="lbl">Total collected</div>
					<div class="val"><?php echo wp_kses_post( wc_price( $totals['amount'] ) ); ?></div></div>
				<div class="mpsa-card"><div class="lbl">Payments</div>
					<div class="val"><?php echo (int) $totals['count']; ?></div></div>
				<div class="mpsa-card"><div class="lbl">Needs attention</div>
					<div class="val"><?php echo (int) $totals['issues']; ?></div></div>
			</div>

			<h2>Collected payments</h2>
			<table class="widefat striped">
				<thead><tr>
					<th>Time</th><th>Order</th><th>Customer</th><th>Phone</th><th>M-Pesa receipt</th><th style="text-align:right;">Amount</th>
				</tr></thead>
				<tbody>
				<?php if ( ! $by_day ) : ?>
					<tr><td colspan="6">No paid M-Pesa orders in this period.</td></tr>
				<?php endif; ?>
				<?php foreach ( $by_day as $day => $rows ) :
					$day_total = array_sum( wp_list_pluck( $rows, 'amount' ) );
					?>
					<tr class="mpsa-day-row">
						<td colspan="5"><?php echo esc_html( mysql2date( 'l, j M Y', $day . ' 00:00:00' ) ); ?> · <?php echo count( $rows ); ?> payment(s)</td>
						<td style="text-align:right;"><?php echo wp_kses_post( wc_price( $day_total ) ); ?></td>
					</tr>
					<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['time'] ); ?></td>
						<td><a href="<?php echo esc_url( $r['order']->get_edit_order_url() ); ?>">#<?php echo esc_html( $r['number'] ); ?></a>
							<?php echo $r['recovered'] ? ' <span style="background:#0f6b3f;color:#fff;border-radius:4px;padding:1px 6px;font-size:11px;">recovered</span>' : ''; ?></td>
						<td><?php echo esc_html( $r['customer'] ); ?></td>
						<td><?php echo esc_html( $r['phone'] ); ?></td>
						<td><?php echo esc_html( $r['receipt'] ?: 'n/a' ); ?></td>
						<td style="text-align:right;"><?php echo wp_kses_post( wc_price( $r['amount'] ) ); ?></td>
					</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
				</tbody>
				<tfoot><tr>
					<th colspan="5" style="text-align:right;">GRAND TOTAL</th>
					<th style="text-align:right;"><?php echo wp_kses_post( wc_price( $totals['amount'] ) ); ?></th>
				</tr></tfoot>
			</table>

			<h2 style="margin-top:28px;">Needs attention</h2>
			<table class="widefat striped" style="max-width:1000px;">
				<thead><tr><th>Date</th><th>Order</th><th style="text-align:right;">Amount</th><th>Why it is not in the totals</th></tr></thead>
				<tbody>
				<?php if ( ! $issues ) : ?>
					<tr><td colspan="4">Nothing pending. Every order in this period is either collected or closed.</td></tr>
				<?php endif; ?>
				<?php foreach ( $issues as $i ) : ?>
					<tr>
						<td><?php echo esc_html( $i['date'] ); ?></td>
						<td><a href="<?php echo esc_url( $i['order']->get_edit_order_url() ); ?>">#<?php echo esc_html( $i['number'] ); ?></a></td>
						<td style="text-align:right;"><?php echo wp_kses_post( wc_price( $i['amount'] ) ); ?></td>
						<td><?php echo esc_html( $i['reason'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<p style="color:#9aa0a6;margin-top:16px;">Figures come from WooCommerce order records; receipts are Daraja confirmation numbers. &middot; Developed by <a href="https://theewaweru.dev" target="_blank" rel="noopener">Waweru</a></p>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------
	 * CSV export
	 * ------------------------------------------------------------- */
	public static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( 'mpesa_daraja_export_recon' ) ) {
			wp_die( 'Not allowed.' );
		}

		list( $range, $from, $to )        = Mpesa_Daraja_Analytics::resolve_range();
		list( $by_day, $issues, $totals ) = self::collect( $from, $to );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . sprintf( 'mpesa-reconciliation-%s_to_%s.csv', $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) ) );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( get_bloginfo( 'name' ) . ' - M-Pesa Reconciliation', $from->format( 'Y-m-d' ) . ' to ' . $to->format( 'Y-m-d' ), 'Generated ' . wp_date( 'Y-m-d H:i' ) ) );
		fputcsv( $out, array() );
		fputcsv( $out, array( 'Date', 'Time', 'Order', 'Customer', 'Phone', 'M-Pesa Receipt', 'Amount (KES)', 'Recovered' ) );

		foreach ( $by_day as $day => $rows ) {
			foreach ( $rows as $r ) {
				fputcsv(
					$out,
					array( $day, $r['time'], '#' . $r['number'], $r['customer'], $r['phone'], $r['receipt'], $r['amount'], $r['recovered'] ? 'yes' : '' )
				);
			}
			fputcsv( $out, array( $day, '', 'DAY SUBTOTAL', '', '', '', array_sum( wp_list_pluck( $rows, 'amount' ) ), '' ) );
		}

		fputcsv( $out, array() );
		fputcsv( $out, array( '', '', 'GRAND TOTAL', '', '', '', $totals['amount'], '' ) );

		if ( $issues ) {
			fputcsv( $out, array() );
			fputcsv( $out, array( 'NEEDS ATTENTION (not included in totals)' ) );
			fputcsv( $out, array( 'Date', 'Order', 'Amount (KES)', 'Reason' ) );
			foreach ( $issues as $i ) {
				fputcsv( $out, array( $i['date'], '#' . $i['number'], $i['amount'], $i['reason'] ) );
			}
		}

		fclose( $out );
		exit;
	}
}

Mpesa_Daraja_Reports::init();
