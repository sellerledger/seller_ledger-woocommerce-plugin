<?php
/**
 * Seller Ledger AJAX actions.
 *
 * @package SellerLedger_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class SellerLedger_AJAX {

	public function __construct() {
		add_action( 'wp_ajax_sellerledger_run_transaction_sync', array( $this, 'run_transaction_sync' ) );
	}

	public function run_transaction_sync() {
		check_admin_referer( 'sellerledger-transaction-sync', 'security' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'error' => __( 'You are not allowed to do that.', 'seller-ledger' ) ), 403 );
		}

		$format     = 'Y-m-d';
		$start_date = $this->parse_date( 'start_date', $format );
		$end_date   = $this->parse_date( 'end_date', $format );

		try {
			$started = SellerLedger()->transaction_sync->schedule_backfill( $start_date, $end_date );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'error' => $e->getMessage() ) );
		}

		if ( ! $started ) {
			wp_send_json_error( array( 'error' => __( 'An import is already running. Start another once it finishes.', 'seller-ledger' ) ) );
		}

		wp_send_json_success(
			array(
				'message' => SellerLedger_WooPayments::available()
					? __( 'Import started. Orders and refunds appear in the transaction history below as they are processed, and WooPayments payouts are sent after them.', 'seller-ledger' )
					: __( 'Import started. Orders and refunds appear in the transaction history below as they are processed.', 'seller-ledger' ),
			)
		);
	}

	private function parse_date( $key, $format ) {
		// Nonce is verified in run_transaction_sync() before this is called.
		if ( empty( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return current_time( $format );
		}

		$raw  = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$date = DateTime::createFromFormat( $format, $raw );

		return $date instanceof DateTime ? $date->format( $format ) : current_time( $format );
	}
}

new SellerLedger_AJAX();
