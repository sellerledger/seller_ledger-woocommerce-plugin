<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {}
}

class SL_Sync_Order extends WC_Order {
	public $id;
	public $created_via;
	public $payment_method;
	public $refunds;
	public $notes = array();

	public function __construct( $id, $created_via, $payment_method, $refunds = array() ) {
		$this->id             = $id;
		$this->created_via    = $created_via;
		$this->payment_method = $payment_method;
		$this->refunds        = $refunds;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_created_via() {
		return $this->created_via;
	}

	public function get_payment_method() {
		return $this->payment_method;
	}

	public function get_payment_method_title() {
		return 'Shopify Payments';
	}

	public function get_refunds() {
		return $this->refunds;
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}
}

class SL_Sync_Refund {
	public $id;

	public function __construct( $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}
}

class SL_Sync_Client {
	public $calls    = array();
	public $failures = array();

	public function deleteOrder( $connection_id, $id ) {
		return $this->call( 'order', $connection_id, $id );
	}

	public function deleteRefund( $connection_id, $id ) {
		return $this->call( 'refund', $connection_id, $id );
	}

	private function call( $kind, $connection_id, $id ) {
		$this->calls[] = array( $kind, $connection_id, $id );

		if ( isset( $this->failures[ "$kind:$id" ] ) ) {
			throw new SellerLedger\Exception( 'failed', $this->failures[ "$kind:$id" ] );
		}

		return null;
	}
}

class SL_Sync_Wpdb {
	public $prefix   = 'wp_';
	public $inserted = array();
	public $ids      = array();
	public $insert_id = 0;

	public function insert( $table, $data ) {
		$this->inserted[] = $data;
		$this->insert_id  = count( $this->inserted );
		return 1;
	}

	public function prepare( $sql, ...$args ) {
		return $sql;
	}

	public function get_col( $sql ) {
		return $this->ids;
	}

	public function get_var( $sql ) {
		return 0;
	}
}

class SL_Sync_Connection {
	public function get_connection_id() {
		return 'conn-1';
	}
}

class SL_Sync_Integration {
	public $connection;

	public function __construct() {
		$this->connection = new SL_Sync_Connection();
	}
}

class SL_Test_Order_Sources_Sync extends SellerLedger_Order_Sources_Sync {
	public $test_client;

	protected function client() {
		return $this->test_client;
	}
}

class OrderSourcesSyncTest extends TestCase {
	private $client;
	private $sync;
	private $options;
	private $scheduled;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();

		global $wpdb;
		$wpdb = new SL_Sync_Wpdb();

