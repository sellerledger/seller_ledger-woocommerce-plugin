<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

class SL_History_Business {
	public function sync_start_date() {
		return '2026-06-01';
	}
}

class SL_History_Integration {
	public $business;

	public function __construct() {
		$this->business = new SL_History_Business();
	}
}

class SL_History_WooPayments extends SellerLedger_WooPayments {
	public $pages      = array();
	public $fail_sends = false;
	public $sent       = array();

	protected function ready() {
		return 'conn-1';
	}

	protected function payouts_page( $page ) {
		return array_key_exists( $page, $this->pages ) ? $this->pages[ $page ] : array();
	}

	protected function send_payouts( $connection_id, $payouts ) {
		$this->sent = array_merge( $this->sent, array_column( $payouts, 'id' ) );
		return ! $this->fail_sends;
	}
}

class WooPaymentsHistoryTest extends TestCase {
	private $options;
	private $scheduled;
	private $woopayments;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options     = array();
		$this->scheduled   = array();
		$this->woopayments = new SL_History_WooPayments( new SL_History_Integration() );

		Functions\when( 'get_option' )->alias(
			function ( $key, $fallback = false ) {
				return $this->options[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'as_enqueue_async_action' )->alias(
			function ( $hook, $args ) {
				$this->scheduled[] = array( $hook, $args );
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $time, $hook, $args ) {
				$this->scheduled[] = array( $hook, $args );
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function page( $count, $last_day = '2026-11-30' ) {
		$payouts = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$payouts[] = array(
				'id'   => 'po_' . $i,
				'date' => ( strtotime( $last_day . ' 00:00:00 UTC' ) - $i * 86400 ) * 1000,
			);
		}
		return $payouts;
	}

	private function history_sent_back_to() {
		return $this->options[ SellerLedger_WooPayments::HISTORY_OPTION ] ?? null;
	}

	public function test_a_full_page_after_the_sync_start_is_sent_and_the_next_page_queued() {
		$this->woopayments->pages[2] = $this->page( SellerLedger_WooPayments::PAYOUT_PAGE_SIZE );

		$this->woopayments->sync_history( 2, 1 );

		$this->assertCount( SellerLedger_WooPayments::PAYOUT_PAGE_SIZE, $this->woopayments->sent );
		$this->assertSame( array( array( SellerLedger_WooPayments::HISTORY_HOOK, array( 3, 1 ) ) ), $this->scheduled );
		$this->assertNull( $this->history_sent_back_to() );
	}

	public function test_the_page_reaching_past_the_sync_start_sends_only_the_payouts_after_it_and_finishes() {
		$this->woopayments->pages[1] = $this->page( SellerLedger_WooPayments::PAYOUT_PAGE_SIZE, '2026-06-02' );

		$this->woopayments->sync_history( 1, 1 );

		$this->assertSame( array( 'po_0', 'po_1' ), $this->woopayments->sent );
		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( '2026-06-01', $this->history_sent_back_to() );
	}

	public function test_a_failed_page_is_tried_again_later() {
		$this->woopayments->pages[4]   = $this->page( 3 );
		$this->woopayments->fail_sends = true;

		$this->woopayments->sync_history( 4, 2 );

		$this->assertSame( array( array( SellerLedger_WooPayments::HISTORY_HOOK, array( 4, 3 ) ) ), $this->scheduled );
		$this->assertNull( $this->history_sent_back_to() );
	}

	public function test_a_page_that_cannot_be_read_on_its_last_attempt_stops_the_job_unfinished() {
		$this->woopayments->pages[4] = null;

		$this->woopayments->sync_history( 4, SellerLedger_WooPayments::HISTORY_ATTEMPTS );

		$this->assertSame( array(), $this->scheduled );
		$this->assertNull( $this->history_sent_back_to() );
	}

	public function test_a_last_page_that_cannot_be_sent_is_not_marked_finished() {
		$this->woopayments->pages[1]   = $this->page( 3 );
		$this->woopayments->fail_sends = true;

		$this->woopayments->sync_history( 1, SellerLedger_WooPayments::HISTORY_ATTEMPTS );

		$this->assertSame( array(), $this->scheduled );
		$this->assertNull( $this->history_sent_back_to() );
	}

	public function test_nothing_is_sent_once_history_reaches_the_sync_start() {
		$this->options[ SellerLedger_WooPayments::HISTORY_OPTION ] = '2026-06-01';
		$this->woopayments->pages[1]                               = $this->page( 3 );

		$this->woopayments->sync_history( 1, 1 );

		$this->assertSame( array(), $this->woopayments->sent );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_history_is_needed_again_when_the_sync_start_moves_earlier() {
		$this->assertTrue( SellerLedger_WooPayments::history_needed( '2026-06-01' ) );

		$this->options[ SellerLedger_WooPayments::HISTORY_OPTION ] = '2026-06-01';

		$this->assertFalse( SellerLedger_WooPayments::history_needed( '2026-06-01' ) );
		$this->assertFalse( SellerLedger_WooPayments::history_needed( '2026-08-01' ) );
		$this->assertTrue( SellerLedger_WooPayments::history_needed( '2026-03-01' ) );
	}
}
