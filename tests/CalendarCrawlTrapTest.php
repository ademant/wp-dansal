<?php
/**
 * Calendar month navigation must not be an endless crawl path: years far
 * from now are refused, month pages are noindex, and the prev/next links
 * carry rel="nofollow".
 */

class CalendarCrawlTrapTest extends WP_UnitTestCase {

	public function tear_down(): void {
		unset( $_GET['wpd_month'], $_GET['wpd_year'] );
		parent::tear_down();
	}

	public function test_year_window_around_now() {
		$now = (int) current_time( 'Y' );

		$this->assertTrue( WPD_Frontend::calendar_year_in_range( $now ) );
		$this->assertTrue( WPD_Frontend::calendar_year_in_range( $now - WPD_Frontend::CALENDAR_YEAR_SPAN ) );
		$this->assertTrue( WPD_Frontend::calendar_year_in_range( $now + WPD_Frontend::CALENDAR_YEAR_SPAN ) );
		$this->assertFalse( WPD_Frontend::calendar_year_in_range( $now + WPD_Frontend::CALENDAR_YEAR_SPAN + 1 ) );
		$this->assertFalse( WPD_Frontend::calendar_year_in_range( 0 ) );
		$this->assertFalse( WPD_Frontend::calendar_year_in_range( 12826 ) );
	}

	public function test_month_pages_are_noindex() {
		$_GET['wpd_month'] = '3';
		$_GET['wpd_year']  = '2027';

		$robots = apply_filters( 'wp_robots', array() );

		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['follow'] );
	}

	public function test_plain_pages_stay_indexable() {
		$robots = apply_filters( 'wp_robots', array() );

		$this->assertArrayNotHasKey( 'noindex', $robots );
	}

	public function test_mini_calendar_arrows_are_nofollow() {
		$html = do_shortcode( '[dansal_calendar_embed]' );
		if ( false === strpos( $html, 'wpd-mini-prev' ) ) {
			$this->markTestSkipped( 'Mini calendar arrows need an events archive URL.' );
		}

		$this->assertMatchesRegularExpression( '/class="wpd-mini-prev" rel="nofollow"/', $html );
		$this->assertMatchesRegularExpression( '/class="wpd-mini-next" rel="nofollow"/', $html );
	}
}
