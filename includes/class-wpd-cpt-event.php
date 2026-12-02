<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "dansal_event" custom post type. Editing happens in the normal WP post
 * editor (title = event title, content = description); a meta box carries
 * everything dansal-specific. save_post creates the event in dansal on
 * first save (POST) and PATCHes on every subsequent save, per API.md's
 * "Event sync — create or update, never duplicate": the dansal event id is
 * persisted in post meta so we never re-POST the same event.
 */
class WPD_CPT_Event {

	// dansal's internal event id. Admin-only — must not appear in any
	// frontend template, data attribute, or public JSON payload, because
	// exposing it lets an outsider correlate this WP site with any other
	// site publishing to the same dansal instance.
	const META_DANSAL_ID              = '_wpd_dansal_id';
	const META_LAST_SYNCED_AT         = '_wpd_last_synced_at';
	const META_LAST_SYNCED_LOCATION   = '_wpd_last_synced_location_dansal_id';
	const META_LAST_SYNCED_IMAGE      = '_wpd_last_synced_image_attachment_id';
	// #134: last-synced is_published / is_cancelled so we can detect a
	// becoming-true transition and route it through dansal's dedicated
	// lifecycle endpoints (which carry side effects PATCH skips) instead
	// of the plain boolean in the PATCH body.
	const META_LAST_SYNCED_PUBLISHED  = '_wpd_last_synced_is_published';
	const META_LAST_SYNCED_CANCELLED  = '_wpd_last_synced_is_cancelled';
	// #135: dansal-side changed_at we last observed (unix ts). Used to
	// send `If-Match: W/"<changed_at>"` on PATCH so a concurrent
	// dansal-web edit surfaces as a 412 and routes into the pending-update
	// hint instead of silently clobbering.
	const META_LAST_PULLED_CHANGED_AT = '_wpd_last_pulled_changed_at';
	/** dansal's changed_by for the version in META_LAST_PULLED_CHANGED_AT. */
	const META_LAST_PULLED_CHANGED_BY = '_wpd_last_pulled_changed_by';
	const POST_TYPE                   = 'dansal_event';
	/** One-shot marker: every event's pre-#121 _wpd_room_id/_wpd_room_name has been resolved. */
	const OPTION_ROOMS_MIGRATED       = 'wpd_rooms_model_migrated';
	/** Per-user rate-limit counter prefix for rest_create_entity() (#133). */
	const ENTITY_CREATE_RATE_TRANSIENT = 'wpd_entity_create_';

	/** @var WPD_Api_Client */
	private $api;
	/** @var WPD_Settings */
	private $settings;
	/** @var WPD_Event_Fields */
	private $fields;

	/**
	 * Per-request set of post IDs sync_to_dansal() has already been
	 * called for (#125 slice C). Both the classic $_POST save handler
	 * and the REST-driven rest_after_insert hook route through
	 * maybe_sync_to_dansal(), which consults this to skip the second
	 * call — the block editor's save fires the REST write AND a
	 * meta-box fallback POST in the same request, and without this
	 * guard every block-editor save would push twice to dansal.
	 *
	 * @var array<int,true>
	 */
	private static $synced_this_request = array();

