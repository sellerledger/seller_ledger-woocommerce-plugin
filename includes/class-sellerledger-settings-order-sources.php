<?php
/**
 * The Order sources section of the Seller Ledger settings tab.
 *
 * @package SellerLedger_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class SellerLedger_Settings_Order_Sources {

	const SECTION = 'order_sources';

	private $business;

	public function __construct( $business ) {
		$this->business = $business;
	}

	public function render() {
		$start_date = $this->business->sync_start_date();
		$pairs      = SellerLedger_Order_Sources::pairs( $start_date );
		$excluded   = SellerLedger_Order_Sources::excluded();
		$by_creator = SellerLedger_Order_Sources::rows( $pairs, 'created_via' );
		$by_method  = SellerLedger_Order_Sources::rows( $pairs, 'payment_method' );

		echo '<h3>' . esc_html__( 'Order sources', 'seller-ledger' ) . '</h3>';
		echo '<p>' . esc_html__( 'Choose which orders are sent to Seller Ledger, by where each order came from. An order is sent when both how it was created and how it was paid are checked. Unchecking removes those orders from Seller Ledger; checking them again sends them back.', 'seller-ledger' ) . '</p>';

		$this->render_progress();

		if ( empty( $pairs ) ) {
			/* translators: %s: earliest date orders are sent from */
			echo '<p>' . esc_html( sprintf( __( 'There are no paid orders since %s yet.', 'seller-ledger' ), $start_date ) ) . '</p>';
			return;
		}

		$data = array(
			'pairs'       => array_map(
				function ( $pair ) {
					return array(
						'created_via'    => (string) $pair['created_via'],
						'payment_method' => (string) $pair['payment_method'],
						'orders'         => (int) $pair['orders'],
						'in_ledger'      => (int) $pair['in_ledger'],
					);
				},
				$pairs
			),
			'excluded'    => $excluded,
			'always_sent' => array_values(
				array_filter(
					array_keys( $by_method ),
					function ( $value ) {
						return SellerLedger_Order_Sources::always_sent( $value );
					}
				)
			),
		);

		echo '<div class="sellerledger-order-sources" data-sources="' . esc_attr( wp_json_encode( $data ) ) . '">';

		echo '<h4>' . esc_html__( 'Created by', 'seller-ledger' ) . '</h4>';
		$this->render_table( 'created_via', $by_creator, $excluded['created_via'] );

		echo '<h4>' . esc_html__( 'Paid with', 'seller-ledger' ) . '</h4>';
		$this->render_table( 'payment_method', $by_method, $excluded['payment_method'] );

		echo '</div>';
	}

	private function render_progress() {
		$progress = SellerLedger_Order_Sources_Sync::progress();

		if ( ! $progress ) {
			return;
		}

		$lines = array();

		if ( $progress['remove']['done'] < $progress['remove']['total'] ) {
			/* translators: 1: orders removed so far, 2: orders to remove */
			$lines[] = sprintf( __( 'Removing orders from Seller Ledger: %1$s of %2$s.', 'seller-ledger' ), number_format_i18n( $progress['remove']['done'] ), number_format_i18n( $progress['remove']['total'] ) );
		}

		if ( $progress['send']['done'] < $progress['send']['total'] ) {
			/* translators: 1: orders queued so far, 2: orders to send */
			$lines[] = sprintf( __( 'Sending orders to Seller Ledger: %1$s of %2$s queued.', 'seller-ledger' ), number_format_i18n( $progress['send']['done'] ), number_format_i18n( $progress['send']['total'] ) );
		}

		foreach ( $lines as $line ) {
			echo '<p class="sellerledger-status-warning">' . esc_html( $line ) . '</p>';
		}
	}

	private function render_table( $field, $rows, $excluded ) {
		?>
		<table class="widefat striped sellerledger-order-sources-table">
			<thead>
				<tr>
					<th class="check-column"><?php esc_html_e( 'Send', 'seller-ledger' ); ?></th>
					<th><?php echo esc_html( 'created_via' === $field ? __( 'Created by', 'seller-ledger' ) : __( 'Paid with', 'seller-ledger' ) ); ?></th>
					<th><?php esc_html_e( 'Orders', 'seller-ledger' ); ?></th>
					<th><?php esc_html_e( 'First order', 'seller-ledger' ); ?></th>
					<th><?php esc_html_e( 'Last order', 'seller-ledger' ); ?></th>
					<th><?php esc_html_e( 'In Seller Ledger', 'seller-ledger' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$value       = $row['value'];
					$always_sent = 'payment_method' === $field && SellerLedger_Order_Sources::always_sent( $value );
					$checked     = $always_sent || ! in_array( $value, $excluded, true );
					$label       = 'created_via' === $field
						? SellerLedger_Order_Sources::created_via_label( $value )
						: SellerLedger_Order_Sources::payment_method_label( $value, $row['title'] );
					$channel     = 'payment_method' === $field ? SellerLedger_Order_Sources::other_channel( $value ) : '';
					$input_id    = 'sellerledger-source-' . $field . '-' . md5( $value );
					?>
					<tr>
						<th class="check-column">
							<input type="hidden" name="sellerledger_shown_<?php echo esc_attr( $field ); ?>[]" value="<?php echo esc_attr( $value ); ?>">
							<input type="checkbox" id="<?php echo esc_attr( $input_id ); ?>" name="sellerledger_send_<?php echo esc_attr( $field ); ?>[]" value="<?php echo esc_attr( $value ); ?>" data-list="<?php echo esc_attr( $field ); ?>" <?php checked( $checked ); ?> <?php disabled( $always_sent ); ?>>
						</th>
						<td>
							<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
							<?php if ( $always_sent ) : ?>
								<p class="description"><?php esc_html_e( 'Always sent: WooPayments payouts are matched against every payment in them, so these orders are needed to reconcile them.', 'seller-ledger' ); ?></p>
							<?php elseif ( '' !== $channel ) : ?>
								<p class="description">
									<?php
									/* translators: %s: sales channel name, e.g. eBay */
									echo esc_html( sprintf( __( 'These may be sales Seller Ledger already imports from your %s connection.', 'seller-ledger' ), $channel ) );
									?>
								</p>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?></td>
						<td><?php echo esc_html( self::date_label( $row['first_date'] ) ); ?></td>
						<td><?php echo esc_html( self::date_label( $row['last_date'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['in_ledger'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Save the selection and start the jobs that bring Seller Ledger in line with it. WooCommerce
	 * checks the settings nonce and the user's capability before it calls this.
	 */
	public function save() {
		$old  = SellerLedger_Order_Sources::excluded();
		$next = SellerLedger_Order_Sources::next_excluded( $old, self::posted( 'shown' ), self::posted( 'send' ) );

		if ( $next === $old ) {
			return;
		}

		SellerLedger_Order_Sources::save_excluded( $next );

		$changes = SellerLedger_Order_Sources::changes( SellerLedger_Order_Sources::pairs( $this->business->sync_start_date() ), $old, $next );
		SellerLedger_Order_Sources_Sync::start( $old, $next, $changes );
	}

	private static function posted( $kind ) {
		$values = array();

		foreach ( SellerLedger_Order_Sources::LISTS as $field ) {
			$key = 'sellerledger_' . $kind . '_' . $field;
			// WooCommerce verified the settings nonce before calling save().
			$raw              = isset( $_POST[ $key ] ) ? (array) wp_unslash( $_POST[ $key ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
			$values[ $field ] = array_map( 'sanitize_text_field', $raw );
		}

		return $values;
	}

	private static function date_label( $gmt ) {
		$timestamp = strtotime( $gmt . ' UTC' );
		return $timestamp ? date_i18n( get_option( 'date_format' ), $timestamp ) : '';
	}
}
