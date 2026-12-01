<?php
/**
 * #178: a repeated nearby lookup is served from cache, and coordinates that
 * round to the same 3 decimals share one entry.
 */

class NearbyCacheTest extends WP_UnitTestCase {

	/** @var int Upstream requests seen. */
	private $upstream = 0;

	public function set_up(): void {
		parent::set_up();
		update_option(
			'wpd_settings',
			array(
				'base_url' => 'https://dansal.example',
				'api_key'  => 'ak_test',
			)
		);
		set_transient( WPD_Api_Client::TOKEN_TRANSIENT, 'session-token', HOUR_IN_SECONDS );
		$this->upstream = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->upstream;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '[]',
				);
			}
		);
	}

	public function tear_down(): void {
		delete_option( 'wpd_settings' );
		delete_transient( WPD_Api_Client::TOKEN_TRANSIENT );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function nearby( $lat, $lon ) {
		$request = new WP_REST_Request( 'POST', '/wpd/v1/nearby' );
		$request->set_param( 'lat', $lat );
		$request->set_param( 'lon', $lon );
		return rest_do_request( $request );
	}

	public function test_a_repeated_lookup_makes_no_upstream_request() {
		$this->nearby( 50.9375, 6.9603 );
		$after_first = $this->upstream;

		$this->nearby( 50.9375, 6.9603 );

		$this->assertGreaterThan( 0, $after_first, 'the first lookup does reach dansal' );
		$this->assertSame( $after_first, $this->upstream, 'the second lookup is served from cache (#178)' );
	}

	public function test_coordinates_that_round_to_the_same_value_share_one_entry() {
		$this->nearby( 50.93751, 6.96031 );
		$after_first = $this->upstream;

		$this->nearby( 50.93749, 6.96029 );

		$this->assertSame( $after_first, $this->upstream, 'both round to 50.937 / 6.960' );
	}
}
