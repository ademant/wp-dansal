<?php
/**
 * #175 + #183: 429/503 is retried only for GET, and only where blocking is
 * allowed (cron or a logged-in caller). Anonymous visitor requests fail fast.
 */

class OutboundRetryPolicyTest extends WP_UnitTestCase {

	/** @var int Requests the (mocked) dansal has seen. */
	private $hits = 0;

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
		$this->hits = 0;
	}

	public function tear_down(): void {
		delete_option( 'wpd_settings' );
		delete_transient( WPD_Api_Client::TOKEN_TRANSIENT );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'wpd_outbound_may_block' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Every request is answered 429 with Retry-After: 1. */
	private function always_rate_limited() {
		add_filter(
			'pre_http_request',
			function () {
				++$this->hits;
				return array(
					'response' => array( 'code' => 429 ),
					'headers'  => array( 'retry-after' => '1' ),
					'body'     => '{"error":"slow down"}',
				);
			}
		);
	}

	public function test_an_anonymous_visitor_get_is_not_retried_and_gets_the_error_at_once() {
		$this->always_rate_limited();

		$result = wpd_plugin()->api->get_public( '/api/v1/info' );

		$this->assertSame( 1, $this->hits, 'a visitor request does not block a worker for a retry (#183)' );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 429, $result->get_error_data()['status'] );
	}

	public function test_a_logged_in_get_is_retried_once() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->always_rate_limited();

		wpd_plugin()->api->get_public( '/api/v1/info' );

		$this->assertSame( 2, $this->hits, 'a bounded retry still happens where blocking is allowed' );
	}

	public function test_a_logged_in_post_is_never_retried_because_it_may_duplicate_the_write() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->always_rate_limited();

		wpd_plugin()->api->post( '/api/v1/events', array( 'title' => 'x' ) );

		$this->assertSame( 1, $this->hits, 'a POST is not retried after 429/503 (#175)' );
	}

	public function test_the_filter_can_re_enable_blocking_for_visitors() {
		add_filter( 'wpd_outbound_may_block', '__return_true' );
		$this->always_rate_limited();

		wpd_plugin()->api->get_public( '/api/v1/info' );

		$this->assertSame( 2, $this->hits, 'a site can opt back into blocking (documented filter)' );
	}
}
