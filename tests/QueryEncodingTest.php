<?php
/**
 * #179: query values are encoded once. A value with a space and reserved
 * characters must reach dansal as the same value, not double-encoded
 * (%2520), and in the RFC 3986 form that the HMAC canonical string uses.
 */

class QueryEncodingTest extends WP_UnitTestCase {

	/** @var string[] Every URL that reached the HTTP layer. */
	private $urls = array();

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
		$this->urls = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				$this->urls[] = $url;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '[]',
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		delete_option( 'wpd_settings' );
		delete_transient( WPD_Api_Client::TOKEN_TRANSIENT );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function query_string_of( $url ) {
		return (string) wp_parse_url( $url, PHP_URL_QUERY );
	}

	public function test_a_space_and_reserved_characters_are_encoded_once() {
		$api = wpd_plugin()->api;

		$api->get_public( '/api/v1/events', array( 'name' => 'foo bar+baz' ) );

		$this->assertCount( 1, $this->urls );
		$this->assertSame( 'name=foo%20bar%2Bbaz', $this->query_string_of( $this->urls[0] ) );
		$this->assertStringNotContainsString( '%25', $this->query_string_of( $this->urls[0] ), 'no double encoding' );
	}

	public function test_the_value_round_trips_to_what_was_sent() {
		$api = wpd_plugin()->api;

		$api->get_public( '/api/v1/events', array( 'name' => 'Tanz & Musik, 50%' ) );

		parse_str( $this->query_string_of( $this->urls[0] ), $parsed );
		$this->assertSame( 'Tanz & Musik, 50%', $parsed['name'] );
	}

	public function test_a_path_that_already_has_a_query_keeps_it() {
		$api = wpd_plugin()->api;

		$api->get_public( '/api/v1/events?limit=5', array( 'name' => 'a b' ) );

		$this->assertSame( 'limit=5&name=a%20b', $this->query_string_of( $this->urls[0] ) );
	}
}
