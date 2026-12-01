<?php
/**
 * #177: the API-key renewal lock is taken atomically, a stale lock from a
 * dead request is taken over, and the lock is released when the HTTP call
 * throws.
 */

class RenewLockTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option(
			'wpd_settings',
			array(
				'base_url' => 'https://dansal.example',
				'api_key'  => 'ak_test',
			)
		);
		delete_option( WPD_Api_Client::RENEW_LOCK );
	}

	public function tear_down(): void {
		delete_option( 'wpd_settings' );
		delete_option( WPD_Api_Client::RENEW_LOCK );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function count_renew_requests( &$count ) {
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$count ) {
				if ( false !== strpos( $url, '/apikeys/renew' ) ) {
					++$count;
				}
				return array(
					'response' => array( 'code' => 401 ),
					'body'     => '{"error":"expired"}',
				);
			},
			10,
			3
		);
	}

	public function test_a_held_lock_refuses_a_second_renewal_without_a_request() {
		update_option( WPD_Api_Client::RENEW_LOCK, time() + 30, false );
		$count = 0;
		$this->count_renew_requests( $count );

		$result = wpd_plugin()->api->renew_apikey();

		$this->assertSame( 'wpd_renew_locked', $result->get_error_code() );
		$this->assertSame( 0, $count, 'no renewal request is sent while another holds the lock' );
	}

	public function test_an_expired_lock_from_a_dead_request_is_taken_over() {
		update_option( WPD_Api_Client::RENEW_LOCK, time() - 5, false );
		$count = 0;
		$this->count_renew_requests( $count );

		wpd_plugin()->api->renew_apikey();

		$this->assertSame( 1, $count, 'a stale lock does not block renewal forever' );
		$this->assertFalse( get_option( WPD_Api_Client::RENEW_LOCK ), 'the lock is released after the attempt' );
	}

	public function test_the_lock_is_released_when_the_http_call_throws() {
		add_filter(
			'pre_http_request',
			static function () {
				throw new RuntimeException( 'simulated transport failure' );
			}
		);

		try {
			wpd_plugin()->api->renew_apikey();
			$this->fail( 'the exception should propagate' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'simulated transport failure', $e->getMessage() );
		}

		$this->assertFalse( get_option( WPD_Api_Client::RENEW_LOCK ), 'the lock is not left behind (#177)' );
	}
}
