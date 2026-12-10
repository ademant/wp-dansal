<?php
/**
 * Plugin Name: WP Dansal
 * Plugin URI: https://github.com/ademant/wp-dansal
 * Description: Manage dance events and locations in WordPress, backed by a dansal server (https://github.com/ademant/dansal) as the storage/publishing backend.
 * Version: 0.33.1
 * Author: ademant
 * License: GPL-2.0-or-later
 * Text Domain: wp-dansal
 * Domain Path: /languages
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * Update URI: https://github.com/ademant/wp-dansal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPD_VERSION', '0.33.1' );
define( 'WPD_PLUGIN_FILE', __FILE__ );
define( 'WPD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Cache-buster for enqueued assets. In WP_DEBUG we return the file mtime
 * so edits to CSS/JS show up without bumping WPD_VERSION; in production
 * we return WPD_VERSION so one release = one cache generation.
 *
 * @param string $rel Path relative to the plugin directory, e.g. 'assets/js/foo.js'.
 */
function wpd_asset_ver( $rel ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		$abs = WPD_PLUGIN_DIR . ltrim( $rel, '/' );
		if ( file_exists( $abs ) ) {
			return (string) filemtime( $abs );
		}
	}
	return WPD_VERSION;
}

/**
 * Formats a stored or remote datetime for display in the site's timezone (#193).
 * A value with an explicit offset (dansal's `+01:00` or `Z`) keeps it. A naive
 * local value, such as `2026-09-06T15:00`, is read in the site timezone. The
 * timestamp is then formatted with wp_date(), so the displayed wall-clock time
 * matches the site. date_i18n() printed the UTC wall-clock time instead.
 *
 * @param string $value  ISO 8601 datetime.
 * @param string $format date()-style format.
 * @return string
 */
function wpd_format_datetime( $value, $format ) {
	$dt = date_create( (string) $value, wp_timezone() );
	return $dt ? wp_date( $format, $dt->getTimestamp() ) : (string) $value;
}

/**
 * Arguments for enqueuing a front-end script: in the footer and, on WordPress
 * 6.3+, deferred so it never blocks parsing. Older WordPress reads a truthy
 * array in this position as plain `$in_footer`, so it degrades to the previous
 * behavior instead of breaking. Deferred scripts still run before
 * DOMContentLoaded, which is all the plugin's scripts wait for.
 */
function wpd_footer_script_args() {
	return array(
		'strategy'  => 'defer',
		'in_footer' => true,
	);
}

/**
 * Records an authentication or authorization rejection (#153): written to
 * PHP's error log and offered to the `wpd_security_event` action. Callers
 * pass only non-secret context (codes, IP addresses), never keys or tokens.
 *
 * @param string $event   Dotted event name, e.g. 'webhook.rejected'.
 * @param array  $context Non-secret details.
 */
function wpd_security_event( $event, array $context = array() ) {
	do_action( 'wpd_security_event', $event, $context );
	error_log( '[wp-dansal] security: ' . $event . ' ' . wp_json_encode( $context ) );
}

require_once WPD_PLUGIN_DIR . 'includes/class-wpd-vocab.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-rest-status.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-secret.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-settings.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-api-client.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-nominatim.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-admin-menu.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-cpt-location.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-event-fields.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-event-prefill.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-admin-action.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-event-draft.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-preset-menu.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-preset-buttons.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-datetime-hint.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-cpt-event.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-webhook.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-cpt-series.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-cpt-person.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-cpt-musician.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-cpt-instructor.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-remote-events.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-frontend.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-blocks.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-widget-mini-calendar.php';
require_once WPD_PLUGIN_DIR . 'includes/class-wpd-widget-upcoming-events.php';

/**
 * Central bootstrap. Everything else is wired up through the classes below,
 * each hooking its own actions/filters in its constructor.
 */
final class WPD_Plugin {

	private static $instance = null;

	public $settings;
	public $api;
	public $nominatim;
	public $admin_menu;
	public $cpt_location;
	public $event_fields;
	public $cpt_event;
	public $webhook;
	public $cpt_series;
	public $cpt_musician;
	public $cpt_instructor;
	public $remote_events;
	public $frontend;
	public $blocks;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings     = new WPD_Settings();
		$this->api          = new WPD_Api_Client( $this->settings );
		$this->nominatim    = new WPD_Nominatim();
		$this->admin_menu   = new WPD_Admin_Menu();
		$this->cpt_location = new WPD_CPT_Location( $this->api, $this->nominatim, $this->settings );
		$this->event_fields = new WPD_Event_Fields( $this->api );
		$this->cpt_event    = new WPD_CPT_Event( $this->api, $this->settings, $this->event_fields );
		$this->webhook      = new WPD_Webhook( $this->settings, $this->cpt_event );
		$this->cpt_series   = new WPD_CPT_Series( $this->api, $this->settings, $this->event_fields );
		$this->cpt_musician   = new WPD_CPT_Musician( $this->api, $this->settings );
		$this->cpt_instructor = new WPD_CPT_Instructor( $this->api, $this->settings );
		$this->remote_events  = new WPD_Remote_Events( $this->settings, $this->api );
		$this->frontend     = new WPD_Frontend( $this->settings, $this->remote_events, $this->api );
		$this->blocks       = new WPD_Blocks( $this->frontend );

