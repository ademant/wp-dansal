=== WP Dansal ===
Contributors: ademant
Tags: events, calendar, dance, locations, dansal
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.33.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage dance events and locations in WordPress, backed by a dansal server as the storage and publishing backend.

== Description ==

WP Dansal turns WordPress into an editing frontend for the [dansal](https://github.com/ademant/dansal) events backend. It ships two custom post types — **Dance Locations** and **Dance Events** — plus an optional **Dance Series** for recurring programs, and syncs each save to dansal so the same event data is available to any dansal consumer.

**Features**

* Dance Locations and Dance Events CPTs edited from the normal WordPress admin.
* Locations can have rooms (dansal models a room as a location inside a building); events are held in a building or one of its rooms, picked building → room on the event screen.
* Creating a location searches OpenStreetMap (Nominatim) for the address, then checks dansal for an existing location (by OSM id, then by proximity) before creating a duplicate. The same search widget, plus a small draggable-marker map and a reverse-geocode action, is also available when editing an already-synced location.
* Event and location edit screens group their fields into collapsible sections so editors aren't scrolling past fields they rarely touch.
* Saving an event or location syncs it to dansal (create on first save, update thereafter), using a publisher API key scoped to one organization.
* Event pricing supports dansal's full model — free, donation, a single price, or a growable table of named tiers (e.g. "Normal"/"Reduced"/"Presale"), all sharing one currency.
* Events can carry a multi-slot timetable (e.g. a workshop followed by a ball), edited as a growable Start/End/Title/Type table and synced via dansal's dedicated timetable endpoint.
* Events can carry an image via WordPress's native Featured Image, synced to dansal's image upload endpoint and shown on the single-event page.
* The Dance Events list has an "Accept dansal update" bulk action for applying several pending dansal-side changes at once, alongside the existing per-event Accept/Ignore notice.
* Musicians and instructors get a lightweight bulk stub-import (name + dansal ID only) so the Dance → Musicians / Instructors lists are browsable without a full per-entity sync; a "Fetch full details" row action promotes a stub to a fully editable local copy.
* `[dansal_events]` shortcode for upcoming events as a list or a monthly calendar, with `location`, `tag`, `limit`, `view`, `show_past` attributes.
* `[dansal_events]` can also surface events from *other* organizations/cities on the same dansal instance — `org`, `country`, `bbox`, `lat`/`lon`/`radius_km`, `exclude_own_org` — fetched live from dansal's public REST API and rendered in the same list/calendar templates as local events.
* `[dansal_locations]` shortcode for a directory of locations with a self-hosted Leaflet map.
* `[dansal_calendar_embed]` shortcode — thin iframe wrapper around dansal-web's `/embed/calendar` widget for sites that want dansal's own server-rendered combined map + list.
* Single and archive templates for events and locations, with theme override support at `{theme}/dansal/`.
* Filter hooks for OSM tile source (`wpd_tile_url_template`), HTTP timeouts (`wpd_http_timeout`), and content wipe on uninstall (`wpd_uninstall_delete_content`).

== Installation ==

1. Download the latest release zip: https://github.com/ademant/wp-dansal/releases/latest/download/wp-dansal.zip
2. In WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, and install (or extract into `/wp-content/plugins/`).
3. Activate **WP Dansal** in the Plugins menu.
4. In dansal, open `/admin/users`, click **Connect link** next to your organization's publisher row (or create one).
5. In WordPress, go to **Settings → Dansal**, paste the one-time link under "Connect via Link", and click **Connect**.
6. Create locations under **Dance → Locations**, then events under **Dance → Events**.

== Frequently Asked Questions ==

= Do I need a dansal server? =

Yes. This plugin is an editing frontend for [dansal](https://github.com/ademant/dansal); it does not store event data on its own.

= Can I use my own map tiles instead of OpenStreetMap? =

Yes — filter `wpd_tile_url_template` to point at a self-hosted or paid tile proxy. The default `Referrer-Policy` for tile requests is `origin`, sending only the page's scheme+host to the tile host, not its full path/query.

= Can I override the plugin templates from my theme? =

Yes. Place any of `single-dansal_event.php`, `single-dansal_location.php`, `archive-dansal_event.php`, `archive-dansal_location.php` under `{theme}/dansal/` and the plugin will pick it up via `locate_template()`.

= Does uninstalling the plugin delete my events? =

No. Uninstalling removes plugin settings and caches only. To also wipe event/location/series posts on uninstall, add `add_filter( 'wpd_uninstall_delete_content', '__return_true' );` in a mu-plugin before deleting the plugin.

= Can I translate the plugin to my language? =

Yes! The plugin is fully translation-ready with the `wp-dansal` text domain. Translation files are available for German (de_DE), French (fr_FR), Spanish (es_ES), Czech (cs_CZ), and Polish (pl_PL). To contribute translations: edit the `.po` file for your locale and compile it to `.mo`, or use a tool like Poedit. Files can be placed in the plugin's `languages/` directory or in `wp-content/languages/plugins/` to persist across updates.

== Screenshots ==

1. **Events Calendar View** - The `[dansal_events view="calendar"]` shortcode displays upcoming dance events in a monthly calendar with color-coded event types.
2. **Interactive Locations Map** - The `[dansal_locations]` shortcode renders a directory of dance venues with an interactive Leaflet map showing all location markers.
3. **Connection Management** - Settings page for connecting to your dansal instance via one-time link or manual API credentials.

== Changelog ==

= 0.33.1 =
* Fix: the calendar month navigation no longer lets crawlers walk months forever. The previous/next month links are rel="nofollow", calendar month pages are noindex, and years more than 10 years from now answer 404. Crawlers had followed the links to year 12826.
* Fix: event sync sends If-Match in the ETag form dansal expects and normalises line endings before comparing content.

= 0.33.0 =
* Sync with dansal changes (#167): a newer version on dansal is no longer treated as a conflict on its own. The content is compared first. Identical content is adopted silently. Different content shows a yellow hint on the edit screen with a button to sync the dansal version to WordPress. Saving then asks whether to force your version over dansal's, with Force and Cancel. The Ignore action is removed. It had left the sync state stale, so every later save failed with "changed since your last sync".
* Fix: saving an event after clearing its location no longer fails with a false conflict. The plugin's own DELETE updated dansal's change timestamp before the save that followed.
* Fix: the single location and event map inlays now show a map and pin (#147).
* Support dansal's "no live music" event flag (#149).
* Quick "Add event here" actions on locations (#159).
* Security: rate-limit the public webhook receiver per caller address, send hardening headers on the plugin's own pages and REST routes, log rejected webhook deliveries, and optionally restrict connect links to an allowlist of hosts.
* Fix: a publisher key that expires is probed again after a 400 from the renew call instead of being left unusable.
* Fix: the event sync no longer aborts on a 404 from the legacy /publish call, and the event title is sent without WordPress filters applied.
* Internal: the location and nearby widgets use the Interactivity API, and the admin location and event scripts are plain JavaScript.

= 0.32.0 =
* Push-based reverse sync via webhook (#141, paired with dansal's own [dansal#1370](https://github.com/ademant/dansal/issues/1370)): when registered, dansal pushes a signed notification to this site the moment one of its events changes, so the local copy updates within seconds instead of waiting for the scheduled pull (0.30.0) to catch it. A new **Settings → Dansal → Webhooks** panel lets an admin explicitly register/test/unregister the subscription (never automatic) and shows its live status, including when dansal has auto-disabled it after repeated delivery failures. Reuses the exact HMAC scheme from 0.31.0's request signing — same `X-Wpd-Timestamp`/`X-Wpd-Nonce`/`X-Wpd-Signature` headers, verified instead of generated — so the public `POST /wp-json/wpd/v1/webhook` receiver needs no WordPress capability check; authentication is entirely the signature. Requires having connected via Connect Link (not the manual base URL/API key form), since only that response ever hands us this site's own dansal publisher id. The scheduled pull keeps running regardless, as the fallback for any push that's ever missed or dropped (dansal's own delivery has no persistent queue).

= 0.31.0 =
* HMAC request signing on authenticated writes to dansal, matching the server-side scheme in ademant/dansal#1366. Every `POST`/`PATCH`/`PUT`/`DELETE` now carries `X-Wpd-Timestamp`, `X-Wpd-Nonce`, and `X-Wpd-Signature` headers computed over a five-line canonical payload — `<METHOD>\n<path>?<sorted-encoded-query>\n<ts>\n<sha256(body) hex>\n<32-hex nonce>` — signed with the publisher's signing secret. Fixes the pre-existing latent `'\n'` literal-backslash-n bug (single-quoted PHP string, so the previous signatures never matched anything anyway). The setting `hmac_secret` is renamed to `signing_secret`, encrypted at rest via the same libsodium wrapper the API key uses, and captured from the connect-link redemption response when dansal returns it. A new **Settings → Dansal → Rotate signing secret** button calls `POST /api/v1/apikeys/rotate-signing-secret` and swaps in the new secret; dansal hard-swaps server-side without a grace window, so clicking rotate should be timed for a quiet moment. Signing is only enforced by dansal for publishers with `require_signature` opted in on their key — for existing publishers the headers are sent quietly with no effect until the flag is turned on server-side (closes #137).

= 0.30.0 =
* WP-Cron baseline pull-sync: a new `wpd_pull_sync_tick` cron event runs the same pull-sync the admin event/location list screens fire on view, so a dansal-side change is mirrored to WP even when no admin has opened those screens. Interval is hourly by default and filterable via `wpd_pull_sync_interval` (any string from WP's `cron_schedules`, e.g. `twicedaily`, `daily`; falls back to `hourly` for an unregistered value). Reuses the existing 30-second transient locks and 0.29.0's conditional-GET short-circuit, so a quiet org is one `304 Not Modified` per tick and cannot race an in-progress admin view. Note: WP-Cron itself only fires on page visits, so a completely visitor-less site still stalls indefinitely — that's a WP-core-wide issue solved out-of-plugin by `DISABLE_WP_CRON` + a real system cron pinging `/wp-cron.php` (closes #140).

= 0.29.0 =
* Publish/cancel go through dansal's dedicated `POST /api/v1/events/{id}/publish` and `/cancel` endpoints on the becoming-true transition instead of the plain PATCH boolean, so dansal applies the associated side effects — clearing `suggester_email`/`email_verified` on publish, canonical `touchEvent` on cancel — that a bare PATCH `is_published`/`is_cancelled` skipped. Unpublish and un-cancel stay on PATCH (dansal has no reverse endpoint). Legacy events treat missing last-synced-state as "was false"; worst case one idempotent extra POST per already-published event on next save (closes #134).
* Optimistic concurrency on push: the plugin now sends `If-Match: W/"<last-pulled changed_at>"` on `PATCH /api/v1/events/{id}`. When a concurrent dansal-web edit landed since the plugin's last pull, dansal returns `412 Precondition Failed`, and the plugin fetches the current version and routes it into the existing pending-pull Accept/Ignore notice instead of silently overwriting the concurrent edit. The stored changed_at is refreshed from every successful PATCH response so subsequent saves stay protected without needing an intervening pull (closes #135).
* Pull sync is materially cheaper: `limit=1000` (was 500) halves the round-trips on the event and location list endpoints; the walker stops when the server-supplied `X-Total-Count` says we've read every row instead of only on a short page; and the walker records the response `ETag` and sends `If-None-Match` on the next tab-open — dansal answering `304 Not Modified` short-circuits the entire pull loop, so a quiet org is a single conditional GET per open of the events/locations list screens. Multi-org fan-out remains for now; that half needs a dansal-side change to accept repeated `organization_id` (closes #136).
* When creating a location that racy pre-checks (OSM id + proximity) failed to detect as a duplicate, dansal returns `409 Conflict` with `existing_id` — the plugin now auto-recovers by assigning the org to that pre-existing location via `POST /api/v1/locations/{id}/assign-org` and linking the WP post to it, matching dansal's own admin conflict flow. Previously this fell through to a generic error notice that required a manual multi-click cleanup (closes #138).
* Updated the plugin README to note that event updates use dansal's `PATCH /api/v1/events/{id}` (RFC 7396 merge-patch) — the stale claim that dansal only registered `PUT` and that the plugin sent `PUT` predated both sides of that flip (closes #139).

= 0.28.0 =
* Third slice of #125: the REST-registered post meta from 0.27.0 is now REST-writable too. The `auth_callback` on every registered meta key changed from `__return_false` to `current_user_can( 'edit_post', $object_id )` — the same check the classic $_POST-driven save handlers already enforce. A REST client (or a future block-editor sidebar) can now `POST /wp/v2/events/{id}` with a `meta` block to update start_time, tags, pricing, etc.; the change is pushed through to the dansal API via a new `rest_after_insert_{post_type}` hook on each CPT. A per-request dedup guard (`WPD_CPT_Event::$synced_this_request` and siblings) collapses the two save-post firings the block editor produces (REST write + meta-box fallback POST) into a single dansal push per save. No Gutenberg sidebar UI yet — the classic meta boxes still render in the block editor's "Meta boxes" panel and remain the canonical editing surface for now; a proper sidebar (slice D) follows once the fields are chosen for de-duplication against the meta boxes so the two can't overwrite each other's values.

= 0.27.0 =
* Second slice of #125: a read-safe subset of post meta is now registered for REST on four of the five CPTs. Query Loop / Post Template blocks (and any REST client) can now read: event start/end time, booking URL, workshop difficulty, tags, dance IDs, pricing type/amount/currency, is_cancelled, musician/instructor display names, and the location FK on `/wp/v2/events`; address / zipcode / town / country(_code) / latitude / longitude on `/wp/v2/locations`; country / MusicBrainz ID / description on `/wp/v2/musicians`; description on `/wp/v2/instructors`. Every registered meta refuses writes (`auth_callback => __return_false`) so nothing is REST-writable in this slice — block-editor-driven meta writes come in slice C alongside a save-handler refactor. Internal sync state (`_wpd_dansal_id`, `_wpd_last_synced_*`, `_wpd_pending_*`, `_wpd_series_token`, timetable, pricing tiers, contact PII, amenity flags) is deliberately NOT registered, so it stays invisible to REST. `dansal_series` (which is `public: false`) also skips meta registration in this slice.

= 0.26.0 =
* First slice of #125 (block-editor / REST support for the plugin's CPTs): the five custom post types — `dansal_event`, `dansal_location`, `dansal_series`, `dansal_musician`, `dansal_instructor` — now set `show_in_rest: true` with dedicated `rest_base` values (`events`, `locations`, `series`, `musicians`, `instructors`). Consequence: editors get the block editor as the default editing mode, the existing classic meta boxes render in the block editor's "Meta boxes" panel below (WP fires the legacy meta-box save request alongside the REST save, so the `$_POST`-based save handlers and dansal sync flow keep working unchanged), and block-theme templates + Query Loop / Post Template blocks can now list events/locations/etc. No post meta is registered for REST yet — internal `_wpd_*` sync-state meta (dansal IDs, last-synced timestamps, pending-pull markers, series tokens) stays invisible to REST because WordPress only exposes meta keys explicitly opted in via `register_post_meta(..., show_in_rest: true)`. Slice B (register a read-safe subset of meta so Query Loop cards show real event data) and slice C (writable REST meta + a Gutenberg sidebar panel) follow in later releases.

= 0.25.0 =
* Rate-limited two REST routes that had no throttling (#133): the Nominatim proxy (`/wpd/v1/nominatim/{search,reverse}`) now enforces a short site-wide cooldown before each outbound call to OpenStreetMap (whose usage policy caps 1 request/second *per site*, not per user), plus a 5-minute cache so repeated identical lookups never hit the network at all; entity creation (`POST /wpd/v1/entities`) now caps each user to 10 creations/minute (`wpd_entity_create_rate_limit` filter) instead of allowing unlimited musician/instructor records to be spammed onto the org's shared dansal account.
* Added a WordPress Playground `blueprint.json` at the repo root — a "Try it in your browser" link (see `README.md`) launches a sandboxed WordPress with the plugin pre-installed and a few sample events/locations already seeded, no dansal connection required (closes #131).

= 0.24.0 =
* Declares `Requires at least: 6.3` (up from 6.0), matching what the plugin has actually needed since 0.16.0: its blocks ship as block API `apiVersion: 3` (WordPress 6.3+) and its front-end scripts use the 6.3+ script-loading `strategy => 'defer'`. Sites on WordPress 6.0-6.2 were never fully supported despite the lower declared floor; this just states it. `Requires PHP: 8.1` is unchanged (raised in 0.17.0). No restructuring (namespaces/autoloader/DI) — decided against for now; the codebase's plain class-per-file layout stays as is (closes #124).

= 0.23.0 =
* Cleanup after the admin admin-ajax → REST migration (#130): removed the deprecated `wpd_nominatim_search` / `wpd_nominatim_reverse`, `wpd_search_entity` / `wpd_create_entity` / `wpd_promote_entity`, `wpd_check_location_duplicate` / `wpd_list_rooms` / `wpd_add_room` / `wpd_delete_room`, and `wpd_test_connection` / `wpd_connect_link` / `wpd_disconnect` admin-ajax endpoints that were kept live as bridges for one release. Any custom JS or third-party integration still calling them via admin-ajax.php will now get a WordPress "0" response — switch to the corresponding `/wp-json/wpd/v1/…` REST route (see the previous four release notes for the full mapping). Localized JS globals `wpdEvent.ajaxUrl` / `wpdEvent.nonce`, `wpdRooms.ajaxUrl` / `wpdRooms.nonce`, and `wpdLocation.ajaxUrl` / `wpdLocation.nonceSearch` / `wpdLocation.nonceDuplicate` / `wpdLocation.nonceRooms` are also gone for the same reason. This completes the migration; no admin JS in the plugin talks to `admin-ajax.php` any more (frontend endpoints `wpd_mini_calendar` / `wpd_nearby` / `wpd_tile` are unaffected).

= 0.22.0 =
* Final slice of the admin admin-ajax → REST migration (#130): the Settings → Dansal page's Test Connection button, Connect via Link redemption, and Disconnect now go through `POST /wp-json/wpd/v1/connection/test`, `POST /wp-json/wpd/v1/connection/link`, and `DELETE /wp-json/wpd/v1/connection`. The settings page's home-address search also switches to the REST Nominatim route added in 0.19.0 (it was still on admin-ajax by oversight). The old `wpd_test_connection` / `wpd_connect_link` / `wpd_disconnect` admin-ajax endpoints stay live as bridges for one release and will be removed in the next release; that will complete the migration of every admin JS caller from admin-ajax to REST (closes #130).

= 0.21.0 =
* Third slice of the admin admin-ajax → REST migration (#130): the location duplicate-check and the rooms CRUD (list/add/delete) on the location edit screen, plus the room picker on the event and series edit screens, all now go through `GET /wp-json/wpd/v1/locations/duplicates`, `GET|POST /wp-json/wpd/v1/locations/{post_id}/rooms`, and `DELETE /wp-json/wpd/v1/locations/{post_id}/rooms/{room_id}`. Route paths are REST-idiomatic (parent-scoped `/locations/{post_id}/rooms/...`) rather than mirroring the old action names. The old `wpd_check_location_duplicate` / `wpd_list_rooms` / `wpd_add_room` / `wpd_delete_room` admin-ajax endpoints stay live as bridges for one release, to be removed in the release after this one. No user-visible behaviour change.

= 0.20.0 =
* Second slice of the admin admin-ajax → REST migration (#130): the musician/instructor picker on the event edit screen now goes through `GET /wp-json/wpd/v1/entities/search`, `POST /wp-json/wpd/v1/entities`, and `POST /wp-json/wpd/v1/entities/{id}/promote`. The old `wpd_search_entity` / `wpd_create_entity` / `wpd_promote_entity` admin-ajax endpoints stay live as bridges for one release and will be removed in the release after this one. No user-visible behaviour change.

= 0.19.0 =
* First slice of the admin admin-ajax → REST migration (#130): the Nominatim search / reverse-geocode helpers used by the location edit screen now go through `GET /wp-json/wpd/v1/nominatim/search` and `/reverse`. The old `wpd_nominatim_search` and `wpd_nominatim_reverse` admin-ajax endpoints are kept live as bridges for one release so any custom JS still calling them keeps working; they will be removed in the next release. No user-visible behaviour change — this is groundwork for future block-editor integrations and to align with WordPress core's guidance to use REST for new plugin code.

= 0.18.0 =
* Opt-in self-update from GitHub Releases (**off by default**). Enable it under **Settings → Dansal → Automated updates → Check github.com/ademant/wp-dansal for new releases** and WordPress will poll GitHub daily for new tagged releases and offer them under **Plugins → Updates**, just like a wordpress.org-hosted plugin — installing an offered update still requires you to click Update, nothing is installed silently. Turning the option off again fully stops the update check; combined with the `Update URI` header added in 0.17.0, WordPress then consults nobody about this plugin. Built on the `yahnis-elsts/plugin-update-checker` library, which ships in the release zip as a runtime composer dep (closes #129).

= 0.17.0 =
* Minimum PHP is now 8.1 (previously 7.4, which reached end-of-life in November 2022 and no longer receives security patches). Sites still on 7.4 or 8.0 should upgrade their host's PHP before installing this release; WordPress core itself has recommended 8.1+ for a while (closes #127).
* Added an `Update URI: https://github.com/ademant/wp-dansal` header so WordPress never consults wordpress.org for updates to this plugin — a defensive measure against a future wordpress.org slug collision silently rerouting installs to someone else's code. Distribution stays via GitHub Releases; an opt-in in-WP updater is planned separately (closes #128).

= 0.16.4 =
* A building's page (and any `[dansal_events location="…"]` list for a building) now also shows the events held in its rooms. Events link to the room they take place in, so the building's "Upcoming events here" list used to come up empty even though its rooms had events. A room's own page still lists only that room's events.

= 0.16.3 =
* Event page: the "Add to calendar (.ics)" link now has breathing room below the booking button instead of touching it.

= 0.16.2 =
* Regenerated the translation template (`wp-dansal.pot`) so the new blocks, room screens and notices can be translated (closes #123). Not part of this release and tracked separately: the PHP/WordPress minimum and structural refactor (#124), block-editor/REST exposure of the post types (#125), and the Interactivity API / dropping jQuery from the admin JS (#126).

= 0.16.1 =
* The stored dansal API key is now encrypted with libsodium's authenticated `secretbox` (a tampered value is rejected instead of decrypting to garbage) instead of unauthenticated AES-CBC. Existing keys are re-encrypted once automatically on the first request after the update, and the old format stays readable, so nobody has to reconnect; the uninstall-time self-revoke of the key keeps working in both formats (refs #123).
* Front-end scripts are loaded with the WordPress 6.3+ `defer` strategy (falling back to plain footer loading on older versions).
* Tested with WordPress 7.1, including block themes (Twenty Twenty-Five): single event/location pages, the locations map and the new blocks render correctly.

= 0.16.0 =
* Gutenberg blocks for the shortcodes (refs #123): **Dance events**, **Dance locations map**, **Dance events nearby**, **Dance festivals** and **Dansal calendar embed**, with live preview and sidebar controls. They are server-side rendered by exactly the same code as the shortcodes, so the two can never disagree; the shortcodes keep working unchanged (classic themes, the Shortcode block, existing content). Block equivalents of the two widgets are available as variations of the events block — *Upcoming dance events* (the Upcoming Events widget) and *Dance mini calendar* (the Mini Calendar widget); the legacy widgets remain for classic themes.

= 0.15.1 =
* The plugin's own front-end endpoints (mini-calendar month arrows, `[dansal_nearby]` refresh, map tiles) now run on the REST API (`/wp-json/wpd/v1/…`) instead of `admin-ajax.php`. They only render data that is already public on your pages, so they need no nonce — pages served from a full-page cache no longer break once the nonce baked into their HTML expires, tiles get clean cacheable URLs, and hosts/WAFs that block `admin-ajax.php` for visitors are no longer a problem. The old `admin-ajax` actions stay registered so pages cached before the upgrade keep working. Refs #123.

= 0.15.0 =
* Adopted dansal's room model (closes #121). Dansal now treats a room as an ordinary location with a parent building, and an event's location as either the building or one of its rooms — there is no separate `room_id` anymore. Fixes: the room picker, *Add room* / *Remove* and event sync no longer hit the removed `/rooms` endpoints (they 404'd); an event dansal has moved to a room (or to any location outside your org's list) is now fetched on demand instead of losing its location — previously *Accept dansal update* blanked the stored location link and the next save then cleared the location on dansal too. Rooms are imported as their own locations (shown under *Room of* in the location list, editable with floor, capacity, area and notes), the event form is now *building → room*, and events show "Building — Room". A room's inherited address and coordinates are never pushed back to dansal. Existing events with a pre-upgrade room are migrated automatically in the background from dansal's own record of the event's location.

= 0.14.6 =
* Tile proxy fixes (closes #122): tiles and the public tile token are now requested from the *Dansal Web URL* (falling back to the base URL when unset) since `dansal_web`, not the API host, serves `/tiles/*` — previously a split API/web deployment got 404s. A rejected API key no longer sinks the same request to a raw-OSM fetch; it falls through to dansal's public tile token. A rotated public tile token is now dropped and re-fetched once on a 401 instead of staying broken for up to 24 hours. Uninstall now also removes the cached tile-token transient.

= 0.14.5 =
* The tile proxy now works with no dansal API key configured at all — sites that only display events (never publish their own) previously fell back to a direct, CSP-breaking OpenStreetMap URL. `WPD_Api_Client::fetch_tile()` now falls back to dansal's public tile token (requires dansal #1287) when there's no usable API key, before finally falling back to a same-origin server-side OSM fetch; `tile_config()` always routes through the local proxy regardless of connection state, so no site's CSP ever needs to allow a third-party image host for the map to work (closes #120).

= 0.14.4 =
* `[dansal_nearby]` now hides cancelled events by default — pass `show_cancelled="1"` to include them again, same pattern as `[dansal_festivals]`'s `show_past` (closes #119).

= 0.14.3 =
* Security fix: the dansal tile-proxy support added in 0.14.2 put the publisher API key in a `?key=` query parameter, which then rendered into public page HTML on any `[dansal_locations]`/map page — anyone viewing page source could lift a live, full-privilege API key. Tile requests are now proxied through a same-origin WordPress endpoint instead: the browser's Leaflet map fetches from WordPress, and only the WordPress server (never the visitor's browser) sends the key to dansal, as an `Authorization: Bearer` header — the only auth path dansal's tile proxy actually accepts for a real API key. Also fixes the proxy silently continuing to use a revoked/expired key instead of falling back to public OSM tiles (closes #118).

= 0.14.2 =
* Added support for dansal's built-in OSM tile proxy: when a custom tile URL is not configured, the plugin now automatically uses `{base_url}/tiles/osm/{z}/{x}/{y}.png` with API key authentication (closes #109, #111). This routes tile requests through the dansal instance instead of directly to OSM, hiding visitor IPs from OSM servers and complying with OSM's tile usage policy. Requires a dansal instance with the tile proxy enabled (dansal #1079). Falls back to direct OSM tiles when no base URL or API key is configured.
* Map Tile URL setting added to Settings → Dansal for sites that want to use a different tile source without writing PHP (closes #110).

= 0.14.1 =
* Connect-link redemption now records the `expires_at` dansal returns on the response (dansal #1189), so the daily renewal cron proactively rotates the publisher key via `POST /api/v1/apikeys/renew` before it expires instead of only discovering the expiry via a failed 401. When dansal omits `expires_at` (invite-created keys have none by default), the key is correctly marked as having no expiry.
* Dead-key admin notice now points at dansal's **Reconnect link** flow (dansal #1190): asking an org member to click "Reconnect link" next to the publisher on `/admin/users` rotates the key in place (same publisher, same `user_id`/`org_id`) instead of creating a duplicate account, which is what a plain fresh connect link would do (closes #108).

= 0.14.0 =
* `[dansal_festivals]` now sends `tag=festival` to dansal instead of overfetching up to 500 events and filtering non-festivals in PHP — the `limit` attribute actually caps the transferred payload now (closes #105).
* New shortcode `[dansal_calendar_embed]` — thin iframe wrapper around dansal-web's `/embed/calendar` widget (combined map + filterable event list, server-rendered). Attributes: `org`, `location` (both comma-separated → repeated query params), `from`/`to` (`YYYY-MM-DD`), `tag`, `lang`, `width` (default `100%`), `height` (default `700`, bare numbers get `px` appended). Complements the native `[dansal_events]`/`[dansal_nearby]` for sites that specifically want dansal's own widget (closes #107).
* Housekeeping: refreshed the `EventFieldsTest` flag-key coverage to use the surviving `_wpd_attr_*` amenity flags instead of the removed `_wpd_has_*` bucket booleans (closes #106).

= 0.13.0 =
* Removed the deprecated Ball / Workshop / Festival checkboxes from the event edit page. Buckets exist only for display now (mini-calendar dots, calendar legend colors, `[dansal_events] type=` filter, `[dansal_festivals]` grouping) and are derived on the fly from tags: `bal-folk`/`fest-noz` → ball; `workshop`/`dance-workshop`/`musician-workshop`/`music-course` → workshop; `festival` → festival. The old `_wpd_has_ball`/`_wpd_has_workshop`/`_wpd_has_festival` post meta is purged from all events on upgrade (one-shot, guarded by `wpd_has_flags_purged`), and the plugin no longer sends `has_ball`/`has_workshop`/`has_festival` in event write payloads to dansal (they were deprecated there too — dansal auto-derived tags from them anyway). Aligns wp-dansal with dansal's tag-authoritative model (closes #104).

= 0.12.0 =
* Dance Events list gains an "Accept dansal update" bulk action, so several pending dansal-side changes can be applied at once instead of opening each event individually (closes #102).
* Musicians and instructors get a lightweight bulk stub-import: visiting Dance → Musicians / Instructors now also creates a bare name+ID stub post for any dansal entity not yet linked locally, with a "Synced" column (stub/full) and a "Fetch full details" row action to promote a stub on demand (closes #103).

= 0.11.0 =
* Events can carry an image, sourced from WordPress's native Featured Image on the event edit screen. Synced to dansal via its dedicated image upload endpoint (create/replace on save, removed on dansal when the featured image is cleared); single-event pages show it, preferring the local Featured Image and falling back to dansal's own copy for events pulled in without ever getting a local attachment (closes #101).

= 0.10.0 =
* New shortcode `[dansal_festivals]` — cross-org festival browser (map + list). Groups editions by `location_id + style_bucket` so yearly editions (e.g. "Danserla 2026"/"2027") collapse to one row/pin showing the latest edition, while a balfolk festival and a tango festival at the same venue stay distinct. Attributes: `view` (`list`|`map`|`map+list`, default `map+list`), `limit` (1..200, default 50), `show_past` (default 1), plus `tag`/`org`/`country`/`bbox`/`lat`/`lon`/`radius_km`. Style buckets are derived from event tags via a built-in synonym map (balfolk ← bal-folk/fest-noz, tango ← tango-argentino/tango-nuevo, swing ← lindy-hop/balboa, salsa ← bachata/kizomba); untagged events get a per-event bucket so they never wrongly merge. Filter hook `wpd_festival_style_bucket` for custom mappings (closes #100).

= 0.9.0 =
* Mini calendar widget: prev/next month arrows now swap the grid in place via AJAX instead of reloading the whole archive page. Hrefs are preserved as a JS-off fallback (closes #98).
* New shortcode `[dansal_nearby]` — a proximity-scoped list/map of dansal events. Attributes: `radius_km` (default 50, bounded 1..500), `lat`/`lon` (optional override), `view` (`list`|`map`|`map+list`, default `map+list`), plus `limit`/`tag`/`type`/`exclude_own_org`/`show_cancelled` (default 0 — cancelled events are hidden unless set to 1). If the visitor's browser grants geolocation, the widget re-fetches around them; otherwise it falls back to the site-configured Home location.
* Settings → Dansal gains a **Home location** section: address + latitude/longitude, with a Nominatim "Search" button that populates coordinates from the picked result. Auto-seeded on activation from the most recently modified `dansal_location` post carrying coordinates (guarded by a one-shot `home_seeded` flag). Values are **not** synced to dansal — they live only in WordPress.
* Remote-event map: `[dansal_events]` map / map+list views now work for remote (org/country/bbox/proximity) queries too, feeding the same Leaflet markup as local queries (closes #99).

= 0.8.2 =
* Fix: 0.8.1's location backfill only ran on newly-imported locations, so upgrades from an older version left previously-synced events without a location link. Backfill now runs for existing location posts too — visiting Dance → Locations once after the upgrade heals affected installs.

= 0.8.1 =
* `[dansal_events]` gains a `type` attribute filtering the boolean event-type flags (`ball`, `workshop`, `festival`, `other`) — the existing `tag` attribute only ever matched the free-tags meta.
* `[dansal_events view="simple"]` gains `show_types="1"`, prepending a colored dot per active event type (reusing the mini calendar palette).
* New classic widget **Dansal Upcoming Events**: compact one-line-per-event sidebar list, with title/limit/tag/event-types/show-icons fields.
* Settings → Dansal gains a **Disconnect** button that first probes the dansal server (OPTIONS /api/v1/apikeys/current) and, if supported, revokes the publisher key server-side before wiping local credentials; otherwise clears locally and hints that the key must be deleted by hand. `uninstall.php` does the same best-effort DELETE before dropping wpd_settings.
* Fix: after a fresh connect-link, visiting Dance → Events before Dance → Locations left events with an empty location — `pull_one_location()` now backfills `_wpd_location_post_id` for events that were pulled before their location existed.

= 0.8.0 =
* `[dansal_locations]` gains `tag`, `country`, and `location` attributes for filtering the directory (tag filter subqueries events → locations, since only events carry tags).
* `[dansal_events]` gains `view="map"` (Leaflet map of upcoming events grouped by location), `view="map+list"` (map above the list, reusing one query), plus `view="simple"` and `view="map+simple"` for a compact one-line-per-event layout — date · title · venue in aligned columns (CSS grid + tabular-nums).
* Map popups now list every event at that location (title + start time) instead of just the venue link, and open in the same tab.
* i18n: weekday headers in the calendar and mini calendar now use `$wp_locale`, so they follow the WordPress site language. Frontend single-event / single-location templates now render `food` / `drink` / `parking` / `floor_condition` via `WPD_Vocab::label()` — users see the translated label ("Parkett") instead of the raw slug ("parquet"). All existing translations for de/fr/es/cs/pl remain valid.

= 0.7.0 =
* Events can now have a timetable — a multi-slot schedule (e.g. a workshop followed by a ball), edited as a growable Start/End/Title/Type table on the event edit screen (and shared with the series edit screen and the settings page's "Event defaults" section, same as pricing tiers). Synced via dansal's dedicated `PUT /api/v1/events/{id}/timetable` endpoint rather than the plain event save, since dansal doesn't expose it there. Description/room/location/musician per entry aren't editable from WordPress yet, but are preserved rather than wiped if set via dansal-web.

= 0.6.2 =
* Fix: the 0.6.1 attempt at fixing the bulk "Assign to series…" redirect wasn't enough — `wp-admin/edit.php` re-processes whatever URL the bulk-action handler returns with its own `add_query_arg()` call (appending its own `ids` param), which re-parses and re-serializes the whole query string, silently dropping the array-valued `post` param again regardless of how it was originally encoded. The redirect now carries a single-use transient token instead of the post IDs directly, so nothing array-valued ever travels through a redirect URL.

= 0.6.1 =
* Fix: the new bulk "Assign to series…" action (0.6.0) landed on an "Not a dansal event" error instead of the picker — the redirect it builds carried the selected event IDs as an array-valued query arg via `add_query_arg()`, which wasn't reliably round-tripping through the redirect. Rebuilt as an explicit query string for the redirect and hidden form fields for the actual submission, sidestepping the ambiguity entirely.

= 0.6.0 =
* Dance Events list screen: "Assign to series…" is now also available as a bulk action, not just a per-row link — select several events, choose it from the bulk actions dropdown, and pick one series to apply to all of them (or "— no change —" to leave some of them alone).

= 0.5.1 =
* Fix: picking a location on a new/existing Dance Series never populated its Room dropdown, even when the location had rooms — the location→room refresh logic only ever ran on the event edit screen (`admin-event.js`), never on the series edit screen even though it renders the same Location/Room fields. Extracted into a shared `admin-rooms.js`, now loaded on both.

= 0.5.0 =
* Event pricing type vocabulary now matches dansal's own (`free`/`donation`/`single`/`multiple` instead of the old `free`/`fixed`/`donation`), and `type="multiple"` gets a growable Label/Amount tiers table — same shape as dansal-web's own pricing table (`prices: [{label, amount}]`), sharing one currency.
* Fixes a data-loss bug: because the plugin always pushed a flat `{type, amount, currency}` pricing object and dansal replaces the whole `pricing` field on save rather than deep-merging it, saving *any* event from WordPress previously wiped out `multiple`-tier pricing set via dansal-web or the API directly. Pricing tiers now round-trip through WordPress correctly.

= 0.4.0 =
* Location edit screen: the Nominatim search widget is now available even after a location is synced (previously it disappeared once matched), defaulting to collapsed behind a "Re-match location" toggle once an OSM match already exists. Added a small draggable-marker map (drag or click to fine-tune coordinates) and "search from fields below" / "reverse geocode from lat/long" actions, both proxied server-side like the existing search.
* Event and location edit screens now group their fields into collapsible `<details>` sections (When & where, Classification, Pricing & booking, Amenities & floor, People / Address & geocoding, Details, Rooms) instead of one long flat table.

= 0.3.3 =
* Removed the free-text "Workshop difficulty" event field — dansal only accepts a fixed enum for it, so free text could be rejected on sync. The dansal tags vocabulary's "Level" category (Beginners/Intermediate/Advanced) already covered the same purpose and is now labelled "Workshop difficulty" on the event edit screen instead.

= 0.3.2 =
* Single event page now lays out its details as a table, with a small linked-location map to its right (falls below the table on narrow screens) instead of a full-width map under the "Where" line.

= 0.3.1 =
* Fix: frontend map tiles failed to load ("blocked due to missing referer") because tile requests used `Referrer-Policy: no-referrer`. OSM's tile servers require a referer and reject requests with none; switched the default to `origin`, which still only exposes the page's scheme+host, not its full path/query.

= 0.3.0 =
* `[dansal_events]` shortcode can now show events from other organizations/cities on the same dansal instance, fetched live via `GET /api/v1/events` instead of the locally synced `dansal_event` posts: `org="slug1,slug2"` (resolved against `GET /api/v1/organizations`, cached), `country="de,fr"`, `bbox="minLng,minLat,maxLng,maxLat"`, `lat`/`lon`/`radius_km` proximity search, and `exclude_own_org="1"`. Remote results reuse the existing list/calendar templates and link out to dansal-web for events/orgs/locations that have no page on this WordPress site.
* New optional **Dansal Web URL** setting (falls back to the API base URL) used to build those outbound dansal-web links.

= 0.2.0 =
* Rooms: named sub-locations (e.g. "Grand Hall", "Studio 2") within a venue. Managed from the location edit screen (add/remove); events can be assigned to a specific room from the event edit screen, and the room name shows on the single-event page. Backed by dansal's `/api/v1/locations/{id}/rooms` endpoints and `Event.room_id`.
* Clearing an event's location now issues `DELETE /api/v1/events/{id}/location` instead of a PATCH — merge-patch can't clear a nullable `*int` reference, so the previous behavior silently left the old location on dansal.

= 0.1.11 =
* Release job now publishes an unversioned `wp-dansal.zip` alias next to the versioned zip, so the readme can link to `.../releases/latest/download/wp-dansal.zip` as a stable direct-download URL.

= 0.1.10 =
* Event edit screen auto-fills the end datetime with start + 2h when end is still empty; existing end values are never touched. Duration filterable via `wpd_default_event_duration` (seconds).
* Single event page now shows an OpenStreetMap inlay from the linked location's coordinates (same Leaflet component the single-location page uses). Assets only enqueue when the map can actually render, so events without coordinates stay lean.

= 0.1.8 =
* Connect-link redemption now requires HTTPS (filter `wpd_allow_insecure_connect_url` to opt out for local dev), sends a random challenge dansal must echo back (verified with `hash_equals`), and generates an ephemeral RSA-2048 keypair so dansal returns the API key encrypted rather than in plaintext.
* After redemption the plugin immediately exchanges the returned key for a session token; if that fails the previous settings are restored so a broken key never silently poisons later requests.
* Event description sync strips inline `color` / `background` / `background-color` styles from dansal HTML so descriptions written against dansal's dark theme stay readable in WordPress's white editor. Layout styles are preserved.

= 0.1.7 =
* New `dansal_musician` and `dansal_instructor` post types for editing musician / instructor details in WordPress; only entities the admin promotes get a local WP post, others stay dansal-only. On save, WP → dansal via `PATCH` merge-patch so fields the plugin doesn't surface (biography, wikidata_id, discogs_id, website, email, images) survive.
* Musicians and locations follow dansal-priority sync (dansal overwrites silently).
* Events instead surface a "dansal has newer changes" banner on the edit screen with Accept / Ignore actions — WP is the primary authoring surface, drift must be explicit.
* New pencil affordance on each musician / instructor chip on the event edit screen creates a local WP copy and returns an edit link.

= 0.1.6 =
* Musician / instructor picker on the event edit screen can now create a new dansal entity inline when a typed name has no match; two-step click-to-confirm prevents accidental duplicates from typos.

= 0.1.5 =
* Publisher API keys with a bounded expiry now auto-renew via `POST /api/v1/apikeys/renew` on a daily WP-Cron tick when their stored expiry is within the lead-time window (default 7 days, filter `wpd_apikey_renew_leadtime`).
* Persistent admin notice on the settings page when the key has already expired and needs a manual reconnect.

= 0.1.4 =
* Event food / drink / floor-condition and location parking / floor-condition are now `<select>` dropdowns matching dansal's closed vocabularies, sanitized against the vocab on save so an off-vocab value can no longer silently persist.
* Vocabulary slugs are fetched from dansal's public `/api/v1/vocabulary` endpoint (cached for 1 hour) so a slug dansal adds later doesn't require a plugin release; the hardcoded fallback shipped with each version keeps the edit screen working when dansal is unreachable.
* `wpd_{food,drink,floor_condition,parking}_options` filters let a site extend or reorder the option labels without editing the plugin.

= 0.1.3 =
* Events update via `PATCH` (RFC 7396 merge-patch) instead of `PUT`, so fields the plugin doesn't manage (timetable, images, pricing tiers added via the dansal admin) survive a WP save.
* Retry once on `429 Too Many Requests` / `503 Service Unavailable`, honoring the `Retry-After` header (clamped to 30s); previously any non-2xx surfaced as an immediate failure.
* Validation errors from dansal now show the field name in the admin notice (`food: invalid value` instead of just `invalid value`).

= 0.1.2 =
* Public-side robustness: frontend refresh only runs on published posts and is capped by a 5-second global fan-out lock; shortcode attributes bounded before hitting WP_Query.
* Themes can override plugin templates via `{theme}/dansal/…` (WooCommerce-style `locate_template` resolution).
* Selectable page templates "Dansal: Locations Map" and "Dansal: Events Calendar" for placing the map/calendar on any Page.
* CSP-friendly frontend: no inline `<script>` blocks; map data on `data-` attributes; Leaflet popups built via DOM (`textContent`).
* OSM tile privacy: `Referrer-Policy: no-referrer` default and `wpd_tile_url_template` filter for self-hosted tile proxies.
* `uninstall.php` cleans up plugin options and transients; opt-in content wipe via `wpd_uninstall_delete_content`.
* `filemtime()` cache-busting on plugin assets under `WP_DEBUG`.
* `readme.txt` in wordpress.org header format; `languages/wp-dansal.pot` header + `make pot` target.
* CI: `wp plugin-check` job and PHPUnit + wp-phpunit test suite.
* Dansal descriptions filtered through `wp_kses_post` on pull-sync; classic-editor design choice documented on all three CPT registrations.

= 0.1.1 =
* Hardening and cleanup pass across settings, admin notices, HTTP timeouts, transient keys, and shortcode attribute validation.
* Frontend refresh now only runs on published posts and is capped by a global fan-out lock.
* Theme template overrides via `{theme}/dansal/…`.
* CSP-friendly map: point/tile data moved from inline `<script>` blocks to data-attributes; Leaflet popups built via DOM.
* OSM tile privacy: `Referrer-Policy: no-referrer` by default, `wpd_tile_url_template` filter for self-hosted proxies.
* `wpd_http_timeout` filter routes every outbound HTTP call through one knob.
* `uninstall.php` cleans up options and transients; opt-in content wipe.
* `filemtime()` cache-busting under `WP_DEBUG`.
* Shipped `languages/wp-dansal.pot` and `make pot` target.

= 0.1.0 =
* Initial release: Dance Locations and Dance Events CPTs, dansal sync, Nominatim-backed location dedup, event templates and series, list/calendar shortcodes, single/archive templates, self-hosted Leaflet map.
