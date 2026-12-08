<?php
/**
 * PHPUnit bootstrap for plugin unit tests.
 *
 * These are isolated unit tests: WordPress and WooCommerce functions are stubbed
 * with brain/monkey, so no live WP runtime is required. They cover the pure logic
 * (request building, cache keys, rate-injection decisions) — the actual hook wiring
 * is verified manually in a real WooCommerce install.
 */

define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-cart-tax-request.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-tax-calculator.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-payments.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-woopayments.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-transaction.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-logger.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-transaction-order.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-transaction-refund.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-transaction-sync.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-order-sources.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-order-sources-sync.php';
require_once dirname( __DIR__ ) . '/includes/class-sellerledger-business.php';
