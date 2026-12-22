<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

class SL_Test_Fields {
	private $fields;

	public function __construct( $fields ) {
		$this->fields = $fields;
	}

	public function __get( $name ) {
		return $this->fields[ $name ];
	}

	public function __call( $name, $args ) {
		return $this->fields[ preg_replace( '/^get_/', '', $name ) ] ?? '';
	}
}

class SL_Test_Shipping extends SL_Test_Fields {
	public function get_tax_status() {
		return $this->tax_status;
	}
}

class TaxRequestTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		$countries = new SL_Test_Fields( array( 'base_country' => 'US', 'base_state' => 'WA', 'base_postcode' => '98101', 'base_city' => 'Seattle' ) );
		Functions\when( 'WC' )->justReturn( (object) array( 'countries' => $countries ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function customer( $fields = array() ) {
		return new SL_Test_Fields( $fields + array( 'shipping_country' => 'US', 'shipping_state' => 'TX', 'shipping_postcode' => '78701', 'shipping_city' => 'Austin' ) );
	}

	private function product( $name, $sku, $taxable = true ) {
		return new SL_Test_Fields( array( 'name' => $name, 'sku' => $sku, 'is_taxable' => $taxable ) );
	}

	private function shipping( $cost, $tax_status = 'taxable', $method_id = 'flat_rate' ) {
		return new SL_Test_Shipping( array( 'cost' => $cost, 'total' => $cost, 'tax_status' => $tax_status, 'method_id' => $method_id ) );
	}

	private function cart( $items, $fees = array(), $shipping = array() ) {
		return new class( $items, $fees, $shipping ) {
			private $items;
			private $fees;
			private $shipping;

			public function __construct( $items, $fees, $shipping ) {
				$this->items    = $items;
				$this->fees     = $fees;
				$this->shipping = $shipping;
			}

			public function get_cart() {
				return $this->items;
			}

			public function get_fees() {
				return $this->fees;
			}

			public function get_shipping_methods() {
				return $this->shipping;
			}
		};
	}

	private function widget_cart( $shipping = null ) {
		return $this->cart(
			array( 'abc' => array( 'data' => $this->product( 'Widget', 'W-1' ), 'quantity' => 2, 'line_subtotal' => 100.0, 'line_total' => 90.0 ) ),
			array(),
			array( 0 => $shipping ?? $this->shipping( 10 ) )
		);
	}

	public function test_sends_what_each_line_and_shipping_cost_after_discounts() {
		$request = SellerLedger_Tax_Request::from_cart( $this->widget_cart(), $this->customer() );

		$this->assertSame(
			array(
				'transaction_date'         => gmdate( 'Y-m-d' ),
				'currency_code'            => 'USD',
				'ship_to_country_code'     => 'US',
				'ship_to_state'            => 'TX',
				'ship_to_zip'              => '78701',
				'ship_to_city'             => 'Austin',
				'total_amount'             => 100.0,
				'items_subtotal'           => 90.0,
				'shipping_amount'          => 10.0,
				'discount_amount'          => 0.0,
				'tax_amount'               => 0,
				'marketplace_remitted_tax' => false,
				'items'                    => array(
					array( 'id' => '1', 'product_name' => 'Widget', 'sku' => 'W-1', 'quantity' => 2, 'item_amount' => 90.0, 'total_amount' => 90.0 ),
				),
			),
			$request->to_params()
		);
		$this->assertSame( 'abc', $request->line_keys()['1'] );
		$this->assertSame( 0, $request->shipping_key() );
	}

	public function test_an_order_builds_the_same_request_as_its_cart() {
		$order = new SL_Test_Fields(
			array(
				'date_created'      => new DateTime(),
				'currency'          => 'USD',
				'shipping_country'  => 'US',
				'shipping_state'    => 'TX',
				'shipping_postcode' => '78701',
				'shipping_city'     => 'Austin',
				'items'             => array( 41 => new SL_Test_Fields( array( 'name' => 'Widget', 'product' => $this->product( 'Widget', 'W-1' ), 'quantity' => 2, 'total' => '90', 'tax_status' => 'taxable' ) ) ),
				'fees'              => array(),
				'shipping_methods'  => array( 42 => $this->shipping( '10.00' ) ),
			)
		);

		$from_order = SellerLedger_Tax_Request::from_order( $order );

		$this->assertSame( SellerLedger_Tax_Request::from_cart( $this->widget_cart(), $this->customer() )->cache_key(), $from_order->cache_key() );
		$this->assertSame( 41, $from_order->line_keys()['1'] );
		$this->assertSame( 42, $from_order->shipping_key() );
	}

	public function test_leaves_out_what_the_store_marked_not_taxable() {
		$cart = $this->cart(
			array(
				'gift' => array( 'data' => $this->product( 'Gift card', 'G-1', false ), 'quantity' => 1, 'line_total' => 50.0 ),
				'mug'  => array( 'data' => $this->product( 'Mug', 'M-1' ), 'quantity' => 1, 'line_total' => 20.0 ),
			),
			array(
				'tip'  => (object) array( 'name' => 'Tip', 'total' => 5.0, 'taxable' => false ),
				'wrap' => (object) array( 'name' => 'Gift wrap', 'total' => 3.0, 'taxable' => true ),
			),
			array( $this->shipping( 10, 'none' ) )
		);

		$request = SellerLedger_Tax_Request::from_cart( $cart, $this->customer() );
		$params  = $request->to_params();

		$this->assertSame( array( 'Mug', 'Gift wrap' ), array_column( $params['items'], 'product_name' ) );
		$this->assertSame( 0.0, $params['shipping_amount'] );
		$this->assertNull( $request->shipping_key() );
		$this->assertSame( 'wrap', $request->line_keys()['2'] );
	}

	public function test_a_negative_fee_is_sent_as_a_discount() {
		$cart = $this->cart(
			array( 'mug' => array( 'data' => $this->product( 'Mug', 'M-1' ), 'quantity' => 1, 'line_total' => 20.0 ) ),
			array( 'off' => (object) array( 'name' => 'Loyalty', 'total' => -5.0, 'taxable' => true ) )
		);

		$params = SellerLedger_Tax_Request::from_cart( $cart, $this->customer() )->to_params();

		$this->assertCount( 1, $params['items'] );
		$this->assertSame( 5.0, $params['discount_amount'] );
		$this->assertSame( 15.0, $params['total_amount'] );
	}

	public function test_a_destination_needs_a_us_state_and_zip() {
		$cart = $this->widget_cart();

		$this->assertTrue( SellerLedger_Tax_Request::from_cart( $cart, $this->customer() )->has_destination() );
		$this->assertFalse( SellerLedger_Tax_Request::from_cart( $cart, $this->customer( array( 'shipping_postcode' => '' ) ) )->has_destination() );
		$this->assertFalse( SellerLedger_Tax_Request::from_cart( $cart, $this->customer( array( 'shipping_country' => 'CA' ) ) )->has_destination() );
	}

	public function test_uses_the_billing_address_without_a_shipping_one() {
		$customer = new SL_Test_Fields( array( 'billing_country' => 'US', 'billing_state' => 'NY', 'billing_postcode' => '10001' ) );

		$this->assertSame( 'NY', SellerLedger_Tax_Request::from_cart( $this->widget_cart(), $customer )->state() );
	}

	public function test_local_pickup_is_taxed_at_the_store() {
		$cart = $this->widget_cart( $this->shipping( 0, 'taxable', 'pickup_location' ) );

		$this->assertSame( 'WA', SellerLedger_Tax_Request::from_cart( $cart, $this->customer() )->state() );
	}

	public function test_free_shipping_carries_no_tax() {
		$this->assertNull( SellerLedger_Tax_Request::from_cart( $this->widget_cart( $this->shipping( 0 ) ), $this->customer() )->shipping_key() );
	}
}
