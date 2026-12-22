<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * A sales tax calculation request for a cart or an order.
 *
 * A cart and the order placed from it build the same request, so the order is charged the
 * tax the customer was shown without asking Seller Ledger again.
 */
class SellerLedger_Tax_Request {

	const SUPPORTED_COUNTRIES = array( 'US' );
	const PICKUP_METHODS      = array( 'local_pickup', 'pickup_location' );

	private $address;
	private $currency;
	private $date;
	private $lines        = array();
	private $shipping     = 0.0;
	private $shipping_key = null;
	private $discount     = 0.0;

	public static function from_cart( $cart, $customer ) {
		$methods = self::cart_shipping_methods( $cart );
		$request = new self( self::customer_address( $customer, $methods ), get_woocommerce_currency(), gmdate( 'Y-m-d' ) );

		foreach ( $cart->get_cart() as $key => $item ) {
			$product = $item['data'];

			if ( $product->is_taxable() ) {
				$request->add_line( $key, $product->get_name(), $product->get_sku(), $item['quantity'], $item['line_total'] );
			}
		}

		foreach ( $cart->get_fees() as $key => $fee ) {
			if ( $fee->taxable ) {
				$request->add_fee( $key, $fee->name, $fee->total );
			}
		}

		foreach ( $methods as $key => $rate ) {
			if ( self::shipping_rate_taxable( $rate ) ) {
				$request->add_shipping( $key, $rate->cost );
			}
		}

		return $request;
	}

	public static function from_order( $order, $address = array() ) {
		$created = $order->get_date_created();
		$request = new self(
			self::order_address( $order, $address ),
			$order->get_currency(),
			$created ? gmdate( 'Y-m-d', $created->getTimestamp() ) : gmdate( 'Y-m-d' )
		);

		foreach ( $order->get_items() as $key => $item ) {
			if ( self::order_item_taxable( $item ) ) {
				$product = $item->get_product();
				$request->add_line( $key, $item->get_name(), $product ? $product->get_sku() : '', $item->get_quantity(), $item->get_total() );
			}
		}

		foreach ( $order->get_fees() as $key => $fee ) {
			if ( self::order_item_taxable( $fee ) ) {
				$request->add_fee( $key, $fee->get_name(), $fee->get_total() );
			}
		}

		foreach ( $order->get_shipping_methods() as $key => $method ) {
			if ( ! method_exists( $method, 'get_tax_status' ) || 'taxable' === $method->get_tax_status() ) {
				$request->add_shipping( $key, $method->get_total() );
			}
		}

		return $request;
	}

	public function __construct( array $address, $currency, $date ) {
		$this->address  = $address;
		$this->currency = $currency;
		$this->date     = $date;
	}

	/**
	 * Whether the destination is complete enough to know if tax is due there.
	 */
	public function has_destination() {
		return in_array( $this->address['country'], self::SUPPORTED_COUNTRIES, true )
			&& '' !== $this->address['state']
			&& '' !== $this->address['zip'];
	}

	public function has_lines() {
		return ! empty( $this->lines );
	}

	public function state() {
		return $this->address['state'];
	}

	/**
	 * The cart or order key of each line, by the id the line was sent with.
	 */
	public function line_keys() {
		return array_column( $this->lines, 'key', 'id' );
	}

	/**
	 * The key of the shipping method that carries the shipping tax, or null when nothing
	 * taxable was charged for shipping.
	 */
	public function shipping_key() {
		return $this->shipping_key;
	}

	public function to_params() {
		$subtotal = array_sum( array_column( $this->lines, 'amount' ) );

		return array(
			'transaction_date'         => $this->date,
			'currency_code'            => $this->currency,
			'ship_to_country_code'     => $this->address['country'],
			'ship_to_state'            => $this->address['state'],
			'ship_to_zip'              => $this->address['zip'],
			'ship_to_city'             => $this->address['city'],
			'total_amount'             => round( $subtotal + $this->shipping - $this->discount, 2 ),
			'items_subtotal'           => round( $subtotal, 2 ),
			'shipping_amount'          => round( $this->shipping, 2 ),
			'discount_amount'          => round( $this->discount, 2 ),
			'tax_amount'               => 0,
			'marketplace_remitted_tax' => false,
			'items'                    => array_map(
				function ( $line ) {
					return array(
						'id'           => $line['id'],
						'product_name' => $line['name'],
						'sku'          => $line['sku'],
						'quantity'     => $line['quantity'],
						'item_amount'  => $line['amount'],
						'total_amount' => $line['amount'],
					);
				},
				$this->lines
			),
		);
	}

