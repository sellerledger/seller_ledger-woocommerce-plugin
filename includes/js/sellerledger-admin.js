jQuery( document ).ready(
	function ( $ ) {
		var SellerLedgerAdmin = ( function ( $ ) {
			var setup = function () {
				$( 'button.js-sellerledger-transaction-sync' )
					.off( 'click', instigateSync )
					.on( 'click', instigateSync );

				$( 'a.sellerledger-disconnect' )
					.off( 'click', confirmDisconnect )
					.on( 'click', confirmDisconnect );

				if ( $( '.sellerledger-order-sources' ).length ) {
					$( 'form#mainform' )
						.off( 'submit', confirmOrderSources )
						.on( 'submit', confirmOrderSources );
				}
			};

			var allows = function ( pair, excluded, alwaysSent ) {
				if ( alwaysSent.indexOf( pair.payment_method ) !== -1 ) {
					return true;
				}

				return excluded.created_via.indexOf( pair.created_via ) === -1 &&
					excluded.payment_method.indexOf( pair.payment_method ) === -1;
			};

			var nextExcluded = function ( sources ) {
				var next = { created_via: [], payment_method: [] };

				$.each(
					next,
					function ( list ) {
						var shown = [];

						$( '.sellerledger-order-sources input[type=checkbox][data-list=' + list + ']' ).each(
							function () {
								shown.push( this.value );

								if ( ! this.checked && ! this.disabled ) {
									next[ list ].push( this.value );
								}
							}
						);

						$.each(
							sources.excluded[ list ],
							function ( i, value ) {
								if ( shown.indexOf( value ) === -1 ) {
									next[ list ].push( value );
								}
							}
						);
					}
				);

				return next;
			};

			var countLabel = function ( count, strings ) {
				return ( 1 === count ? strings[0] : strings[1] ).replace( '%d', count );
			};

			var confirmOrderSources = function ( e ) {
				var sources = $( '.sellerledger-order-sources' ).data( 'sources' );
				var next    = nextExcluded( sources );
				var remove  = 0;
				var send    = 0;

				$.each(
					sources.pairs,
					function ( i, pair ) {
						var was  = allows( pair, sources.excluded, sources.always_sent );
						var will = allows( pair, next, sources.always_sent );

						if ( ! will ) {
							remove += pair.in_ledger;
						} else if ( ! was ) {
							send += pair.orders - pair.in_ledger;
						}
					}
				);

				if ( 0 === remove && 0 === send ) {
					return;
				}

				var lines = [];
				if ( remove > 0 ) {
					lines.push( countLabel( remove, sellerledger_admin_data.order_sources_remove ) );
				}
				if ( send > 0 ) {
					lines.push( countLabel( send, sellerledger_admin_data.order_sources_send ) );
				}

				if ( ! window.confirm( lines.join( ' ' ) ) ) {
					e.preventDefault();
				}
			};

			var confirmDisconnect = function ( e ) {
				if ( ! window.confirm( sellerledger_admin_data.disconnect_confirm ) ) {
					e.preventDefault();
				}
			};

			var instigateSync = function ( e ) {
				e.preventDefault();

				var button = $( e.currentTarget );
				var status = $( '.js-sellerledger-sync-status' );

				button.prop( 'disabled', true );
				status.text( 'Starting import…' );

				$.ajax(
					{
						method: 'POST',
						dataType: 'json',
						url: sellerledger_admin_data.ajax_url,
						data: {
							action: 'sellerledger_run_transaction_sync',
							security: sellerledger_admin_data.transaction_sync_nonce,
							start_date: $( 'input#start_date' ).val(),
							end_date: $( 'input#end_date' ).val()
						}
					}
				).done(
					function ( response ) {
						if ( response && response.success ) {
							status.text( response.data.message );
						} else {
							status.text( ( response && response.data && response.data.error ) || 'Something went wrong.' );
						}
					}
				).fail(
					function () {
						status.text( 'Something went wrong. Please try again.' );
					}
				).always(
					function () {
						button.prop( 'disabled', false );
					}
				);
			};

			return {
				setup: setup
			};
		}( jQuery ) );

		SellerLedgerAdmin.setup();
	}
);
