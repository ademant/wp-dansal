# Hardening plan status

Tracks the plan in #186 (Stage 1 correctness fixes, then Stage 2 design-gated
hardening). Every item is closed and merged.

## Stage 1: correctness fixes

| Issue | Summary | Merged in |
|-------|---------|-----------|
| #179 | Query parameters encoded once, as RFC 3986 | #187 |
| #176 | Paginated 401 after token refresh marks the API key dead | #187 |
| #177 | Renewal lock taken atomically, always released | #187 |
| #182 | Tile cache writes are atomic (temp file + rename) | #187 |
| #181 | Tile cache bounded by age and size, with a daily sweep | #187 |
| #185 | Every `wpd/v1` REST error carries an HTTP status | #187 |
| #180 | Nominatim reverse coordinates bounded in the REST arguments | #187 |

## Stage 2: design-gated hardening

| Issue | Decision | Merged in |
|-------|----------|-----------|
| #175 | Only GET is retried after 429/503 | #188 |
| #183 | Sleeping retries only for cron and logged-in callers; `wpd_outbound_may_block` filter | #188 |
| #178 | Nearby results cached for 10 minutes, coordinates rounded to 3 decimals | #188 |
| #184 | Return types on `WPD_Nominatim`, `WPD_Secret`, `WPD_Vocab` and the API client | #189 |

## Known gaps

- The Nominatim throttle still uses `usleep()` (up to about 1 s). It runs only for logged-in editors, so it is outside the visitor path covered by #183.
- No PHPStan or Psalm gate has been added to CI. #184 listed it as optional.
- Parameter types on the API client are left untyped where callers pass mixed scalars.
