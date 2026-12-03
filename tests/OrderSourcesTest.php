<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

class SL_Source_Order {
	public $created_via;
	public $payment_method;
	public $payment_method_title;

	public function __construct( $created_via, $payment_method, $payment_method_title = '' ) {
		$this->created_via          = $created_via;
		$this->payment_method       = $payment_method;
		$this->payment_method_title = $payment_method_title;
	}

	public function get_created_via() {
		return $this->created_via;
	}

	public function get_payment_method() {
		return $this->payment_method;
	}

	public function get_payment_method_title() {
		return $this->payment_method_title;
	}
}

class OrderSourcesTest extends TestCase {
	private $none = array(
		'created_via'    => array(),
		'payment_method' => array(),
	);

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function excluding( $created_via = array(), $payment_method = array() ) {
		return array(
			'created_via'    => $created_via,
			'payment_method' => $payment_method,
		);
	}

	public function test_sends_every_order_until_something_is_unchecked() {
		$this->assertTrue( SellerLedger_Order_Sources::allows( 'checkout', 'stripe', $this->none ) );
		$this->assertTrue( SellerLedger_Order_Sources::allows( '', 'shopify_payments', $this->none ) );
	}

	public function test_an_unchecked_creator_or_payment_method_stops_the_order() {
		$excluded = $this->excluding( array( 'codisto' ), array( 'shopify_payments' ) );

		$this->assertFalse( SellerLedger_Order_Sources::allows( 'codisto', 'stripe', $excluded ) );
		$this->assertFalse( SellerLedger_Order_Sources::allows( 'checkout', 'shopify_payments', $excluded ) );
		$this->assertFalse( SellerLedger_Order_Sources::allows( 'codisto', 'shopify_payments', $excluded ) );
		$this->assertTrue( SellerLedger_Order_Sources::allows( 'checkout', 'stripe', $excluded ) );
	}

	public function test_an_order_with_no_creator_recorded_can_be_left_out() {
		$excluded = $this->excluding( array( '' ) );

		$this->assertFalse( SellerLedger_Order_Sources::allows( '', 'paypal', $excluded ) );
		$this->assertTrue( SellerLedger_Order_Sources::allows( 'checkout', 'paypal', $excluded ) );
	}

	public function test_woopayments_orders_are_sent_whatever_is_unchecked() {
		$excluded = $this->excluding( array( 'checkout' ), array( 'woocommerce_payments' ) );

		$this->assertTrue( SellerLedger_Order_Sources::allows( 'checkout', 'woocommerce_payments', $excluded ) );
		$this->assertTrue( SellerLedger_Order_Sources::allows( 'checkout', 'woocommerce_payments_affirm', $excluded ) );
		$this->assertFalse( SellerLedger_Order_Sources::allows( 'checkout', 'stripe', $excluded ) );
	}

	public function test_sends_reads_the_saved_selection() {
		Functions\when( 'get_option' )->justReturn( $this->excluding( array(), array( 'amazon' ) ) );

		$this->assertFalse( SellerLedger_Order_Sources::sends( new SL_Source_Order( 'rest-api', 'amazon' ) ) );
		$this->assertTrue( SellerLedger_Order_Sources::sends( new SL_Source_Order( 'rest-api', 'stripe' ) ) );
	}

	public function test_a_missing_or_malformed_option_sends_everything() {
		Functions\when( 'get_option' )->justReturn( 'garbage' );

		$this->assertSame( $this->none, SellerLedger_Order_Sources::excluded() );
	}

	public function test_saving_unchecks_what_was_shown_and_left_unchecked() {
		$next = SellerLedger_Order_Sources::next_excluded(
			$this->none,
			$this->excluding( array( 'checkout', 'codisto' ), array( 'stripe', 'shopify_payments', 'amazon' ) ),
			$this->excluding( array( 'checkout' ), array( 'stripe' ) )
		);

		$this->assertSame( $this->excluding( array( 'codisto' ), array( 'amazon', 'shopify_payments' ) ), $next );
	}

	public function test_saving_keeps_unchecked_values_the_screen_did_not_show() {
		$old  = $this->excluding( array( 'codisto' ), array( 'ebay_payments' ) );
		$next = SellerLedger_Order_Sources::next_excluded(
			$old,
			$this->excluding( array( 'checkout' ), array( 'stripe' ) ),
			$this->excluding( array( 'checkout' ), array( 'stripe' ) )
		);

		$this->assertSame( $old, $next );
	}

	public function test_checking_a_value_again_takes_it_off_the_list() {
		$next = SellerLedger_Order_Sources::next_excluded(
			$this->excluding( array(), array( 'amazon', 'shopify_payments' ) ),
			$this->excluding( array(), array( 'amazon', 'shopify_payments' ) ),
			$this->excluding( array(), array( 'amazon' ) )
		);

		$this->assertSame( $this->excluding( array(), array( 'shopify_payments' ) ), $next );
	}

	public function test_woopayments_cannot_be_unchecked() {
		$next = SellerLedger_Order_Sources::next_excluded(
			$this->none,
			$this->excluding( array(), array( 'woocommerce_payments', 'stripe' ) ),
			$this->excluding( array(), array( 'stripe' ) )
		);

		$this->assertSame( $this->none, $next );
	}

	private function pair( $created_via, $payment_method, $orders, $in_ledger ) {
		return array(
			'created_via'          => $created_via,
			'payment_method'       => $payment_method,
			'payment_method_title' => '',
			'orders'               => $orders,
			'in_ledger'            => $in_ledger,
			'first_date'           => '2023-01-19 10:00:00',
			'last_date'            => '2024-11-02 10:00:00',
		);
	}

