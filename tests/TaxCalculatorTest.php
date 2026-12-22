<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

class TaxCalculatorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function integration( $reachable = true, $states = array( 'TX' => 'Texas' ) ) {
		return new class( $reachable, $states ) {
			private $reachable;
			private $states;

			public function __construct( $reachable, $states ) {
				$this->reachable = $reachable;
				$this->states    = $states;
			}

			public function nexus_reachable() {
				return $this->reachable;
			}

			public function nexus_states() {
				return $this->states;
			}
		};
	}

	private function request( $shipping = true, $country = 'US' ) {
		$request = new SellerLedger_Tax_Request( array( 'country' => $country, 'state' => 'TX', 'zip' => '78701', 'city' => 'Austin' ), 'USD', '2026-01-01' );
		$this->call( $request, 'add_line', array( 'mug', 'Mug', 'M-1', 1, 100 ) );
		$this->call( $request, 'add_line', array( 'shirt', 'Shirt', 'S-1', 1, 50 ) );

		if ( $shipping ) {
			$this->call( $request, 'add_shipping', array( 0, 10 ) );
		}

		return $request;
	}

	private function call( $object, $method, $args ) {
		$ref = new ReflectionMethod( $object, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( $object, $args );
	}

	private function response( $order_fee = 0 ) {
		return json_decode(
			json_encode(
				array(
					'has_nexus'         => true,
					'rate'              => 0.05,
					'amount_to_collect' => 8.8 + $order_fee,
					'breakdown'         => array(
						'shipping'   => array( 'tax_collectable' => 0.8 ),
						'order'      => array( 'tax_collectable' => $order_fee ),
						'line_items' => array(
							array( 'id' => '1', 'tax_collectable' => 8 ),
							array( 'id' => '2', 'tax_collectable' => 0 ),
						),
					),
				)
			)
		);
	}

	private function tax_for( $request, $response = false, $integration = null ) {
		Functions\when( 'get_transient' )->justReturn( $response );

		return $this->call( new SellerLedger_Tax_Calculator( $integration ?? $this->integration() ), 'tax_for', array( $request ) );
	}

	public function test_each_line_and_shipping_gets_the_tax_that_was_returned() {
		$tax = $this->tax_for( $this->request(), $this->response() );

		$this->assertSame( array( 'mug' => 8.0, 'shirt' => 0.0 ), $tax['lines'] );
		$this->assertSame( 0.8, $tax['shipping'] );
		$this->assertSame( 0, $tax['shipping_key'] );
		$this->assertSame( 8.8, $tax['total'] );
	}

	public function test_a_fee_on_the_whole_order_goes_with_shipping() {
		$tax = $this->tax_for( $this->request(), $this->response( 0.28 ) );

		$this->assertEqualsWithDelta( 1.08, $tax['shipping'], 0.0001 );
		$this->assertEqualsWithDelta( $tax['total'], array_sum( $tax['lines'] ) + $tax['shipping'], 0.0001 );
	}

	public function test_a_fee_on_the_whole_order_goes_with_the_first_line_when_nothing_ships() {
		$response                                       = $this->response( 0.28 );
		$response->breakdown->shipping->tax_collectable = 0;

		$tax = $this->tax_for( $this->request( false ), $response );

		$this->assertEqualsWithDelta( 8.28, $tax['lines']['mug'], 0.0001 );
		$this->assertSame( 0.0, $tax['shipping'] );
	}

	public function test_no_tax_in_a_state_the_store_does_not_collect_in() {
		$tax = $this->tax_for( $this->request(), false, $this->integration( true, array( 'WA' => 'Washington' ) ) );

		$this->assertSame( array(), $tax['lines'] );
		$this->assertSame( 0.0, $tax['total'] );
	}

	public function test_no_tax_when_seller_ledger_finds_no_nexus() {
		$this->assertSame( 0.0, $this->tax_for( $this->request(), (object) array( 'has_nexus' => false ) )['total'] );
	}

	public function test_woocommerce_rates_stand_outside_the_us() {
		$this->assertNull( $this->tax_for( $this->request( true, 'CA' ) ) );
	}

	public function test_woocommerce_rates_stand_when_the_states_cannot_be_loaded() {
		$this->assertNull( $this->tax_for( $this->request(), false, $this->integration( false ) ) );
	}

	public function test_a_response_missing_a_line_is_not_complete() {
		$calculator = new SellerLedger_Tax_Calculator( $this->integration() );
		$short      = $this->response();
		$old        = $this->response();
		array_pop( $short->breakdown->line_items );
		unset( $old->breakdown->shipping );

		$this->assertTrue( $this->call( $calculator, 'complete', array( $this->request(), $this->response() ) ) );
		$this->assertFalse( $this->call( $calculator, 'complete', array( $this->request(), $short ) ) );
		$this->assertFalse( $this->call( $calculator, 'complete', array( $this->request(), $old ) ) );
	}
}
