<?php
/**
 * Sends WooPayments payouts to Seller Ledger.
 *
 * A WooPayments account is a Stripe account owned by Automattic, so Seller Ledger cannot
 * read it directly. The store can, through WooPayments' own admin routes, so the plugin
 * reads each payout and the transactions in it and sends them to a payment processor
 * connection in Seller Ledger. There they clear the WooPayments clearing account that
 * the store's orders post to.
 *
 * @package SellerLedger
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * WooPayments payouts sync.
 */
class SellerLedger_WooPayments {

	const CONNECTION_ID_OPTION  = 'sellerledger-woopayments-connection-id';
	const SENT_OPTION           = 'sellerledger-woopayments-sent-payouts';
	const SYNC_HOOK             = 'sellerledger_woopayments_sync';
	const SYNC_INTERVAL         = 3600;
	const PAYOUT_PAGE_SIZE      = 25;
	const TRANSACTION_PAGE_SIZE = 100;
	const CATEGORY_PAGE_SIZE    = 100;
	const SENT_LIMIT            = 500;

	/**
	 * Payout statuses worth sending: paid ones are final, in-transit ones are resent when they land.
	 */
	const SENDABLE_STATUSES = array( 'paid', 'in_transit' );

	/**
	 * Statuses sent only for a payout already sent, so Seller Ledger takes it back off the books.
	 */
	const UNPAID_STATUSES = array( 'failed', 'canceled' );

	/**
	 * Currencies with no minor unit, whose amounts WooPayments reports as whole units.
	 */
	const ZERO_DECIMAL_CURRENCIES = array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/**
	 * WooPayments transaction types that are a payment the store took, and one that returns it.
	 */
	const PAYMENT_TYPES = array( 'charge', 'payment' );
	const REFUND_TYPE   = 'refund';

	/**
	 * WooPayments transaction types that are the processor's own fees.
	 */
	const FEE_TYPES = array( 'fee', 'fee_refund' );

	/**
	 * Category codes for what a payout took other than payments and refunds.
	 */
	const FEE_CATEGORY     = 'commissions_and_fees';
	const EXPENSE_CATEGORY = 'uncategorized_expense';
	const INCOME_CATEGORY  = 'uncategorized_income';

	/**
	 * Integration.
	 *
	 * @var SellerLedger_Integration
	 */
	private $integration;

	public static function init( $integration ) {
		$instance = new self( $integration );
		$instance->add_hooks();
		return $instance;
	}

	public function __construct( $integration ) {
		$this->integration = $integration;
	}

