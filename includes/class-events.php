<?php
/**
 * M-Pesa event log: every push, resend, failure, payment and webhook event.
 * Developed by Waweru — https://theewaweru.dev
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mpesa_Daraja_Events {

	const TERMINAL_TYPES = array( 'paid', 'c2b_received', 'cancelled', 'timeout', 'wrong_pin', 'insufficient', 'failed_other' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mpesa_daraja_events';
	}

	/* ---------------------------------------------------------------
	 * Schema / migrations
	 * ------------------------------------------------------------- */
	public static function maybe_install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();

		dbDelta(
			"CREATE TABLE {$table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				event_time DATETIME NOT NULL,
				event_type VARCHAR(32) NOT NULL,
				order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				amount DECIMAL(12,2) NOT NULL DEFAULT 0,
				phone VARCHAR(20) NOT NULL DEFAULT '',
				receipt VARCHAR(32) NOT NULL DEFAULT '',
				code VARCHAR(16) NOT NULL DEFAULT '',
				detail TEXT NULL,
				PRIMARY KEY  (id),
				KEY event_time (event_time),
				KEY order_id (order_id),
				KEY event_type (event_type),
				KEY receipt (receipt)
			) {$charset};"
		);
	}

	/* ---------------------------------------------------------------
	 * Writing
	 * ------------------------------------------------------------- */
	public static function log( $type, $order_id = 0, $amount = 0, $phone = '', $receipt = '', $code = '', $detail = '' ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'event_time' => current_time( 'mysql' ),
				'event_type' => substr( (string) $type, 0, 32 ),
				'order_id'   => (int) $order_id,
				'amount'     => (float) $amount,
				'phone'      => substr( (string) $phone, 0, 20 ),
				'receipt'    => substr( (string) $receipt, 0, 32 ),
				'code'       => substr( (string) $code, 0, 16 ),
				'detail'     => $detail ? wp_strip_all_tags( (string) $detail ) : null,
			),
			array( '%s', '%s', '%d', '%f', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Replay protection: has this M-Pesa receipt already paid a different order?
	 */
	public static function receipt_used( $receipt, $current_order_id ) {
		global $wpdb;
		if ( '' === (string) $receipt ) {
			return false;
		}
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT order_id FROM ' . self::table() .
				" WHERE receipt = %s AND event_type IN ('paid','c2b_received') AND order_id <> %d LIMIT 1",
				$receipt,
				(int) $current_order_id
			)
		);
		return ! empty( $found );
	}

	/* ---------------------------------------------------------------
	 * Reading (Transactions screen)
	 * ------------------------------------------------------------- */

	/**
	 * Filtered event query.
	 *
	 * $args: from, to (Y-m-d H:i:s), status (all|success|failed|stalled|onhold),
	 *        mode (all|stk|manual|c2b), search, orderby (date|amount), order (asc|desc),
	 *        per_page, page.
	 * Returns array( rows, total ).
	 */
	public static function query( array $args ) {
		global $wpdb;
		$table = self::table();
		$where = array( '1=1' );
		$prep  = array();

		if ( ! empty( $args['from'] ) ) {
			$where[] = 'event_time >= %s';
			$prep[]  = $args['from'];
		}
		if ( ! empty( $args['to'] ) ) {
			$where[] = 'event_time <= %s';
			$prep[]  = $args['to'];
		}

		$status = $args['status'] ?? 'all';
		if ( 'success' === $status ) {
			$where[] = "event_type IN ('paid','c2b_received')";
		} elseif ( 'failed' === $status ) {
			$where[] = "event_type IN ('cancelled','timeout','wrong_pin','insufficient','failed_other','callback_rejected')";
		} elseif ( 'onhold' === $status ) {
			$where[] = "event_type IN ('manual_selected','c2b_partial','verified_unapplied')";
		} elseif ( 'stalled' === $status ) {
			// Latest event per order is a push older than 30 minutes, or a
			// verified-but-unapplied payment awaiting an admin decision.
			$terminal = "'" . implode( "','", self::TERMINAL_TYPES ) . "'";
			$where[]  = "( ( event_type IN ('push_sent','push_resent')
					AND event_time < DATE_SUB(NOW(), INTERVAL 30 MINUTE)
					AND NOT EXISTS ( SELECT 1 FROM {$table} t2 WHERE t2.order_id = {$table}.order_id AND t2.id > {$table}.id AND t2.event_type IN ({$terminal}) ) )
				OR event_type = 'verified_unapplied' )";
		}

		$mode = $args['mode'] ?? 'all';
		if ( 'stk' === $mode ) {
			$where[] = "event_type IN ('push_sent','push_resent','paid','cancelled','timeout','wrong_pin','insufficient','failed_other','verified_unapplied')";
		} elseif ( 'manual' === $mode ) {
			$where[] = "event_type = 'manual_selected'";
		} elseif ( 'c2b' === $mode ) {
			$where[] = "event_type IN ('c2b_received','c2b_partial')";
		}

		if ( ! empty( $args['search'] ) ) {
			$s = trim( $args['search'] );
			if ( ctype_digit( $s ) ) {
				$where[] = '( order_id = %d OR phone LIKE %s OR receipt LIKE %s )';
				$prep[]  = (int) $s;
				$prep[]  = '%' . $wpdb->esc_like( $s ) . '%';
				$prep[]  = '%' . $wpdb->esc_like( $s ) . '%';
			} else {
				// Try matching customer names via WooCommerce order search.
				$ids = function_exists( 'wc_get_orders' ) ? wc_get_orders(
					array( 'limit' => 100, 's' => $s, 'return' => 'ids', 'payment_method' => 'mpesa_daraja' )
				) : array();
				if ( $ids ) {
					$where[] = '( receipt LIKE %s OR detail LIKE %s OR order_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ') )';
				} else {
					$where[] = '( receipt LIKE %s OR detail LIKE %s )';
				}
				$prep[] = '%' . $wpdb->esc_like( $s ) . '%';
				$prep[] = '%' . $wpdb->esc_like( $s ) . '%';
			}
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $prep ? $wpdb->prepare( $count_sql, $prep ) : $count_sql );

		$orderby = ( 'amount' === ( $args['orderby'] ?? '' ) ) ? 'amount' : 'event_time';
		$order   = ( 'asc' === strtolower( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';

		$per_page = max( 1, (int) ( $args['per_page'] ?? 25 ) );
		$offset   = max( 0, ( (int) ( $args['page'] ?? 1 ) - 1 ) ) * $per_page;

		$sql  = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order}, id {$order} LIMIT {$per_page} OFFSET {$offset}";
		$rows = $wpdb->get_results( $prep ? $wpdb->prepare( $sql, $prep ) : $sql );

		return array( $rows ?: array(), $total );
	}

	/* ---------------------------------------------------------------
	 * Conversion funnel: per-order STK outcomes for a period
	 * ------------------------------------------------------------- */
	public static function funnel( $from, $to ) {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, GROUP_CONCAT(DISTINCT event_type) AS types
				 FROM {$table}
				 WHERE order_id > 0 AND event_time >= %s AND event_time <= %s
				 GROUP BY order_id",
				$from,
				$to
			)
		);

		$f = array( 'pushed' => 0, 'answered' => 0, 'paid' => 0, 'timeout' => 0, 'recovery_sent' => 0, 'recovered' => 0 );

		foreach ( (array) $rows as $r ) {
			$t   = explode( ',', (string) $r->types );
			$has = function ( $type ) use ( $t ) {
				return in_array( $type, $t, true );
			};

			if ( $has( 'recovery_sent' ) ) {
				$f['recovery_sent']++;
			}
			if ( $has( 'recovered' ) ) {
				$f['recovered']++;
			}

			if ( ! $has( 'push_sent' ) && ! $has( 'push_resent' ) ) {
				continue; // Manual/C2B orders are outside the STK funnel.
			}
			$f['pushed']++;

			$paid     = $has( 'paid' );
			$answered = $paid || $has( 'cancelled' ) || $has( 'wrong_pin' ) || $has( 'insufficient' );

			if ( $answered ) {
				$f['answered']++;
			} elseif ( $has( 'timeout' ) ) {
				$f['timeout']++;
			}
			if ( $paid ) {
				$f['paid']++;
			}
		}

		return $f;
	}

	/* ---------------------------------------------------------------
	 * Retention: gentle batched pruning
	 * ------------------------------------------------------------- */
	public static function prune( $months = 12, $batch = 500, $max_batches = 10 ) {
		global $wpdb;
		$months = max( 1, (int) $months );
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months" ) );
		$table  = self::table();

		for ( $i = 0; $i < $max_batches; $i++ ) {
			$deleted = $wpdb->query(
				$wpdb->prepare( "DELETE FROM {$table} WHERE event_time < %s LIMIT %d", $cutoff, $batch )
			);
			if ( $deleted < $batch ) {
				break; // Done — nothing (or little) left to prune.
			}
			usleep( 250000 ); // 0.25s breather between batches; keep the hot server calm.
		}
	}
}
