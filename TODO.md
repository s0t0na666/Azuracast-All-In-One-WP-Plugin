# WP Azura Shortcode — project checklist

## Stable release 1.3.4 — completed

- [x] Complete source audit and harden station configuration, REST proxy handling and diagnostic logging.
- [x] Keep configured stations dynamic through the `azns_settings` option; no hardcoded station URL or shortcode.
- [x] Use AzuraCast's official public pages for Player, History, Podcasts and Schedule.
- [x] Use AzuraCast JSON and WebSocket data for Now Playing and Playing Next.
- [x] Handle empty Playing Next queue, WebSocket reconnects and stale REST responses.
- [x] Preserve existing shortcode names and multi-station selection.
- [x] Confirm the public API routes and response fields against the AzuraCast 0.24.0 source/schema.
- [x] Add PHP syntax checks for PHP 8.1 and 8.5, plus JavaScript syntax and regression tests.
- [x] Build a clean WordPress-installable ZIP and verify its contents.
- [x] Publish Git tag `v1.3.4` and GitHub Release with `azuracast-native-suite-1.3.4.zip` attached.
- [x] Merge the release into `main` through [PR #2](https://github.com/s0t0na666/WP-Azura-shortcode/pull/2), preserving both branch histories.
- [x] User-confirmed end-to-end testing: all plugin elements work; installation and settings saving work; responsive desktop/tablet/mobile layouts and Light/Dark themes work; the configured AzuraCast connection and live data work.

### 1.3.4 validation notes

The user confirmed that all functionality has been tested successfully. GitHub Actions separately passed PHP lint on PHP 8.1 and 8.5, JavaScript syntax checks, frontend regression tests and clean ZIP packaging. These are distinct forms of validation; the runtime integration testing was performed by the user.

## Released 1.4.0

[Release and installable ZIP](https://github.com/s0t0na666/WP-Azura-shortcode/releases/tag/v1.4.0). See [CHANGELOG.md](CHANGELOG.md) for the published changes.

Staging validation confirmed by the maintainer: the plugin connects to AzuraCast stations and renders components through shortcodes.

## 1.4.1 release candidate

The post-release source audit covered the `v1.4.0` tag and the admin changes in [PR #4](https://github.com/s0t0na666/WP-Azura-shortcode/pull/4).

### Priority 0 — maintenance release

- [x] Remove the manual connection test, its AJAX handler and the old status indicators from admin and diagnostics ([PR #4](https://github.com/s0t0na666/WP-Azura-shortcode/pull/4)).
- [ ] On staging, upgrade from 1.4.0 and verify station settings, the default station, embedded playback and live Now Playing/Playing Next data. Check station add/remove and sanitized diagnostics export.
- [ ] Exercise all nine blocks in the editor and frontend, including History limits and Upcoming Show with an empty schedule. Record verified WordPress and PHP versions.
- [x] Make the Plugin Check job discover the generated ZIP.
- [x] Build and inspect the installable ZIP locally with PHP 8.2.
- [x] Confirm CI generated the installable artifact and WordPress Plugin Check passed for the original PR #4 staging build.
- [ ] Confirm CI and the versioned ZIP for the 1.4.1 candidate.

Staging verification on WordPress 7.1.4 and PHP 8.1.34 confirmed the PR #4 candidate is active, the default station is still `mugadavanje`, and all nine Gutenberg blocks return HTML through the authenticated block renderer. History renders the requested limit of 3. Live WordPress-to-AzuraCast checks are deferred due to the hosting DNS issue. Interactive editor and frontend checks remain open.

### Priority 1 — reliability and accessibility

- [x] Give Playing Next a visible, accessible loading and error state. Its template omits the status element, so request errors and reconnect messages cannot be shown there. Keep the empty-queue state distinct.
- [x] Recover when a WebSocket opens but stops delivering usable station data. Add a timeout for the initial publication, detect stale data and use a bounded REST fallback with backoff. Preserve one shared feed per station and retire fallback requests when live updates resume.
- [x] Refresh Upcoming Show on long-open pages. It currently loads once at startup (or on back/forward cache restore), so a show can remain marked upcoming after it starts. Verify refreshes respect the Schedule cache and are shared by duplicate widgets.
- [x] Validate Now Playing payloads before publishing them and skip malformed History rows. A null history row currently interrupts rendering and can prevent other widgets sharing the feed from receiving the update.
- [x] Make the Default station selector follow row additions, shortcode edits and deletions before saving. The options currently reflect the rows saved at page load.
- [x] Rotate diagnostic logs at 1 MiB with one retained archive. Allow a private directory via `AZNS_LOG_DIR`.
- [ ] Verify that diagnostic log files are inaccessible via HTTP on supported hosting setups.

- [ ] Verify how live widgets recover after temporary network loss and browser back/forward navigation with two real stations. Confirm each station shares one WebSocket and refreshes its own REST snapshot on reconnect.
- [ ] Check keyboard navigation and screen-reader announcements in the station settings, editor and frontend. Include track changes and empty or unavailable data.
- [x] Inspect the HTML of published staging pages for conditional asset delivery. The mixed component page, `/elementor-2326/`, includes the frontend CSS and JS. Five pages without AzuraCast Suite components omit both references.
- [x] Maintainer confirmed staging components and assets load correctly.
- [ ] Capture browser network requests on isolated iframe-only and native Gutenberg test pages.

### Priority 2 — documentation and builder integrations

- [x] Add Upcoming Show to the admin shortcode reference and explain that the History limit applies to the native Gutenberg renderer; the default History shortcode embeds the AzuraCast history page.

- [x] Assess builder integration boundaries. Native Elementor, Divi and Beaver Builder adapters can reuse the station model and shortcode renderer. Editor preview and frontend asset loading must be tested in each builder with its own fixtures.
- [ ] Prototype a native Elementor widget with component and station controls.
- [ ] Prototype and test native Divi 5 and Beaver Builder modules with the same controls.
- [ ] Prototype a separate opt-in mini-player. A player that survives full page navigation requires its own playback lifecycle and browser testing.

## 1.5.0 follow-up

- [ ] Diagnose the staging Upcoming Show failure (`Unable to load schedule`). On dev.mugadavanje.rs both station proxy endpoints, `/wp-json/azns/v1/station/mugadavanje/schedule` and `/wp-json/azns/v1/station/mugadavanje/nowplaying`, returned HTTP 502. Upcoming Show requests `schedule`; the console's `nowplaying` error is from a separate request. Compare the upstream AzuraCast responses with requests from the WordPress host, check the known hosting DNS issue, and verify Upcoming Show with both populated and empty schedules.
- [x] Add configurable Broadcast Mode text per station in the admin. Keep AutoDJ and Live DJ as defaults. Allow administrators to enter or clear a custom label for each supported station mode. Use the selected labels in the shortcode and Gutenberg block, preserve defaults for existing stations, and keep unavailable data distinct from AutoDJ.

- [x] Use Upcoming Show for future entries by default and allow a per-station override.

## 1.7.0 — Track Likes & Charts

### Implemented and verified in CI

- [x] Compact player wrapper vertical spacing, preserving iframe dimensions, original playback controls and 22.5px heart overlay.
- [x] Administrator reset by track, station shortcode, or all stations; explicit typed confirmation, nonce, capability checks and direct admin POST forms.
- [x] Real database and HTTP tests for vote persistence, unlike/re-like, same-IP duplicate prevention, 24-hour expiry, historical charts, schema migration, scoped reset, rollbacks and concurrent requests.
- [x] Preserve selected heart color across multiple stations and both heart states; retain individual station themes.
- [x] Shared admin navigation, responsive panels, color preview, sortable vote log and reset controls.
- [x] PHP 8.1–8.6, WordPress 7.2 integration with MariaDB 10.6/MySQL 5.7, 8.0, 8.4, JavaScript regression tests, Plugin Check and clean ZIP.
- [x] Maintainer reports the updated appearance and functionality look OK in staging.

- [x] Single color for outline/filled heart, replacing the previous optional hover-color setting at maintainer request. Button background remains transparent, including theme-generated hover/active/focus styling; CI and maintainer staging feedback confirmed.

### Release approval and follow-up

- [x] Maintainer confirmed the final test build functions as expected and explicitly approved the GitHub production release v1.7.0.
- [ ] Follow-up: repeat a clean 1.6.1-to-1.7.0 upgrade on representative real hosting plans, verify mobile/desktop and builder variations, without resetting live votes.
- [ ] Follow-up: review remaining Plugin Check warnings (prepared SQL identifiers and direct database access), chart/log queries at larger vote volumes and managed/shared hosting cache, proxy, REST and upstream DNS behavior.
- [x] Release documentation and changelog prepared; feature CI and installable ZIP checks passed, and maintainer approval received. Final release workflow verifies the tagged ZIP.

Older unchecked items above remain a separate backlog, particularly native builder integrations, temporary network recovery and log-file access verification; they are not automatically part of the 1.7.0 release scope.

## 1.8.0 — approved feature backlog (after 1.7.0)

- [x] Implement export of votes and top-track rankings to CSV (filters, administrator capability/nonce, safe spreadsheet escaping and no raw IP data).
- [x] Implement dashboard with vote analytics per station and selectable time period.
- [x] Implement automatic cleanup of expired IP voting windows without deleting historical votes, with bounded batch cleanup appropriate for shared hosting.
- [x] Prototype native Elementor, Divi 5 and Beaver Builder elements with reusable station/component controls.
- [ ] Validate actual installed builder versions (registration, editing, saving, asset delivery, responsive published output, multiple stations and cache behavior). Divi 5 station control uses a shortcode text field; editor previews are static.
- [x] Replace opt-in iframe docking with native compact controls portaled to the viewport, one continuous audio element, rotating record, station dropdown, gradient progress and responsive layout. Native inline public-style card shares the sticky audio element; original iframe remains selectable and retains prior explicit handoff fallback.
- [ ] Verify sticky playback with real streams, theme/builders, and navigation; full page navigation is not persistent.
- [x] Implement Gutenberg Top Tracks block exposing station, period, limit, artwork, vote counts and filter settings.

CI and real-host verification are tracked separately from implementation; experimental builder integrations still need real-builder verification. CSV exports are bounded to 5,000 filtered rows, cleanup to 500 windows per hourly execution.

These six proposals were approved by the maintainer for the next version. Keep them separate from the 1.7.0 release.

## Architecture and operational notes

- AzuraCast remains the source of truth for playback, queue, history, podcasts and schedule data.
- WordPress handles configuration, layout integration and lightweight presentation; it should not recreate AzuraCast's streaming/player internals.
- The plugin uses public endpoints and must not require an API key in browser-side code.
- Keep station URLs and shortcodes configurable per station; do not hardcode Mugadavanje-specific values.
- The plugin diagnostic log directory is `wp-content/uploads/azuracast-logs/`. This is not the AzuraCast server log, cPanel error log, Apache access log or WordPress `debug.log`.
- Apache/LiteSpeed protection uses `.htaccess`; IIS uses `web.config`; Nginx needs a server-level deny rule because it does not read `.htaccess`.


## 1.9.0 — approved scope
- [x] Remember native player station and volume locally; no autoplay on page load.
- [x] Native Media Session controls and metadata; graceful browser fallback.
- [x] Bounded automatic stream reconnect; cancel on explicit pause, close or station change.
- [x] One active native stream per page (including multiple native player shortcodes).
- [x] Optional sticky appearance controls with live admin preview; unchanged default design.
- [x] Chart movement compared to previous equivalent period.
- [x] Previous completed week/month periods.
- [x] Artist ranking, combined multi-station track ranking and additional chart styles.
- [x] Administrator settings JSON export/import (no votes, tokens, logs or cookie data).
- [x] Cache-control headers, LiteSpeed opt-out and configuration guidance.
- [x] Add actual HTTP integration coverage for REST cache headers (including failures), separate anonymous voting sessions, token rejection and token-free public player markup.
- [ ] Actual cache plugin tests on staging (WP Rocket, LiteSpeed Cache, W3 Total Cache); real mobile OS Media Session controls still need device validation.
- [x] Remove legacy aliases from admin catalog; retain hidden compatibility.
- [ ] Verify existing WordPress content before unregistering legacy aliases.

Not selected: persistent playback across full page navigation, new native Track History, optional diagnostics, high-volume chart caching, load benchmarking, and log privacy server tests. Existing builder integration verification remains a separate backlog.