	/**
	 * Whether WooPayments is installed and active on this store.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'WC_Payments' );
	}

	public static function connection_id() {
		return get_option( self::CONNECTION_ID_OPTION );
	}

	public static function forget() {
		delete_option( self::CONNECTION_ID_OPTION );
		delete_option( self::SENT_OPTION );
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::SYNC_HOOK, array(), SellerLedger_Transaction_Sync::GROUP_NAME );
		}
	}

	public function add_hooks() {
		if ( ! $this->integration->active() || ! self::available() ) {
			return;
		}

		add_action( 'admin_init', array( $this, 'ensure_connection' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
		add_action( self::SYNC_HOOK, array( $this, 'sync' ) );
	}

	public function schedule() {
		if ( ! as_has_scheduled_action( self::SYNC_HOOK ) ) {
			as_schedule_recurring_action( time(), self::SYNC_INTERVAL, self::SYNC_HOOK, array(), SellerLedger_Transaction_Sync::GROUP_NAME );
		}
	}

	/**
	 * Create the WooPayments payment processor connection in Seller Ledger once. Asking
	 * again with the same external id returns the same connection.
	 *
	 * @return string|null The connection id.
	 */
	public function ensure_connection() {
		if ( self::connection_id() ) {
			return self::connection_id();
		}

		$host = SellerLedger_Connection::store_host();

		try {
			$response = SellerLedger_Integration::api_client( $this->integration->token->get() )->createConnection(
				array(
					/* translators: %s: the store's domain */
					'name'                       => sprintf( __( 'WooPayments (%s)', 'seller-ledger' ), $host ),
					'balance_sheet_account_type' => 'asset',
					'kind'                       => 'payment_processor',
					'platform'                   => 'woopayments',
					'external_id'                => 'woopayments:' . $host,
				)
			);
			update_option( self::CONNECTION_ID_OPTION, $response->id );
			return $response->id;
		} catch ( SellerLedger\Exception $e ) {
			SellerLedger_Logger::error( 'Could not create the WooPayments connection: ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Send every recent payout that is new or has changed status since it was last sent, oldest
	 * first, so a payment is in Seller Ledger before a later payout refunds it.
	 */
	public function sync() {
		$connection_id = $this->ready();
		if ( ! $connection_id ) {
			return;
		}

		$this->send_payouts( $connection_id, array_reverse( $this->payouts_page( 1 ) ?? array() ) );
	}

	/**
	 * Send one page of the payouts dated in a range, for the transaction import, which reads
	 * them page by page after the range's orders. Pages run oldest first, so each payment is in
	 * Seller Ledger before a later payout refunds it, and a page that reaches past the range's
	 * end, or comes back short, is the last. Payouts already sent are sent again, as the import
	 * sends its orders again.
	 *
	 * @param string $start_date First day of the range (Y-m-d).
	 * @param string $end_date   Last day of the range (Y-m-d).
	 * @param int    $page       Page of payouts, newest first.
	 * @return bool|null Whether that was the last page, or null when the page could not be sent.
	 */
	public function import_page( $start_date, $end_date, $page ) {
		$connection_id = $this->ready();
		$payouts       = $connection_id ? $this->payouts_page( (int) $page, 'asc' ) : null;
		if ( null === $payouts ) {
			return null;
		}

		$from = strtotime( $start_date . ' 00:00:00 UTC' );
		$to   = strtotime( $end_date . ' 23:59:59 UTC' );

		if ( ! $this->send_payouts( $connection_id, self::dated_between( $payouts, $from, $to ), true ) ) {
			return null;
		}

		return self::last_import_page( $payouts, $to );
	}

	/**
	 * The payouts paid between two times.
	 *
	 * @param array $payouts WooPayments payouts.
	 * @param int   $from    Unix time, inclusive.
	 * @param int   $to      Unix time, inclusive.
	 * @return array
	 */
	public static function dated_between( $payouts, $from, $to ) {
		return array_values(
			array_filter(
				$payouts,
				function ( $payout ) use ( $from, $to ) {
					$paid = self::paid_at( $payout );
					return $paid >= $from && $paid <= $to;
				}
			)
		);
	}

	/**
	 * Whether a page of payouts, oldest first, is the last one an import up to a date needs: it
	 * is short, or its newest payout is after that date.
	 *
	 * @param array $payouts Every payout on the page.
	 * @param int   $to      Unix time the import ends at.
	 * @return bool
	 */
	public static function last_import_page( $payouts, $to ) {
		return count( $payouts ) < self::PAYOUT_PAGE_SIZE || self::paid_at( end( $payouts ) ) > $to;
	}

	/**
	 * A payout's transactions with its payments first, so a refund in the same payout finds
	 * the payment it returns.
	 *
	 * @param array $transactions WooPayments transactions.
	 * @return array
	 */
	public static function payments_first( $transactions ) {
		usort(
			$transactions,
			function ( $a, $b ) {
				return (int) ! in_array( $a['type'] ?? '', self::PAYMENT_TYPES, true ) <=> (int) ! in_array( $b['type'] ?? '', self::PAYMENT_TYPES, true );
			}
		);
		return $transactions;
	}

	private static function paid_at( $payout ) {
		return (int) floor( (int) ( $payout['date'] ?? 0 ) / 1000 );
	}

	/**
	 * Send each payout that is new or has changed status since it was last sent: each payment in
	 * it with its fee, each refund under the payment it returns, everything else as a transaction
	 * with the payout's id, and then the payout itself.
	 *
	 * @param string $connection_id Seller Ledger connection id.
	 * @param array  $payouts       WooPayments payouts.
	 * @param bool   $again         Send payouts already sent unchanged too.
	 * @return bool Whether every payout that needed sending was sent.
	 */
	protected function send_payouts( $connection_id, $payouts, $again = false ) {
		$client     = SellerLedger_Integration::api_client( $this->integration->token->get() );
		$sent       = (array) get_option( self::SENT_OPTION, array() );
		$categories = null;
		$complete   = true;

		foreach ( $payouts as $payout ) {
			$status = (string) ( $payout['status'] ?? '' );
			$id     = (string) ( $payout['id'] ?? '' );

			if ( '' === $id || ! self::sendable( $status, isset( $sent[ $id ] ) ) || ( ! $again && ( $sent[ $id ] ?? '' ) === $status ) ) {
				continue;
			}

			if ( 'withdrawal' === ( $payout['type'] ?? '' ) ) {
				SellerLedger_Logger::warning( 'Skipped a WooPayments withdrawal; Seller Ledger records payouts only.', array( 'payout' => $id ) );
				$sent[ $id ] = $status;
				continue;
			}

			$found = $this->payout_transactions( $id );
			if ( null === $found ) {
				$complete = false;
				continue;
			}

			try {
				$categories = $categories ?? self::category_ids( $client );
				$currency   = strtoupper( (string) ( $payout['currency'] ?? '' ) );
				foreach ( self::payments_first( $found ) as $transaction ) {
					self::send_transaction( $client, $connection_id, $transaction, $id, $currency, $categories );
				}
				self::send_payout( $client, $connection_id, self::map_payout( $payout ) );
				$sent[ $id ] = $status;
			} catch ( SellerLedger\Exception $e ) {
				SellerLedger_Logger::error( 'Could not send WooPayments payout ' . $id . ': ' . $e->getMessage(), array( 'payout' => $id ) );
				$complete = false;
			}
		}

		update_option( self::SENT_OPTION, array_slice( $sent, -self::SENT_LIMIT, null, true ), false );

		return $complete;
	}

	/**
	 * The Seller Ledger connection id, once the job can act for the store.
	 *
	 * @return string|null
	 */
	protected function ready() {
		$connection_id = $this->ensure_connection();

		return $connection_id && $this->act_as_connected_user() ? $connection_id : null;
	}

	/**
	 * Whether a payout in this status is worth sending.
	 *
	 * @param string $status       WooPayments payout status.
	 * @param bool   $sent_before  Whether the payout was sent before in another status.
	 * @return bool
	 */
	public static function sendable( $status, $sent_before ) {
		return in_array( $status, self::SENDABLE_STATUSES, true ) ||
			( $sent_before && in_array( $status, self::UNPAID_STATUSES, true ) );
	}

	/**
	 * The ids of the categories a payout's other lines book to, by their codes.
	 *
	 * @param SellerLedger\Client $client API client.
	 * @return array Category ids keyed by code.
	 */
	public static function category_ids( $client ) {
		$categories = self::collect_pages(
			function ( $page ) use ( $client ) {
				return (array) $client->getCategories(
					array(
						'page'     => $page,
						'per_page' => self::CATEGORY_PAGE_SIZE,
					)
				);
			},
			self::CATEGORY_PAGE_SIZE
		);

		$ids = array();
		foreach ( $categories as $category ) {
			$code = (string) ( $category->code ?? '' );
			if ( '' !== $code ) {
				$ids[ $code ] = (string) $category->id;
			}
		}
		return $ids;
	}

	/**
	 * Send one line of a payout to where it belongs in Seller Ledger.
	 *
	 * @param SellerLedger\Client $client        API client.
	 * @param string              $connection_id The WooPayments connection.
	 * @param array               $transaction   WooPayments report transaction.
	 * @param string              $payout_id     The payout it was paid out in.
	 * @param string              $currency      The payout's currency, used when the line omits it.
	 * @param array               $categories    Category ids keyed by code.
	 */
	private static function send_transaction( $client, $connection_id, $transaction, $payout_id, $currency, $categories ) {
		$type = (string) ( $transaction['type'] ?? '' );

		if ( in_array( $type, self::PAYMENT_TYPES, true ) ) {
			$payment = self::map_payment( $transaction, $payout_id, $currency );
			self::create_or_update(
				function () use ( $client, $connection_id, $payment ) {
					return $client->updatePayment( $connection_id, $payment['transaction_id'], $payment );
				},
				function () use ( $client, $connection_id, $payment ) {
					return $client->createPayment( $connection_id, $payment );
				}
			);
			return;
		}

		if ( self::REFUND_TYPE === $type && self::send_refund( $client, $connection_id, $transaction, $payout_id, $currency ) ) {
			return;
		}

		$params = self::map_other( $transaction, $payout_id, $currency, $categories, $connection_id );
		self::create_or_update(
			function () use ( $client, $params ) {
				return $client->updateTransaction( $params['transaction_id'], $params );
			},
			function () use ( $client, $params ) {
				return $client->createTransaction( $params );
			}
		);
	}

	/**
	 * Send a refund under the payment it returns.
	 *
	 * @return bool False when that payment is not in Seller Ledger, because it was paid out
	 *              before the plugin started sending payouts; the refund is then sent as a
	 *              transaction instead.
	 */
	/**
	 * Send a refund under the payment it returns. Once it is there, a copy sent earlier as a
	 * plain transaction, from before Seller Ledger had the payment, is deleted.
	 *
	 * @param SellerLedger\Client $client        API client.
	 * @param string              $connection_id Seller Ledger connection id.
	 * @param array               $transaction   WooPayments refund transaction.
	 * @param string              $payout_id     WooPayments payout id.
	 * @param string              $currency      Payout currency.
	 * @return bool Whether it was sent as a refund; false when Seller Ledger has no such payment.
	 * @throws SellerLedger\Exception For any failure other than not found.
	 */
	public static function send_refund( $client, $connection_id, $transaction, $payout_id, $currency ) {
		$refund     = self::map_refund( $transaction, $payout_id, $currency );
		$payment_id = self::payment_transaction_id( $transaction );

		try {
			self::create_or_update(
				function () use ( $client, $connection_id, $payment_id, $refund ) {
					return $client->updatePaymentRefund( $connection_id, $payment_id, $refund['transaction_id'], $refund );
				},
				function () use ( $client, $connection_id, $payment_id, $refund ) {
					return $client->createPaymentRefund( $connection_id, $payment_id, $refund );
				}
			);
		} catch ( SellerLedger\Exception $e ) {
			if ( 404 !== (int) $e->getCode() ) {
				throw $e;
			}
			return false;
		}

		SellerLedger_Order_Sources_Sync::delete_ignoring_missing(
			function () use ( $client, $refund ) {
				return $client->deleteTransaction( $refund['transaction_id'] );
			}
		);
		return true;
	}

	private static function send_payout( $client, $connection_id, $payout ) {
		self::create_or_update(
			function () use ( $client, $connection_id, $payout ) {
				return $client->updatePayout( $connection_id, $payout['payout_id'], $payout );
			},
			function () use ( $client, $connection_id, $payout ) {
				return $client->createPayout( $connection_id, $payout );
			}
		);
	}

	/**
	 * Update a record, or create it when Seller Ledger does not have it yet.
	 *
	 * @param callable $update Sends the update.
	 * @param callable $create Sends the create.
	 * @return mixed The API's answer.
	 */
	public static function create_or_update( $update, $create ) {
		try {
			return $update();
		} catch ( SellerLedger\Exception $e ) {
			if ( 404 !== (int) $e->getCode() ) {
				throw $e;
			}
		}

		return $create();
	}

	/**
	 * A WooPayments payout in the shape /connections/:id/payouts takes.
	 *
	 * @param array $payout WooPayments payout.
	 * @return array
	 */
	public static function map_payout( $payout ) {
		$currency = strtoupper( (string) ( $payout['currency'] ?? '' ) );
		$date     = isset( $payout['date'] ) ? (int) $payout['date'] : 0;

		return array(
			'payout_id'     => (string) $payout['id'],
			'amount'        => self::to_major( $payout['amount'] ?? 0, $currency ),
			'currency_code' => $currency,
			'payout_date'   => gmdate( DATE_ATOM, (int) floor( $date / 1000 ) ),
			'status'        => (string) $payout['status'],
		);
	}

	/**
	 * A charge in the shape /connections/:id/payments takes. Its id is the charge's, which the
	 * charge's refunds carry too.
	 *
	 * @param array  $transaction WooPayments report transaction.
	 * @param string $payout_id   The payout it was paid out in.
	 * @param string $currency    The payout's currency, used when the line omits it.
	 * @return array
	 */
	public static function map_payment( $transaction, $payout_id, $currency ) {
		$currency = self::line_currency( $transaction, $currency );

		return SellerLedger_Payments::entry(
			array(
				'transaction_id'       => self::payment_transaction_id( $transaction ),
				'amount'               => abs( self::to_major( $transaction['amount'] ?? 0, $currency ) ),
				'fee_amount'           => abs( self::to_major( $transaction['fees'] ?? 0, $currency ) ),
				'currency_code'        => $currency,
				'paid_at'              => self::line_date( $transaction ),
				'processor_charge_id'  => (string) ( $transaction['charge_id'] ?? '' ),
				'processor_payment_id' => (string) ( $transaction['payment_id'] ?? '' ),
				'payout_id'            => $payout_id,
			)
		);
	}

	/**
	 * A refund in the shape /connections/:id/payments/:payment_id/refunds takes. Amounts are
	 * never negative; the fee the processor gave back is the gross less what left the balance.
	 *
	 * @param array  $transaction WooPayments report transaction.
	 * @param string $payout_id   The payout it was taken out of.
	 * @param string $currency    The payout's currency, used when the line omits it.
	 * @return array
	 */
	public static function map_refund( $transaction, $payout_id, $currency ) {
		$currency = self::line_currency( $transaction, $currency );
		$amount   = abs( self::to_major( $transaction['amount'] ?? 0, $currency ) );
		$net      = isset( $transaction['net_amount'] ) ? abs( self::to_major( $transaction['net_amount'], $currency ) ) : $amount;

		return array(
			'transaction_id' => (string) $transaction['transaction_id'],
			'amount'         => $amount,
			'fee_amount'     => max( 0, round( $amount - $net, 2 ) ),
			'currency_code'  => $currency,
			'paid_at'        => self::line_date( $transaction ),
			'payout_id'      => $payout_id,
		);
	}

	/**
	 * Anything else a payout took or added, in the shape /transactions takes with the
	 * connection: the processor's fees, disputes, adjustments, and refunds of payments paid out
	 * before the plugin started sending payouts. The amount is what it did to the balance.
	 *
	 * @param array  $transaction   WooPayments report transaction.
	 * @param string $payout_id     The payout it was in.
	 * @param string $currency      The payout's currency, used when the line omits it.
	 * @param array  $categories    Category ids keyed by code.
	 * @param string $connection_id The WooPayments connection.
	 * @return array
	 */
	public static function map_other( $transaction, $payout_id, $currency, $categories, $connection_id ) {
		$currency = self::line_currency( $transaction, $currency );
		$type     = (string) ( $transaction['type'] ?? '' );
		$net      = isset( $transaction['net_amount'] )
			? self::to_major( $transaction['net_amount'], $currency )
			: self::to_major( $transaction['amount'] ?? 0, $currency );

		if ( in_array( $type, self::FEE_TYPES, true ) ) {
			$code = self::FEE_CATEGORY;
		} else {
			$code = $net < 0 ? self::EXPENSE_CATEGORY : self::INCOME_CATEGORY;
		}

		$order = (string) ( $transaction['order_id'] ?? '' );

		return array(
			'connection_id'    => $connection_id,
			'transaction_id'   => (string) $transaction['transaction_id'],
			'transaction_date' => self::line_date( $transaction ),
			'transacted_with'  => 'WooPayments',
			'description'      => trim( 'WooPayments ' . str_replace( '_', ' ', $type ) . ( '' !== $order ? ' for order ' . $order : '' ) ),
			'amount'           => $net,
			'currency_code'    => $currency,
			'category_id'      => (string) ( $categories[ $code ] ?? '' ),
			'payout_id'        => $payout_id,
		);
	}

	/**
	 * The id a charge is sent with, and its refunds are sent under: the charge's own.
	 *
	 * @param array $transaction WooPayments report transaction.
	 * @return string
	 */
	public static function payment_transaction_id( $transaction ) {
		$charge = (string) ( $transaction['charge_id'] ?? '' );
		return '' !== $charge ? $charge : (string) $transaction['transaction_id'];
	}

	private static function line_currency( $transaction, $currency ) {
		return strtoupper( (string) ( $transaction['deposit_currency'] ?? $currency ) );
	}

	private static function line_date( $transaction ) {
		return gmdate( DATE_ATOM, strtotime( (string) ( $transaction['date'] ?? 'now' ) . ' UTC' ) );
	}

	/**
	 * An amount in a currency's minor units, in major units.
	 *
	 * @param int|float|string $amount Minor units.
	 * @param string           $currency ISO currency code.
	 * @return float
	 */
	public static function to_major( $amount, $currency ) {
		if ( in_array( strtoupper( (string) $currency ), self::ZERO_DECIMAL_CURRENCIES, true ) ) {
			return (float) $amount;
		}

		return round( (float) $amount / 100, 2 );
	}

	/**
	 * WooPayments' routes check manage_woocommerce, and a background job has no user, so the
	 * job acts as the admin who connected the store.
	 *
	 * @return bool
	 */
	private function act_as_connected_user() {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}

		$user_id = SellerLedger_Connection::connected_user_id();
		if ( ! $user_id || ! user_can( $user_id, 'manage_woocommerce' ) ) {
			SellerLedger_Logger::warning( 'WooPayments payouts were not sent: reconnect Seller Ledger as a store manager.' );
			return false;
		}

		wp_set_current_user( $user_id );
		return true;
	}

	/**
	 * A page of payouts by date.
	 *
	 * @param int    $page      Page number.
	 * @param string $direction desc for newest first, asc for oldest first.
	 * @return array|null
	 */
	protected function payouts_page( $page, $direction = 'desc' ) {
		return $this->rest_get(
			'/wc/v3/payments/deposits',
			array(
				'page'      => $page,
				'pagesize'  => self::PAYOUT_PAGE_SIZE,
				'sort'      => 'date',
				'direction' => $direction,
			)
		);
	}

	/**
	 * Every transaction in a payout, or null when any page of them could not be read, so the
	 * payout is left unsent and tried again on the next sync rather than sent short.
	 *
	 * @param string $payout_id WooPayments payout id.
	 * @return array|null
	 */
	private function payout_transactions( $payout_id ) {
		return self::collect_pages(
			function ( $page ) use ( $payout_id ) {
				return $this->rest_get(
					'/wc/v3/payments/reports/transactions',
					array(
						'deposit_id' => $payout_id,
						'page'       => $page,
						'per_page'   => self::TRANSACTION_PAGE_SIZE,
					)
				);
			},
			self::TRANSACTION_PAGE_SIZE
		);
	}

	/**
	 * Read pages until one comes back short.
	 *
	 * @param callable $fetch     Takes a page number, returns that page's rows or null on failure.
	 * @param int      $page_size Rows in a full page.
	 * @return array|null Every row, or null when any page failed.
	 */
	public static function collect_pages( $fetch, $page_size ) {
		$all  = array();
		$page = 1;

		do {
			$batch = $fetch( $page );
			if ( null === $batch ) {
				return null;
			}

			$all  = array_merge( $all, $batch );
			$more = count( $batch ) >= $page_size;
			++$page;
		} while ( $more );

		return $all;
	}

	private function rest_get( $route, $params ) {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			SellerLedger_Logger::error( 'WooPayments request failed: ' . $route, array( 'status' => $response->get_status() ) );
			return null;
		}

		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$data = $data['data'];
		}

		return is_array( $data ) ? array_values( array_map( array( __CLASS__, 'to_array' ), $data ) ) : array();
	}

	private static function to_array( $value ) {
		return is_object( $value ) ? json_decode( wp_json_encode( $value ), true ) : (array) $value;
	}
}