		$this->client            = new SL_Sync_Client();
		$this->sync              = new SL_Test_Order_Sources_Sync( new SL_Sync_Integration() );
		$this->sync->test_client = $this->client;
		$this->scheduled         = array();
		$this->options           = array(
			SellerLedger_Order_Sources::OPTION => array(
				'created_via'    => array(),
				'payment_method' => array( 'shopify_payments' ),
			),
		);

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
		Functions\when( 'wc_get_order' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function excluded_rows() {
		global $wpdb;

		return array_map(
			function ( $row ) {
				return array( $row['record_type'], $row['record_id'], $row['status'] );
			},
			$wpdb->inserted
		);
	}

	public function test_removes_the_order_and_its_refunds_and_marks_them_excluded() {
		$order = new SL_Sync_Order( 41, 'rest-api', 'shopify_payments', array( new SL_Sync_Refund( 52 ) ) );

		$this->assertTrue( $this->sync->remove( $order, $this->client, 1 ) );

		$this->assertSame( array( array( 'order', 'conn-1', 41 ), array( 'refund', 'conn-1', 52 ) ), $this->client->calls );
		$this->assertSame( array( array( 'order', 41, 'excluded' ), array( 'refund', 52, 'excluded' ) ), $this->excluded_rows() );
		$this->assertSame( array( 'Removed from Seller Ledger: orders paid with Shopify Payments (shopify_payments) are not sent.' ), $order->notes );
	}

	public function test_an_order_seller_ledger_never_had_counts_as_removed() {
		$this->client->failures['order:41'] = 404;
		$order                              = new SL_Sync_Order( 41, 'rest-api', 'shopify_payments' );

		$this->assertTrue( $this->sync->remove( $order, $this->client, 1 ) );
		$this->assertSame( array( array( 'order', 41, 'excluded' ) ), $this->excluded_rows() );
	}

	public function test_a_failed_removal_is_retried_and_nothing_is_marked() {
		$this->client->failures['refund:52'] = 500;
		$order                               = new SL_Sync_Order( 41, 'rest-api', 'shopify_payments', array( new SL_Sync_Refund( 52 ) ) );

		$this->assertFalse( $this->sync->remove( $order, $this->client, 2 ) );

		$this->assertSame( array(), $this->excluded_rows() );
		$this->assertSame( array( array( SellerLedger_Order_Sources_Sync::REMOVE_ORDER_HOOK, array( 41, 3 ) ) ), $this->scheduled );
		$this->assertSame( array(), $order->notes );
	}

	public function test_the_last_failed_attempt_leaves_a_note_and_stops() {
		$this->client->failures['order:41'] = 500;
		$order                              = new SL_Sync_Order( 41, 'rest-api', 'shopify_payments' );

		$this->assertFalse( $this->sync->remove( $order, $this->client, SellerLedger_Order_Sources_Sync::MAX_ATTEMPTS ) );

		$this->assertSame( array(), $this->scheduled );
		$this->assertSame( array( 'Could not remove this order from Seller Ledger: failed' ), $order->notes );
	}

	public function test_only_not_found_is_ignored() {
		SellerLedger_Order_Sources_Sync::delete_ignoring_missing(
			function () {
				throw new SellerLedger\Exception( 'gone', 404 );
			}
		);

		$this->expectException( SellerLedger\Exception::class );
		SellerLedger_Order_Sources_Sync::delete_ignoring_missing(
			function () {
				throw new SellerLedger\Exception( 'down', 503 );
			}
		);
	}

	private function start( $remove, $send ) {
		SellerLedger_Order_Sources_Sync::start(
			array(
				'created_via'    => array(),
				'payment_method' => array(),
			),
			$this->options[ SellerLedger_Order_Sources::OPTION ],
			array(
				'remove' => $remove,
				'send'   => $send,
			)
		);
	}

	public function test_starting_schedules_only_the_jobs_with_work() {
		$this->start( 103, 0 );

		$this->assertSame( array( array( SellerLedger_Order_Sources_Sync::REMOVE_HOOK, array( 1, 0 ) ) ), $this->scheduled );
		$this->assertSame( 103, SellerLedger_Order_Sources_Sync::progress()['remove']['total'] );
	}

	public function test_a_page_removes_excluded_orders_skips_sent_ones_and_finishes() {
		global $wpdb;
		$wpdb->ids = array( 41, 42 );
		$orders    = array(
			41 => new SL_Sync_Order( 41, 'rest-api', 'shopify_payments' ),
			42 => new SL_Sync_Order( 42, 'checkout', 'stripe' ),
		);
		Functions\when( 'wc_get_order' )->alias(
			function ( $id ) use ( $orders ) {
				return $orders[ $id ] ?? false;
			}
		);
		$this->start( 1, 0 );
		$this->scheduled = array();

		$this->sync->remove_page( 1, 0 );

		$this->assertSame( array( array( 'order', 'conn-1', 41 ) ), $this->client->calls );
		$this->assertSame( array(), $this->scheduled );
		$this->assertNull( SellerLedger_Order_Sources_Sync::progress() );
	}

	public function test_a_full_page_schedules_the_next_one_after_its_last_id() {
		global $wpdb;
		$wpdb->ids = range( 1, SellerLedger_Order_Sources_Sync::PAGE_SIZE );
		$this->start( 5, 0 );
		$this->scheduled = array();

		$this->sync->remove_page( 1, 0 );

		$this->assertSame( array( array( SellerLedger_Order_Sources_Sync::REMOVE_HOOK, array( 1, SellerLedger_Order_Sources_Sync::PAGE_SIZE ) ) ), $this->scheduled );
	}

	public function test_a_job_from_an_older_change_stops() {
		global $wpdb;
		$wpdb->ids = array( 41 );
		$this->start( 1, 0 );
		$this->start( 1, 0 );
		$this->scheduled = array();

		$this->sync->remove_page( 1, 0 );

		$this->assertSame( array(), $this->client->calls );
		$this->assertSame( array(), $this->scheduled );
	}
}
