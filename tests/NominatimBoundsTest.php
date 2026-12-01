<?php
/**
 * #180: the authenticated reverse-geocoding route rejects coordinates outside
 * the geographic range with a 400, before any request to Nominatim.
 */

class NominatimBoundsTest extends WP_UnitTestCase {

	/** @var int Upstream requests seen. */
	private $upstream = 0;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->upstream = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->upstream;
				return new WP_Error( 'stopped_by_test' );
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function reverse( $lat, $lng ) {
		$request = new WP_REST_Request( 'GET', '/wpd/v1/nominatim/reverse' );
		$request->set_query_params(
			array(
				'lat' => $lat,
				'lng' => $lng,
			)
		);
		return rest_do_request( $request );
	}

	public function test_a_latitude_above_90_is_rejected_without_an_upstream_request() {
		$response = $this->reverse( 91, 6.9 );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 0, $this->upstream, 'no Nominatim request for an invalid latitude (#180)' );
	}

	public function test_a_longitude_below_minus_180_is_rejected_without_an_upstream_request() {
		$response = $this->reverse( 50.9, -180.5 );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 0, $this->upstream );
	}

	public function test_the_edge_values_are_accepted() {
		$response = $this->reverse( 90, 180 );

		$this->assertNotSame( 400, $response->get_status(), 'the bounds are inclusive' );
	}
}