	public function test_counts_what_a_change_removes_and_sends() {
		$pairs = array(
			$this->pair( 'checkout', 'stripe', 49, 49 ),
			$this->pair( 'rest-api', 'shopify_payments', 103, 103 ),
			$this->pair( 'rest-api', 'amazon', 62, 0 ),
		);

		$removing = SellerLedger_Order_Sources::changes( $pairs, $this->none, $this->excluding( array(), array( 'shopify_payments' ) ) );
		$this->assertSame(
			array(
				'remove' => 103,
				'send'   => 0,
			),
			$removing
		);

		$sending = SellerLedger_Order_Sources::changes( $pairs, $this->excluding( array(), array( 'amazon' ) ), $this->none );
		$this->assertSame(
			array(
				'remove' => 0,
				'send'   => 62,
			),
			$sending
		);
	}

	public function test_an_order_left_out_by_both_lists_is_counted_once() {
		$pairs = array( $this->pair( 'codisto', 'ebay_payments', 4, 4 ) );

		$changes = SellerLedger_Order_Sources::changes( $pairs, $this->none, $this->excluding( array( 'codisto' ), array( 'ebay_payments' ) ) );

		$this->assertSame( 4, $changes['remove'] );
	}

	public function test_sends_only_the_orders_not_already_in_seller_ledger() {
		$pairs = array( $this->pair( 'admin', 'cod', 10, 3 ) );

		$changes = SellerLedger_Order_Sources::changes( $pairs, $this->excluding( array( 'admin' ) ), $this->none );

		$this->assertSame( 7, $changes['send'] );
	}

	public function test_a_list_row_sums_its_pairs() {
		$pairs   = array(
			$this->pair( 'checkout', 'stripe', 30, 30 ),
			$this->pair( 'rest-api', 'stripe', 19, 10 ),
			$this->pair( 'rest-api', 'shopify_payments', 103, 103 ),
		);
		$pairs[] = array_merge( $this->pair( 'admin', 'stripe', 1, 0 ), array( 'payment_method_title' => 'Credit card (Stripe)', 'first_date' => '2022-12-01 00:00:00' ) );

		$rows = SellerLedger_Order_Sources::rows( $pairs, 'payment_method' );

		$this->assertSame( array( 'shopify_payments', 'stripe' ), array_keys( $rows ) );
		$this->assertSame( 50, $rows['stripe']['orders'] );
		$this->assertSame( 40, $rows['stripe']['in_ledger'] );
		$this->assertSame( 'Credit card (Stripe)', $rows['stripe']['title'] );
		$this->assertSame( '2022-12-01 00:00:00', $rows['stripe']['first_date'] );
		$this->assertSame( '2024-11-02 10:00:00', $rows['stripe']['last_date'] );
	}

	public function test_names_the_channel_a_payment_method_comes_from() {
		$this->assertSame( 'Shopify', SellerLedger_Order_Sources::other_channel( 'shopify_payments' ) );
		$this->assertSame( 'Shopify', SellerLedger_Order_Sources::other_channel( 'shop_pay_installments' ) );
		$this->assertSame( 'Amazon', SellerLedger_Order_Sources::other_channel( 'amazon' ) );
		$this->assertSame( 'eBay', SellerLedger_Order_Sources::other_channel( 'ebay_payments' ) );
		$this->assertSame( 'eBay', SellerLedger_Order_Sources::other_channel( 'eBay' ) );
		$this->assertSame( 'TikTok Shop', SellerLedger_Order_Sources::other_channel( 'tiktok' ) );
	}

	public function test_store_gateways_name_no_other_channel() {
		$this->assertSame( '', SellerLedger_Order_Sources::other_channel( 'amazon_pay' ) );
		$this->assertSame( '', SellerLedger_Order_Sources::other_channel( 'amazon_payments_advanced' ) );
		$this->assertSame( '', SellerLedger_Order_Sources::other_channel( 'stripe' ) );
		$this->assertSame( '', SellerLedger_Order_Sources::other_channel( 'ppcp-gateway' ) );
		$this->assertSame( '', SellerLedger_Order_Sources::other_channel( '' ) );
	}

	public function test_labels() {
		$this->assertSame( 'Store checkout', SellerLedger_Order_Sources::created_via_label( 'checkout' ) );
		$this->assertSame( 'Not recorded', SellerLedger_Order_Sources::created_via_label( '' ) );
		$this->assertSame( 'Created by: codisto', SellerLedger_Order_Sources::created_via_label( 'codisto' ) );
		$this->assertSame( 'Shopify Payments (shopify_payments)', SellerLedger_Order_Sources::payment_method_label( 'shopify_payments', 'Shopify Payments' ) );
		$this->assertSame( 'amazon', SellerLedger_Order_Sources::payment_method_label( 'amazon', '' ) );
		$this->assertSame( 'No payment method', SellerLedger_Order_Sources::payment_method_label( '', '' ) );
	}

	public function test_the_reason_names_the_payment_method_before_the_creator() {
		$excluded = $this->excluding( array( 'rest-api' ), array( 'shopify_payments' ) );

		$this->assertSame(
			'orders paid with Shopify Payments (shopify_payments) are not sent',
			SellerLedger_Order_Sources::reason( new SL_Source_Order( 'rest-api', 'shopify_payments', 'Shopify Payments' ), $excluded )
		);
		$this->assertSame(
			'orders from "Added through the WooCommerce REST API" are not sent',
			SellerLedger_Order_Sources::reason( new SL_Source_Order( 'rest-api', 'paypal', 'PayPal' ), $excluded )
		);
	}
}
