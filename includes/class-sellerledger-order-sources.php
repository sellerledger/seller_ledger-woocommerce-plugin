<?php
/**
 * Which orders the store sends to Seller Ledger, decided by where each order came from.
 *
 * WooCommerce records two things on every order that say where it came from: what created it
 * (`created_via`) and how it was paid (the payment method). The seller unchecks values in either
 * list, and an order is sent only when neither of its values is unchecked. Everything is sent
 * until the seller unchecks something, so the stored option holds the unchecked values.
 *
 * @package SellerLedger_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class SellerLedger_Order_Sources {

	const OPTION = 'sellerledger_order_sources';

	/**
	 * The order statuses the history import reads, so the counts match what it would send.
	 */
	const STATUSES = array( 'processing', 'on-hold', 'completed', 'refunded' );

	const LISTS = array( 'created_via', 'payment_method' );

	/**
	 * Payment method id prefixes that name another sales channel, matched in order. Amazon Pay is
	 * a checkout gateway on the store itself, so it is matched first and names no channel.
	 */
	const OTHER_CHANNELS = array(
		'amazon_pay' => '',
		'shopify'    => 'Shopify',
		'shop_pay'   => 'Shopify',
		'amazon'     => 'Amazon',
		'ebay'       => 'eBay',
		'etsy'       => 'Etsy',
		'walmart'    => 'Walmart',
		'tiktok'     => 'TikTok Shop',
		'whatnot'    => 'Whatnot',
	);

	/**
	 * The values the seller has unchecked.
	 *
	 * @return array Lists keyed created_via and payment_method.
	 */
	public static function excluded() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$excluded = array();
		foreach ( self::LISTS as $field ) {
			$excluded[ $field ] = array_values( array_map( 'strval', (array) ( $saved[ $field ] ?? array() ) ) );
		}

		return $excluded;
	}

	/**
	 * Store the values the seller has unchecked.
	 *
	 * @param array $excluded Lists keyed created_via and payment_method.
	 */
	public static function save_excluded( $excluded ) {
		update_option( self::OPTION, self::normalize( $excluded ), false );
	}

	public static function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * Whether this store's orders are sent to Seller Ledger.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function sends( $order ) {
		return self::allows( $order->get_created_via(), $order->get_payment_method(), self::excluded() );
	}

	/**
	 * Whether an order with these values is sent under a set of unchecked values.
	 *
	 * @param string $created_via    The order's created_via.
	 * @param string $payment_method The order's payment method id.
	 * @param array  $excluded       Lists keyed created_via and payment_method.
	 * @return bool
	 */
	public static function allows( $created_via, $payment_method, $excluded ) {
		if ( self::always_sent( $payment_method ) ) {
			return true;
		}

		return ! in_array( (string) $created_via, $excluded['created_via'], true )
			&& ! in_array( (string) $payment_method, $excluded['payment_method'], true );
	}

	/**
	 * WooPayments payouts are reconciled against every payment in them, and a WooPayments payment
	 * can only come from this store's checkout, so those orders are always sent.
	 *
	 * @param string $payment_method Payment method id.
	 * @return bool
	 */
	public static function always_sent( $payment_method ) {
		return 'woopayments' === SellerLedger_Payments::processor_for( (string) $payment_method );
	}

	/**
	 * The unchecked values after a save of the Order sources screen. Values the screen did not
	 * show (no orders in the sync window) keep whatever they were.
	 *
	 * @param array $old      Unchecked values before the save.
	 * @param array $shown    Values the screen showed, per list.
	 * @param array $selected Values left checked, per list.
	 * @return array
	 */
	public static function next_excluded( $old, $shown, $selected ) {
		$next = array();

		foreach ( self::LISTS as $field ) {
			$shown_values    = array_map( 'strval', (array) ( $shown[ $field ] ?? array() ) );
			$selected_values = array_map( 'strval', (array) ( $selected[ $field ] ?? array() ) );
			$kept            = array_diff( (array) ( $old[ $field ] ?? array() ), $shown_values );
			$unchecked       = array_diff( $shown_values, $selected_values );

			if ( 'payment_method' === $field ) {
				$unchecked = array_filter(
					$unchecked,
					function ( $value ) {
						return ! self::always_sent( $value );
					}
				);
			}

			$next[ $field ] = array_merge( $kept, $unchecked );
		}

		return self::normalize( $next );
	}

	/**
	 * How many orders a change of unchecked values removes from Seller Ledger and sends to it,
	 * from the per-pair counts of pairs().
	 *
	 * @param array $pairs Rows with created_via, payment_method, orders, in_ledger.
	 * @param array $old   Unchecked values before.
	 * @param array $next  Unchecked values after.
	 * @return array remove and send counts.
	 */
	public static function changes( $pairs, $old, $next ) {
		$changes = array(
			'remove' => 0,
			'send'   => 0,
		);

		foreach ( $pairs as $pair ) {
			$was  = self::allows( $pair['created_via'], $pair['payment_method'], $old );
			$will = self::allows( $pair['created_via'], $pair['payment_method'], $next );

			if ( ! $will ) {
				$changes['remove'] += (int) $pair['in_ledger'];
			} elseif ( ! $was ) {
				$changes['send'] += (int) $pair['orders'] - (int) $pair['in_ledger'];
			}
		}

		return $changes;
	}

	/**
	 * One row per value of a list, summed from the per-pair counts.
	 *
	 * @param array  $pairs Rows from pairs().
	 * @param string $field  created_via or payment_method.
	 * @return array Rows keyed by value, with title, orders, in_ledger, first_date, last_date.
	 */
	public static function rows( $pairs, $field ) {
		$rows = array();

		foreach ( $pairs as $pair ) {
			$value = (string) $pair[ $field ];

			if ( ! isset( $rows[ $value ] ) ) {
				$rows[ $value ] = array(
					'value'      => $value,
					'title'      => '',
					'orders'     => 0,
					'in_ledger'  => 0,
					'first_date' => $pair['first_date'],
					'last_date'  => $pair['last_date'],
				);
			}

			$row               = &$rows[ $value ];
			$row['orders']    += (int) $pair['orders'];
			$row['in_ledger'] += (int) $pair['in_ledger'];
			$row['first_date'] = min( $row['first_date'], $pair['first_date'] );
			$row['last_date']  = max( $row['last_date'], $pair['last_date'] );

			if ( '' === $row['title'] && ! empty( $pair['payment_method_title'] ) ) {
				$row['title'] = (string) $pair['payment_method_title'];
			}
			unset( $row );
		}

		uasort(
			$rows,
			function ( $a, $b ) {
				if ( $a['orders'] !== $b['orders'] ) {
					return $b['orders'] <=> $a['orders'];
				}
				return strcmp( $a['value'], $b['value'] );
			}
		);

		return $rows;
	}

	/**
	 * How the screen names a created_via value.
	 *
	 * @param string $value created_via.
	 * @return string
	 */
	public static function created_via_label( $value ) {
		switch ( (string) $value ) {
			case 'checkout':
				return __( 'Store checkout', 'seller-ledger' );
			case 'store-api':
				return __( 'Store checkout (block checkout)', 'seller-ledger' );
			case 'admin':
				return __( 'Added in WooCommerce', 'seller-ledger' );
			case 'rest-api':
				return __( 'Added through the WooCommerce REST API', 'seller-ledger' );
			case '':
				return __( 'Not recorded', 'seller-ledger' );
			default:
				/* translators: %s: the created_via value a plugin or tool set on the order */
				return sprintf( __( 'Created by: %s', 'seller-ledger' ), $value );
		}
	}

	/**
	 * How the screen names a payment method.
	 *
	 * @param string $value Payment method id.
	 * @param string $title Payment method title.
	 * @return string
	 */
	public static function payment_method_label( $value, $title ) {
		if ( '' === (string) $value ) {
			return __( 'No payment method', 'seller-ledger' );
		}

		if ( '' === (string) $title || $title === $value ) {
			return (string) $value;
		}

		return sprintf( '%s (%s)', $title, $value );
	}

	/**
	 * The sales channel a payment method id names, for the "may already be imported" line.
	 *
	 * @param string $payment_method Payment method id.
	 * @return string Channel name, or '' when it names none.
	 */
	public static function other_channel( $payment_method ) {
		$id = strtolower( (string) $payment_method );

		foreach ( self::OTHER_CHANNELS as $prefix => $channel ) {
			if ( 0 === strpos( $id, $prefix ) ) {
				return $channel;
			}
		}

		return '';
	}

	/**
	 * Why an order is not sent, for its order note and status box.
	 *
	 * @param WC_Order $order    The order.
	 * @param array    $excluded Unchecked values.
	 * @return string
	 */
	public static function reason( $order, $excluded ) {
		$payment_method = (string) $order->get_payment_method();

		if ( in_array( $payment_method, $excluded['payment_method'], true ) ) {
			/* translators: %s: payment method */
			return sprintf( __( 'orders paid with %s are not sent', 'seller-ledger' ), self::payment_method_label( $payment_method, $order->get_payment_method_title() ) );
		}

		/* translators: %s: where the order was created, e.g. Store checkout */
		return sprintf( __( 'orders from "%s" are not sent', 'seller-ledger' ), self::created_via_label( $order->get_created_via() ) );
	}

	/**
	 * Order counts in the sync window, one row per created_via and payment method pair, with how
	 * many of each are in Seller Ledger now. One grouped query, against HPOS or posts storage.
	 *
	 * @param string $start_date Sync window start (Y-m-d).
	 * @return array
	 */
	public static function pairs( $start_date ) {
		global $wpdb;

		$queue               = SellerLedger_Transaction::table_name();
		$statuses            = array_map(
			function ( $status ) {
				return 'wc-' . $status;
			},
			self::STATUSES
		);
		$status_placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$in_ledger           = self::in_ledger_sql();
		$start               = $start_date . ' 00:00:00';

		if ( self::hpos() ) {
			$sql  = "SELECT COALESCE( od.created_via, '' ) AS created_via, COALESCE( o.payment_method, '' ) AS payment_method,
					MAX( o.payment_method_title ) AS payment_method_title, COUNT(*) AS orders,
					MIN( o.date_created_gmt ) AS first_date, MAX( o.date_created_gmt ) AS last_date,
					SUM( CASE WHEN l.record_id IS NULL THEN 0 ELSE 1 END ) AS in_ledger
				FROM %i o
				LEFT JOIN %i od ON od.order_id = o.id
				LEFT JOIN ( {$in_ledger} ) l ON l.record_id = o.id
				WHERE o.type = 'shop_order' AND o.status IN ( {$status_placeholders} ) AND o.date_created_gmt >= %s
				GROUP BY COALESCE( od.created_via, '' ), COALESCE( o.payment_method, '' )";
			$args = array_merge( array( $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_operational_data', $queue ), $statuses, array( $start ) );
		} else {
			$sql  = "SELECT COALESCE( cv.meta_value, '' ) AS created_via, COALESCE( pm.meta_value, '' ) AS payment_method,
					MAX( pt.meta_value ) AS payment_method_title, COUNT(*) AS orders,
					MIN( p.post_date_gmt ) AS first_date, MAX( p.post_date_gmt ) AS last_date,
					SUM( CASE WHEN l.record_id IS NULL THEN 0 ELSE 1 END ) AS in_ledger
				FROM %i p
				LEFT JOIN %i cv ON cv.post_id = p.ID AND cv.meta_key = '_created_via'
				LEFT JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = '_payment_method'
				LEFT JOIN %i pt ON pt.post_id = p.ID AND pt.meta_key = '_payment_method_title'
				LEFT JOIN ( {$in_ledger} ) l ON l.record_id = p.ID
				WHERE p.post_type = 'shop_order' AND p.post_status IN ( {$status_placeholders} ) AND p.post_date_gmt >= %s
				GROUP BY COALESCE( cv.meta_value, '' ), COALESCE( pm.meta_value, '' )";
			$args = array_merge( array( $wpdb->posts, $wpdb->postmeta, $wpdb->postmeta, $wpdb->postmeta, $queue ), $statuses, array( $start ) );
		}

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- built from placeholders above.

		return array_map(
			function ( $row ) {
				$row['orders']    = (int) $row['orders'];
				$row['in_ledger'] = (int) $row['in_ledger'];
				return $row;
			},
			(array) $rows
		);
	}

	/**
	 * Whether an order is in Seller Ledger now: it has synced since it was last removed.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	public static function in_ledger( $order_id ) {
		global $wpdb;

		$sql = 'SELECT COUNT(*) FROM ( ' . self::in_ledger_sql() . ' ) l WHERE l.record_id = %d';

		return (int) $wpdb->get_var( $wpdb->prepare( $sql, SellerLedger_Transaction::table_name(), (int) $order_id ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- built from placeholders.
	}

	/**
	 * Order ids in Seller Ledger now, in id order after a cursor, for the removal job.
	 *
	 * @param int $after Last id of the previous page.
	 * @param int $limit Page size.
	 * @return int[]
	 */
	public static function ledger_order_ids_after( $after, $limit ) {
		global $wpdb;

		$sql = 'SELECT l.record_id FROM ( ' . self::in_ledger_sql() . ' ) l WHERE l.record_id > %d ORDER BY l.record_id ASC LIMIT %d';

		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, SellerLedger_Transaction::table_name(), (int) $after, (int) $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- built from placeholders.
	}

	/**
	 * Orders whose latest sync came after their latest removal. Takes the queue table as its one
	 * %i placeholder.
	 *
	 * @return string
	 */
	private static function in_ledger_sql() {
		return "SELECT record_id FROM %i WHERE record_type = 'order' GROUP BY record_id
			HAVING MAX( CASE WHEN status = 'complete' THEN id ELSE 0 END ) > MAX( CASE WHEN status = 'excluded' THEN id ELSE 0 END )";
	}

	private static function hpos() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	private static function normalize( $excluded ) {
		$normalized = array();

		foreach ( self::LISTS as $field ) {
			$values = array_values( array_unique( array_map( 'strval', (array) ( $excluded[ $field ] ?? array() ) ) ) );
			sort( $values );
			$normalized[ $field ] = $values;
		}

		return $normalized;
	}
}
