<?php

use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'WC_Order_Refund' ) ) {
	class WC_Order_Refund {}
}

if ( ! class_exists( 'WC_Order_Item_Fee' ) ) {
	class WC_Order_Item_Fee {
		private $name;
		private $total;

		public function __construct( $name, $total ) {
			$this->name  = $name;
			$this->total = $total;
		}

		public function get_name() {
			return $this->name;
		}

		public function get_total() {
			return $this->total;
		}

		public function get_total_tax() {
			return 0;
		}
	}
}

trait SL_Fee_Order {
	public $values = array();

	public function get_items() {
		return array_merge( $this->values['items'], $this->values['fees'] );
	}

	public function get_fees() {
		return $this->values['fees'];
	}

	public function get_subtotal() {
		return $this->values['subtotal'];
	}

	public function get_discount_total() {
		return $this->values['discount'];
	}
}

class SL_Fee_Paid_Order {
	use SL_Fee_Order;
}

class SL_Fee_Refund extends WC_Order_Refund {
	use SL_Fee_Order;
}

class FeeDiscountTest extends TestCase {

	private function item( $subtotal, $total, $tax ) {
		return new class( $subtotal, $total, $tax ) {
			private $values;

			public function __construct( ...$values ) {
				$this->values = $values;
			}

			public function get_name() {
				return 'Widget';
			}

			public function get_product() {
				return null;
			}

			public function get_quantity() {
				return 1;
			}

			public function get_subtotal() {
				return $this->values[0];
			}

			public function get_total() {
				return $this->values[1];
			}

			public function get_total_tax() {
				return $this->values[2];
			}
		};
	}

	private function sent( $class, $order, $values ) {
		$order->values = $values;
		$transaction   = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
		$property      = new ReflectionProperty( $transaction, 'order' );
		$property->setAccessible( true );
		$property->setValue( $transaction, $order );
		$discount = new ReflectionMethod( $transaction, 'discount_total' );
		$discount->setAccessible( true );

		return array(
			'subtotal' => $transaction->items_subtotal(),
			'discount' => $discount->invoke( $transaction ),
			'items'    => $transaction->line_items_to_params(),
		);
	}

	public function test_a_negative_fee_is_a_discount_on_the_order() {
		$sent = $this->sent(
			SellerLedger_Transaction_Order::class,
			new SL_Fee_Paid_Order(),
			array( 'subtotal' => 100, 'discount' => 10, 'items' => array( $this->item( 100, 90, 7 ) ), 'fees' => array( new WC_Order_Item_Fee( 'Loyalty', -20 ), new WC_Order_Item_Fee( 'Gift wrap', 5 ) ) )
		);

		$this->assertSame( 105.0, $sent['subtotal'] );
		$this->assertSame( 30.0, $sent['discount'] );
		$this->assertSame( array( 'Widget', 'Gift wrap' ), array_column( $sent['items'], 'product_name' ) );
		$this->assertSame( $sent['subtotal'], array_sum( array_column( $sent['items'], 'item_amount' ) ) );
		$this->assertSame( 0.0, (float) array_sum( array_column( $sent['items'], 'discount_amount' ) ) );
		$this->assertSame( 107.0, $sent['items'][0]['total_amount'] );
	}

	public function test_a_coupon_stays_on_its_item_without_a_negative_fee() {
		$sent = $this->sent(
			SellerLedger_Transaction_Order::class,
			new SL_Fee_Paid_Order(),
			array( 'subtotal' => 100, 'discount' => 10, 'items' => array( $this->item( 100, 90, 7 ) ), 'fees' => array() )
		);

		$this->assertSame( 10.0, $sent['discount'] );
		$this->assertSame( 10.0, $sent['items'][0]['discount_amount'] );
		$this->assertSame( 97.0, $sent['items'][0]['total_amount'] );
	}

	public function test_refunding_a_negative_fee_lowers_the_refund() {
		$sent = $this->sent(
			SellerLedger_Transaction_Refund::class,
			new SL_Fee_Refund(),
			array( 'subtotal' => -100, 'discount' => 0, 'items' => array( $this->item( -100, -100, -7 ) ), 'fees' => array( new WC_Order_Item_Fee( 'Loyalty', 20 ), new WC_Order_Item_Fee( 'Gift wrap', -5 ) ) )
		);

		$this->assertSame( -105.0, $sent['subtotal'] );
		$this->assertSame( 20.0, $sent['discount'] );
		$this->assertCount( 2, $sent['items'] );
	}
}