		// WP 6.7+ core warns (_doing_it_wrong) if just-in-time translation
		// loading is triggered before 'init', so load here rather than on
		// 'plugins_loaded' even though the real fix for #88 was the missing
		// Domain Path header below.
		add_action( 'init', array( $this, 'load_textdomain' ), 1 );
		add_action( 'init', array( $this, 'ensure_cron_scheduled' ) );
		add_action( 'init', array( $this, 'maybe_flush_rewrite_rules' ), 20 );
		// Cover the plugin-update path — WP fires the activation hook only on
		// manual activate, not on plugin updates, so bare-minimum cleanup for
		// deprecated meta has to run on init too. The option guard makes it a
		// single DB query after the one-time purge.
		add_action( 'init', 'wpd_maybe_purge_has_flags', 20 );
		add_action( 'wpd_apikey_renew_check', array( $this, 'cron_renew_apikey' ) );
		add_action( 'wpd_pull_sync_tick', array( $this, 'cron_pull_sync' ) );
		add_action( 'admin_notices', array( $this, 'admin_notice_apikey_dead' ) );
	}

	/**
	 * Catches upgrades from an older version installed before the renewal
	 * cron existed — activation hook only runs on activate/reactivate.
	 * Also covers #140's pull-sync tick, added later than the renewal one.
	 */
	public function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( 'wpd_apikey_renew_check' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpd_apikey_renew_check' );
		}
		if ( ! wp_next_scheduled( 'wpd_tile_cache_sweep' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpd_tile_cache_sweep' );
		}
		if ( ! wp_next_scheduled( 'wpd_pull_sync_tick' ) ) {
			// Interval filterable so admins on real system-cron setups
			// can dial it tighter than hourly. Any string in the standard
			// `cron_schedules` list is accepted; falls back to `hourly`
			// if the filtered value isn't registered.
			$interval  = (string) apply_filters( 'wpd_pull_sync_interval', 'hourly' );
			$schedules = wp_get_schedules();
			if ( ! isset( $schedules[ $interval ] ) ) {
				$interval = 'hourly';
			}
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, $interval, 'wpd_pull_sync_tick' );
		}
	}

	/**
	 * Daily WP-Cron tick. Renews the publisher API key when its stored
	 * expiry is within the lead-time window (default 7 days) — never
	 * touches a key we already know has no expiry or is dead.
	 */
	/**
	 * #140: hourly WP-Cron tick that runs the same pull-sync the admin
	 * list screens fire on view. Reuses the existing 30s transient
	 * locks and #136's conditional-GET ETag storage, so a quiet org is
	 * one 304 per tick and the cron cannot fight an in-progress admin
	 * view. Only useful with real system cron on a low-traffic site:
	 * WP-Cron itself only fires on page visits, so a completely
	 * visitor-less site still stalls indefinitely — that's a WP-core-
	 * wide issue solved out-of-plugin by `DISABLE_WP_CRON` + a real
	 * cron pinging /wp-cron.php.
	 */
	public function cron_pull_sync() {
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		$this->cpt_event->run_pull_sync();
		$this->cpt_location->run_pull_sync();
	}

	public function cron_renew_apikey() {
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		if ( ! $this->api->apikey_should_renew() ) {
			return;
		}
		$this->api->renew_apikey();
	}

	public function admin_notice_apikey_dead() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->settings->is_api_key_dead() ) {
			return;
		}
		// Point the admin at dansal's Reconnect-link flow (dansal #1190):
		// an org member clicks "Reconnect link" next to this publisher's
		// row on /admin/users, then pastes the resulting URL into the same
		// Connect-via-link field. Redemption reuses the existing publisher
		// (same user_id/org_id, key rotated in place) instead of creating
		// a duplicate account, which is what a plain fresh connect link
		// would do here.
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'WP Dansal: the publisher API key has expired. Ask an org member to click "Reconnect link" next to this publisher on dansal\'s /admin/users page, then paste the new URL below — the existing publisher will be reused (key rotated in place, no duplicate account).', 'wp-dansal' ),
			esc_url( admin_url( 'options-general.php?page=wpd-settings' ) ),
			esc_html__( 'Open WP Dansal settings', 'wp-dansal' )
		);
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'wp-dansal', false, dirname( plugin_basename( WPD_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Runs on 'init' at priority 20, after the CPT classes have registered
	 * their post types at the default priority. Activation can't flush
	 * rewrite rules directly — 'init' has already fired once by the time the
	 * activation hook runs, and re-firing it with do_action('init') breaks
	 * other plugins whose 'init' callbacks aren't safe to run twice in one
	 * request (#93). So activation just sets a flag, and the actual flush
	 * happens here on the next real 'init'.
	 */
	public function maybe_flush_rewrite_rules() {
		if ( get_option( 'wpd_flush_rewrite_rules' ) ) {
			flush_rewrite_rules();
			delete_option( 'wpd_flush_rewrite_rules' );
		}
	}
}

function wpd_plugin() {
	return WPD_Plugin::instance();
}
wpd_plugin();
wpd_maybe_init_update_checker();

/**
 * Opt-in GitHub-Releases-driven self-update (#129). Off by default; the admin
 * enables it in Settings → Dansal. When enabled, WordPress's own Plugins →
 * Updates screen offers each new tagged release from ademant/wp-dansal for
 * one-click install. When disabled, no background polling of GitHub happens
 * at all — the update checker library is never instantiated — and the
 * Update URI header (see plugin file header) blocks the w.org fallback,
 * so WP consults nobody about this plugin.
 *
 * The library (yahnis-elsts/plugin-update-checker) is a runtime composer
 * dep bundled into the release zip. In a dev checkout without composer
 * install having run, vendor/ is absent — silently bail so the plugin
 * loads without the updater rather than fatal-erroring.
 */
function wpd_maybe_init_update_checker() {
	$opts = get_option( 'wpd_settings', array() );
	if ( empty( $opts['github_updates_enabled'] ) ) {
		return;
	}
	$loader = WPD_PLUGIN_DIR . 'vendor/yahnis-elsts/plugin-update-checker/plugin-update-checker.php';
	if ( ! is_readable( $loader ) ) {
		return;
	}
	require_once $loader;
	if ( ! class_exists( '\YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
		return;
	}
	$checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/ademant/wp-dansal/',
		WPD_PLUGIN_FILE,
		'wp-dansal'
	);
	// Tags, not branches — a release is the unit of update, not every
	// commit on main. CI's build-zip job attaches wp-dansal.zip and
	// wp-dansal-<version>.zip to each vX.Y.Z release, so enable release
	// assets rather than letting PUC clone the tarball itself.
	$vcs = $checker->getVcsApi();
	if ( $vcs && method_exists( $vcs, 'enableReleaseAssets' ) ) {
		$vcs->enableReleaseAssets();
	}
}

/**
 * Activation: defer the rewrite-rules flush to the next real 'init' (see
 * WPD_Plugin::maybe_flush_rewrite_rules()) rather than forcing 'init' to
 * fire a second time in this request, which is unsafe for other plugins.
 */
function wpd_activate() {
	update_option( 'wpd_flush_rewrite_rules', 1 );
	if ( ! wp_next_scheduled( 'wpd_apikey_renew_check' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpd_apikey_renew_check' );
	}
	wpd_plugin()->settings->maybe_seed_home_coords();
	wpd_maybe_purge_has_flags();
}

/**
 * One-shot cleanup of the deprecated _wpd_has_ball/workshop/festival meta
 * (#104). Buckets are derived from tags on the fly now, so this stored
 * meta is dead weight. Guarded by wpd_has_flags_purged so re-activation
 * doesn't re-scan the table.
 */
function wpd_maybe_purge_has_flags() {
	if ( get_option( 'wpd_has_flags_purged' ) ) {
		return;
	}
	foreach ( array( '_wpd_has_ball', '_wpd_has_workshop', '_wpd_has_festival' ) as $key ) {
		delete_post_meta_by_key( $key );
	}
	update_option( 'wpd_has_flags_purged', 1 );
}
register_activation_hook( __FILE__, 'wpd_activate' );

function wpd_deactivate() {
	flush_rewrite_rules();
	wp_clear_scheduled_hook( 'wpd_apikey_renew_check' );
	wp_clear_scheduled_hook( 'wpd_pull_sync_tick' );
	wp_clear_scheduled_hook( 'wpd_tile_cache_sweep' );
}
register_deactivation_hook( __FILE__, 'wpd_deactivate' );
