<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Automattic\WooCommerce\Utilities\OrderUtil;

class SellerLedger_Transaction_Sync {
	private $integration;

	const QUEUE_NAME         = 'sellerledger_queue';
	const GROUP_NAME         = 'sellerledger_group';
	const PROCESS_BATCH_HOOK = 'sellerledger_process_batch';
	const BACKFILL_HOOK      = 'sellerledger_backfill';
	const BATCH_SIZE         = 100;
	const BACKFILL_PAGE_SIZE = 100;
	const BACKFILL_ATTEMPTS  = 5;
	const BACKFILL_RETRY     = 3600;
	const ORDERS             = 'orders';
	const PAYOUTS            = 'woopayments';
	const IMPORT_PAYOUTS     = 'sellerledger_import_payouts';

	public static function init( $integration ) {
		$instance = new self( $integration );
		$instance->add_hooks();

		// The integration loads before Action Scheduler's data store is ready, and a job
		// scheduled before then is dropped, so the first backfill waits for it.
		if ( did_action( 'action_scheduler_init' ) ) {
			$instance->initial_backfill();
		} else {
			add_action( 'action_scheduler_init', array( $instance, 'initial_backfill' ) );
		}

		return $instance;
	}

	public static function schedule() {
		if ( ! as_has_scheduled_action( self::QUEUE_NAME ) ) {
			as_schedule_recurring_action( time(), 600, self::QUEUE_NAME, array(), self::GROUP_NAME );
		}
	}

