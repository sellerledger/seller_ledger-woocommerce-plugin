<?php
/**
 * Brings Seller Ledger in line with the Order sources selection: removes the orders the seller
 * unchecked and sends the ones checked again, in background jobs that page through the orders.
 *
 * @package SellerLedger_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class SellerLedger_Order_Sources_Sync {

	const REMOVE_HOOK       = 'sellerledger_remove_excluded_orders';
	const SEND_HOOK         = 'sellerledger_send_included_orders';
	const REMOVE_ORDER_HOOK = 'sellerledger_remove_excluded_order';
	const RUN_OPTION        = 'sellerledger_order_sources_run';
	const PROGRESS_OPTION   = 'sellerledger_order_sources_progress';
	const PAGE_SIZE         = 100;
	const RETRY_DELAY       = 600;
	const MAX_ATTEMPTS      = 5;

	private $integration;

	public static function init( $integration ) {
		$instance = new self( $integration );
		$instance->add_hooks();
		return $instance;
	}

	public static function unschedule() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		foreach ( array( self::REMOVE_HOOK, self::SEND_HOOK, self::REMOVE_ORDER_HOOK ) as $hook ) {
			as_unschedule_all_actions( $hook, null, SellerLedger_Transaction_Sync::GROUP_NAME );
		}
	}

	public static function forget() {
		delete_option( self::RUN_OPTION );
		delete_option( self::PROGRESS_OPTION );
	}

	public function __construct( $integration ) {
		$this->integration = $integration;
	}

	public function add_hooks() {
		if ( ! $this->integration->active() ) {
			return;
		}

		add_action( self::REMOVE_HOOK, array( $this, 'remove_page' ), 10, 2 );
		add_action( self::SEND_HOOK, array( $this, 'send_page' ), 10, 2 );
		add_action( self::REMOVE_ORDER_HOOK, array( $this, 'remove_order' ), 10, 2 );
	}

	/**
	 * Start the jobs for a change of selection. A newer change makes any job still running from
	 * an older one stop at its next page, so the new jobs take over what it had left.
	 *
	 * @param array $changes remove and send counts from SellerLedger_Order_Sources::changes().
	 */
	public static function start( $changes ) {
		$left = self::progress();
		$run  = (int) get_option( self::RUN_OPTION, 0 ) + 1;
		update_option( self::RUN_OPTION, $run, false );

		$progress = array( 'run' => $run );
		foreach ( array( 'remove', 'send' ) as $job ) {
			$progress[ $job ] = array(
				'done'  => 0,
				'total' => (int) $changes[ $job ] + ( $left ? $left[ $job ]['total'] - $left[ $job ]['done'] : 0 ),
			);
		}
		update_option( self::PROGRESS_OPTION, $progress, false );

		if ( $progress['remove']['total'] > 0 ) {
			as_enqueue_async_action( self::REMOVE_HOOK, array( $run, 0 ), SellerLedger_Transaction_Sync::GROUP_NAME );
		}

		if ( $progress['send']['total'] > 0 ) {
			as_enqueue_async_action( self::SEND_HOOK, array( $run, 1 ), SellerLedger_Transaction_Sync::GROUP_NAME );
		}
	}

	/**
	 * The jobs' progress, or null when nothing is running.
	 *
	 * @return array|null
	 */
	public static function progress() {
		$progress = get_option( self::PROGRESS_OPTION );

		if ( ! is_array( $progress ) ) {
			return null;
		}

		foreach ( array( 'remove', 'send' ) as $job ) {
			if ( $progress[ $job ]['done'] < $progress[ $job ]['total'] ) {
				return $progress;
			}
		}

		return null;
	}

	/**
	 * Remove one page of the orders in Seller Ledger that are no longer sent.
	 *
	 * @param int $run   The selection change this job belongs to.
	 * @param int $after Last order id of the previous page.
	 */
	public function remove_page( $run, $after ) {
		if ( ! self::current( $run ) ) {
			return;
		}

		$ids    = SellerLedger_Order_Sources::ledger_order_ids_after( (int) $after, self::PAGE_SIZE );
		$client = $this->client();

		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );

			if ( ! $order instanceof WC_Order || SellerLedger_Order_Sources::sends( $order ) ) {
				continue;
			}

			if ( $this->remove( $order, $client, 1 ) ) {
				self::advance( $run, 'remove' );
			}
		}

		if ( count( $ids ) >= self::PAGE_SIZE ) {
			as_enqueue_async_action( self::REMOVE_HOOK, array( $run, end( $ids ) ), SellerLedger_Transaction_Sync::GROUP_NAME );
		} else {
			self::finish( $run, 'remove' );
		}
	}

	/**
	 * Queue one page of the orders that are sent and not in Seller Ledger. It does not look at
	 * which orders the selection before sent: a newer change stops this job, and the job it
	 * starts has to pick up what this one had not reached.
	 *
	 * @param int $run  The selection change this job belongs to.
	 * @param int $page Page of orders in the sync window.
	 */
	public function send_page( $run, $page ) {
		if ( ! self::current( $run ) ) {
			return;
		}

		$orders = wc_get_orders(
			array(
				'limit'        => self::PAGE_SIZE,
				'offset'       => ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'type'         => 'shop_order',
				'status'       => SellerLedger_Order_Sources::STATUSES,
				'date_created' => '>=' . $this->integration->business->sync_start_date(),
			)
		);

		foreach ( $orders as $order ) {
			if ( ! SellerLedger_Order_Sources::sends( $order ) || SellerLedger_Order_Sources::in_ledger( $order->get_id() ) ) {
				continue;
			}

			$this->integration->transaction_sync->queue_order( $order->get_id() );
			self::advance( $run, 'send' );
		}

		if ( count( $orders ) >= self::PAGE_SIZE ) {
			as_enqueue_async_action( self::SEND_HOOK, array( $run, (int) $page + 1 ), SellerLedger_Transaction_Sync::GROUP_NAME );
		} else {
			self::finish( $run, 'send' );
		}
	}

	/**
	 * Queue the removal of an order that is no longer sent, unless one is queued already.
	 *
	 * @param int $order_id Order id.
	 */
	public static function schedule_removal( $order_id ) {
		foreach ( range( 1, self::MAX_ATTEMPTS ) as $attempt ) {
			if ( as_has_scheduled_action( self::REMOVE_ORDER_HOOK, array( (int) $order_id, $attempt ), SellerLedger_Transaction_Sync::GROUP_NAME ) ) {
				return;
			}
		}

		as_enqueue_async_action( self::REMOVE_ORDER_HOOK, array( (int) $order_id, 1 ), SellerLedger_Transaction_Sync::GROUP_NAME );
	}

	/**
	 * Remove one order that is no longer sent: after an edit changed its source, or as a retry.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  Which attempt this is.
	 */
	public function remove_order( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || SellerLedger_Order_Sources::sends( $order ) || ! SellerLedger_Order_Sources::in_ledger( $order_id ) ) {
			return;
		}

		$this->remove( $order, $this->client(), (int) $attempt );
	}

	/**
	 * Delete an order and its refunds from Seller Ledger. Seller Ledger removes the sale with its
	 * payments and re-checks the payout they were in. A 404 means it was never there.
	 *
	 * @param WC_Order            $order   The order.
	 * @param SellerLedger\Client $client  API client.
	 * @param int                 $attempt Which attempt this is.
	 * @return bool Whether the order is out of Seller Ledger.
	 */
	public function remove( $order, $client, $attempt ) {
		$connection_id = $this->integration->connection->get_connection_id();
		$refunds       = $order->get_refunds();

		try {
			self::delete_ignoring_missing(
				function () use ( $client, $connection_id, $order ) {
					return $client->deleteOrder( $connection_id, $order->get_id() );
				}
			);

			foreach ( $refunds as $refund ) {
				self::delete_ignoring_missing(
					function () use ( $client, $connection_id, $refund ) {
						return $client->deleteRefund( $connection_id, $refund->get_id() );
					}
				);
			}
		} catch ( SellerLedger\Exception $e ) {
			$this->removal_failed( $order, $e, $attempt );
			return false;
		}

		self::mark_excluded( $order->get_id(), 'order' );
		foreach ( $refunds as $refund ) {
			self::mark_excluded( $refund->get_id(), 'refund' );
		}

		/* translators: %s: why the order is not sent, e.g. orders paid with Shopify Payments are not sent */
		$order->add_order_note( sprintf( __( 'Removed from Seller Ledger: %s.', 'seller-ledger' ), SellerLedger_Order_Sources::reason( $order, SellerLedger_Order_Sources::excluded() ) ) );

		return true;
	}

	/**
	 * Run an API delete, treating "not found" as already deleted.
	 *
	 * @param callable $delete The API call.
	 * @throws SellerLedger\Exception For any failure other than not found.
	 */
	public static function delete_ignoring_missing( $delete ) {
		try {
			$delete();
		} catch ( SellerLedger\Exception $e ) {
			if ( 404 !== (int) $e->getCode() ) {
				throw $e;
			}
		}
	}

	private function removal_failed( $order, $error, $attempt ) {
		$context = array(
			'record_id' => $order->get_id(),
			'attempt'   => $attempt,
		);

		if ( $attempt < self::MAX_ATTEMPTS ) {
			SellerLedger_Logger::warning( 'Removing order from Seller Ledger failed, will retry: ' . $error->getMessage(), $context );
			as_schedule_single_action( time() + self::RETRY_DELAY, self::REMOVE_ORDER_HOOK, array( $order->get_id(), $attempt + 1 ), SellerLedger_Transaction_Sync::GROUP_NAME );
			return;
		}

		SellerLedger_Logger::error( 'Removing order from Seller Ledger failed permanently: ' . $error->getMessage(), $context );
		/* translators: %s: error message */
		$order->add_order_note( sprintf( __( 'Could not remove this order from Seller Ledger: %s', 'seller-ledger' ), $error->getMessage() ) );
	}

	/**
	 * Record that a transaction is out of Seller Ledger. Its rows still waiting to sync are closed
	 * first, so none of them syncs later under an id older than this one, and the row recording
	 * the removal is always the newest.
	 *
	 * @param int    $record_id   Order or refund id.
	 * @param string $record_type order or refund.
	 */
	private static function mark_excluded( $record_id, $record_type ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'excluded' WHERE record_id = %d AND record_type = %s AND status IN ( 'new', 'error' )", SellerLedger_Transaction::table_name(), (int) $record_id, $record_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$transaction = 'order' === $record_type
			? SellerLedger_Transaction_Order::build( array( 'record_id' => $record_id ) )
			: SellerLedger_Transaction_Refund::build( array( 'record_id' => $record_id ) );

		$transaction->status = 'excluded';
		$transaction->save();
	}

	private static function current( $run ) {
		return (int) get_option( self::RUN_OPTION, 0 ) === (int) $run;
	}

	private static function advance( $run, $job ) {
		$progress = get_option( self::PROGRESS_OPTION );

		if ( ! is_array( $progress ) || (int) $progress['run'] !== (int) $run ) {
			return;
		}

		$progress[ $job ]['done'] = min( $progress[ $job ]['done'] + 1, $progress[ $job ]['total'] );
		update_option( self::PROGRESS_OPTION, $progress, false );
	}

	private static function finish( $run, $job ) {
		$progress = get_option( self::PROGRESS_OPTION );

		if ( ! is_array( $progress ) || (int) $progress['run'] !== (int) $run ) {
			return;
		}

		$progress[ $job ]['total'] = $progress[ $job ]['done'];
		update_option( self::PROGRESS_OPTION, $progress, false );
	}

	protected function client() {
		return SellerLedger_Integration::api_client( $this->integration->token->get() );
	}
}