	public function cache_key() {
		return 'sellerledger_tax_' . md5( wp_json_encode( $this->to_params() ) );
	}

	private function add_line( $key, $name, $sku, $quantity, $amount ) {
		$this->lines[] = array(
			'key'      => $key,
			'id'       => (string) ( count( $this->lines ) + 1 ),
			'name'     => (string) $name,
			'sku'      => (string) $sku,
			'quantity' => (int) $quantity,
			'amount'   => round( (float) $amount, 2 ),
		);
	}

	/**
	 * A negative fee is how WooCommerce extensions take money off an order, so it is sent as
	 * a discount for Seller Ledger to spread over the lines.
	 *
	 * @param int|string $key    Cart or order key of the fee.
	 * @param string     $name   Name of the fee.
	 * @param float      $amount Amount of the fee.
	 */
	private function add_fee( $key, $name, $amount ) {
		if ( (float) $amount < 0 ) {
			$this->discount -= (float) $amount;
			return;
		}

		$this->add_line( $key, $name, '', 1, $amount );
	}

	private function add_shipping( $key, $amount ) {
		$this->shipping += (float) $amount;

		if ( is_null( $this->shipping_key ) && (float) $amount > 0 ) {
			$this->shipping_key = $key;
		}
	}

	private static function customer_address( $customer, $methods ) {
		foreach ( $methods as $rate ) {
			if ( in_array( $rate->get_method_id(), self::PICKUP_METHODS, true ) ) {
				return self::store_address();
			}
		}

		if ( '' !== (string) $customer->get_shipping_country() ) {
			return self::address( $customer->get_shipping_country(), $customer->get_shipping_state(), $customer->get_shipping_postcode(), $customer->get_shipping_city() );
		}

		return self::address( $customer->get_billing_country(), $customer->get_billing_state(), $customer->get_billing_postcode(), $customer->get_billing_city() );
	}

	private static function order_address( $order, $address ) {
		if ( ! empty( $address['country'] ) && ! empty( $address['state'] ) && ! empty( $address['postcode'] ) ) {
			return self::address( $address['country'], $address['state'], $address['postcode'], $address['city'] ?? '' );
		}

		foreach ( $order->get_shipping_methods() as $method ) {
			if ( in_array( $method->get_method_id(), self::PICKUP_METHODS, true ) ) {
				return self::store_address();
			}
		}

		if ( '' !== (string) $order->get_shipping_country() ) {
			return self::address( $order->get_shipping_country(), $order->get_shipping_state(), $order->get_shipping_postcode(), $order->get_shipping_city() );
		}

		if ( '' !== (string) $order->get_billing_country() ) {
			return self::address( $order->get_billing_country(), $order->get_billing_state(), $order->get_billing_postcode(), $order->get_billing_city() );
		}

		return self::store_address();
	}

	private static function store_address() {
		$countries = WC()->countries;

		return self::address( $countries->get_base_country(), $countries->get_base_state(), $countries->get_base_postcode(), $countries->get_base_city() );
	}

	private static function address( $country, $state, $zip, $city ) {
		return array(
			'country' => (string) $country,
			'state'   => (string) $state,
			'zip'     => (string) $zip,
			'city'    => (string) $city,
		);
	}

	private static function cart_shipping_methods( $cart ) {
		$methods = method_exists( $cart, 'get_shipping_methods' ) ? $cart->get_shipping_methods() : $cart->calculate_shipping();

		return is_array( $methods ) ? $methods : array();
	}

	private static function shipping_rate_taxable( $rate ) {
		if ( method_exists( $rate, 'get_tax_status' ) ) {
			return 'taxable' === $rate->get_tax_status();
		}

		$method = WC_Shipping_Zones::get_shipping_method( $rate->get_instance_id() );

		return ! $method || 'taxable' === $method->tax_status;
	}

	private static function order_item_taxable( $item ) {
		return 'taxable' === $item->get_tax_status() && '0' !== $item->get_tax_class();
	}
}
