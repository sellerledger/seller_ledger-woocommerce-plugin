<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;

class WooPaymentsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_maps_a_payout_from_minor_units_and_milliseconds() {
		$payout = SellerLedger_WooPayments::map_payout(
			array(
				'id'       => 'po_1',
				'amount'   => 5013,
				'currency' => 'usd',
				'date'     => 1763078400000,
				'status'   => 'paid',
			)
		);

		$this->assertSame(
			array(
				'payout_id'     => 'po_1',
				'amount'        => 50.13,
				'currency_code' => 'USD',
				'payout_date'   => '2025-11-14T00:00:00+00:00',
				'status'        => 'paid',
			),
			$payout
		);
	}

	public function test_maps_a_charge_to_a_payment_keyed_on_its_charge_with_its_fee() {
		$payment = SellerLedger_WooPayments::map_payment(
			array(
				'transaction_id'   => 'txn_1',
				'charge_id'        => 'ch_1',
				'payment_id'       => 'pi_1',
				'type'             => 'charge',
				'amount'           => 5400,
				'fees'             => 187,
				'net_amount'       => 5213,
				'deposit_currency' => 'usd',
				'date'             => '2026-11-10 12:00:00',
				'order_id'         => 24,
			),
			'po_1',
			'USD'
		);

		$this->assertSame(
			array(
				'transaction_id'       => 'ch_1',
				'amount'               => 54.0,
				'fee_amount'           => 1.87,
				'currency_code'        => 'USD',
				'paid_at'              => '2026-11-10T12:00:00+00:00',
				'processor_charge_id'  => 'ch_1',
				'processor_payment_id' => 'pi_1',
				'payout_id'            => 'po_1',
			),
			$payment
		);
	}

	public function test_sends_a_refund_under_its_charge_with_unsigned_amounts() {
		$transaction = array(
			'transaction_id' => 'txn_r1',
			'charge_id'      => 'ch_1',
			'type'           => 'refund',
			'amount'         => -2000,
			'fees'           => 0,
			'net_amount'     => -2000,
			'date'           => '2026-11-11 09:30:00',
		);

		$refund = SellerLedger_WooPayments::map_refund( $transaction, 'po_2', 'USD' );

		$this->assertSame( 'ch_1', SellerLedger_WooPayments::payment_transaction_id( $transaction ) );
		$this->assertSame(
			array(
				'transaction_id' => 'txn_r1',
				'amount'         => 20.0,
				'fee_amount'     => 0,
				'currency_code'  => 'USD',
				'paid_at'        => '2026-11-11T09:30:00+00:00',
				'payout_id'      => 'po_2',
			),
			$refund
		);
	}

	public function test_counts_a_fee_given_back_on_a_refund() {
		$refund = SellerLedger_WooPayments::map_refund(
			array( 'transaction_id' => 'txn_r2', 'amount' => -2000, 'net_amount' => -1950, 'date' => '2026-11-11 09:30:00' ),
			'po_2',
			'USD'
		);

		$this->assertSame( 0.5, $refund['fee_amount'] );
	}

	public function test_books_the_processors_own_fee_to_commissions_and_fees() {
		$fee = SellerLedger_WooPayments::map_other(
			array( 'transaction_id' => 'txn_f1', 'type' => 'fee', 'amount' => -500, 'net_amount' => -500, 'date' => '2026-11-12 00:00:00' ),
			'po_2',
			'USD',
			array( 'commissions_and_fees' => 'cat-fees', 'uncategorized_expense' => 'cat-exp' ),
			'conn-2'
		);

		$this->assertSame(
			array(
				'connection_id'    => 'conn-2',
				'transaction_id'   => 'txn_f1',
				'transaction_date' => '2026-11-12T00:00:00+00:00',
				'transacted_with'  => 'WooPayments',
				'description'      => 'WooPayments fee',
				'amount'           => -5.0,
				'currency_code'    => 'USD',
				'category_id'      => 'cat-fees',
				'payout_id'        => 'po_2',
			),
			$fee
		);
	}

	public function test_books_a_dispute_and_its_reversal_as_uncategorized() {
		$categories = array( 'uncategorized_expense' => 'cat-exp', 'uncategorized_income' => 'cat-inc' );
		$dispute    = SellerLedger_WooPayments::map_other(
			array( 'transaction_id' => 'txn_d1', 'type' => 'dispute', 'amount' => -5400, 'fees' => 1500, 'net_amount' => -6900, 'order_id' => 24, 'date' => '2026-11-12 00:00:00' ),
			'po_2',
			'USD',
			$categories,
			'conn-2'
		);
		$reversal   = SellerLedger_WooPayments::map_other(
			array( 'transaction_id' => 'txn_d2', 'type' => 'dispute_reversal', 'amount' => 6900, 'net_amount' => 6900, 'date' => '2026-11-20 00:00:00' ),
			'po_3',
			'USD',
			$categories,
			'conn-2'
		);

		$this->assertSame( -69.0, $dispute['amount'] );
		$this->assertSame( 'cat-exp', $dispute['category_id'] );
		$this->assertSame( 'WooPayments dispute for order 24', $dispute['description'] );
		$this->assertSame( 69.0, $reversal['amount'] );
		$this->assertSame( 'cat-inc', $reversal['category_id'] );
	}

	public function test_sends_a_failed_payout_only_when_it_was_sent_before() {
		$this->assertTrue( SellerLedger_WooPayments::sendable( 'paid', false ) );
		$this->assertTrue( SellerLedger_WooPayments::sendable( 'in_transit', false ) );
		$this->assertFalse( SellerLedger_WooPayments::sendable( 'failed', false ) );
		$this->assertTrue( SellerLedger_WooPayments::sendable( 'failed', true ) );
		$this->assertFalse( SellerLedger_WooPayments::sendable( 'pending', true ) );
	}

	public function test_creates_what_seller_ledger_does_not_have_and_updates_what_it_does() {
		$calls  = array();
		$update = function () use ( &$calls ) {
			$calls[] = 'update';
			throw new SellerLedger\Exception( '404 – Record not found', 404 );
		};
		$create = function () use ( &$calls ) {
			$calls[] = 'create';
			return 'created';
		};

		$this->assertSame( 'created', SellerLedger_WooPayments::create_or_update( $update, $create ) );
		$this->assertSame( array( 'update', 'create' ), $calls );
		$this->assertSame(
			'updated',
			SellerLedger_WooPayments::create_or_update(
				function () {
					return 'updated';
				},
				$create
			)
		);
	}

	public function test_lets_any_other_error_through() {
		$this->expectException( SellerLedger\Exception::class );

		SellerLedger_WooPayments::create_or_update(
			function () {
				throw new SellerLedger\Exception( '406 – amount cannot be less than the payment\'s refunds', 406 );
			},
			function () {
				return 'created';
			}
		);
	}

	public function test_keeps_zero_decimal_currencies_whole() {
		$this->assertSame( 5400.0, SellerLedger_WooPayments::to_major( 5400, 'jpy' ) );
		$this->assertSame( 54.0, SellerLedger_WooPayments::to_major( 5400, 'USD' ) );
	}

	public function test_collects_pages_until_one_comes_back_short() {
		$pages = array( 1 => array( 'a', 'b' ), 2 => array( 'c' ) );

		$rows = SellerLedger_WooPayments::collect_pages(
			function ( $page ) use ( $pages ) {
				return $pages[ $page ];
			},
			2
		);

		$this->assertSame( array( 'a', 'b', 'c' ), $rows );
	}

	public function test_collects_nothing_when_a_later_page_fails() {
		$pages = array( 1 => array( 'a', 'b' ), 2 => null );

		$rows = SellerLedger_WooPayments::collect_pages(
			function ( $page ) use ( $pages ) {
				return $pages[ $page ];
			},
			2
		);

		$this->assertNull( $rows );
	}

	private function payouts_dated( ...$days ) {
		return array_map(
			function ( $day ) {
				return array(
					'id'   => 'po_' . $day,
					'date' => strtotime( $day . ' 00:00:00 UTC' ) * 1000,
				);
			},
			$days
		);
	}

	public function test_keeps_the_payouts_paid_within_the_import_dates() {
		$payouts = $this->payouts_dated( '2026-07-01', '2026-06-30', '2026-06-01', '2026-05-31' );

		$kept = SellerLedger_WooPayments::dated_between( $payouts, strtotime( '2026-06-01 00:00:00 UTC' ), strtotime( '2026-06-30 23:59:59 UTC' ) );

		$this->assertSame( array( 'po_2026-06-30', 'po_2026-06-01' ), array_column( $kept, 'id' ) );
	}

	public function test_an_import_reads_on_while_a_full_page_is_all_before_its_end() {
		$payouts = array_fill( 0, SellerLedger_WooPayments::PAYOUT_PAGE_SIZE, $this->payouts_dated( '2026-06-30' )[0] );

		$this->assertFalse( SellerLedger_WooPayments::last_import_page( $payouts, strtotime( '2026-06-30 23:59:59 UTC' ) ) );
	}

	public function test_an_import_stops_at_a_short_page() {
		$this->assertTrue( SellerLedger_WooPayments::last_import_page( $this->payouts_dated( '2026-06-10' ), strtotime( '2026-06-30 23:59:59 UTC' ) ) );
	}

	public function test_an_import_stops_at_a_page_reaching_past_its_end() {
		$payouts   = array_fill( 0, SellerLedger_WooPayments::PAYOUT_PAGE_SIZE - 1, $this->payouts_dated( '2026-06-10' )[0] );
		$payouts[] = $this->payouts_dated( '2026-07-01' )[0];

		$this->assertTrue( SellerLedger_WooPayments::last_import_page( $payouts, strtotime( '2026-06-30 23:59:59 UTC' ) ) );
	}

	public function test_puts_a_payouts_payments_before_its_refunds_and_fees() {
		$sorted = SellerLedger_WooPayments::payments_first(
			array(
				array( 'transaction_id' => 'r1', 'type' => 'refund' ),
				array( 'transaction_id' => 'c1', 'type' => 'charge' ),
				array( 'transaction_id' => 'f1', 'type' => 'fee' ),
				array( 'transaction_id' => 'p1', 'type' => 'payment' ),
			)
		);

		$this->assertSame( array( 'c1', 'p1', 'r1', 'f1' ), array_column( $sorted, 'transaction_id' ) );
	}

	private function refund_client( $payment_found ) {
		return new class( $payment_found ) {
			public $calls = array();
			private $payment_found;

			public function __construct( $payment_found ) {
				$this->payment_found = $payment_found;
			}

			public function updatePaymentRefund( $connection_id, $payment_id, $id, $refund ) {
				$this->calls[] = 'update ' . $payment_id . ' ' . $id;
				throw new SellerLedger\Exception( 'not found', 404 );
			}

			public function createPaymentRefund( $connection_id, $payment_id, $refund ) {
				$this->calls[] = 'create ' . $payment_id;
				if ( ! $this->payment_found ) {
					throw new SellerLedger\Exception( 'payment not found', 404 );
				}
			}

			public function deleteTransaction( $id ) {
				$this->calls[] = 'delete transaction ' . $id;
				throw new SellerLedger\Exception( 'not found', 404 );
			}
		};
	}

	private function refund_transaction() {
		return array(
			'transaction_id' => 'txn_r1',
			'charge_id'      => 'ch_1',
			'type'           => 'refund',
			'amount'         => -1000,
			'fees'           => 0,
			'net_amount'     => -1000,
			'date'           => '2026-11-11 09:30:00',
		);
	}

	public function test_a_refund_sent_under_its_payment_clears_a_copy_sent_before_the_payment_was_there() {
		$client = $this->refund_client( true );

		$this->assertTrue( SellerLedger_WooPayments::send_refund( $client, 'conn', $this->refund_transaction(), 'po_2', 'USD' ) );
		$this->assertSame( array( 'update ch_1 txn_r1', 'create ch_1', 'delete transaction txn_r1' ), $client->calls );
	}

	public function test_a_refund_whose_payment_is_not_there_is_left_to_be_sent_as_a_transaction() {
		$client = $this->refund_client( false );

		$this->assertFalse( SellerLedger_WooPayments::send_refund( $client, 'conn', $this->refund_transaction(), 'po_2', 'USD' ) );
		$this->assertSame( array( 'update ch_1 txn_r1', 'create ch_1' ), $client->calls );
	}
}
