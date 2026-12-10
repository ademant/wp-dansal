<?php
/**
 * #193: remote and local datetimes display in the site's timezone. Explicit
 * offsets are kept, naive local values are read in the site timezone, and the
 * output is not the UTC wall-clock time.
 */

class DatetimeDisplayTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Europe/Berlin' );
	}

	public function tear_down(): void {
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	public function test_a_winter_remote_time_with_an_offset_shows_local_wall_clock() {
		$this->assertSame( '18:00', wpd_format_datetime( '2026-12-08T18:00:00+01:00', 'H:i' ) );
	}

	public function test_a_summer_remote_time_with_an_offset_shows_local_wall_clock() {
		$this->assertSame( '18:00', wpd_format_datetime( '2026-07-08T18:00:00+02:00', 'H:i' ) );
	}

	public function test_a_utc_time_is_converted_to_the_site_timezone() {
		$this->assertSame( '18:00', wpd_format_datetime( '2026-12-08T17:00:00Z', 'H:i' ) );
	}

	public function test_a_naive_local_value_is_not_shifted() {
		$this->assertSame( '15:00', wpd_format_datetime( '2026-09-06T15:00', 'H:i' ), 'local events keep their stored time' );
	}

	public function test_an_unparseable_value_is_returned_unchanged() {
		$this->assertSame( 'not a date', wpd_format_datetime( 'not a date', 'H:i' ) );
	}
}
