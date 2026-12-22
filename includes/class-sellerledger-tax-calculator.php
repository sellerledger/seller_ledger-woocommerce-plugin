<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class SellerLedger_Tax_Calculator {

	const RATE_ID_OPTION = 'sellerledger-tax-rate-id';
	const CACHE_TTL      = 900;
	const NEXUS_HOOK     = 'sellerledger_refresh_nexus';
	const NEXUS_INTERVAL = 3600;
	const GROUP_NAME     = 'sellerledger_group';

	const ORDER_EDIT_ACTIONS = array(
		'woocommerce_add_order_fee',
		'woocommerce_add_coupon_discount',
		'woocommerce_remove_order_coupon',
		'woocommerce_remove_order_item',
	);

	private $integration;
	private $cart_tax = null;
	private $order_addresses;
	private $results       = array();
	private $recalculating = false;

	public static function init( $integration ) {
		$instance = new self( $integration );
		$instance->add_hooks();
		return $instance;
	}

	public function __construct( $integration ) {
		$this->integration     = $integration;
		$this->order_addresses = new WeakMap();
	}

	public function enabled() {
		return $this->integration->token->valid()
			&& $this->integration->connection->has_connection()
			&& SellerLedger_Settings::realtime_tax_enabled()
			&& function_exists( 'wc_tax_enabled' )
			&& wc_tax_enabled();
	}

	public function add_hooks() {
		if ( ! $this->enabled() ) {
			if ( $this->misconfigured() ) {
				add_action( 'admin_notices', array( $this, 'tax_disabled_notice' ) );
			}
			return;
		}

		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( self::NEXUS_HOOK, array( $this->integration, 'refresh_nexus_states' ) );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'apply_to_cart' ), 5, 1 );
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( $this, 'apply_to_shipping_item' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'stamp_order' ), 10, 2 );
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this, 'remember_order_address' ), 5, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'apply_to_order' ), 10, 2 );
	}

	/**
	 * Refresh the states the store collects in hourly, so a shopper never waits for them.
	 */
	public static function schedule() {
		if ( ! as_has_scheduled_action( self::NEXUS_HOOK ) ) {
			as_schedule_recurring_action( time() + self::NEXUS_INTERVAL, self::NEXUS_INTERVAL, self::NEXUS_HOOK, array(), self::GROUP_NAME );
		}
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::NEXUS_HOOK, array(), self::GROUP_NAME );
		}
	}

	private function misconfigured() {
		return is_admin()
			&& SellerLedger_Settings::realtime_tax_enabled()
			&& function_exists( 'wc_tax_enabled' )
			&& ! wc_tax_enabled();
	}

	public function tax_disabled_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Seller Ledger real-time sales tax is turned on, but WooCommerce tax calculation is disabled. Enable taxes under WooCommerce > Settings > General for it to take effect.', 'seller-ledger' );
		echo '</p></div>';
	}

	/**
	 * Put the tax Seller Ledger returned on a cart whose totals WooCommerce has just worked out.
	 * WooCommerce's own tax stays in place when Seller Ledger has no answer.
	 *
	 * @param WC_Cart $cart Cart with its line, shipping and fee totals set.
	 */
	public function apply_to_cart( $cart ) {
		$this->cart_tax = null;

		if ( ! $cart instanceof WC_Cart || $cart->is_empty() || WC()->customer->get_is_vat_exempt() ) {
			return;
		}

		$tax = $this->tax_for( SellerLedger_Tax_Request::from_cart( $cart, WC()->customer ) );

		if ( is_null( $tax ) ) {
			return;
		}

		$this->cart_tax = $tax;
		$items_tax      = 0.0;
		$fees_tax       = 0.0;
		$contents       = $cart->get_cart_contents();
		$before_tax     = (float) $cart->get_total( 'edit' ) - (float) $cart->get_total_tax();

		foreach ( $contents as $key => $item ) {
			$amount = $tax['lines'][ $key ] ?? 0.0;
			$taxes  = $this->taxes( $amount );

			$contents[ $key ]['line_tax']          = $amount;
			$contents[ $key ]['line_subtotal_tax'] = $amount;
			$contents[ $key ]['line_tax_data']     = array(
				'subtotal' => $taxes,
				'total'    => $taxes,
			);

			$items_tax += $amount;
		}

		foreach ( $cart->get_fees() as $key => $fee ) {
			$fee->tax      = $tax['lines'][ $key ] ?? 0.0;
			$fee->tax_data = $this->taxes( $fee->tax );
			$fees_tax     += $fee->tax;
		}

		$cart->set_cart_contents( $contents );
		$cart->set_subtotal_tax( $items_tax );
		$cart->set_discount_tax( 0 );
		$cart->set_cart_contents_tax( $items_tax );
		$cart->set_cart_contents_taxes( $this->taxes( $items_tax ) );
		$cart->set_fee_tax( $fees_tax );
		$cart->set_fee_taxes( $this->taxes( $fees_tax ) );
		$cart->set_shipping_tax( $tax['shipping'] );
		$cart->set_shipping_taxes( $this->taxes( $tax['shipping'] ) );
		$cart->set_total_tax( $tax['total'] );
		$cart->set_total( max( 0, round( $before_tax + $tax['total'], wc_get_price_decimals() ) ) );
	}

	/**
	 * WooCommerce copies an order's shipping tax from the shipping rate, which still holds the
	 * store's own rates.
	 *
	 * @param WC_Order_Item_Shipping $item        Shipping line being added to the order.
	 * @param int|string             $package_key Key of the package it ships.
	 */
	public function apply_to_shipping_item( $item, $package_key ) {
		if ( is_null( $this->cart_tax ) ) {
			return;
		}

		$item->set_taxes( array( 'total' => $this->shipping_taxes( $this->cart_tax, $package_key ) ) );
	}

	/**
	 * The admin order screen recalculates for the address on the form, which may not be saved.
	 *
	 * @param array             $args  Address WooCommerce was asked to calculate for, if any.
	 * @param WC_Abstract_Order $order Order being calculated.
	 */
	public function remember_order_address( $args, $order ) {
		$this->order_addresses[ $order ] = (array) $args;
	}

	public function apply_to_order( $and_taxes, $order ) {
		if ( $this->recalculating || ! $order instanceof WC_Order ) {
			return;
		}

		$calculated = isset( $this->order_addresses[ $order ] );

		// WooCommerce leaves tax out when items, fees or coupons are edited in the admin.
		if ( ! $and_taxes && ! $calculated ) {
			if ( ! $this->is_order_edit_request() ) {
				return;
			}

			$this->recalculating = true;
			try {
				$order->calculate_taxes();
				$order->calculate_totals( false );
			} finally {
				$this->recalculating = false;
			}
		}

		$address = $this->order_addresses[ $order ] ?? array();
		unset( $this->order_addresses[ $order ] );

		/**
		 * WooCommerce filter for orders exempt from tax.
		 *
		 * @since 0.4.0
		 */
		if ( apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
			return;
		}

		$tax = $this->tax_for( SellerLedger_Tax_Request::from_order( $order, $address ) );

		if ( is_null( $tax ) ) {
			return;
		}

		$before_tax = (float) $order->get_total( 'edit' ) - (float) $order->get_cart_tax( 'edit' ) - (float) $order->get_shipping_tax( 'edit' );

		foreach ( $order->get_items() as $key => $item ) {
			$taxes = $this->taxes( $tax['lines'][ $key ] ?? 0.0 );
			$item->set_taxes(
				array(
					'total'    => $taxes,
					'subtotal' => $taxes,
				)
			);
		}

		foreach ( $order->get_fees() as $key => $fee ) {
			$fee->set_taxes( array( 'total' => $this->taxes( $tax['lines'][ $key ] ?? 0.0 ) ) );
		}

		foreach ( $order->get_shipping_methods() as $key => $method ) {
			$method->set_taxes( array( 'total' => $this->shipping_taxes( $tax, $key ) ) );
		}

		$order->set_discount_tax( 0 );
		$order->update_taxes();
		$order->set_total( round( $before_tax + $tax['total'], wc_get_price_decimals() ) );
	}

	private function is_order_edit_request() {
		if ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) {
			return false;
		}

		// WooCommerce verifies the order-item nonce before this runs; we only
		// read the action name to scope live recalculation to order edits.
		$action = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return in_array( $action, self::ORDER_EDIT_ACTIONS, true );
	}

	/**
	 * The tax to charge, by cart or order key.
	 *
	 * @param SellerLedger_Tax_Request $request Request for the cart or order.
	 * @return array|null Null when WooCommerce's own rates should stand.
	 */
	private function tax_for( $request ) {
		if ( ! $request->has_destination() || ! $this->integration->nexus_reachable() ) {
			return null;
		}

		$nexus = $this->integration->nexus_states();

		if ( ! isset( $nexus[ $request->state() ] ) || ! $request->has_lines() ) {
			return $this->no_tax();
		}

		$result = $this->lookup( $request );

		if ( is_null( $result ) ) {
			return null;
		}

		if ( empty( $result->has_nexus ) ) {
			return $this->no_tax();
		}

		return $this->returned_tax( $request, $result );
	}

	private function no_tax() {
		return array(
			'lines'        => array(),
			'shipping'     => 0.0,
			'shipping_key' => null,
			'total'        => 0.0,
			'result'       => null,
		);
	}

	private function returned_tax( $request, $result ) {
		$keys  = $request->line_keys();
		$lines = array();

		foreach ( $result->breakdown->line_items as $line ) {
			$lines[ $keys[ $line->id ] ] = (float) $line->tax_collectable;
		}

		$shipping     = (float) $result->breakdown->shipping->tax_collectable;
		$shipping_key = $request->shipping_key();
		$order_fee    = (float) $result->breakdown->order->tax_collectable;

		// WooCommerce has nowhere to keep a fee charged on the whole order, such as Colorado's
		// retail delivery fee, so it goes with the shipping tax.
		if ( is_null( $shipping_key ) ) {
			$lines[ reset( $keys ) ] += $order_fee;
		} else {
			$shipping += $order_fee;
		}

		return array(
			'lines'        => $lines,
			'shipping'     => $shipping,
			'shipping_key' => $shipping_key,
			'total'        => (float) $result->amount_to_collect,
			'result'       => $result,
		);
	}

	private function lookup( $request ) {
		$cache_key = $request->cache_key();

		// Kept for the rest of the page load, failures included, because WooCommerce totals a
		// cart several times and each attempt could wait for the timeout.
		if ( ! array_key_exists( $cache_key, $this->results ) ) {
			$cached                      = get_transient( $cache_key );
			$this->results[ $cache_key ] = false === $cached ? $this->calculate( $request, $cache_key ) : $cached;
		}

		return $this->results[ $cache_key ];
	}

	private function calculate( $request, $cache_key ) {
		try {
			$client = SellerLedger_Integration::api_client( $this->integration->token->get() );
			$tax    = $client->calculateSalesTax(
				$request->to_params(),
				array(
					'timeout'         => 5,
					'connect_timeout' => 3,
				)
			);
		} catch ( SellerLedger\Exception $e ) {
			SellerLedger_Logger::warning( 'Sales tax calculation rejected: ' . $e->getMessage(), array( 'code' => $e->getCode() ) );
			return null;
		} catch ( \Throwable $e ) {
			SellerLedger_Logger::error( 'Sales tax calculation failed: ' . $e->getMessage() );
			return null;
		}

		if ( ! $this->complete( $request, $tax ) ) {
			SellerLedger_Logger::error( 'Sales tax calculation did not return the tax for every line.' );
			return null;
		}

		set_transient( $cache_key, $tax, self::CACHE_TTL );
		return $tax;
	}

	private function complete( $request, $tax ) {
		if ( isset( $tax->has_nexus ) && ! $tax->has_nexus ) {
			return true;
		}

		if ( ! isset( $tax->amount_to_collect, $tax->breakdown->line_items, $tax->breakdown->shipping->tax_collectable, $tax->breakdown->order->tax_collectable ) ) {
			return false;
		}

		$sent     = array_map( 'strval', array_keys( $request->line_keys() ) );
		$returned = array_map( 'strval', array_column( $tax->breakdown->line_items, 'id' ) );
		sort( $sent );
		sort( $returned );

		return $sent === $returned;
	}

	public function stamp_order( $order, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $data is part of the woocommerce_checkout_create_order action signature.
		if ( is_null( $this->cart_tax ) || is_null( $this->cart_tax['result'] ) ) {
			return;
		}

		$result = $this->cart_tax['result'];

		$order->update_meta_data( '_sellerledger_tax_source', 'realtime' );
		$order->update_meta_data( '_sellerledger_tax_rate', (string) $result->rate );
		$order->update_meta_data( '_sellerledger_amount_to_collect', (string) $result->amount_to_collect );
	}

	private function shipping_taxes( $tax, $key ) {
		$carries_tax = ! is_null( $tax['shipping_key'] ) && (string) $tax['shipping_key'] === (string) $key;

		return $this->taxes( $carries_tax ? $tax['shipping'] : 0.0 );
	}

	private function taxes( $amount ) {
		return $amount > 0 ? array( $this->rate_id() => $amount ) : array();
	}

	private function rate_id() {
		$id = get_option( self::RATE_ID_OPTION );

		if ( $id ) {
			return (int) $id;
		}

		$id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'Sales Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		update_option( self::RATE_ID_OPTION, $id );
		return (int) $id;
	}
}
