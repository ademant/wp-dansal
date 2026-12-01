<?php
/**
 * #176: a paginated pull (request_raw) that still gets 401 after the session
 * token was re-exchanged must mark the publisher API key dead, as request()
 * already does, so the reconnect notice appears instead of silent empty syncs.
 */

class PaginatedAuthTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option(
			'wpd_settings',
			array(
				'base_url' => 'https://dansal.example',
				'api_key'  => 'ak_test',
			)
		);
		delete_transient( WPD_Api_Client::TOKEN_TRANSIENT );
	}

	public function tear_down(): void {
		delete_option( 'wpd_settings' );
		delete_transient( WPD_Api_Client::TOKEN_TRANSIENT );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	/** Token exchange succeeds; every list request is refused with 401. */
	private function mock_always_unauthorized() {
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				if ( '/api/v1/publishers/token' === $path ) {
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => '{"token":"session-token-2"}',
					);
				}
				return array(
					'response' => array( 'code' => 401 ),
					'body'     => '{"error":"unauthorized"}',
				);
			},
			10,
			3
		);
	}

	public function test_a_401_after_token_refresh_on_a_paginated_pull_marks_the_key_dead() {
		$this->mock_always_unauthorized();
		$api = wpd_plugin()->api;

		$result = $api->get_all_pages( '/api/v1/events' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertTrue( wpd_plugin()->settings->is_api_key_dead(), 'a paginated 401 after refresh marks the key dead (#176)' );
	}

	public function test_a_transient_401_that_recovers_does_not_mark_the_key_dead() {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$calls ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				if ( '/api/v1/publishers/token' === $path ) {
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => '{"token":"session-token-2"}',
					);
				}
				++$calls;
				$code = 1 === $calls ? 401 : 200;
				return array(
					'response' => array( 'code' => $code ),
					'body'     => 401 === $code ? '{"error":"expired"}' : '[]',
				);
			},
			10,
			3
		);

		wpd_plugin()->api->get_all_pages( '/api/v1/events' );

		$this->assertFalse( wpd_plugin()->settings->is_api_key_dead() );
	}
}
