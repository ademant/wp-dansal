<?php
/**
 * Admin event list: the Start and Location columns sort. Location sorts by
 * the label the column shows, so a room sorts by its building's title, not
 * by its own title alone.
 */

class AdminEventSortTest extends WP_UnitTestCase {

	private $previous_query;

	public function set_up(): void {
		parent::set_up();
		$this->previous_query = isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null;
		$GLOBALS['pagenow']   = 'edit.php';
		set_current_screen( 'edit-' . WPD_CPT_Event::POST_TYPE );
	}

	public function tear_down(): void {
		$GLOBALS['wp_the_query'] = $this->previous_query;
		unset( $GLOBALS['pagenow'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function location( $title, $dansal_id, $parent_dansal_id = 0 ) {
		$id = self::factory()->post->create(
			array(
				'post_type'  => WPD_CPT_Location::POST_TYPE,
				'post_title' => $title,
			)
		);
		update_post_meta( $id, WPD_CPT_Location::META_DANSAL_ID, $dansal_id );
		if ( $parent_dansal_id ) {
			update_post_meta( $id, WPD_CPT_Location::META_PARENT_DANSAL_ID, $parent_dansal_id );
		}
		return $id;
	}

	private function event( $start, $location_id = 0 ) {
		$id = self::factory()->post->create(
			array(
				'post_type'   => WPD_CPT_Event::POST_TYPE,
				'post_title'  => 'Event ' . $start,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $id, '_wpd_start_time', $start );
		if ( $location_id ) {
			update_post_meta( $id, '_wpd_location_post_id', $location_id );
		}
		return $id;
	}

	/** Runs the admin list query for $orderby, as edit.php does for the main query. */
	private function list_order( $orderby, $order ) {
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query;
		$query->query(
			array(
				'post_type'      => WPD_CPT_Event::POST_TYPE,
				'post_status'    => 'any',
				'orderby'        => $orderby,
				'order'          => $order,
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		return array_map( 'intval', $query->posts );
	}

	public function test_the_start_column_sorts_by_start_time() {
		$later   = $this->event( '2027-02-01T10:00' );
		$earlier = $this->event( '2027-01-01T10:00' );

		$this->assertSame( array( $earlier, $later ), $this->list_order( 'wpd_start', 'ASC' ) );
		$this->assertSame( array( $later, $earlier ), $this->list_order( 'wpd_start', 'DESC' ) );
	}

	public function test_the_location_column_sorts_by_the_label_the_column_shows() {
		$this->location( 'Zeta Hall', 10 );
		$room  = $this->location( 'Alpha Room', 11, 10 ); // Shown as "Zeta Hall — Alpha Room".
		$venue = $this->location( 'Mid Venue', 20 );

		$in_room  = $this->event( '2027-02-01T10:00', $room );
		$at_venue = $this->event( '2027-02-02T10:00', $venue );

		$this->assertSame( array( $at_venue, $in_room ), $this->list_order( 'wpd_location', 'ASC' ), 'sorted by "Mid Venue" before "Zeta Hall — Alpha Room"' );
	}
}