	public static function unschedule() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( self::QUEUE_NAME, array(), self::GROUP_NAME );
		as_unschedule_all_actions( self::PROCESS_BATCH_HOOK, array(), self::GROUP_NAME );
		as_unschedule_all_actions( self::BACKFILL_HOOK, null, self::GROUP_NAME );
	}

	public function __construct( $integration ) {
		$this->integration = $integration;
	}

	public function add_hooks() {
		if ( ! $this->integration->active() ) {
			return;
		}

		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( self::QUEUE_NAME, array( $this, 'process_queue' ) );
		add_action( self::PROCESS_BATCH_HOOK, array( $this, 'process_batch' ), 10, 1 );
		add_action( self::BACKFILL_HOOK, array( $this, 'run_backfill' ), 10, 5 );
		add_action( 'woocommerce_new_order', array( $this, 'queue_order' ) );
		add_action( 'woocommerce_update_order', array( $this, 'queue_order' ) );
		add_action( 'woocommerce_order_refunded', array( $this, 'queue_refund' ), 10, 2 );
		add_action( 'woocommerce_trash_order', array( $this, 'delete_order' ), 9, 1 );
		add_action( 'woocommerce_delete_order', array( $this, 'delete_order' ), 9, 1 );
		add_action( 'woocommerce_delete_order_refund', array( $this, 'delete_refund' ), 9, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'restore_order' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_order' ), 10, 2 );
	}

	/**
	 * Import the store's history when Seller Ledger's sync start date is new or earlier than
	 * before. This replaces any import still queued, which covers less: one from Import
	 * transactions, or a retry left from before the store reconnected. After an update that
	 * added payouts to the import, import them once on their own.
	 */
	public function initial_backfill() {
		$start_date = $this->integration->business->sync_start_date();
		$end_date   = current_time( 'Y-m-d' );

		if ( $this->integration->business->needs_backfill() ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::BACKFILL_HOOK, null, self::GROUP_NAME );
			}
			$this->continue_backfill( $start_date, $end_date, 1, self::ORDERS );
			return;
		}

		if ( get_option( self::IMPORT_PAYOUTS ) && $start_date <= $end_date ) {
			delete_option( self::IMPORT_PAYOUTS );
			$this->continue_backfill( $start_date, $end_date, 1, self::PAYOUTS );
		}
	}

	/**
	 * Import a date range of transactions as a background job: the orders and refunds first,
	 * then the WooPayments payouts. Each run processes one page and schedules the next, so a
	 * large history never blocks a web request.
	 *
	 * @param string $start_date Inclusive start date (Y-m-d).
	 * @param string $end_date   Inclusive end date (Y-m-d).
	 * @return bool Whether a job was scheduled (or run).
	 */
	public function schedule_backfill( $start_date, $end_date ) {
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::BACKFILL_HOOK, null, self::GROUP_NAME ) ) {
			return false;
		}

		$this->continue_backfill( $start_date, $end_date, 1, self::ORDERS );
		return true;
	}

	private function continue_backfill( $start_date, $end_date, $page, $part, $attempt = 1, $delay = 0 ) {
		$args = array( $start_date, $end_date, (int) $page, $part, (int) $attempt );

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->run_backfill( ...$args );
		} elseif ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::BACKFILL_HOOK, $args, self::GROUP_NAME );
		} else {
			as_enqueue_async_action( self::BACKFILL_HOOK, $args, self::GROUP_NAME );
		}
	}

	/**
	 * Import one page of a date range.
	 *
	 * @param string $start_date Inclusive start date (Y-m-d).
	 * @param string $end_date   Inclusive end date (Y-m-d).
	 * @param int    $page       Page to import.
	 * @param string $part       orders, or woopayments for the payouts.
	 * @param int    $attempt    Which attempt at a payouts page this is.
	 */
	public function run_backfill( $start_date, $end_date, $page = 1, $part = self::ORDERS, $attempt = 1 ) {
		$earliest_start_date = $this->integration->business->sync_start_date();
		$bounded_start_date  = $start_date < $earliest_start_date ? $earliest_start_date : $start_date;

		if ( self::PAYOUTS === $part ) {
			$this->import_payouts( $start_date, $bounded_start_date, $end_date, (int) $page, (int) $attempt );
			return;
		}

		$orders_and_refunds = wc_get_orders(
			array(
				'limit'        => self::BACKFILL_PAGE_SIZE,
				'offset'       => ( max( 1, (int) $page ) - 1 ) * self::BACKFILL_PAGE_SIZE,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'type'         => array( 'shop_order', 'shop_order_refund' ),
				'status'       => array( 'processing', 'on-hold', 'completed', 'refunded' ),
				'date_created' => $bounded_start_date . '...' . $end_date,
			)
		);

		foreach ( $orders_and_refunds as $order ) {
			if ( $order instanceof WC_Order ) {
				$this->queue_order( $order->get_id() );
			} else {
				$this->queue_refund( $order->get_id() );
			}
		}

		if ( count( $orders_and_refunds ) >= self::BACKFILL_PAGE_SIZE ) {
			$this->continue_backfill( $start_date, $end_date, $page + 1, self::ORDERS );
		} elseif ( SellerLedger_WooPayments::available() ) {
			$this->continue_backfill( $start_date, $end_date, 1, self::PAYOUTS );
		}
	}

	private function import_payouts( $start_date, $bounded_start_date, $end_date, $page, $attempt ) {
		$last = $this->integration->woopayments->import_page( $bounded_start_date, $end_date, $page );

		if ( null === $last ) {
			if ( $attempt < self::BACKFILL_ATTEMPTS ) {
				$this->continue_backfill( $start_date, $end_date, $page, self::PAYOUTS, $attempt + 1, self::BACKFILL_RETRY );
				return;
			}

			SellerLedger_Logger::error( 'Stopped importing WooPayments payouts; a page kept failing.', array( 'page' => $page ) );
			return;
		}

		if ( ! $last ) {
			$this->continue_backfill( $start_date, $end_date, $page + 1, self::PAYOUTS );
		}
	}

	public function queue_order( $order_id ) {
		$order = SellerLedger_Transaction_Order::build( array( 'record_id' => $order_id ) );

		if ( $order->loaded && ! $order->sent_by_source() ) {
			if ( SellerLedger_Order_Sources::in_ledger( $order_id ) ) {
				SellerLedger_Order_Sources_Sync::schedule_removal( $order_id );
			}
			return;
		}

		if ( ! $order->can_queue() ) {
			return;
		}

		$refunds_data = $order->refunds();

		foreach ( $refunds_data as $refund_data ) {
			$data   = array( 'record_id' => $refund_data->get_id() );
			$refund = SellerLedger_Transaction_Refund::build( $data );

			if ( ! $refund->can_queue() ) {
				continue;
			}

			$refund->save();
		}

		$order->save();
	}

	public function queue_refund( $order_id, $refund_id = null ) {
		$record_id = is_null( $refund_id ) ? $order_id : $refund_id;
		$refund    = SellerLedger_Transaction_Refund::build( array( 'record_id' => $record_id ) );

		if ( ! $refund->can_queue() ) {
			return;
		}

		$refund->save();
	}

	public function delete_order( $id ) {
		if ( 'shop_order' !== OrderUtil::get_order_type( $id ) ) {
			return;
		}

		$order         = SellerLedger_Transaction_Order::build( array( 'record_id' => $id ) );
		$connection_id = $this->integration->connection->get_connection_id();
		$client        = SellerLedger_Integration::api_client( $this->integration->token->get() );

		try {
			$client->deleteOrder( $connection_id, $order->record_id );
		} catch ( SellerLedger\Exception $e ) {
			SellerLedger()->log( "ERROR DELETING {$id} FROM SELLER LEDGER: " . $e->getMessage() );
		}

		$refunds_data = $order->refunds();
		$order->delete();

		foreach ( $refunds_data as $refund_data ) {
			$data = array(
				'record_id' => $refund_data->get_id(),
			);

			$refund = SellerLedger_Transaction_Refund::build( $data );

			try {
				$client->deleteRefund( $connection_id, $refund->record_id );
			} catch ( SellerLedger\Exception $e ) {
				SellerLedger()->log( "ERROR DELETING {$id} REFUND FROM SELLER LEDGER: " . $e->getMessage() );
			}

			$refund->delete();
		}
	}

	public function delete_refund( $id ) {
		if ( 'shop_order_refund' !== OrderUtil::get_order_type( $id ) ) {
			return;
		}

		$refund        = SellerLedger_Transaction_Refund::build( array( 'record_id' => $id ) );
		$connection_id = $this->integration->connection->get_connection_id();
		$client        = SellerLedger_Integration::api_client( $this->integration->token->get() );

		try {
			$client->deleteRefund( $connection_id, $refund->record_id );
		} catch ( SellerLedger\Exception $e ) {
			SellerLedger()->log( "ERROR DELETING REFUND {$id} FROM SELLER LEDGER: " . $e->getMessage() );
		}

		$refund->delete();
	}

	/**
	 * Queue an order restored from the trash. WooCommerce fires woocommerce_untrash_order before
	 * it puts the status back, so the order still reads as trashed there and cannot sync; the
	 * status change away from trash that follows is the first point it can.
	 *
	 * @param int    $id   Order ID.
	 * @param string $from The status the order is leaving.
	 */
	public function restore_order( $id, $from ) {
		if ( 'trash' !== $from ) {
			return;
		}

		$this->queue_order( $id );
	}

	public function cancel_order( $id, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $order is part of the woocommerce_order_status_cancelled action signature.
		$this->delete_order( $id );
	}

	/**
	 * Recurring job: split the active queue into batches and schedule a dedicated
	 * background action for each, so every batch is retried and observable on its
	 * own in the Scheduled Actions screen.
	 */
	public function process_queue() {
		if ( as_has_scheduled_action( self::PROCESS_BATCH_HOOK, null, self::GROUP_NAME ) ) {
			return;
		}

		$ids = SellerLedger_Transaction_Queries::active_ids();

		if ( empty( $ids ) ) {
			return;
		}

		foreach ( array_chunk( $ids, self::BATCH_SIZE ) as $chunk ) {
			// Action Scheduler passes a job's arguments positionally, so the list goes in as the first one.
			as_schedule_single_action( time(), self::PROCESS_BATCH_HOOK, array( $chunk ), self::GROUP_NAME );
		}
	}

	/**
	 * Keep a queued transaction whose order is no longer sent out of Seller Ledger. When the order
	 * is in Seller Ledger the removal takes it out and closes this row; marking the row here
	 * would make the order look removed before it is.
	 *
	 * @param SellerLedger_Transaction $transaction Queued transaction.
	 */
	private function hold_back( $transaction ) {
		$order = $transaction->source_order();

		if ( $order && SellerLedger_Order_Sources::in_ledger( $order->get_id() ) ) {
			SellerLedger_Order_Sources_Sync::schedule_removal( $order->get_id() );
			return;
		}

		$transaction->status = 'excluded';
		$transaction->save();
	}

	/**
	 * Sync one batch of queued transactions.
	 *
	 * @param array $queue_ids Queue row ids.
	 */
	public function process_batch( $queue_ids ) {
		$ids = array_map( 'intval', (array) $queue_ids );

		if ( empty( $ids ) ) {
			return;
		}

		$client = SellerLedger_Integration::api_client( $this->integration->token->get() );

		foreach ( SellerLedger_Transaction_Queries::for_ids( $ids ) as $transaction ) {
			if ( $transaction->loaded && ! $transaction->sent_by_source() ) {
				$this->hold_back( $transaction );
				continue;
			}

			if ( ! $transaction->can_sync() ) {
				continue;
			}

			$this->sync_transaction( $transaction, $client );
		}
	}

	private function sync_transaction( $transaction, $client ) {
		$connection_id = $this->integration->connection->get_connection_id();
		$body          = $transaction->to_params();
		$error         = false;

		try {
			if ( $transaction instanceof SellerLedger_Transaction_Order ) {
				$client->createOrder( $connection_id, $body );
			} else {
				$client->createRefund( $connection_id, $body );
			}
		} catch ( SellerLedger\Exception $e ) {
			$error = $e;
		}

		if ( $error && 406 === (int) $error->getCode() && false !== strpos( $error->getMessage(), 'Record not unique' ) ) {
			$error = false;
			try {
				if ( $transaction instanceof SellerLedger_Transaction_Order ) {
					$client->updateOrder( $connection_id, $transaction->record_id, $body );
				} else {
					$client->updateRefund( $connection_id, $transaction->record_id, $body );
				}
			} catch ( SellerLedger\Exception $e ) {
				$error = $e;
			}
		}

		if ( false === $error ) {
			$transaction->sync_success();
			$transaction->add_note( __( 'Order synced to Seller Ledger', 'seller-ledger' ) );
		} else {
			$transaction->sync_fail( $error->getMessage() );
		}
	}
}
