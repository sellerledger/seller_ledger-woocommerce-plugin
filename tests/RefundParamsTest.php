<?php

use PHPUnit\Framework\TestCase;

class RefundParamsTest extends TestCase {

	private function params( $total, $shipping, $tax ) {
		$refund = ( new ReflectionClass( SellerLedger_Transaction_Refund::class ) )->newInstanceWithoutConstructor();
		$order  = new class( $total, $shipping, $tax ) {
			private $total;
			private $shipping;
			private $tax;

			public function __construct( $total, $shipping, $tax ) {
				$this->total    = $total;
				$this->shipping = $shipping;
				$this->tax      = $tax;
			}

			public function get_total() {
				return $this->total;
			}

			public function get_shipping_total() {
				return $this->shipping;
			}

			public function get_total_tax() {
				return $this->tax;
			}

			public function get_items() {
				return array();
			}

			public function get_fees() {
				return array();
			}

			public function __call( $name, $args ) {
				return '';
			}
		};

		$parent = new class() {
			public function __call( $name, $args ) {
				return '';
			}
		};

		foreach ( array( 'order' => $order, 'parent_order' => $parent ) as $name => $value ) {
			$property = new ReflectionProperty( $refund, $name );
			$property->setAccessible( true );
			$property->setValue( $refund, $value );
		}

		return $refund->build_params();
	}

	public function test_a_shipping_refund_does_not_count_shipping_and_tax_twice() {
		$this->assertSame( 0.0, abs( $this->params( '-11.06', '-10', '-1.06' )['items_subtotal'] ) );
	}

	public function test_a_refund_of_an_amount_is_all_items() {
		$this->assertSame( -25.0, $this->params( '-25', '0', '0' )['items_subtotal'] );
	}
}
