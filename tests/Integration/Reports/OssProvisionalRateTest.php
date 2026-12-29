<?php

namespace Vatright\Tests\Integration\Reports;

use Vatright\Domain\Scheme;
use Vatright\Ledger\Fx;
use Vatright\Ledger\Schema;
use Vatright\Registry\HttpTransport;
use Vatright\Reports\EcSalesList;
use Vatright\Reports\IntrastatReport;
use Vatright\Reports\OssReport;
use Vatright\Reports\ReportPeriod;
use Vatright\Reports\ReportsScreen;
use Vatright\Reports\RestController;
use RuntimeException;
use WP_REST_Request;

require_once __DIR__ . '/ReportsTestCase.php';

class OssProvisionalRateTest extends ReportsTestCase {

	/** @var OssReport */
	private $report;

	/** @var ReportsScreen */
	private $screen;

	/** @var string */
	private $quoted;

	public function set_up() {
		parent::set_up();
		// What the ECB answers for days it has not published.
		$offline      = new class() implements HttpTransport {
			public function request( string $method, string $url, string $body = '', array $headers = array(), int $timeout = 5 ): array {
				return array(
					'status' => 404,
					'body'   => '',
					'error'  => '',
				);
			}
		};
		$this->report = new OssReport( new Fx( $offline ) );
		$this->screen = new ReportsScreen( $this->report, new EcSalesList(), new IntrastatReport() );
		$this->quoted = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array();
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	private function publish( string $currency, float $rate ): void {
		global $wpdb;
		$wpdb->replace(
			Schema::fx_table(),
			array(
				'currency'  => $currency,
				'rate_date' => $this->quoted,
				'rate'      => $rate,
			)
		);
	}

	private function sell_today( string $place, float $net, float $percent, string $currency ): void {
		$this->sell(
			Scheme::OSS_DESTINATION,
			'goods',
			$place,
			$net,
			$percent,
			array(
				'currency' => $currency,
				'created'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	private function current_quarter(): ReportPeriod {
		return ReportPeriod::quarter( (int) gmdate( 'Y' ), (int) ceil( (int) gmdate( 'n' ) / 3 ) );
	}

	private function render(): string {
		ob_start();
		try {
			$this->screen->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function test_an_unpublished_period_end_rate_uses_the_latest_one_as_provisional(): void {
		$this->publish( 'PLN', 4.0 );
		$this->sell_today( 'DE', 100, 19, 'PLN' );
		$this->sell_today( 'FR', 100, 20, 'EUR' );

		$report = $this->report->build_for( $this->current_quarter() );

		$this->assertSame( 25.0, $report['rows'][0]['taxable'] );
		$this->assertTrue( $report['rows'][0]['provisional'] );
		$this->assertArrayNotHasKey( 'provisional', $report['rows'][1] );
		$this->assertSame( $this->quoted, $report['rates'][0]['rate_date'] );
		$this->assertTrue( $report['rates'][0]['provisional'] );
		$this->assertStringContainsString( 'Provisional', (string) wp_json_encode( OssReport::csv( $report )[1] ) );

		$html = $this->render();
		$this->assertStringContainsString( '25.00 (provisional)', $html );
		$this->assertStringContainsString( 'is not available yet', $html );
		$this->assertStringContainsString( '>100.00<', $html );
		$this->assertStringContainsString( 'EC Sales List', $html );
		$this->assertStringContainsString( 'INTRASTAT dispatches', $html );
		$this->assertStringContainsString( 'vatright_export_oss', $html );
		$this->assertStringContainsString( 'vatright_export_orders', $html );
	}

	public function test_a_currency_with_no_rate_at_all_blanks_only_its_own_figures(): void {
		$this->sell_today( 'DE', 100, 19, 'GBP' );
		$this->sell_today( 'FR', 100, 20, 'EUR' );

		$report = $this->report->build_for( $this->current_quarter() );

		$this->assertNull( $report['rows'][0]['taxable'] );
		$this->assertNull( $report['rows'][0]['vat'] );
		$this->assertSame( 100.0, $report['rows'][1]['taxable'] );

		$html = $this->render();
		$this->assertStringContainsString( 'No ECB rate is available for GBP', $html );
		$this->assertStringContainsString( 'Not available', $html );
		$this->assertStringContainsString( '>100.00<', $html );
		$this->assertStringContainsString( 'EC Sales List', $html );
		$this->assertStringContainsString( 'vatright_export_orders', $html );
		$this->assertStringNotContainsString( 'vatright_export_oss', $html );
	}

	public function test_rest_reports_an_unavailable_rate(): void {
		$this->sell_today( 'DE', 100, 19, 'GBP' );
		$request = new WP_REST_Request( 'GET', '/vatright/v1/reports/oss' );
		$request->set_query_params(
			array(
				'year'     => (int) gmdate( 'Y' ),
				'quarter'  => (int) ceil( (int) gmdate( 'n' ) / 3 ),
				'currency' => 'EUR',
			)
		);

		$response = ( new RestController( $this->report, new EcSalesList(), new IntrastatReport() ) )->oss( $request );

		$this->assertWPError( $response );
		$this->assertSame( 502, $response->get_error_data()['status'] );
	}

	public function test_the_oss_export_stops_when_a_rate_is_missing(): void {
		$this->sell_today( 'DE', 100, 19, 'GBP' );
		$_POST                = array();
		$_REQUEST['_wpnonce'] = wp_create_nonce( ReportsScreen::NONCE );
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message ) {
					throw new RuntimeException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput
				};
			}
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The OSS return cannot be exported: no ECB rate is available for GBP.' );
		$this->screen->export_oss();
	}
}
