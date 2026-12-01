<?php
/**
 * #182 + #181: tile disk-cache writes are atomic, and the daily sweep bounds
 * the cache by age and size, touching only files inside wpd-tiles.
 */

class TileCacheTest extends WP_UnitTestCase {

	private $root;

	public function set_up(): void {
		parent::set_up();
		$this->root = trailingslashit( wp_upload_dir()['basedir'] ) . 'wpd-tiles';
		$this->rrmdir( $this->root );
		wp_mkdir_p( $this->root . '/3/1/2' );
	}

	public function tear_down(): void {
		remove_all_filters( 'wpd_tile_cache_max_age' );
		remove_all_filters( 'wpd_tile_cache_max_bytes' );
		$this->rrmdir( $this->root );
		parent::tear_down();
	}

	private function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) ? $this->rrmdir( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}

	/** Writes a file of $size bytes and sets its mtime $age seconds ago. */
	private function make_file( $path, $size, $age ) {
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, str_repeat( 'x', $size ) );
		touch( $path, time() - $age );
	}

	public function test_a_tile_write_leaves_only_the_final_file() {
		$frontend = wpd_plugin()->frontend;
		$method   = new ReflectionMethod( $frontend, 'write_tile_cache' );
		$method->setAccessible( true );
		$final = $this->root . '/3/1/2/img.png';

		$this->assertTrue( $method->invoke( $frontend, $final, 'PNGDATA' ) );

		$this->assertSame( 'PNGDATA', file_get_contents( $final ) );
		$this->assertSame( array(), glob( $this->root . '/3/1/2/*.tmp' ), 'no temporary file is left behind (#182)' );
	}

	public function test_the_sweep_removes_abandoned_temp_files_but_not_fresh_ones() {
		$this->make_file( $this->root . '/3/1/2/old.png.abc.tmp', 4, 2 * HOUR_IN_SECONDS );
		$this->make_file( $this->root . '/3/1/2/new.png.def.tmp', 4, 10 );

		wpd_plugin()->frontend->sweep_tile_cache();

		$this->assertFileDoesNotExist( $this->root . '/3/1/2/old.png.abc.tmp' );
		$this->assertFileExists( $this->root . '/3/1/2/new.png.def.tmp', 'a write in progress is not swept' );
	}

	public function test_tiles_older_than_the_max_age_are_expired() {
		add_filter( 'wpd_tile_cache_max_age', static fn() => 100 );
		$this->make_file( $this->root . '/3/1/2/stale.png', 4, 200 );
		$this->make_file( $this->root . '/3/1/2/fresh.png', 4, 10 );

		wpd_plugin()->frontend->sweep_tile_cache();

		$this->assertFileDoesNotExist( $this->root . '/3/1/2/stale.png' );
		$this->assertFileExists( $this->root . '/3/1/2/fresh.png' );
	}

	public function test_the_oldest_tiles_are_evicted_until_the_cache_is_under_the_cap() {
		add_filter( 'wpd_tile_cache_max_bytes', static fn() => 10 );
		$this->make_file( $this->root . '/3/1/2/a.png', 5, 300 );
		$this->make_file( $this->root . '/3/1/2/b.png', 5, 200 );
		$this->make_file( $this->root . '/3/1/2/c.png', 5, 100 );

		wpd_plugin()->frontend->sweep_tile_cache();

		$this->assertFileDoesNotExist( $this->root . '/3/1/2/a.png', 'the oldest tile goes first' );
		$this->assertFileExists( $this->root . '/3/1/2/b.png' );
		$this->assertFileExists( $this->root . '/3/1/2/c.png' );
	}

	public function test_files_outside_the_tile_directory_are_never_touched() {
		add_filter( 'wpd_tile_cache_max_age', static fn() => 1 );
		$outside = trailingslashit( wp_upload_dir()['basedir'] ) . 'not-ours.png';
		file_put_contents( $outside, 'keep me' );
		touch( $outside, time() - 10 * DAY_IN_SECONDS );

		wpd_plugin()->frontend->sweep_tile_cache();

		$this->assertFileExists( $outside, 'the sweep only walks wpd-tiles' );
		unlink( $outside );
	}
}
