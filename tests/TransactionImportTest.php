<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {}
}

if ( ! class_exists( 'WC_Payments' ) ) {
	class WC_Payments {}
}

class SL_Import_Business {
	public $needs_backfill = false;

	public function sync_start_date() {
		return '2026-01-01';
	}

	public function needs_backfill() {
		return $this->needs_backfill;
	}
}

class SL_Import_WooPayments {
	public $pages = array();
	public $calls = array();

	public function import_page( $start_date, $end_date, $page ) {
		$this->calls[] = array( $start_date, $end_date, $page );
		return array_key_exists( $page, $this->pages ) ? $this->pages[ $page ] : true;
	}
}

class SL_Import_Integration {
	public $business;
	public $woopayments;

	public function __construct() {
		$this->business    = new SL_Import_Business();
		$this->woopayments = new SL_Import_WooPayments();
	}
}

class SL_Test_Transaction_Sync extends SellerLedger_Transaction_Sync {
	public $queued = array();

	public function queue_order( $order_id ) {
		$this->queued[] = $order_id;
	}
}

class SL_Import_Order extends WC_Order {
	private $id;

	public function __construct( $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}
}

class TransactionImportTest extends TestCase {
	private $integration;
	private $sync;
	private $options;
	private $scheduled;
	private $pending;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->integration = new SL_Import_Integration();
		$this->sync        = new SL_Test_Transaction_Sync( $this->integration );
		$this->options     = array();
		$this->scheduled   = array();
		$this->pending     = false;

		Functions\when( 'get_option' )->alias(
			function ( $key, $fallback = false ) {
				return $this->options[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		Functions\when( 'current_time' )->justReturn( '2026-12-08' );
		Functions\when( 'as_has_scheduled_action' )->alias(
			function () {
				return $this->pending;
			}
		);
		Functions\when( 'as_enqueue_async_action' )->alias(
			function ( $hook, $args ) {
				$this->scheduled[] = array( 'now', $args );
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $time, $hook, $args ) {
				$this->scheduled[] = array( 'later', $args );
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function orders( $count ) {
		return array_map(
			function ( $id ) {
				return new SL_Import_Order( $id );
			},
			range( 1, $count )
		);
	}

	public function test_an_import_starts_with_the_first_page_of_orders() {
		$this->assertTrue( $this->sync->schedule_backfill( '2026-03-01', '2026-03-31' ) );

		$this->assertSame( array( array( 'now', array( '2026-03-01', '2026-03-31', 1, 'orders', 1 ) ) ), $this->scheduled );
	}

	public function test_an_import_does_not_start_while_another_is_running() {
		$this->pending = true;

		$this->assertFalse( $this->sync->schedule_backfill( '2026-03-01', '2026-03-31' ) );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_full_page_of_orders_is_followed_by_the_next_page() {
		Functions\when( 'wc_get_orders' )->justReturn( $this->orders( SellerLedger_Transaction_Sync::BACKFILL_PAGE_SIZE ) );

		$this->sync->run_backfill( '2026-03-01', '2026-03-31', 2 );

		$this->assertCount( SellerLedger_Transaction_Sync::BACKFILL_PAGE_SIZE, $this->sync->queued );
		$this->assertSame( array( array( 'now', array( '2026-03-01', '2026-03-31', 3, 'orders', 1 ) ) ), $this->scheduled );
	}

	public function test_the_last_page_of_orders_is_followed_by_the_payouts_for_the_same_dates() {
		Functions\when( 'wc_get_orders' )->justReturn( $this->orders( 3 ) );

		$this->sync->run_backfill( '2026-03-01', '2026-03-31', 4 );

		$this->assertSame( array( 1, 2, 3 ), $this->sync->queued );
		$this->assertSame( array( array( 'now', array( '2026-03-01', '2026-03-31', 1, 'woopayments', 1 ) ) ), $this->scheduled );
	}

	public function test_payouts_are_read_from_the_sync_start_at_the_earliest() {
		$this->sync->run_backfill( '2025-01-01', '2026-03-31', 1, 'woopayments' );

		$this->assertSame( array( array( '2026-01-01', '2026-03-31', 1 ) ), $this->integration->woopayments->calls );
	}

	public function test_a_page_of_payouts_that_is_not_the_last_is_followed_by_the_next() {
		$this->integration->woopayments->pages[2] = false;

		$this->sync->run_backfill( '2026-03-01', '2026-03-31', 2, 'woopayments' );

		$this->assertSame( array( array( 'now', array( '2026-03-01', '2026-03-31', 3, 'woopayments', 1 ) ) ), $this->scheduled );
	}

	public function test_the_last_page_of_payouts_ends_the_import() {
		$this->sync->run_backfill( '2026-03-01', '2026-03-31', 2, 'woopayments' );

		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_page_of_payouts_that_failed_is_tried_again_later() {
		$this->integration->woopayments->pages[2] = null;

		$this->sync->run_backfill( '2026-03-01', '2026-03-31', 2, 'woopayments', 3 );

		$this->assertSame( array( array( 'later', array( '2026-03-01', '2026-03-31', 2, 'woopayments', 4 ) ) ), $this->scheduled );
	}

	public function test_a_page_of_payouts_that_fails_on_its_last_attempt_stops_the_import() {
		$this->integration->woopayments->pages[2] = null;

		$this->sync->run_backfill( '2026-03-01', '2026-03-31', 2, 'woopayments', SellerLedger_Transaction_Sync::BACKFILL_ATTEMPTS );

		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_new_or_earlier_sync_start_replaces_any_queued_import_with_every_transaction_since() {
		$this->integration->business->needs_backfill = true;
		$this->pending                               = true;
		$unscheduled                                 = array();
		Functions\when( 'as_unschedule_all_actions' )->alias(
			function ( $hook, $args ) use ( &$unscheduled ) {
				$unscheduled[] = array( $hook, $args );
			}
		);

		$this->sync->initial_backfill();

		$this->assertSame( array( array( SellerLedger_Transaction_Sync::BACKFILL_HOOK, null ) ), $unscheduled );
		$this->assertSame( array( array( 'now', array( '2026-01-01', '2026-12-08', 1, 'orders', 1 ) ) ), $this->scheduled );
	}

	public function test_after_the_update_the_payouts_are_imported_once() {
		$this->options[ SellerLedger_Transaction_Sync::IMPORT_PAYOUTS ] = 'yes';

		$this->sync->initial_backfill();
		$this->sync->initial_backfill();

		$this->assertSame( array( array( 'now', array( '2026-01-01', '2026-12-08', 1, 'woopayments', 1 ) ) ), $this->scheduled );
	}
}
