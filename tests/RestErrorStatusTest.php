<?php
/**
 * #185: a wpd/v1 REST error always carries an HTTP status. Transport
 * failures are 502, existing statuses pass through, and anything unknown
 * is 500 explicitly rather than by WordPress default.
 */

class RestErrorStatusTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'wpd_settings' );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function request_for( $route ) {
		return new WP_REST_Request( 'POST', $route );
	}

	private function status_of( WP_Error $error ) {
		return $error->get_error_data()['status'];
	}

	public function test_a_transport_failure_on_a_wpd_route_is_502() {
		$error = new WP_Error( 'http_request_failed', 'cURL error 28' );

		$out = WPD_Rest_Status::ensure_status( $error, null, $this->request_for( '/wpd/v1/connection/test' ) );

		$this->assertSame( 502, $this->status_of( $out ) );
	}

	public function test_an_unknown_statusless_error_is_500_explicitly() {
		$error = new WP_Error( 'something_unexpected', 'boom' );

		$out = WPD_Rest_Status::ensure_status( $error, null, $this->request_for( '/wpd/v1/connection/test' ) );

		$this->assertSame( 500, $this->status_of( $out ) );
	}

	public function test_an_existing_status_is_kept() {
		$error = new WP_Error( 'wpd_http_404', 'not found', array( 'status' => 404 ) );

		$out = WPD_Rest_Status::ensure_status( $error, null, $this->request_for( '/wpd/v1/connection/test' ) );

		$this->assertSame( 404, $this->status_of( $out ) );
	}

	public function test_errors_from_other_namespaces_are_left_alone() {
		$error = new WP_Error( 'http_request_failed', 'cURL error 28' );

		$out = WPD_Rest_Status::ensure_status( $error, null, $this->request_for( '/wp/v2/posts' ) );

		$this->assertArrayNotHasKey( 'status', (array) $out->get_error_data() );
	}

	public function test_a_route_whose_upstream_is_unreachable_answers_502() {
		update_option(
			'wpd_settings',
			array(
				'base_url' => 'https://dansal.example',
				'api_key'  => 'ak_test',
			)
		);
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'http_request_failed', 'Could not resolve host' );
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/wpd/v1/connection/rotate-signing-secret' ) );

		$this->assertSame( 502, $response->get_status() );
	}
}