	public function __construct( WPD_Api_Client $api, WPD_Settings $settings, WPD_Event_Fields $fields ) {
		$this->api      = $api;
		$this->settings = $settings;
		$this->fields   = $fields;

		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		// #125 slice C: on a REST-driven write (block editor / any REST
		// client) the classic $_POST-based save() bails on the missing
		// nonce, so we hook rest_after_insert too and route both paths
		// through maybe_sync_to_dansal() — its per-request guard collapses
		// them when both fire (block editor triggers REST insert + a
		// meta-box fallback POST in the same round-trip).
		add_action( 'rest_after_insert_' . self::POST_TYPE, array( $this, 'rest_after_insert' ), 10, 3 );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'load-edit.php', array( $this, 'maybe_pull_sync' ) );
		add_action( 'admin_init', array( $this, 'maybe_migrate_legacy_rooms' ), 30 );
		add_action( 'admin_notices', array( $this, 'render_pending_pull_notice' ) );
		WPD_Admin_Action::register( 'wpd_event_pull_accept', 'edit_posts', array( $this, 'handle_pull_accept' ) );

		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'post_submitbox_misc_actions', array( $this, 'render_clone_button' ) );

		// #159: filter the event list by location (building incl. its rooms).
		add_action( 'restrict_manage_posts', array( $this, 'render_location_filter' ) );
		add_action( 'pre_get_posts', array( $this, 'apply_location_filter' ) );
		// Sortable Start and Location columns in the admin list.
		add_filter( 'manage_edit-' . self::POST_TYPE . '_sortable_columns', array( $this, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( $this, 'apply_column_sort' ) );
		WPD_Admin_Action::register( 'wpd_clone_event', 'edit_posts', array( $this, 'handle_clone' ) );

		add_action( 'admin_menu', array( $this, 'add_assign_series_page' ) );
		WPD_Admin_Action::register( 'wpd_assign_event_series', 'edit_posts', array( $this, 'handle_assign_series' ) );

		add_filter( 'bulk_actions-edit-' . self::POST_TYPE, array( $this, 'register_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . self::POST_TYPE, array( $this, 'handle_bulk_assign_series' ), 10, 3 );
		add_filter( 'handle_bulk_actions-edit-' . self::POST_TYPE, array( $this, 'handle_bulk_accept_pull' ), 10, 3 );
	}

	/**
	 * Bulk-action counterpart of the per-row "Assign to series…" action:
	 * redirects to the same wpd-assign-event-series page (render_assign_series_page()
	 * already handles either one post ID or several) rather than duplicating
	 * that UI. WP calls this filter then redirects to whatever URL it returns.
	 */
	public function register_bulk_actions( $bulk_actions ) {
		$bulk_actions['wpd_bulk_assign_series'] = __( 'Assign to series…', 'wp-dansal' );
		$bulk_actions['wpd_bulk_accept_pull']   = __( 'Accept dansal update', 'wp-dansal' );
		return $bulk_actions;
	}

	/**
	 * Bulk counterpart of the single-post "Accept dansal version" notice
	 * button (#102): applies apply_pending_pull() to every selected row that
	 * actually has one stashed, silently skipping the rest, then reports a
	 * summary via the shared store_notice() transient (rendered by
	 * WPD_CPT_Location::show_sync_notices(), hooked globally on admin_notices).
	 */
	public function handle_bulk_accept_pull( $redirect_to, $doaction, $post_ids ) {
		if ( 'wpd_bulk_accept_pull' !== $doaction ) {
			return $redirect_to;
		}
		$accepted = 0;
		$skipped  = 0;
		foreach ( (array) $post_ids as $post_id ) {
			$post_id = absint( $post_id );
			if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			if ( $this->apply_pending_pull( $post_id ) ) {
				++$accepted;
			} else {
				++$skipped;
			}
		}
		if ( $accepted || $skipped ) {
			$this->store_notice(
				sprintf(
					/* translators: 1: number of events with an accepted pending pull, 2: number of selected rows that had no pending update. */
					__( 'Accepted %1$d dansal update(s). %2$d selected event(s) had no pending update.', 'wp-dansal' ),
					$accepted,
					$skipped
				),
				'success'
			);
		}
		return $redirect_to;
	}

	public function handle_bulk_assign_series( $redirect_to, $doaction, $post_ids ) {
		if ( 'wpd_bulk_assign_series' !== $doaction ) {
			return $redirect_to;
		}
		$post_ids = array_values( array_filter( array_map( 'absint', (array) $post_ids ) ) );
		if ( ! $post_ids ) {
			return $redirect_to;
		}
		// wp-admin/edit.php re-processes whatever URL this filter returns
		// with its own add_query_arg() call afterwards (it appends its own
		// 'ids' param) — that re-parses the whole query string and
		// re-serializes it, which is what was actually mangling a
		// post[]=1&post[]=2-style array value here (tried both add_query_arg()
		// and a manually-built query string; both got silently dropped by
		// that later re-processing). A transient keyed by a random token
		// sidesteps it entirely: the redirect only ever carries one scalar
		// value, never an array, at any point in the chain.
		$token = wp_generate_password( 12, false );
		set_transient( 'wpd_bulk_series_' . $token, $post_ids, 5 * MINUTE_IN_SECONDS );
		return add_query_arg(
			array(
				'page'  => 'wpd-assign-event-series',
				'batch' => $token,
			),
			admin_url( 'admin.php' )
		);
	}

	public function register_post_type() {
		register_post_type(
            self::POST_TYPE,
            array(
				'labels'       => array(
					'name'          => __( 'Dance Events', 'wp-dansal' ),
					'singular_name' => __( 'Dance Event', 'wp-dansal' ),
					'add_new_item'  => __( 'Add New Event', 'wp-dansal' ),
					'edit_item'     => __( 'Edit Event', 'wp-dansal' ),
				),
				'public'       => true,
				'has_archive'  => true,
				'show_in_menu' => WPD_Admin_Menu::SLUG,
				'supports'     => array( 'title', 'editor', 'thumbnail' ),
				'rewrite'      => array( 'slug' => 'dance-events' ),
				// #125 slice A: block-editor mode + Query Loop / block-theme
				// templating for events. The classic meta boxes still render
				// in a "Meta boxes" panel and WP fires the legacy meta-box
				// save request alongside the REST save, so our $_POST-based
				// save handler and the dansal sync flow keep working
				// unchanged. Meta keys are NOT registered for REST yet
				// (slice B) — `_wpd_*` internal sync state stays invisible.
				'show_in_rest' => true,
				'rest_base'    => 'events',
            )
        );
		// Restricted to this CPT via the array arg so it doesn't force
		// featured-image support onto other post types the theme hasn't
		// opted into itself (#101).
		add_theme_support( 'post-thumbnails', array( self::POST_TYPE ) );

		$this->register_rest_meta();
	}

	/**
	 * Expose a read-and-write subset of the event's post meta on the
	 * /wp/v2/events REST resource, so Query Loop / Post Template blocks
	 * can render the fields a public event card needs and a Gutenberg
	 * sidebar can update them. Every key here is either already surfaced
	 * on the public single-event page or on the frontend shortcodes —
	 * nothing new leaks. Internal sync state (`_wpd_dansal_id`,
	 * `_wpd_last_synced_*`, `_wpd_pending_*`, `_wpd_room_post_id`) is
	 * deliberately NOT registered — REST only exposes meta keys
	 * explicitly opted in, so those stay invisible. `auth_callback`
	 * gates writes to callers who can `edit_post` on the target — the
	 * same check the classic $_POST-driven save handler uses.
	 */
	private function register_rest_meta() {
		$rw = array(
			'auth_callback' => static function ( $allowed, $meta_key, $object_id ) {
				return current_user_can( 'edit_post', $object_id );
			},
			'show_in_rest'  => true,
			'single'        => true,
		);
		foreach (
			array(
				'_wpd_start_time',
				'_wpd_end_time',
				'_wpd_booking_url',
				'_wpd_workshop_difficulty',
				'_wpd_tags',
				'_wpd_dance_ids',
				'_wpd_pricing_type',
				'_wpd_pricing_amount',
				'_wpd_pricing_currency',
				'_wpd_is_cancelled',
				'_wpd_no_live_music',
				'_wpd_musician_names',
				'_wpd_instructor_names',
			) as $key
		) {
			register_post_meta( self::POST_TYPE, $key, $rw + array( 'type' => 'string' ) );
		}
		// FK to the local location post — an integer, useful for template
		// code that wants to hop from an event to its venue.
		register_post_meta(
			self::POST_TYPE,
			'_wpd_location_post_id',
			$rw + array( 'type' => 'integer' )
		);
	}

	public function columns( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['wpd_start']     = __( 'Start', 'wp-dansal' );
				$new['wpd_location']  = __( 'Location', 'wp-dansal' );
				$new['wpd_dansal_id'] = __( 'Dansal ID', 'wp-dansal' );
			}
		}
		return $new;
	}

	/**
	 * Makes the Start and Location columns sortable in the admin list.
	 */
	public function sortable_columns( $columns ) {
		$columns['wpd_start']    = 'wpd_start';
		$columns['wpd_location'] = 'wpd_location';
		return $columns;
	}

	/**
	 * Applies the sort requested by the Start or Location column on the admin
	 * event list. Start is stored as a sortable Y-m-d\TH:i string. Location is
	 * sorted by the text the column shows: the building title first, then the
	 * room title for a room.
	 */
	public function apply_column_sort( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || self::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		global $pagenow;
		if ( 'edit.php' !== $pagenow ) {
			return;
		}
		$orderby = $query->get( 'orderby' );
		if ( 'wpd_start' === $orderby ) {
			$query->set( 'meta_key', '_wpd_start_time' ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$query->set( 'orderby', 'meta_value' );
		} elseif ( 'wpd_location' === $orderby ) {
			$query->set( 'orderby', 'none' );
			add_filter( 'posts_clauses', array( $this, 'order_by_location' ), 10, 2 );
		}
	}

	/**
	 * Replaces the ORDER BY for the Location sort. The joins follow the
	 * event's location, the location's parent (found through its dansal ID),
	 * and the parent's title.
	 */
	public function order_by_location( $clauses, $query ) {
		remove_filter( 'posts_clauses', array( $this, 'order_by_location' ), 10 );
		global $wpdb;
		$dir = 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ? 'DESC' : 'ASC';

		$clauses['join'] .= $wpdb->prepare(
			" LEFT JOIN {$wpdb->postmeta} wpd_loc_meta ON wpd_loc_meta.post_id = {$wpdb->posts}.ID AND wpd_loc_meta.meta_key = %s"
			. " LEFT JOIN {$wpdb->posts} wpd_loc ON wpd_loc.ID = wpd_loc_meta.meta_value"
			. " LEFT JOIN {$wpdb->postmeta} wpd_loc_parent ON wpd_loc_parent.post_id = wpd_loc.ID AND wpd_loc_parent.meta_key = %s"
			. " LEFT JOIN {$wpdb->postmeta} wpd_parent_dansal ON wpd_parent_dansal.meta_key = %s AND wpd_parent_dansal.meta_value = wpd_loc_parent.meta_value"
			. " LEFT JOIN {$wpdb->posts} wpd_parent ON wpd_parent.ID = wpd_parent_dansal.post_id",
			'_wpd_location_post_id',
			WPD_CPT_Location::META_PARENT_DANSAL_ID,
			WPD_CPT_Location::META_DANSAL_ID
		);
		$clauses['orderby'] = "COALESCE( wpd_parent.post_title, wpd_loc.post_title ) {$dir}, wpd_loc.post_title {$dir}";
		return $clauses;
	}

	public function render_column( $column, $post_id ) {
		switch ( $column ) {
			case 'wpd_start':
				echo esc_html( get_post_meta( $post_id, '_wpd_start_time', true ) );
				break;
			case 'wpd_location':
				$loc_id = get_post_meta( $post_id, '_wpd_location_post_id', true );
				echo $loc_id ? esc_html( WPD_CPT_Location::label( $loc_id ) ) : '';
				break;
			case 'wpd_dansal_id':
				$id = get_post_meta( $post_id, self::META_DANSAL_ID, true );
				echo $id ? esc_html( $id ) : esc_html__( 'not synced', 'wp-dansal' );
				if ( $id && get_post_meta( $post_id, '_wpd_pending_pull', true ) ) {
					echo ' <strong>(' . esc_html__( 'pending update', 'wp-dansal' ) . ')</strong>';
				}
				break;
		}
	}

	public function add_meta_boxes() {
		add_meta_box( 'wpd_event_details', __( 'Dansal Event Details', 'wp-dansal' ), array( $this, 'render_meta_box' ), self::POST_TYPE, 'normal', 'high' );
	}

	public function row_actions( $actions, $post ) {
		if ( self::POST_TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		$clone_url            = WPD_Admin_Action::url( 'wpd_clone_event', array( 'post' => $post->ID ) );
		$actions['wpd_clone'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $clone_url ),
			esc_html__( 'Clone', 'wp-dansal' )
		);
		$assign_url            = add_query_arg(
			array(
				'page' => 'wpd-assign-event-series',
				'post' => $post->ID,
			),
			admin_url( 'admin.php' )
		);
		$actions['wpd_assign_series'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $assign_url ),
			esc_html__( 'Assign to series…', 'wp-dansal' )
		);
		return $actions;
	}

	/**
	 * #159: new-event screen with the location (building or room) preselected.
	 *
	 * @param int $location_post_id WP post ID of a dansal_location.
	 * @return string Admin URL (unescaped).
	 */
	public static function new_event_url( $location_post_id ) {
		return add_query_arg(
			array(
				'post_type'    => self::POST_TYPE,
				'wpd_location' => (int) $location_post_id,
			),
			admin_url( 'post-new.php' )
		);
	}

	/**
	 * #159: the event list filtered to a location and its rooms.
	 *
	 * @param int $location_post_id WP post ID of a dansal_location.
	 * @return string Admin URL (unescaped).
	 */
	public static function list_url( $location_post_id ) {
		return add_query_arg(
			array(
				'post_type'    => self::POST_TYPE,
				'wpd_location' => (int) $location_post_id,
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * The ?wpd_location=<id> query arg, if it names an existing location.
	 *
	 * @return int WP post ID of the location, or 0.
	 */
	public static function requested_location() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only prefill/filter, no state change.
		$id = isset( $_GET['wpd_location'] ) ? absint( $_GET['wpd_location'] ) : 0;
		return ( $id && WPD_CPT_Location::POST_TYPE === get_post_type( $id ) ) ? $id : 0;
	}

	/**
	 * #159: upcoming local events at a location or any of its rooms, soonest
	 * first. Includes drafts and pending posts, since this feeds admin screens.
	 *
	 * @param int $location_post_id WP post ID of a dansal_location.
	 * @param int $limit            Maximum number of posts.
	 * @return WP_Post[]
	 */
	public static function upcoming_at_location( $location_post_id, $limit = 5 ) {
		return get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page' => (int) $limit,
				'meta_key'       => '_wpd_start_time', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'orderby'        => 'meta_value',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_wpd_location_post_id',
						'value'   => WPD_CPT_Location::venue_post_ids( $location_post_id ),
						'compare' => 'IN',
					),
					array(
						'key'     => '_wpd_start_time',
						'value'   => current_time( 'Y-m-d\TH:i' ),
						'compare' => '>=',
					),
				),
			)
		);
	}

	/** #159: location dropdown above the event list table. */
	public function render_location_filter( $post_type ) {
		if ( self::POST_TYPE !== $post_type ) {
			return;
		}
		$selected  = self::requested_location();
		$locations = get_posts(
			array(
				'post_type'      => WPD_CPT_Location::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$options = array();
		foreach ( $locations as $location ) {
			$options[ $location->ID ] = WPD_CPT_Location::label( $location->ID );
		}
		asort( $options, SORT_NATURAL | SORT_FLAG_CASE );
		?>
		<label for="wpd-location-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by location', 'wp-dansal' ); ?></label>
		<select name="wpd_location" id="wpd-location-filter">
			<option value=""><?php esc_html_e( 'All locations', 'wp-dansal' ); ?></option>
			<?php foreach ( $options as $id => $label ) : ?>
				<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $selected, $id ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/** #159: restrict the admin event list to the requested location and its rooms. */
	public function apply_location_filter( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || self::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		global $pagenow;
		if ( 'edit.php' !== $pagenow ) {
			return;
		}
		$location = self::requested_location();
		if ( ! $location ) {
			return;
		}
		$meta_query   = (array) $query->get( 'meta_query' );
		$meta_query[] = array(
			'key'     => '_wpd_location_post_id',
			'value'   => WPD_CPT_Location::venue_post_ids( $location ),
			'compare' => 'IN',
		);
		$query->set( 'meta_query', $meta_query );
	}

	public function add_assign_series_page() {
		add_submenu_page(
			'',
			__( 'Assign to series', 'wp-dansal' ),
			__( 'Assign to series', 'wp-dansal' ),
			'edit_posts',
			'wpd-assign-event-series',
			array( $this, 'render_assign_series_page' )
		);
	}

	public function render_assign_series_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-dansal' ), '', array( 'response' => 403 ) );
		}
		// 'batch' (bulk action, see handle_bulk_assign_series()) resolves a
		// transient to the selected post ids; 'post' (single-row action
		// link, see row_actions()) carries the one id directly.
		if ( isset( $_GET['batch'] ) ) {
			$token    = sanitize_text_field( wp_unslash( $_GET['batch'] ) );
			$stored   = get_transient( 'wpd_bulk_series_' . $token );
			$post_ids = is_array( $stored ) ? array_map( 'absint', $stored ) : array();
		} else {
			$post_ids = isset( $_GET['post'] ) ? array_map( 'absint', (array) $_GET['post'] ) : array();
		}
		$posts = array();
		foreach ( array_unique( array_filter( $post_ids ) ) as $id ) {
			$candidate = get_post( $id );
			if ( $candidate && self::POST_TYPE === $candidate->post_type ) {
				$posts[] = $candidate;
			}
		}
		if ( ! $posts ) {
			wp_die( esc_html__( 'Not a dansal event.', 'wp-dansal' ), '', array( 'response' => 400 ) );
		}

		// With several events picked via the bulk action there's no single
		// "current" series to preselect, so the dropdown instead defaults to
		// a distinct "no change" option — -1 never matches a real option's
		// value (0 = detach, or a series post ID), so nothing else is
		// pre-selected and the browser default (the first option) applies.
		$is_bulk    = count( $posts ) > 1;
		$current    = $is_bulk ? -1 : (int) get_post_meta( $posts[0]->ID, '_wpd_series_post_id', true );
		$all_series = get_posts(
			array(
				'post_type'      => WPD_CPT_Series::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		// The nonced action URL carries no post ids of its own — they're
		// submitted as hidden fields in the form body instead (below),
		// sidestepping any ambiguity around array-valued query args.
		$action_url = WPD_Admin_Action::url( 'wpd_assign_event_series' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Assign to series', 'wp-dansal' ); ?></h1>
			<?php if ( $is_bulk ) : ?>
				<p><?php esc_html_e( 'Events:', 'wp-dansal' ); ?></p>
				<ul>
					<?php foreach ( $posts as $p ) : ?>
						<li><?php echo esc_html( $p->post_title ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p>
				<?php
				/* translators: %s: event title (wrapped in <strong>) */
				printf( esc_html__( 'Event: %s', 'wp-dansal' ), '<strong>' . esc_html( $posts[0]->post_title ) . '</strong>' );
				?>
				</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( $action_url ); ?>">
				<?php foreach ( $posts as $p ) : ?>
					<input type="hidden" name="post[]" value="<?php echo esc_attr( $p->ID ); ?>" />
				<?php endforeach; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="wpd_series_select"><?php esc_html_e( 'Series', 'wp-dansal' ); ?></label></th>
						<td>
							<select id="wpd_series_select" name="series_post_id">
								<?php if ( $is_bulk ) : ?>
									<option value=""><?php esc_html_e( '— no change —', 'wp-dansal' ); ?></option>
								<?php endif; ?>
								<option value="0" <?php selected( $current, 0 ); ?>><?php esc_html_e( '— detach from series —', 'wp-dansal' ); ?></option>
								<?php foreach ( $all_series as $s ) : ?>
									<option value="<?php echo esc_attr( $s->ID ); ?>" <?php selected( $current, $s->ID ); ?>><?php echo esc_html( $s->post_title ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save', 'wp-dansal' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Handles the assign-to-series form submission (or a metabox-driven
	 * change). Writes _wpd_series_post_id, and — if this was a
	 * detach-with-existing-dansal-linkage — calls dansal's
	 * remove-from-series endpoint before the next PUT so the two sides
	 * don't drift.
	 */
	public function handle_assign_series() {
		// Nonce is verified by the WPD_Admin_Action framework before this
		// handler is dispatched (see class-wpd-admin-action.php).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$post_ids = isset( $_POST['post'] ) ? array_map( 'absint', (array) $_POST['post'] ) : array();
		$post_ids = array_values(
			array_filter(
				array_unique( array_filter( $post_ids ) ),
				function ( $id ) {
					return current_user_can( 'edit_post', $id );
				}
			)
		);
		if ( ! $post_ids ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-dansal' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw = isset( $_POST['series_post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['series_post_id'] ) ) : '0';
		// '' only ever comes from the bulk page's "— no change —" option
		// (the single-event page always posts '0' or a real series ID) —
		// leave every selected event's series linkage untouched.
		if ( '' !== $raw ) {
			$new_series_post_id = absint( $raw );
			foreach ( $post_ids as $post_id ) {
				$this->set_event_series( $post_id, $new_series_post_id );
			}
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . self::POST_TYPE ) );
		exit;
	}

	/**
	 * Sets (or clears) _wpd_series_post_id and tells dansal so the
	 * server-side linkage matches: attaching PUTs the event onto the new
	 * series (dansal's event.series_id is a single scalar, so this also
	 * covers moving an event from one series to another); detaching calls
	 * remove-from-series. There is no dansal request field for series_id
	 * on the plain event PATCH/PUT (see build_payload()) — this is the
	 * only way to change it (#82).
	 *
	 * Always re-attempts the dansal call when a series is set (or
	 * cleared), even if the local meta already had that value: attaching
	 * to an unsynced series leaves the local meta set but the dansal side
	 * untouched (see the "not synced yet" notice below), and comparing
	 * against the stale local value would make that drift permanent —
	 * a plain re-save couldn't ever retry it. The PUT/remove-from-series
	 * calls are idempotent, so redoing them when nothing actually changed
	 * is harmless (#84).
	 */
	private function set_event_series( $post_id, $new_series_post_id ) {
		$old_series_post_id = (int) get_post_meta( $post_id, '_wpd_series_post_id', true );
		if ( $new_series_post_id ) {
			update_post_meta( $post_id, '_wpd_series_post_id', $new_series_post_id );
		} else {
			delete_post_meta( $post_id, '_wpd_series_post_id' );
		}

		if ( ! $old_series_post_id && ! $new_series_post_id ) {
			return;
		}
		$dansal_event_id = (int) get_post_meta( $post_id, self::META_DANSAL_ID, true );
		if ( ! $dansal_event_id || ! $this->settings->is_configured() ) {
			return;
		}

		if ( ! $new_series_post_id ) {
			$this->api->post( "/api/v1/events/{$dansal_event_id}/remove-from-series", array() );
			return;
		}

		$dansal_series_id = (int) get_post_meta( $new_series_post_id, WPD_CPT_Series::META_DANSAL_ID, true );
		if ( ! $dansal_series_id ) {
			/* translators: %s: event title. */
			$this->store_notice( sprintf( __( 'Event "%s" was saved locally but its series was not synced to dansal: the selected series has not been synced yet.', 'wp-dansal' ), get_the_title( $post_id ) ), 'error' );
			return;
		}
		$result = $this->api->put( "/api/v1/series/{$dansal_series_id}/events/{$dansal_event_id}", array() );
		if ( is_wp_error( $result ) ) {
			/* translators: 1: dansal event ID, 2: underlying error message. */
			$this->store_notice( sprintf( __( 'Failed to attach dansal event #%1$d to its series: %2$s', 'wp-dansal' ), $dansal_event_id, $result->get_error_message() ), 'error' );
		}
	}

	public function render_clone_button( $post ) {
		if ( self::POST_TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		// Nothing meaningful to copy from a brand-new auto-draft, and the
		// user would be cloning the very post they're about to save anyway.
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}
		$url = WPD_Admin_Action::url( 'wpd_clone_event', array( 'post' => $post->ID ) );
		?>
		<div class="misc-pub-section wpd-clone-action">
			<a href="<?php echo esc_url( $url ); ?>" class="button"><?php esc_html_e( 'Clone this event', 'wp-dansal' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Copies the source event's title, content, and overlay-field meta
	 * onto a new draft. Per-occurrence keys (start/end, is_cancelled) are
	 * deliberately not carried over — the user picks new dates and the
	 * cancelled flag resets. Nonce + edit_posts cap already verified by
	 * WPD_Admin_Action; here we additionally check edit_post on the
	 * source ID.
	 */
	public function handle_clone() {
		$source_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $source_id || ! current_user_can( 'edit_post', $source_id ) ) {
			wp_die( esc_html__( 'Cannot clone this event.', 'wp-dansal' ), '', array( 'response' => 403 ) );
		}
		$source = get_post( $source_id );
		if ( ! $source || self::POST_TYPE !== $source->post_type ) {
			wp_die( esc_html__( 'Not a dansal event.', 'wp-dansal' ), '', array( 'response' => 400 ) );
		}

		$meta = array();
		foreach ( WPD_Event_Fields::overlay_keys() as $key ) {
			$meta[ $key ] = get_post_meta( $source_id, $key, true );
		}

		$new_id = WPD_Event_Draft::create(
			$meta,
			array(
				'post_title'   => $source->post_title,
				'post_content' => $source->post_content,
			)
		);
		if ( ! $new_id ) {
			wp_die( esc_html__( 'Failed to create clone.', 'wp-dansal' ), '', array( 'response' => 500 ) );
		}

		wp_safe_redirect( get_edit_post_link( $new_id, '' ) );
		exit;
	}

	private function field( $post_id, $key, $default_value = '' ) {
		$v = get_post_meta( $post_id, $key, true );
		return '' === $v ? $default_value : $v;
	}

	/**
	 * @return array|null ['start_time' => 'HH:MM', 'end_time' => 'HH:MM', 'label' => '…']
	 *                    when this event was created from a series and the hint
	 *                    should still be shown; null otherwise.
	 */
	private function resolve_datetime_hint( $post_id ) {
		$series_post_id = (int) get_post_meta( $post_id, '_wpd_series_post_id', true );
		if ( $series_post_id ) {
			$series = get_post( $series_post_id );
			if ( $series ) {
				return $this->build_hint(
					$series->post_title,
					/* translators: 1: series name, 2: time range (e.g. "20:00–22:00") */
					__( 'Series %1$s: %2$s', 'wp-dansal' ),
					(string) get_post_meta( $series_post_id, '_wpd_series_start_time_of_day', true ),
					(string) get_post_meta( $series_post_id, '_wpd_series_end_time_of_day', true )
				);
			}
		}

		return null;
	}

	private function build_hint( $name, $label_template, $start, $end ) {
		if ( ! $start && ! $end ) {
			return null;
		}
		$range = $start && $end ? $start . '–' . $end : ( $start ? $start : $end );
		return array(
			'start_time' => $start,
			'end_time'   => $end,
			'label'      => sprintf( $label_template, $name, $range ),
		);
	}

	private function get_dances_vocabulary() {
		$cached = get_transient( 'wpd_dances_vocab_' . WPD_VERSION );
		if ( false !== $cached ) {
			return $cached;
		}
		$dances = $this->api->get_public( '/api/v1/dances' );
		if ( is_wp_error( $dances ) || ! is_array( $dances ) ) {
			return array();
		}
		set_transient( 'wpd_dances_vocab_' . WPD_VERSION, $dances, HOUR_IN_SECONDS );
		return $dances;
	}

	public function render_meta_box( $post ) {
		wp_nonce_field( 'wpd_event_save', 'wpd_event_nonce' );
		$dansal_id = get_post_meta( $post->ID, self::META_DANSAL_ID, true );
		if ( $dansal_id ) {
			printf( '<p><strong>%s%s</strong></p>', esc_html__( 'Synced with dansal event #', 'wp-dansal' ), esc_html( $dansal_id ) );
		}

		$stored = array();
		foreach ( WPD_Event_Fields::overlay_keys() as $key ) {
			$stored[ $key ] = get_post_meta( $post->ID, $key, true );
		}
		// On a brand-new draft (auto-draft = created by post-new.php, not yet
		// saved by the user), layer the org-wide defaults underneath. On any
		// real draft/published/pending post we render exactly what's stored.
		$overlay_values = 'auto-draft' === $post->post_status
			? WPD_Event_Prefill::resolve( $this->settings->get_event_defaults(), $stored )
			: $stored;
		// #159: "Add event here" from a location links to post-new.php with
		// ?wpd_location=<id>. Prefill only; nothing is stored until save.
		if ( 'auto-draft' === $post->post_status ) {
			$requested = self::requested_location();
			if ( $requested ) {
				$overlay_values['_wpd_location_post_id'] = (string) $requested;
			}
		}

		$hint = $this->resolve_datetime_hint( $post->ID );
		?>
		<details class="wpd-fieldset" open>
			<summary><?php esc_html_e( 'When & where', 'wp-dansal' ); ?></summary>
			<table class="form-table">
				<tr>
					<th><label for="wpd_start_time"><?php esc_html_e( 'Start', 'wp-dansal' ); ?></label></th>
					<td>
						<?php $start_val = $this->field( $post->ID, '_wpd_start_time' ); ?>
						<input type="datetime-local" id="wpd_start_time" name="wpd_start_time" value="<?php echo esc_attr( $start_val ); ?>" required />
						<?php if ( $hint && $hint['start_time'] && '' === $start_val ) : ?>
							<?php WPD_Datetime_Hint::render( 'wpd_start_time', $hint['start_time'], $hint['label'] ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th><label for="wpd_end_time"><?php esc_html_e( 'End', 'wp-dansal' ); ?></label></th>
					<td>
						<?php $end_val = $this->field( $post->ID, '_wpd_end_time' ); ?>
						<input type="datetime-local" id="wpd_end_time" name="wpd_end_time" value="<?php echo esc_attr( $end_val ); ?>" required />
						<?php if ( $hint && $hint['end_time'] && '' === $end_val ) : ?>
							<?php WPD_Datetime_Hint::render( 'wpd_end_time', $hint['end_time'], $hint['label'] ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<?php $this->fields->render_location_room_fields( $overlay_values, 'wpd_event' ); ?>
				<tr>
					<th><label for="wpd_series_post_id"><?php esc_html_e( 'Series', 'wp-dansal' ); ?></label></th>
					<td>
						<?php
						$current_series = (int) get_post_meta( $post->ID, '_wpd_series_post_id', true );
						$all_series     = get_posts(
							array(
								'post_type'      => WPD_CPT_Series::POST_TYPE,
								'post_status'    => 'publish',
								'posts_per_page' => -1,
								'orderby'        => 'title',
								'order'          => 'ASC',
							)
						);
						?>
						<select id="wpd_series_post_id" name="wpd_series_post_id">
							<option value="0"><?php esc_html_e( '— not part of a series —', 'wp-dansal' ); ?></option>
							<?php foreach ( $all_series as $s ) : ?>
								<option value="<?php echo esc_attr( $s->ID ); ?>" <?php selected( $current_series, $s->ID ); ?>><?php echo esc_html( $s->post_title ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			</table>
		</details>

		<details class="wpd-fieldset">
			<summary><?php esc_html_e( 'Classification', 'wp-dansal' ); ?></summary>
			<table class="form-table">
				<?php $this->fields->render_classification_fields( $overlay_values, 'wpd_event' ); ?>
			</table>
		</details>

		<details class="wpd-fieldset">
			<summary><?php esc_html_e( 'Pricing & booking', 'wp-dansal' ); ?></summary>
			<table class="form-table">
				<?php $this->fields->render_pricing_fields( $overlay_values, 'wpd_event' ); ?>
			</table>
		</details>

		<details class="wpd-fieldset">
			<summary><?php esc_html_e( 'Timetable', 'wp-dansal' ); ?></summary>
			<table class="form-table">
				<?php $this->fields->render_timetable_fields( $overlay_values, 'wpd_event' ); ?>
			</table>
		</details>

		<details class="wpd-fieldset">
			<summary><?php esc_html_e( 'Amenities & floor', 'wp-dansal' ); ?></summary>
			<table class="form-table">
				<?php $this->fields->render_amenities_fields( $overlay_values, 'wpd_event' ); ?>
			</table>
		</details>

		<details class="wpd-fieldset">
			<summary><?php esc_html_e( 'People', 'wp-dansal' ); ?></summary>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Musicians', 'wp-dansal' ); ?></th>
					<td>
						<?php $this->render_entity_picker( $post->ID, 'musician', __( 'Search musicians…', 'wp-dansal' ) ); ?>
						<label>
							<input type="checkbox" name="wpd_no_live_music" value="1" <?php checked( $this->field( $post->ID, '_wpd_no_live_music' ), '1' ); ?> />
							<?php esc_html_e( 'No live music (DJ / recorded)', 'wp-dansal' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'dansal does not allow this together with musicians; it is cleared when musicians are listed.', 'wp-dansal' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Instructors', 'wp-dansal' ); ?></th>
					<td><?php $this->render_entity_picker( $post->ID, 'instructor', __( 'Search instructors…', 'wp-dansal' ) ); ?></td>
				</tr>
				<?php $this->fields->render_contact_fields( $overlay_values, 'wpd_event' ); ?>
			</table>
		</details>

		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Status', 'wp-dansal' ); ?></th>
				<td>
					<p class="description">
						<?php
						if ( 'publish' === get_post_status( $post->ID ) ) {
							esc_html_e( 'This post is published, so it is synced to dansal as a public event. Switch it back to Draft/Pending to unpublish it in dansal too.', 'wp-dansal' );
						} else {
							esc_html_e( 'This post is not published yet, so it is synced to dansal as a draft (not publicly visible). Publishing this WordPress post makes it public in dansal.', 'wp-dansal' );
						}
						?>
					</p>
					<label>
						<input type="checkbox" name="wpd_is_cancelled" value="1" <?php checked( $this->field( $post->ID, '_wpd_is_cancelled' ), '1' ); ?> />
						<?php esc_html_e( 'Cancelled', 'wp-dansal' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php
	}

	private function render_entity_picker( $post_id, $type, $placeholder ) {
		$ids   = array_values( array_filter( explode( ',', $this->field( $post_id, '_wpd_' . $type . '_ids' ) ) ) );
		$names = array_values( array_filter( explode( '|', $this->field( $post_id, '_wpd_' . $type . '_names' ) ) ) );
		$names = array_slice( array_pad( $names, count( $ids ), '' ), 0, count( $ids ) );
		$chips = array_combine( $ids, $names );
		?>
		<div class="wpd-entity-picker" data-type="<?php echo esc_attr( $type ); ?>">
			<div class="wpd-entity-chips">
				<?php foreach ( $chips as $id => $name ) : ?>
					<span class="wpd-chip" data-id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?> <a href="#" class="wpd-chip-promote" title="<?php esc_attr_e( 'Create / edit local copy', 'wp-dansal' ); ?>">&#9998;</a> <a href="#" class="wpd-chip-remove">&times;</a></span>
				<?php endforeach; ?>
			</div>
			<input type="text" class="wpd-entity-search regular-text" placeholder="<?php echo esc_attr( $placeholder ); ?>" />
			<div class="wpd-entity-results"></div>
			<input type="hidden" class="wpd-entity-ids" name="wpd_<?php echo esc_attr( $type ); ?>_ids" value="<?php echo esc_attr( implode( ',', array_keys( $chips ) ) ); ?>" />
			<input type="hidden" class="wpd-entity-names" name="wpd_<?php echo esc_attr( $type ); ?>_names" value="<?php echo esc_attr( implode( '|', $chips ) ); ?>" />
		</div>
		<?php
	}

	public function enqueue_admin_assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen || self::POST_TYPE !== $screen->post_type || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'wpd-admin', WPD_PLUGIN_URL . 'assets/css/admin.css', array(), wpd_asset_ver( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'wpd-admin-event', WPD_PLUGIN_URL . 'assets/js/admin-event.js', array( 'wp-api-fetch' ), wpd_asset_ver( 'assets/js/admin-event.js' ), true );
		wp_enqueue_script( 'wpd-admin-pricing', WPD_PLUGIN_URL . 'assets/js/admin-pricing.js', array(), wpd_asset_ver( 'assets/js/admin-pricing.js' ), true );
		wp_enqueue_script( 'wpd-admin-rooms', WPD_PLUGIN_URL . 'assets/js/admin-rooms.js', array( 'wp-api-fetch' ), wpd_asset_ver( 'assets/js/admin-rooms.js' ), true );
		WPD_Datetime_Hint::enqueue();
		$sync_post_id = $this->refresh_dansal_changes_for_edit_screen();
		wp_enqueue_script( 'wpd-admin-event-sync', WPD_PLUGIN_URL . 'assets/js/admin-event-sync.js', array( 'wp-data', 'wp-api-fetch', 'wp-editor' ), wpd_asset_ver( 'assets/js/admin-event-sync.js' ), true );
		wp_localize_script( 'wpd-admin-event-sync', 'wpdEventSync', $this->event_sync_config( $sync_post_id ) );
		wp_localize_script(
            'wpd-admin-event',
            'wpdEvent',
            array(
				// Auto-fill end datetime with start + this many seconds when
				// end is still empty (see #58). Filterable per-site.
				'defaultDurationSeconds'  => (int) apply_filters( 'wpd_default_event_duration', 2 * HOUR_IN_SECONDS ),
				'i18n'    => array(
					/* translators: %s: name typed by the user. */
					'createMusician'   => __( 'Create "%s" as new musician', 'wp-dansal' ),
					/* translators: %s: name typed by the user. */
					'createInstructor' => __( 'Create "%s" as new instructor', 'wp-dansal' ),
					'confirmCreate'    => __( 'Click again to confirm', 'wp-dansal' ),
					'createFailed'     => __( 'Create failed — click to retry', 'wp-dansal' ),
					'promoteTitle'     => __( 'Create / edit local copy', 'wp-dansal' ),
					'editLocal'        => __( 'Open local copy', 'wp-dansal' ),
					'promoteFailed'    => __( 'Could not create local copy.', 'wp-dansal' ),
				),
            )
        );
		wp_localize_script(
            'wpd-admin-rooms',
            'wpdRooms',
            array(
				'i18n' => array(
					'noRoom' => __( '— no specific room —', 'wp-dansal' ),
				),
            )
        );
	}

	/**
	 * Entity-picker REST endpoints for musicians and instructors on the
	 * event edit screen. All three are edit_posts-gated; wp.apiFetch
	 * attaches X-WP-Nonce automatically for logged-in admin requests.
	 * `type` is a closed enum ('musician' | 'instructor') validated at
	 * the args layer, so handler bodies can trust it.
	 */
	public function register_rest_routes() {
		$edit_posts = static function () {
			return current_user_can( 'edit_posts' );
		};
		$type_arg   = array(
			'type'     => 'string',
			'required' => true,
			'enum'     => array( 'musician', 'instructor' ),
		);

		register_rest_route(
			'wpd/v1',
			'/entities/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_search_entity' ),
				'permission_callback' => $edit_posts,
				'args'                => array(
					'type' => $type_arg,
					'q'    => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $v ) {
							return is_string( $v ) && strlen( trim( $v ) ) >= 2;
						},
					),
				),
			)
		);

		register_rest_route(
			'wpd/v1',
			'/entities',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_create_entity' ),
				'permission_callback' => $edit_posts,
				'args'                => array(
					'type' => $type_arg,
					'name' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static function ( $v ) {
							return is_string( $v ) && '' !== trim( $v );
						},
					),
				),
			)
		);

		register_rest_route(
			'wpd/v1',
			'/entities/(?P<id>\d+)/promote',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_promote_entity' ),
				'permission_callback' => $edit_posts,
				'args'                => array(
					'type' => $type_arg,
					'id'   => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * REST: text query → list of `{id, name}` matches from dansal, plus
	 * a "create new" affordance rendered client-side when the query didn't
	 * match anything. Reads via the public (unauthenticated) API — search
	 * over musicians/instructors is public data on dansal.
	 */
	public function rest_search_entity( WP_REST_Request $request ) {
		$type     = $request->get_param( 'type' );
		$q        = $request->get_param( 'q' );
		$path     = 'musician' === $type ? '/api/v1/musicians' : '/api/v1/instructors';
		$name_key = 'musician' === $type ? 'bandname' : 'name';

		$result = $this->api->get_public( $path, array( 'name' => $q ) );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 502 ) );
		}

		$out = array();
		foreach ( ( is_array( $result ) ? $result : array() ) as $item ) {
			if ( isset( $item['id'], $item[ $name_key ] ) ) {
				$out[] = array(
					'id'   => (int) $item['id'],
					'name' => (string) $item[ $name_key ],
				);
			}
		}
		return rest_ensure_response( $out );
	}

	/**
	 * REST: create a new musician/instructor in dansal from a user-typed
	 * name and echo back `{id, name}`. Uses the authenticated API client
	 * (POST needs publisher auth), unlike search which is public.
	 */
	public function rest_create_entity( WP_REST_Request $request ) {
		$rate_limited = $this->check_entity_create_rate_limit();
		if ( is_wp_error( $rate_limited ) ) {
			return $rate_limited;
		}

		$type     = $request->get_param( 'type' );
		$name     = trim( (string) $request->get_param( 'name' ) );
		$path     = 'musician' === $type ? '/api/v1/musicians' : '/api/v1/instructors';
		$name_key = 'musician' === $type ? 'bandname' : 'name';

		$result = $this->api->post( $path, array( $name_key => $name ) );
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 502 ) );
		}
		if ( ! is_array( $result ) || ! isset( $result['id'], $result[ $name_key ] ) ) {
			return new WP_Error(
				'wpd_entity_bad_response',
				__( 'Unexpected response from dansal.', 'wp-dansal' ),
				array( 'status' => 502 )
			);
		}
		return rest_ensure_response(
			array(
				'id'   => (int) $result['id'],
				'name' => (string) $result[ $name_key ],
			)
		);
	}

	/**
	 * Counts this WP user's entity creations in the current rolling minute
	 * (#133) — nothing stopped a user from spam-creating musician/instructor
	 * records on the org's shared dansal account. Filterable via
	 * `wpd_entity_create_rate_limit` (default 10/minute — generous enough for
	 * an editor legitimately adding several performers to one event/series in
	 * one sitting, low enough to stop a spam loop).
	 *
	 * @return true|WP_Error
	 */
	private function check_entity_create_rate_limit() {
		$key   = self::ENTITY_CREATE_RATE_TRANSIENT . get_current_user_id();
		$count = (int) get_transient( $key );
		$limit = (int) apply_filters( 'wpd_entity_create_rate_limit', 10 );
		if ( $count >= $limit ) {
			return new WP_Error(
				'wpd_entity_rate_limited',
				__( 'Too many entities created in a short time — please wait a moment and try again.', 'wp-dansal' ),
				array( 'status' => 429 )
			);
		}
		// A sliding window: each allowed creation refreshes the minute, rather
		// than a fixed window from the first hit. Simpler, and correct under a
		// persistent object cache too (a fixed window would need reading the
		// transient's own expiry back, which isn't reliably possible once
		// transients live in the object cache instead of wp_options).
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * REST: promote a dansal musician/instructor to a local WP post so an
	 * admin can edit it. Fetches the dansal record, hands it to the matching
	 * CPT's upsert_from_dansal(), and returns the local edit URL.
	 */
	public function rest_promote_entity( WP_REST_Request $request ) {
		$type = $request->get_param( 'type' );
		$id   = (int) $request->get_param( 'id' );
		if ( $id <= 0 ) {
			return new WP_Error( 'wpd_entity_bad_id', __( 'Invalid input.', 'wp-dansal' ), array( 'status' => 400 ) );
		}
		$path   = 'musician' === $type ? '/api/v1/musicians' : '/api/v1/instructors';
		$entity = $this->api->get_public( $path . '/' . $id );
		if ( is_wp_error( $entity ) || ! is_array( $entity ) || empty( $entity['id'] ) ) {
			return new WP_Error(
				'wpd_entity_fetch_failed',
				__( 'Could not fetch entity from dansal.', 'wp-dansal' ),
				array( 'status' => 502 )
			);
		}
		$cpt     = 'musician' === $type ? wpd_plugin()->cpt_musician : wpd_plugin()->cpt_instructor;
		$post_id = $cpt->upsert_from_dansal( $entity );
		if ( ! $post_id ) {
			return new WP_Error(
				'wpd_entity_promote_failed',
				__( 'Failed to create local copy.', 'wp-dansal' ),
				array( 'status' => 500 )
			);
		}
		return rest_ensure_response(
			array(
				'post_id'  => (int) $post_id,
				'edit_url' => get_edit_post_link( $post_id, 'raw' ),
			)
		);
	}

	public function save( $post_id ) {
		$nonce = isset( $_POST['wpd_event_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['wpd_event_nonce'] ) )
			: '';
		if ( ! wp_verify_nonce( $nonce, 'wpd_event_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Per-occurrence datetimes stay flat-named because they live outside
		// the shared overlay group.
		foreach ( array(
			'_wpd_start_time' => 'wpd_start_time',
			'_wpd_end_time'   => 'wpd_end_time',
		) as $meta_key => $post_key ) {
			$value = isset( $_POST[ $post_key ] ) ? wp_unslash( $_POST[ $post_key ] ) : '';
			update_post_meta( $post_id, $meta_key, sanitize_text_field( $value ) );
		}

		// sanitize_field_group unslashes internally, so pass the raw
		// $_POST slice — double-unslashing would eat legitimate backslashes.
		$overlay_input = isset( $_POST['wpd_event'] ) && is_array( $_POST['wpd_event'] ) ? $_POST['wpd_event'] : array();
		$overlay       = WPD_Event_Fields::sanitize_field_group( $overlay_input );
		foreach ( WPD_Event_Fields::overlay_keys() as $key ) {
			update_post_meta( $post_id, $key, isset( $overlay[ $key ] ) ? $overlay[ $key ] : '' );
		}

		update_post_meta( $post_id, '_wpd_is_cancelled', ! empty( $_POST['wpd_is_cancelled'] ) ? '1' : '' );

		// Series linkage sits outside the shared overlay group. Route
		// through set_event_series so a detach also calls dansal's
		// remove-from-series endpoint before the PUT below.
		$new_series_post_id = isset( $_POST['wpd_series_post_id'] ) ? absint( $_POST['wpd_series_post_id'] ) : 0;
		$this->set_event_series( $post_id, $new_series_post_id );

		// AJAX-picker fields (musician / instructor) are system-managed and
		// still submitted flat because they're not part of the shared group.
		foreach ( array(
			'_wpd_musician_ids'     => 'wpd_musician_ids',
			'_wpd_musician_names'   => 'wpd_musician_names',
			'_wpd_instructor_ids'   => 'wpd_instructor_ids',
			'_wpd_instructor_names' => 'wpd_instructor_names',
		) as $meta_key => $post_key ) {
			$value = isset( $_POST[ $post_key ] ) ? wp_unslash( $_POST[ $post_key ] ) : '';
			update_post_meta( $post_id, $meta_key, sanitize_text_field( $value ) );
		}

		// #149: dansal refuses no_live_music together with musicians (400),
		// so musicians win and the flag is dropped with a notice.
		$no_live_music = ! empty( $_POST['wpd_no_live_music'] );
		if ( $no_live_music && self::has_musicians( $post_id ) ) {
			$no_live_music = false;
			$this->store_notice( __( '"No live music" was cleared because the event lists musicians.', 'wp-dansal' ), 'warning' );
		}
		update_post_meta( $post_id, '_wpd_no_live_music', $no_live_music ? '1' : '' );

		$this->maybe_sync_to_dansal( $post_id );
	}

	/**
	 * REST-side counterpart to save(): fires after the block editor (or
	 * any REST client) writes to /wp/v2/events/{id}. save() bails
	 * because there's no `wpd_event_nonce` in an unrelated REST request,
	 * so we mirror the sync push here. maybe_sync_to_dansal() dedups if
	 * the meta-box fallback POST also fires this request.
	 *
	 * @param WP_Post         $post
	 * @param WP_REST_Request $request
	 * @param bool            $creating
	 */
	public function rest_after_insert( $post, $request, $creating ) {
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return;
		}
		$force = '1' === $request->get_header( 'X-WPD-Force-Overwrite' );
		$this->maybe_sync_to_dansal( (int) $post->ID, $force );
	}

	/**
	 * Idempotent per-request wrapper around sync_to_dansal(). Bails on
	 * unconfigured settings and on a repeat call for the same post
	 * within one HTTP request.
	 */
	private function maybe_sync_to_dansal( $post_id, $force = false ) {
		if ( isset( self::$synced_this_request[ $post_id ] ) ) {
			return;
		}
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		self::$synced_this_request[ $post_id ] = true;
		$this->sync_to_dansal( $post_id, $force );
	}

	private function to_rfc3339( $datetime_local ) {
		if ( ! $datetime_local ) {
			return '';
		}
		try {
			$dt = new DateTime( $datetime_local, wp_timezone() );
			return $dt->format( DateTime::RFC3339 );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/** Whether the event post lists at least one dansal musician. */
	private static function has_musicians( $post_id ) {
		return (bool) array_filter( array_map( 'absint', explode( ',', (string) get_post_meta( $post_id, '_wpd_musician_ids', true ) ) ) );
	}

	private function build_payload( $post_id ) {
		$get = function ( $key ) use ( $post_id ) {
			return get_post_meta( $post_id, $key, true );
		};

		$location_post_id   = (int) $get( '_wpd_location_post_id' );
		$location_dansal_id = $location_post_id ? (int) get_post_meta( $location_post_id, WPD_CPT_Location::META_DANSAL_ID, true ) : 0;

		$pricing = null;
		if ( '' !== $get( '_wpd_pricing_type' ) ) {
			$pricing = array(
				'type'     => $get( '_wpd_pricing_type' ),
				'amount'   => (float) $get( '_wpd_pricing_amount' ),
				'currency' => $get( '_wpd_pricing_currency' ) ? $get( '_wpd_pricing_currency' ) : 'EUR',
			);
			if ( 'multiple' === $pricing['type'] ) {
				$tiers = $get( '_wpd_pricing_tiers' );
				$tiers = is_array( $tiers ) ? $tiers : array();
				$pricing['prices'] = array_map(
					function ( $tier ) {
						return array(
							'label'  => isset( $tier['label'] ) ? (string) $tier['label'] : '',
							'amount' => isset( $tier['amount'] ) ? (float) $tier['amount'] : 0.0,
						);
					},
					$tiers
				);
			}
		}

		$post = get_post( $post_id );

		// Series linkage is not a field on the event PATCH/PUT request at
		// all — it's set via set_event_series() calling the dedicated
		// series-membership endpoints instead (see there, #82).

		return array(
			'title'              => get_post_field( 'post_title', $post_id, 'raw' ),
			'description'        => $post ? self::normalize_newlines( $post->post_content ) : '',
			'start_time'         => $this->to_rfc3339( $get( '_wpd_start_time' ) ),
			'end_time'           => $this->to_rfc3339( $get( '_wpd_end_time' ) ),
			'is_cancelled'       => '1' === $get( '_wpd_is_cancelled' ),
			// Mirrors WordPress's own editorial workflow instead of a separate
			// checkbox: WP core already refuses to let a post reach 'publish'
			// status unless the saving user has the publish_posts capability
			// (Contributors are forced to 'pending'), so this can't be used
			// to bypass approval the way an independent checkbox could.
			'is_published'       => 'publish' === get_post_status( $post_id ),
			'tags'               => array_values( array_filter( explode( ',', $get( '_wpd_tags' ) ) ) ),
			'organization_id'    => $this->settings->get_org_id(),
			'location_id'        => $location_dansal_id ? $location_dansal_id : null,
			// No separate room field: dansal models a room as a child location and
			// an event's location_id points at whichever level was chosen — the
			// building or one of its rooms (API.md → Locations, #121). The local
			// _wpd_location_post_id already is that single choice.
			'pricing'            => $pricing,
			'musicians'          => array_values( array_filter( array_map( 'absint', explode( ',', $get( '_wpd_musician_ids' ) ) ) ) ),
			// #149: always sent, because PUT resets omitted fields. Never
			// true alongside musicians, which dansal rejects with 400.
			'no_live_music'      => '1' === $get( '_wpd_no_live_music' ) && ! self::has_musicians( $post_id ),
			'instructors'        => array_values( array_filter( array_map( 'absint', explode( ',', $get( '_wpd_instructor_ids' ) ) ) ) ),
			'dances'             => array_values( array_filter( array_map( 'absint', explode( ',', $get( '_wpd_dance_ids' ) ) ) ) ),
			'booking_url'        => $get( '_wpd_booking_url' ),
			'food'               => $get( '_wpd_food' ),
			'drink'              => $get( '_wpd_drink' ),
			'floor_condition'    => $get( '_wpd_floor_condition' ),
			'attributes'         => array(
				'wheelchair' => '1' === $get( '_wpd_attr_wheelchair' ),
				'bar'        => '1' === $get( '_wpd_attr_bar' ),
				'kitchen'    => '1' === $get( '_wpd_attr_kitchen' ),
			),
			'contact_name'       => $get( '_wpd_contact_name' ),
			'contact_email'      => $get( '_wpd_contact_email' ),
		);
	}

	private function sync_to_dansal( $post_id, $force = false ) {
		$payload   = $this->build_payload( $post_id );
		$dansal_id = (int) get_post_meta( $post_id, self::META_DANSAL_ID, true );

		// CREATE requires a location; an event without one cannot be created
		// server-side. UPDATE (below) accepts a null location — see the
		// DELETE .../location call that clears a previously-set location.
		if ( ! $dansal_id && empty( $payload['location_id'] ) ) {
			/* translators: %s: event title. */
			$this->store_notice( sprintf( __( 'Event "%s" was saved locally but not synced to dansal: select a synced location first.', 'wp-dansal' ), get_the_title( $post_id ) ), 'error' );
			return;
		}

		if ( $dansal_id ) {
			$current_location = ! empty( $payload['location_id'] ) ? (int) $payload['location_id'] : 0;
			$prior_location   = (int) get_post_meta( $post_id, self::META_LAST_SYNCED_LOCATION, true );

			// #134: publish/cancel transitions go through their own POST
			// endpoints so dansal applies the associated side effects
			// (clearing suggester_email/email_verified on publish, canonical
			// touchEvent on cancel) — a plain PATCH boolean would skip
			// those and leave the event in a subtly wrong state. Only the
			// becoming-true transition is routed here; going false stays
			// on the PATCH body because dansal has no unpublish/uncancel
			// endpoint. Legacy events (last-synced meta empty, pulled
			// before #134 added it) treat that as "was false".
			$prior_published = '1' === (string) get_post_meta( $post_id, self::META_LAST_SYNCED_PUBLISHED, true );
			$prior_cancelled = '1' === (string) get_post_meta( $post_id, self::META_LAST_SYNCED_CANCELLED, true );
			$curr_published  = ! empty( $payload['is_published'] );
			$curr_cancelled  = ! empty( $payload['is_cancelled'] );
			if ( ! $prior_published && $curr_published ) {
				$res = $this->api->post( "/api/v1/events/{$dansal_id}/publish", array() );
				// #143: for a publisher/user caller (the plugin's own role),
				// dansal's publishEvent looks the event up with
				// `WHERE id=? AND is_published=0`, so an already-published
				// legacy event 404s here — this is NOT the idempotent
				// no-op the comment above used to assume, and aborting on
				// it silently dropped the rest of this save (the PATCH)
				// every time. Treat a 404 as "already in the state we're
				// pushing" and continue; any other error still aborts.
				if ( is_wp_error( $res ) && 'wpd_http_404' !== $res->get_error_code() ) {
					/* translators: 1: dansal event ID, 2: underlying error message. */
					$this->store_notice( sprintf( __( 'Failed to publish dansal event #%1$d: %2$s', 'wp-dansal' ), $dansal_id, $res->get_error_message() ), 'error' );
					return;
				}
				unset( $payload['is_published'] );
			}
			if ( ! $prior_cancelled && $curr_cancelled ) {
				$res = $this->api->post( "/api/v1/events/{$dansal_id}/cancel", array() );
				// #143 review: unlike /publish, dansal's cancelEvent has no
				// is_cancelled=0 gate — it's a plain `UPDATE ... WHERE id=?`
				// that succeeds (204) whether or not the event was already
				// cancelled, for every role. Confirmed against
				// cmd/dansal/events.go; no 404-tolerance needed here.
				if ( is_wp_error( $res ) ) {
					/* translators: 1: dansal event ID, 2: underlying error message. */
					$this->store_notice( sprintf( __( 'Failed to cancel dansal event #%1$d: %2$s', 'wp-dansal' ), $dansal_id, $res->get_error_message() ), 'error' );
					return;
				}
				unset( $payload['is_cancelled'] );
			}

			// Clearing a nullable *int reference (location_id, organization_id)
			// via PATCH is not possible: merge-patch can't distinguish "field
			// omitted" from "explicitly null" for a plain scalar, and dansal's
			// PATCH handler ignores such omissions. The dansal API exposes
			// DELETE /events/{id}/location (see dansal API.md → Events →
			// Relationship sub-resources) precisely for this transition.
			if ( $prior_location && 0 === $current_location ) {
				$clear = $this->api->delete( "/api/v1/events/{$dansal_id}/location" );
				if ( is_wp_error( $clear ) ) {
					/* translators: 1: dansal event ID, 2: underlying error message. */
					$this->store_notice( sprintf( __( 'Failed to clear location on dansal event #%1$d: %2$s', 'wp-dansal' ), $dansal_id, $clear->get_error_message() ), 'error' );
					return;
				}
				// DELETE bumped dansal's changed_at. Adopt the new value so
				// the PATCH below is not rejected by our own write.
				$this->refresh_baseline( $post_id, $dansal_id );
			}

			// PATCH (RFC 7396 merge-patch) so fields the plugin doesn't manage
			// (images) survive a WP-side save. Strip null values so an unset
			// optional field leaves the dansal-side value untouched instead
			// of clearing it; empty strings on text fields stay, they mean
			// the user cleared it. Note this does NOT apply within `pricing`
			// (see build_payload()) or the timetable (its own sub-resource,
			// see push_timetable()) — both are replaced wholesale rather than
			// deep-merged, so each sends WP's full view rather than relying
			// on omission to preserve the dansal-side value.
			$patch = array_filter(
				$payload,
				static function ( $v ) {
					return null !== $v;
				}
			);
			// #135: optimistic concurrency. Send the weak ETag over the
			// last-pulled changed_at so a concurrent dansal-side edit
			// surfaces as 412 instead of last-write-wins. A forced save
			// sends `*`, which dansal accepts unconditionally.
			$if_match_headers = $force ? array( 'If-Match' => '*' ) : $this->if_match_headers( $post_id );
			$result           = $this->api->patch( "/api/v1/events/{$dansal_id}", $patch, $if_match_headers );
			if ( is_wp_error( $result ) && 'wpd_http_412' === $result->get_error_code() ) {
				// dansal changed since our last pull. If its content already
				// equals what we are saving, the change is not a conflict:
				// adopt its changed_at and retry once.
				$current     = $this->api->get( "/api/v1/events/{$dansal_id}" );
				$has_current = ! is_wp_error( $current ) && is_array( $current ) && ! empty( $current['id'] );
				if ( $has_current && ! $this->differs_from_local( $post_id, $current ) ) {
					$this->store_baseline( $post_id, $current );
					$result = $this->api->patch( "/api/v1/events/{$dansal_id}", $patch, $this->if_match_headers( $post_id ) );
				}
				if ( is_wp_error( $result ) && 'wpd_http_412' === $result->get_error_code() ) {
					if ( $has_current ) {
						// Stash the dansal version so the edit screen shows the hint.
						$this->stash_pending_pull( $post_id, $current, (int) strtotime( (string) ( $current['changed_at'] ?? '' ) ) );
					}
					/* translators: %d: dansal event ID. */
					$this->store_notice( sprintf( __( 'Dansal event #%d changed since your last sync — your edit was not applied. Review the dansal changes on this event before saving again.', 'wp-dansal' ), $dansal_id ), 'error' );
					return;
				}
			}
			if ( is_wp_error( $result ) ) {
				/* translators: 1: dansal event ID, 2: underlying error message. */
				$this->store_notice( sprintf( __( 'Failed to update dansal event #%1$d: %2$s', 'wp-dansal' ), $dansal_id, $result->get_error_message() ), 'error' );
			} else {
				// Marks this push as the most recent known sync point, so a
				// pull-sync (maybe_pull_sync()) right after doesn't consider
				// dansal "newer" than what we just wrote and pull it right
				// back on top of itself.
				update_post_meta( $post_id, self::META_LAST_SYNCED_AT, time() );
				update_post_meta( $post_id, self::META_LAST_SYNCED_LOCATION, $current_location );
				update_post_meta( $post_id, self::META_LAST_SYNCED_PUBLISHED, $curr_published ? '1' : '' );
				update_post_meta( $post_id, self::META_LAST_SYNCED_CANCELLED, $curr_cancelled ? '1' : '' );
				// #135: advance the stored changed_at from the PATCH
				// response so the *next* PATCH's If-Match uses the new
				// value; clear on missing shape rather than sending a
				// stale ETag that would 412 the next legitimate save.
				$this->store_baseline( $post_id, is_array( $result ) ? $result : array() );
				$this->clear_pending_pull( $post_id );
				$this->push_timetable( $post_id, $dansal_id );
				$this->push_image( $post_id, $dansal_id );
			}
			return;
		}

		$result = $this->api->post( '/api/v1/events', $payload );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: underlying error message. */
			$this->store_notice( sprintf( __( 'Failed to create dansal event: %s', 'wp-dansal' ), $result->get_error_message() ), 'error' );
			return;
		}

		// POST /api/v1/events always responds with a JSON array of created
		// events (even for a single-object request body) — see
		// createEvent()'s `json.NewEncoder(w).Encode(allCreatedEvents)`.
		$new_id = isset( $result[0]['id'] ) ? $result[0]['id'] : 0;
		if ( $new_id ) {
			update_post_meta( $post_id, self::META_DANSAL_ID, $new_id );
			update_post_meta( $post_id, self::META_LAST_SYNCED_AT, time() );
			update_post_meta( $post_id, self::META_LAST_SYNCED_LOCATION, ! empty( $payload['location_id'] ) ? (int) $payload['location_id'] : 0 );
			update_post_meta( $post_id, self::META_LAST_SYNCED_PUBLISHED, ! empty( $payload['is_published'] ) ? '1' : '' );
			update_post_meta( $post_id, self::META_LAST_SYNCED_CANCELLED, ! empty( $payload['is_cancelled'] ) ? '1' : '' );
			$this->store_baseline( $post_id, isset( $result[0] ) && is_array( $result[0] ) ? $result[0] : array() );
			/* translators: %d: newly created dansal event ID. */
			$this->store_notice( sprintf( __( 'Created dansal event #%d.', 'wp-dansal' ), $new_id ), 'success' );
			$this->push_timetable( $post_id, $new_id );
			$this->push_image( $post_id, $new_id );
		}
	}

	/**
	 * Event images are dansal's own upload sub-resource (multipart, not part
	 * of the PATCH/PUT body — see API.md → Events → Images), sourced from
	 * WordPress's native Featured Image so no dedicated upload control is
	 * needed on the edit screen (#101). Only fires when the attached
	 * thumbnail actually changed since the last push, so an unrelated field
	 * edit doesn't re-upload the same image on every save.
	 */
	private function push_image( $post_id, $dansal_id ) {
		$thumbnail_id = (int) get_post_thumbnail_id( $post_id );
		$last_synced  = (int) get_post_meta( $post_id, self::META_LAST_SYNCED_IMAGE, true );
		if ( $thumbnail_id === $last_synced ) {
			return;
		}

		// dansal's canonical event-image route (#146; dansal 9617844, "phase
		// 23") is /api/v1/events/{id}/image; the old /api/v1/images/{id}
		// still works as a deprecated alias (RFC 9745 Deprecation header), so
		// a dansal predating the canonical route (404/405) still gets the
		// write via that fallback.
		if ( ! $thumbnail_id ) {
			$result = $this->api->delete( "/api/v1/events/{$dansal_id}/image" );
			if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'wpd_http_404', 'wpd_http_405' ), true ) ) {
				$result = $this->api->delete( "/api/v1/images/{$dansal_id}" );
			}
			// A 404 here just means dansal never had an image for this event
			// in the first place (e.g. it was already cleared dansal-side) —
			// that's not a failure worth surfacing to the admin.
			if ( is_wp_error( $result ) && 'wpd_http_404' !== $result->get_error_code() ) {
				/* translators: 1: dansal event ID, 2: underlying error message. */
				$this->store_notice( sprintf( __( 'Failed to remove image on dansal event #%1$d: %2$s', 'wp-dansal' ), $dansal_id, $result->get_error_message() ), 'error' );
				return;
			}
			update_post_meta( $post_id, self::META_LAST_SYNCED_IMAGE, 0 );
			return;
		}

		$file_path = get_attached_file( $thumbnail_id );
		if ( ! $file_path || ! is_readable( $file_path ) ) {
			return;
		}
		$result = $this->api->post_multipart( "/api/v1/events/{$dansal_id}/image", $file_path );
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'wpd_http_404', 'wpd_http_405' ), true ) ) {
			$result = $this->api->post_multipart( "/api/v1/images/{$dansal_id}", $file_path );
		}
		if ( is_wp_error( $result ) ) {
			/* translators: 1: dansal event ID, 2: underlying error message. */
			$this->store_notice( sprintf( __( 'Failed to upload image for dansal event #%1$d: %2$s', 'wp-dansal' ), $dansal_id, $result->get_error_message() ), 'error' );
			return;
		}
		update_post_meta( $post_id, self::META_LAST_SYNCED_IMAGE, $thumbnail_id );
	}

	/**
	 * Timetable is its own dansal sub-resource (API.md, POST|PUT
	 * /api/v1/events/{id}/timetable) — not part of the event PATCH/PUT body
	 * at all, so it needs its own request. Uses PUT (atomic replace-all,
	 * `[]` clears it) rather than POST (append-only) since a WP save
	 * represents "this is the complete timetable now", matching how the
	 * edit screen only shows one growable table rather than an add-only log.
	 *
	 * Sends the full stored shape (including description/room/location_id/
	 * musician_id, which the WP edit screen doesn't expose editing yet —
	 * see render_timetable_fields()) so a WP-side save doesn't drop fields
	 * set via dansal-web; write_event_post() is what keeps that shape
	 * current on every pull.
	 */
	private function push_timetable( $post_id, $dansal_id ) {
		$entries = get_post_meta( $post_id, '_wpd_timetable', true );
		$entries = is_array( $entries ) ? $entries : array();

		$payload = array_map(
			function ( $entry ) {
				$location_id = isset( $entry['location_id'] ) ? absint( $entry['location_id'] ) : 0;
				$musician_id = isset( $entry['musician_id'] ) ? absint( $entry['musician_id'] ) : 0;
				return array(
					'start_time'  => isset( $entry['start_time'] ) ? (string) $entry['start_time'] : '',
					'end_time'    => isset( $entry['end_time'] ) ? (string) $entry['end_time'] : '',
					'title'       => isset( $entry['title'] ) ? (string) $entry['title'] : '',
					'description' => isset( $entry['description'] ) ? (string) $entry['description'] : '',
					'room'        => isset( $entry['room'] ) ? (string) $entry['room'] : '',
					'entry_type'  => isset( $entry['entry_type'] ) && 'workshop' === $entry['entry_type'] ? 'workshop' : 'bal',
					'location_id' => $location_id ? $location_id : null,
					'musician_id' => $musician_id ? $musician_id : null,
				);
			},
			$entries
		);

		$result = $this->api->put( "/api/v1/events/{$dansal_id}/timetable", $payload );
		if ( is_wp_error( $result ) ) {
			/* translators: 1: dansal event ID, 2: underlying error message. */
			$this->store_notice( sprintf( __( 'Failed to update dansal event #%1$d timetable: %2$s', 'wp-dansal' ), $dansal_id, $result->get_error_message() ), 'error' );
		}
	}

	/**
	 * Pull-sync: import/refresh the org's dansal events into WordPress.
	 * Runs lazily whenever an admin opens the Dance Events list screen (see
	 * load-edit.php hook). Authenticated (not get_public()) so it also
	 * picks up the org's unpublished/draft events, per API.md: "Authenticated
	 * users see their organization's draft events too."
	 */
	public function maybe_pull_sync() {
		global $typenow;
		if ( self::POST_TYPE !== $typenow || ! $this->settings->is_configured() ) {
			return;
		}
		$this->run_pull_sync();
	}

	/**
	 * The actual pull-sync body, extracted so #140's WP-Cron tick can
	 * call it without the typenow guard maybe_pull_sync() uses to keep
	 * admin-view triggers scoped to the events list screen. Same 30s
	 * transient lock, same conditional-GET short-circuit.
	 */
	public function run_pull_sync() {
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		if ( get_transient( 'wpd_event_pull_lock' ) ) {
			return;
		}
		set_transient( 'wpd_event_pull_lock', 1, 30 );

		// #136: conditional GET. Store the list ETag from the last full
		// pull so a subsequent tab-open short-circuits into a 304 (no
		// diff loop, no per-event pull_one_event work) when dansal has
		// nothing new — the common case.
		$etag_key   = 'wpd_events_pull_etag';
		$last_etag  = (string) get_option( $etag_key, '' );
		$new_etag   = null;
		$result     = $this->api->get_all_pages(
			'/api/v1/events',
			array( 'organization_id' => $this->settings->get_org_id() ),
			'' !== $last_etag ? $last_etag : null,
			$new_etag
		);
		if ( null === $result ) {
			// 304 Not Modified — nothing to do; keep the stored ETag.
			return;
		}
		if ( is_wp_error( $result ) ) {
			return;
		}
		if ( '' !== (string) $new_etag ) {
			update_option( $etag_key, (string) $new_etag, false );
		}

		$created = 0;
		$updated = 0;
		$events  = is_array( $result ) ? $result : array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$status = $this->pull_one_event( $event );
			if ( 'created' === $status ) {
				++$created;
			} elseif ( 'updated' === $status ) {
				++$updated;
			}
		}

		if ( $created || $updated ) {
			$this->store_notice(
				sprintf(
					/* translators: 1: number of newly imported events, 2: number of refreshed events. */
					__( 'Synced with dansal: %1$d new event(s) imported, %2$d refreshed.', 'wp-dansal' ),
					$created,
					$updated
				),
				'success'
			);
		}
	}

	/**
	 * Fetches and applies exactly one event by its dansal id (#141): the
	 * webhook receiver's counterpart to run_pull_sync()'s org-wide walk, for
	 * reacting to a single push notification without a full pull. An existing
	 * local post still stashes the fetched version for admin confirmation
	 * (pull_one_event()'s #47 rule — a push is no more trusted than any other
	 * pull source); only a brand-new event not yet seen locally is written
	 * immediately.
	 *
	 * @param int $dansal_id
	 * @return string|WP_Error 'created', 'updated', or 'unchanged' — never
	 *                         null, so a caller building an HTTP response
	 *                         always has a concrete status string — or a
	 *                         WP_Error if the fetch itself failed.
	 */
	public function pull_event_by_dansal_id( $dansal_id ) {
		$event = $this->api->get( "/api/v1/events/{$dansal_id}" );
		if ( is_wp_error( $event ) ) {
			return $event;
		}
		if ( ! is_array( $event ) || empty( $event['id'] ) ) {
			return new WP_Error( 'wpd_webhook_bad_event', __( 'Unexpected event payload from dansal.', 'wp-dansal' ) );
		}
		$status = $this->pull_one_event( $event );
		return $status ? $status : 'unchanged';
	}

	/**
	 * Frontend visitors trigger a lightweight single-item refresh (one
	 * GET /api/v1/events/{id}, not the whole org list) when viewing this
	 * event's page, rate-limited per post so repeated page views/bot
	 * traffic don't hammer dansal. This exists because maybe_pull_sync()
	 * only runs when someone opens the Dance Events list in wp-admin — a
	 * public page would otherwise show stale data until that happens.
	 */
	public function maybe_refresh_single( $post_id ) {
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		// Only refresh public posts; drafts/trash/private have no public page
		// to keep fresh and should never trigger backend calls from visitors.
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		$dansal_id = (int) get_post_meta( $post_id, self::META_DANSAL_ID, true );
		if ( ! $dansal_id ) {
			return;
		}
		// Global short lock caps fan-out across all posts under traffic bursts
		// (bots crawling many distinct URLs at once); per-post lock throttles
		// repeated hits on the same URL.
		$global_lock_key = 'wpd_event_refresh_global';
		if ( get_transient( $global_lock_key ) ) {
			return;
		}
		$lock_key = 'wpd_event_refresh_' . $post_id;
		if ( get_transient( $lock_key ) ) {
			return;
		}
		set_transient( $global_lock_key, 1, 5 );
		set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );

		$event = $this->api->get( "/api/v1/events/{$dansal_id}" );
		if ( is_wp_error( $event ) || ! is_array( $event ) || empty( $event['id'] ) ) {
			return;
		}

		$this->reconcile_dansal_event( $post_id, $event );
	}

	/**
	 * Stash a dansal payload as this event's pending update. The edit screen
	 * shows it as a yellow hint until the admin syncs it or saves over it.
	 */
	private function stash_pending_pull( $post_id, array $event, $changed_at ) {
		set_transient( 'wpd_event_pending_pull_' . $post_id, $event, DAY_IN_SECONDS );
		update_post_meta( $post_id, '_wpd_pending_pull', $changed_at ? (int) $changed_at : time() );
	}

	/**
	 * Decides what a dansal event that changed since our baseline means.
	 *
	 * A newer changed_at alone is not a conflict. Only a content difference
	 * is stashed as a pending update; otherwise the baseline is adopted.
	 */
	private function reconcile_dansal_event( $post_id, array $event ) {
		$changed_at = ! empty( $event['changed_at'] ) ? (int) strtotime( (string) $event['changed_at'] ) : 0;
		$baseline   = (int) get_post_meta( $post_id, self::META_LAST_PULLED_CHANGED_AT, true );
		if ( ! $changed_at || $changed_at <= $baseline ) {
			return; // Already current, or dansal reports no change.
		}
		if ( $this->differs_from_local( $post_id, $event ) ) {
			$this->stash_pending_pull( $post_id, $event, $changed_at );
			return;
		}
		$this->store_baseline( $post_id, $event );
		$this->clear_pending_pull( $post_id );
	}

	/**
	 * Compares a dansal event with the local WordPress copy of $post_id.
	 *
	 * Only fields that dansal returns on GET are compared. Food, drink, floor
	 * condition, contact name, musicians and dances are not returned, so they
	 * are not checked. Tags are not compared either: dansal filters them against
	 * its own vocabulary, so a local tag it dropped would always differ.
	 */
	private function differs_from_local( $post_id, array $remote ) {
		$local = $this->build_payload( $post_id );
		$post  = get_post( $post_id );

		if ( array_key_exists( 'title', $remote ) && trim( (string) $remote['title'] ) !== trim( $local['title'] ) ) {
			return true;
		}
		if ( array_key_exists( 'description', $remote ) ) {
			$local_html  = self::sanitize_dansal_description( self::normalize_newlines( $post ? $post->post_content : '' ) );
			$remote_html = self::sanitize_dansal_description( self::normalize_newlines( (string) $remote['description'] ) );
			if ( $local_html !== $remote_html ) {
				return true;
			}
		}
		foreach ( array( 'start_time', 'end_time' ) as $key ) {
			if ( array_key_exists( $key, $remote ) && self::epoch( $remote[ $key ] ) !== self::epoch( $local[ $key ] ) ) {
				return true;
			}
		}
		foreach ( array( 'is_cancelled', 'is_published', 'no_live_music' ) as $key ) {
			if ( array_key_exists( $key, $remote ) && (bool) $remote[ $key ] !== (bool) $local[ $key ] ) {
				return true;
			}
		}
		if ( array_key_exists( 'location_id', $remote ) && (int) $remote['location_id'] !== (int) $local['location_id'] ) {
			return true;
		}
		if ( array_key_exists( 'booking_url', $remote ) && trim( (string) $remote['booking_url'] ) !== trim( (string) $local['booking_url'] ) ) {
			return true;
		}
		// An empty contact email falls back to the organisation's address on
		// dansal's side, so only a non-empty local value is compared.
		if ( '' !== trim( (string) $local['contact_email'] ) && array_key_exists( 'contact_email', $remote ) && trim( (string) $remote['contact_email'] ) !== trim( $local['contact_email'] ) ) {
			return true;
		}
		if ( null !== $local['pricing'] && array_key_exists( 'pricing', $remote ) ) {
			$remote_pricing = is_array( $remote['pricing'] ) ? $remote['pricing'] : array();
			if (
				( $remote_pricing['type'] ?? '' ) !== $local['pricing']['type']
				|| round( (float) ( $remote_pricing['amount'] ?? 0 ), 2 ) !== round( (float) $local['pricing']['amount'], 2 )
				|| ( $remote_pricing['currency'] ?? '' ) !== $local['pricing']['currency']
			) {
				return true;
			}
		}
		if ( isset( $remote['attributes'] ) && is_array( $remote['attributes'] ) ) {
			foreach ( $local['attributes'] as $key => $value ) {
				if ( array_key_exists( $key, $remote['attributes'] ) && (bool) $remote['attributes'][ $key ] !== (bool) $value ) {
					return true;
				}
			}
		}
		if ( array_key_exists( 'instructors', $remote ) && is_array( $remote['instructors'] ) ) {
			$remote_ids = array_map(
				static function ( $item ) {
					return absint( is_array( $item ) ? ( $item['id'] ?? 0 ) : $item );
				},
				$remote['instructors']
			);
			$local_ids  = $local['instructors'];
			sort( $remote_ids );
			sort( $local_ids );
			if ( $remote_ids !== $local_ids ) {
				return true;
			}
		}
		return false;
	}

	/** Converts CRLF and lone CR to LF. WordPress and dansal store line endings differently. */
	private static function normalize_newlines( $text ) {
		return str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
	}

	/** Unix time of an RFC 3339 / dansal timestamp, 0 when empty. */
	private static function epoch( $value ) {
		return $value ? (int) strtotime( (string) $value ) : 0;
	}

	/**
	 * If-Match header for PATCH, from the stored baseline. Empty when never pulled.
	 * Sent in the form dansal returns in its ETag header: a quoted timestamp, no W/ prefix.
	 */
	private function if_match_headers( $post_id ) {
		$last_pulled = (int) get_post_meta( $post_id, self::META_LAST_PULLED_CHANGED_AT, true );
		return $last_pulled > 0 ? array( 'If-Match' => '"' . $last_pulled . '"' ) : array();
	}

	/** Records dansal's changed_at and changed_by as this site's sync baseline. */
	private function store_baseline( $post_id, array $event ) {
		$changed_at = ! empty( $event['changed_at'] ) ? (int) strtotime( (string) $event['changed_at'] ) : 0;
		update_post_meta( $post_id, self::META_LAST_PULLED_CHANGED_AT, $changed_at );
		update_post_meta( $post_id, self::META_LAST_PULLED_CHANGED_BY, isset( $event['changed_by'] ) ? (string) $event['changed_by'] : '' );
	}

	/**
	 * Re-reads dansal's changed_at after a write this plugin made itself
	 * (e.g. DELETE /location), so the next PATCH's If-Match is not stale.
	 */
	private function refresh_baseline( $post_id, $dansal_id ) {
		$event = $this->api->get( "/api/v1/events/{$dansal_id}" );
		if ( ! is_wp_error( $event ) && is_array( $event ) && ! empty( $event['id'] ) ) {
			$this->store_baseline( $post_id, $event );
		}
	}

	private function clear_pending_pull( $post_id ) {
		delete_transient( 'wpd_event_pending_pull_' . $post_id );
		delete_post_meta( $post_id, '_wpd_pending_pull' );
	}

	private function has_pending_pull( $post_id ) {
		return (bool) get_post_meta( $post_id, '_wpd_pending_pull', true )
			&& (bool) get_transient( 'wpd_event_pending_pull_' . $post_id );
	}

	/**
	 * Before the edit screen renders, checks dansal for changes made by someone
	 * else. Changes whose content matches WordPress are adopted silently; the
	 * rest become the pending update the edit screen shows.
	 *
	 * @return int The post ID being edited, or 0 when there is nothing to check.
	 */
	private function refresh_dansal_changes_for_edit_screen() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) || ! $this->settings->is_configured() ) {
			return 0;
		}
		$dansal_id = (int) get_post_meta( $post_id, self::META_DANSAL_ID, true );
		if ( ! $dansal_id ) {
			return 0;
		}
		$event = $this->api->get( "/api/v1/events/{$dansal_id}" );
		if ( ! is_wp_error( $event ) && is_array( $event ) && ! empty( $event['id'] ) ) {
			$this->reconcile_dansal_event( $post_id, $event );
		}
		return $post_id;
	}

	/** Config for admin-event-sync.js: whether a Force/Cancel confirmation is needed on save. */
	private function event_sync_config( $post_id ) {
		return array(
			'pending' => $post_id ? $this->has_pending_pull( $post_id ) : false,
			'i18n'    => array(
				'message' => __( 'Dansal has changes to this event made by someone else. Force overwrites them with the version you are saving. Continue?', 'wp-dansal' ),
				'force'   => __( 'Force', 'wp-dansal' ),
				'cancel'  => __( 'Cancel', 'wp-dansal' ),
			),
		);
	}

	/**
	 * Same as wp_kses_post but strips color-family CSS from inline styles.
	 *
	 * dansal's own editor renders on a dark theme, so descriptions can carry
	 * things like <span style="color:#fff"> that show as white-on-white in
	 * the WP editor's white background. Layout styles (margins, text-align,
	 * etc.) still round-trip; only the color-family properties are dropped.
	 */
	private static function sanitize_dansal_description( $html ) {
		$strip = static function ( $props ) {
			return array_values( array_diff( $props, array( 'color', 'background', 'background-color' ) ) );
		};
		add_filter( 'safe_style_css', $strip );
		$out = wp_kses_post( (string) $html );
		remove_filter( 'safe_style_css', $strip );
		return $out;
	}

	/**
	 * @return int WordPress post ID linked to this dansal event, or 0.
	 */
	public static function find_post_id_by_dansal_id( $dansal_id ) {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'meta_key'       => self::META_DANSAL_ID,
				'meta_value'     => (int) $dansal_id,
				'fields'         => 'ids',
			)
		);
		return $posts ? (int) $posts[0] : 0;
	}

	/**
	 * @return string|null 'created', 'updated', or null if skipped/unchanged.
	 */
	private function pull_one_event( array $event ) {
		if ( empty( $event['id'] ) ) {
			return null;
		}
		$dansal_id = (int) $event['id'];

		$post_id = self::find_post_id_by_dansal_id( $dansal_id );

		if ( $post_id ) {
			// Same rule as the edit screen: a dansal-side change only shows as
			// a pending update when its content differs from WordPress.
			$this->reconcile_dansal_event( $post_id, $event );
			return null;
		}

		remove_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ) );
		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => ! empty( $event['is_published'] ) ? 'publish' : 'draft',
				'post_title'   => isset( $event['title'] ) ? $event['title'] : '',
				// Filtered through wp_kses_post here too, matching
				// write_event_post() below, so the initial insert doesn't
				// briefly persist unfiltered dansal HTML.
				'post_content' => apply_filters( 'wpd_event_description_kses', true, $event )
					? self::sanitize_dansal_description( isset( $event['description'] ) ? (string) $event['description'] : '' )
					: ( isset( $event['description'] ) ? (string) $event['description'] : '' ),
			),
			true
		);
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ) );

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return null;
		}

		$this->write_event_post( $post_id, $event );
		return 'created';
	}

	private function from_rfc3339( $value ) {
		if ( ! $value ) {
			return '';
		}
		try {
			$dt = new DateTime( $value );
			$dt->setTimezone( wp_timezone() );
			return $dt->format( 'Y-m-d\TH:i' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * Resolves dansal's dance_names (the list endpoint has no dance IDs) back
	 * to local dance IDs by matching against the cached /api/v1/dances
	 * vocabulary, which is also what the meta box's dance <select> uses.
	 */
	private function resolve_dance_ids( $names ) {
		if ( empty( $names ) || ! is_array( $names ) ) {
			return array();
		}
		$by_name = array();
		foreach ( $this->get_dances_vocabulary() as $dance ) {
			if ( isset( $dance['name'], $dance['id'] ) ) {
				$by_name[ $dance['name'] ] = (int) $dance['id'];
			}
		}
		$ids = array();
		foreach ( $names as $name ) {
			if ( isset( $by_name[ $name ] ) ) {
				$ids[] = $by_name[ $name ];
			}
		}
		return $ids;
	}

	/**
	 * Writes a dansal event object onto a (new or existing) local post.
	 * Only touches title/content/status via wp_update_post() if something
	 * actually changed; save_post is unhooked around that call so the pull
	 * can't re-trigger a push right back to dansal.
	 */
	public function render_pending_pull_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || self::POST_TYPE !== $screen->post_type ) {
			return;
		}
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! get_post_meta( $post_id, '_wpd_pending_pull', true ) ) {
			return;
		}
		if ( ! get_transient( 'wpd_event_pending_pull_' . $post_id ) ) {
			// Marker was left behind but the transient expired -- clean up.
			delete_post_meta( $post_id, '_wpd_pending_pull' );
			return;
		}
		$sync = WPD_Admin_Action::url( 'wpd_event_pull_accept', array( 'post' => $post_id ) );
		printf(
			'<div class="notice notice-warning"><p>%s</p><p><a class="button button-primary" href="%s">%s</a></p></div>',
			esc_html__( 'Dansal has changes to this event made by someone else. Sync the dansal version to WordPress, or save and choose Force to overwrite dansal with your version.', 'wp-dansal' ),
			esc_url( $sync ),
			esc_html__( 'Sync dansal version to WordPress', 'wp-dansal' )
		);
	}

	public function handle_pull_accept() {
		$post_id = isset( $_REQUEST['post'] ) ? absint( $_REQUEST['post'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-dansal' ), 403 );
		}
		$this->apply_pending_pull( $post_id );
		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/**
	 * Applies $post_id's stashed pending pull, if any. Shared by the
	 * single-post "Accept dansal version" notice button (handle_pull_accept())
	 * and the "Accept dansal update" bulk action (handle_bulk_accept_pull(),
	 * #102) so both go through the same re-fetch-fresh/fallback logic.
	 *
	 * @return bool True if a pending pull existed and was applied.
	 */
	private function apply_pending_pull( $post_id ) {
		if ( ! get_post_meta( $post_id, '_wpd_pending_pull', true ) ) {
			return false;
		}
		// Re-fetch fresh rather than trusting the stashed snapshot: it can be
		// up to a day old by the time the admin clicks Accept, so a dansal-side
		// edit landing in that gap (e.g. a musician added after the notice was
		// stashed) would otherwise be silently dropped on accept (#71).
		$dansal_id = (int) get_post_meta( $post_id, self::META_DANSAL_ID, true );
		$event     = $dansal_id ? $this->api->get( "/api/v1/events/{$dansal_id}" ) : null;
		if ( is_wp_error( $event ) || ! is_array( $event ) || empty( $event['id'] ) ) {
			// Fresh fetch failed -- fall back to the stashed snapshot rather
			// than leaving the admin's Accept click with no effect.
			$event = get_transient( 'wpd_event_pending_pull_' . $post_id );
		}
		if ( is_array( $event ) ) {
			$this->write_event_post( $post_id, $event );
		}
		delete_transient( 'wpd_event_pending_pull_' . $post_id );
		delete_post_meta( $post_id, '_wpd_pending_pull' );
		return true;
	}

	/**
	 * Links a pulled event to its venue.
	 *
	 * dansal's location_id may be a room, or any location outside this org's
	 * list, so it often has no local post yet — it's then fetched and
	 * imported on demand. If it still can't be resolved (dansal unreachable),
	 * the existing local link and its baseline are left alone: blanking them
	 * would make the next WP save read "location cleared" and issue
	 * DELETE /events/{id}/location, erasing the venue on dansal too (#121).
	 * Only a location_id of 0 — dansal itself saying "no venue" — clears it.
	 *
	 * @return bool False if dansal named a location that couldn't be imported
	 *              (nothing was changed); true otherwise.
	 */
	private function apply_pulled_location( $post_id, array $event ) {
		$location_id = isset( $event['location_id'] ) ? (int) $event['location_id'] : 0;

		if ( $location_id <= 0 ) {
			update_post_meta( $post_id, '_wpd_location_post_id', '' );
			// Baseline for detecting a user-driven "clear location" on the next
			// push — see sync_to_dansal() for the DELETE .../location call.
			update_post_meta( $post_id, self::META_LAST_SYNCED_LOCATION, 0 );
			return true;
		}

		$location_post_id = wpd_plugin()->cpt_location->ensure_local_post( $location_id );
		if ( ! $location_post_id ) {
			/* translators: 1: event title, 2: dansal location ID. */
			$this->store_notice( sprintf( __( 'Event "%1$s": dansal location #%2$d could not be imported, so the previous local location was kept.', 'wp-dansal' ), get_the_title( $post_id ), $location_id ), 'error' );
			return false;
		}

		update_post_meta( $post_id, '_wpd_location_post_id', $location_post_id );
		update_post_meta( $post_id, self::META_LAST_SYNCED_LOCATION, $location_id );
		return true;
	}

	/**
	 * One-shot upgrade from the pre-#121 room model, in small batches on
	 * admin page loads (it needs dansal round-trips, so it can't run on every
	 * request or in one go).
	 *
	 * Events used to carry a separate room_id + room_name. Dansal converted
	 * its rooms into child locations with *new* ids (`INSERT INTO locations …
	 * SELECT … FROM rooms`) and re-pointed each event's location_id at its
	 * room — so the old room id must NOT be read as a location id. Instead
	 * each event's venue is re-read from dansal; only when that isn't possible
	 * (event not on dansal anymore) is the stored room *name* matched against
	 * the building's rooms.
	 */
	public function maybe_migrate_legacy_rooms() {
		if ( get_option( self::OPTION_ROOMS_MIGRATED ) || wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		if ( ! $this->settings->is_configured() || get_transient( 'wpd_rooms_migration_backoff' ) ) {
			return;
		}

		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 10,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array(
					array(
						'key'     => '_wpd_room_id',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);
		if ( ! $ids ) {
			update_option( self::OPTION_ROOMS_MIGRATED, 1 );
			return;
		}

		foreach ( $ids as $post_id ) {
			if ( ! $this->migrate_legacy_room( (int) $post_id ) ) {
				// dansal (or the network) failed for this event; don't retry on
				// every admin page load.
				set_transient( 'wpd_rooms_migration_backoff', 1, 10 * MINUTE_IN_SECONDS );
				return;
			}
		}
	}

	/**
	 * @return bool True when the event no longer carries legacy room meta;
	 *              false when it must be retried later (transient failure).
	 */
	private function migrate_legacy_room( $post_id ) {
		$dansal_id = (int) get_post_meta( $post_id, self::META_DANSAL_ID, true );
		$room_name = trim( (string) get_post_meta( $post_id, '_wpd_room_name', true ) );

		if ( $dansal_id ) {
			$event = $this->api->get( "/api/v1/events/{$dansal_id}" );
			if ( ! is_wp_error( $event ) && is_array( $event ) && ! empty( $event['id'] ) ) {
				if ( ! $this->apply_pulled_location( $post_id, $event ) ) {
					return false;
				}
				$this->drop_legacy_room_meta( $post_id );
				return true;
			}
			// Anything but "this event is gone" is worth a retry.
			if ( ! is_wp_error( $event ) || 'wpd_http_404' !== $event->get_error_code() ) {
				return false;
			}
		}

		// Local-only event (or gone from dansal): match the room by name.
		$building = (int) get_post_meta( $post_id, '_wpd_location_post_id', true );
		if ( $room_name && $building && ! WPD_CPT_Location::is_room( $building ) ) {
			foreach ( wpd_plugin()->cpt_location->fetch_rooms_for_post( $building ) as $room ) {
				if ( 0 === strcasecmp( trim( $room['name'] ), $room_name ) ) {
					update_post_meta( $post_id, '_wpd_location_post_id', $room['post_id'] );
					break;
				}
			}
		}
		$this->drop_legacy_room_meta( $post_id );
		return true;
	}

	private function drop_legacy_room_meta( $post_id ) {
		delete_post_meta( $post_id, '_wpd_room_id' );
		delete_post_meta( $post_id, '_wpd_room_name' );
	}

	private function write_event_post( $post_id, array $event ) {
		$title       = isset( $event['title'] ) ? $event['title'] : '';
		// dansal writers cross a trust boundary WordPress doesn't know
		// about — they're not authenticated WP users, so we can't grant
		// them WP-Author-level HTML privileges. wp_kses_post is what WP
		// applies to Contributor input, and matches the safe intersection
		// of tags site owners already expect in post_content. Filterable
		// via wpd_event_description_kses for anyone who has verified their
		// dansal writers are trusted at Author level.
		$description = isset( $event['description'] ) ? (string) $event['description'] : '';
		if ( apply_filters( 'wpd_event_description_kses', true, $event ) ) {
			$description = self::sanitize_dansal_description( $description );
		}
		$status      = ! empty( $event['is_published'] ) ? 'publish' : 'draft';

		$post = get_post( $post_id );
		if ( $post && ( $post->post_title !== $title || $post->post_content !== $description || $post->post_status !== $status ) ) {
			remove_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ) );
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_title'   => $title,
					'post_content' => $description,
					'post_status'  => $status,
				)
			);
			add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ) );
		}

		update_post_meta( $post_id, '_wpd_start_time', $this->from_rfc3339( isset( $event['start_time'] ) ? $event['start_time'] : '' ) );
		update_post_meta( $post_id, '_wpd_end_time', $this->from_rfc3339( isset( $event['end_time'] ) ? $event['end_time'] : '' ) );

		$this->apply_pulled_location( $post_id, $event );
		// Pre-#121 per-event room fields; dansal no longer has them (the venue
		// is location_id alone), so a pulled event never carries them anymore.
		delete_post_meta( $post_id, '_wpd_room_id' );
		delete_post_meta( $post_id, '_wpd_room_name' );

		$tags = isset( $event['tags'] ) && is_array( $event['tags'] ) ? array_map( 'sanitize_key', $event['tags'] ) : array();
		update_post_meta( $post_id, '_wpd_tags', $tags ? ',' . implode( ',', $tags ) . ',' : '' );

		update_post_meta( $post_id, '_wpd_dance_ids', implode( ',', $this->resolve_dance_ids( isset( $event['dance_names'] ) ? $event['dance_names'] : array() ) ) );

		$musicians = isset( $event['musicians'] ) && is_array( $event['musicians'] ) ? $event['musicians'] : array();
		update_post_meta( $post_id, '_wpd_musician_ids', implode( ',', wp_list_pluck( $musicians, 'id' ) ) );
		update_post_meta( $post_id, '_wpd_musician_names', implode( '|', wp_list_pluck( $musicians, 'bandname' ) ) );
		update_post_meta( $post_id, '_wpd_no_live_music', ! empty( $event['no_live_music'] ) ? '1' : '' );

		$instructors = isset( $event['instructors'] ) && is_array( $event['instructors'] ) ? $event['instructors'] : array();
		update_post_meta( $post_id, '_wpd_instructor_ids', implode( ',', wp_list_pluck( $instructors, 'id' ) ) );
		update_post_meta( $post_id, '_wpd_instructor_names', implode( '|', wp_list_pluck( $instructors, 'name' ) ) );

		update_post_meta( $post_id, '_wpd_is_cancelled', ! empty( $event['is_cancelled'] ) ? '1' : '' );

		// #143: record the publish/cancel baseline on every pull (not just
		// after a successful push), so a legacy event that was already
		// published/cancelled before #134 added these meta keys gets them
		// backfilled here instead of only via sync_to_dansal()'s 404
		// tolerance on the next edit.
		update_post_meta( $post_id, self::META_LAST_SYNCED_PUBLISHED, ! empty( $event['is_published'] ) ? '1' : '' );
		update_post_meta( $post_id, self::META_LAST_SYNCED_CANCELLED, ! empty( $event['is_cancelled'] ) ? '1' : '' );

		update_post_meta( $post_id, '_wpd_booking_url', isset( $event['booking_url'] ) ? $event['booking_url'] : '' );
		update_post_meta( $post_id, '_wpd_food', isset( $event['food'] ) ? $event['food'] : '' );
		update_post_meta( $post_id, '_wpd_drink', isset( $event['drink'] ) ? $event['drink'] : '' );
		update_post_meta( $post_id, '_wpd_floor_condition', isset( $event['floor_condition'] ) ? $event['floor_condition'] : '' );
		update_post_meta( $post_id, '_wpd_contact_name', isset( $event['contact_name'] ) ? $event['contact_name'] : '' );
		update_post_meta( $post_id, '_wpd_contact_email', isset( $event['contact_email'] ) ? $event['contact_email'] : '' );

		// Display-only: dansal's image_url is a relative API path (e.g.
		// "/api/v1/images/123") with no local WP attachment behind it, since
		// the plugin's own source of truth for pushing an image is the
		// Featured Image (see push_image()). We don't sideload it into the
		// media library — just render it directly off the dansal server.
		update_post_meta( $post_id, '_wpd_image_url', isset( $event['image_url'] ) ? (string) $event['image_url'] : '' );

		$pricing = isset( $event['pricing'] ) && is_array( $event['pricing'] ) ? $event['pricing'] : array();
		update_post_meta( $post_id, '_wpd_pricing_type', isset( $pricing['type'] ) ? $pricing['type'] : '' );
		update_post_meta( $post_id, '_wpd_pricing_amount', isset( $pricing['amount'] ) ? $pricing['amount'] : '' );
		update_post_meta( $post_id, '_wpd_pricing_currency', isset( $pricing['currency'] ) ? $pricing['currency'] : '' );

		$tiers = array();
		if ( isset( $pricing['prices'] ) && is_array( $pricing['prices'] ) ) {
			foreach ( $pricing['prices'] as $tier ) {
				if ( is_array( $tier ) && isset( $tier['label'] ) ) {
					$tiers[] = array(
						'label'  => (string) $tier['label'],
						'amount' => isset( $tier['amount'] ) ? (float) $tier['amount'] : 0.0,
					);
				}
			}
		}
		update_post_meta( $post_id, '_wpd_pricing_tiers', $tiers );

		// Stores the full entry shape (description/room/location_id/
		// musician_id included) even though the WP edit screen only shows
		// start/end/title/type — see push_timetable() for why.
		$timetable = array();
		if ( isset( $event['timetable'] ) && is_array( $event['timetable'] ) ) {
			foreach ( $event['timetable'] as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['title'] ) ) {
					continue;
				}
				$timetable[] = array(
					'start_time'  => isset( $entry['start_time'] ) ? (string) $entry['start_time'] : '',
					'end_time'    => isset( $entry['end_time'] ) ? (string) $entry['end_time'] : '',
					'title'       => (string) $entry['title'],
					'entry_type'  => isset( $entry['entry_type'] ) && 'workshop' === $entry['entry_type'] ? 'workshop' : 'bal',
					'description' => isset( $entry['description'] ) ? (string) $entry['description'] : '',
					'room'        => isset( $entry['room'] ) ? (string) $entry['room'] : '',
					'location_id' => isset( $entry['location_id'] ) ? (int) $entry['location_id'] : 0,
					'musician_id' => isset( $entry['musician_id'] ) ? (int) $entry['musician_id'] : 0,
				);
			}
		}
		update_post_meta( $post_id, '_wpd_timetable', $timetable );

		$attrs = isset( $event['attributes'] ) && is_array( $event['attributes'] ) ? $event['attributes'] : array();
		foreach ( array( 'wheelchair', 'bar', 'kitchen' ) as $attr ) {
			update_post_meta( $post_id, '_wpd_attr_' . $attr, ! empty( $attrs[ $attr ] ) ? '1' : '' );
		}

		update_post_meta( $post_id, self::META_DANSAL_ID, (int) $event['id'] );
		update_post_meta( $post_id, self::META_LAST_SYNCED_AT, time() );
		// #135: record the dansal-side changed_at unix ts so the next
		// PATCH from us can send it as an If-Match precondition.
		$this->store_baseline( $post_id, $event );
	}

	private function store_notice( $message, $type ) {
		// Strip all HTML defensively. The message can carry an error string
		// echoed from the dansal server; today it only renders on wp-admin
		// pages, but if a future code path ever surfaces it on the frontend,
		// a remote-sourced HTML fragment still can't inject markup.
		$message   = wp_kses( (string) $message, array() );
		$key       = 'wpd_admin_notices_' . get_current_user_id();
		$notices   = get_transient( $key );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array(
			'message' => $message,
			'type' => $type,
		);
		set_transient( $key, $notices, MINUTE_IN_SECONDS * 5 );
	}
}
