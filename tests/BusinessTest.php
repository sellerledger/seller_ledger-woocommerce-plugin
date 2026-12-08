<?php

use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

class BusinessTest extends TestCase {
	private $options;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		Functions\when( 'get_option' )->alias(
			function ( $name ) {
				return $this->options[ $name ] ?? false;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function load_with_start( $date ) {
		$integration = new class( $date ) {
			private $date;

			public function __construct( $date ) {
				$this->date = $date;
			}

			public function business_data() {
				return (object) array( 'data_syncable_start_date' => $this->date );
			}
		};
		$business    = new SellerLedger_Business( $integration );
		$business->load();
		return $business;
	}

	public function test_imports_when_first_connected() {
		$this->assertTrue( $this->load_with_start( '2026-09-10' )->needs_backfill() );
		$this->assertSame( '2026-09-10', $this->options[ SellerLedger_Business::SYNC_START_DATE_OPTION ] );
	}

	public function test_imports_when_the_start_moves_earlier() {
		$this->options[ SellerLedger_Business::SYNC_START_DATE_OPTION ] = '2026-09-10';

		$this->assertTrue( $this->load_with_start( '2026-06-01' )->needs_backfill() );
	}

	public function test_does_not_import_again_for_the_same_or_a_later_start() {
		$this->options[ SellerLedger_Business::SYNC_START_DATE_OPTION ] = '2026-09-10';

		$this->assertFalse( $this->load_with_start( '2026-09-10' )->needs_backfill() );
		$this->assertFalse( $this->load_with_start( '2026-10-01' )->needs_backfill() );
	}
}
