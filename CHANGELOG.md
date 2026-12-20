# Changelog

## 1.9.0 — player experience and advanced charts

- Add browser-persisted native station/volume, Media Session actions and bounded audio retries; shared native playback ownership.
- Add inherited/custom sticky palette and live admin preview.
- Add previous calendar periods, rank movement and artist/combined track charts with compact/bar styles and Gutenberg controls.
- Add administrator settings JSON backup/restore and no-store REST response guard.
- Hide legacy aliases from public shortcode catalog while retaining compatibility.
- Register assets before block-theme rendering; protect live REST routes with the LiteSpeed Cache no-cache hook and test anonymous session isolation over HTTP.

## 1.8.0 — native sticky player and analytics

- Harden public REST proxy destination validation, response size, podcast IDs and failure backoff; avoid exposing transport diagnostics to visitors. Bound frontend request times in modern browsers and tolerate malformed track labels.
- Add nonce- and capability-protected, filtered CSV downloads for vote history and track rankings, with formula protection and no IP/voter identifiers.
- Add administrator vote analytics with period and station filters, totals, trends and Top 10.
- Migrate to schema 3; use a bounded hourly WP-Cron job to remove expired IP windows without deleting historical votes.
- Add the Top Tracks dynamic Gutenberg block with chart options.
- Add optional native sticky mini player with a station dropdown, spinning album artwork, gradient progress, heart, volume and scoped play/pause icons. Sticky defaults to an inline public-style native player sharing one audio element with the dock, preserving playback while scrolling. The official iframe remains selectable. Native card uses a transparent background, shared sticky transport and volume styling, and an expanded multicolor progress gradient.
- Prototype native Elementor, Beaver Builder and Divi 5 modules using one allowlisted station/component renderer; editor preview is static. Real builder and hosting tests remain pending.

## 1.7.0 — Track Likes & Charts

- Apply one saved color to outline and filled hearts on all enabled stations, retaining the live admin preview. Suppress theme/builder button background fills, gradients, shadows and pseudo layers across hover, active, focus and disabled states. Ignore obsolete test-build hover colors.
- Rework the admin with shared navigation, cards, responsive filters, color preview and inline reset confirmation forms. Test the actual authenticated admin HTTP requests in CI, including invalid nonce and missing confirmation.

- Opt-in heart-only player voting with adjustable position and color; vote counts remain in charts. Overlay preserves original player width; heart reduced by 10%.
- Optional browser compatibility mode for hosting connectivity failures; server verification remains the default.
- Per-station vote storage, public date-filtered top-track shortcode, and server-side validation.
- One vote per IP and track per rolling 24 hours; history preserved, admin vote log and sortable rankings.
- Compact player wrapper vertical spacing; preserve the iframe and heart size.
- Administrator-only per-track, per-station and global vote reset with scoped nonce, typed confirmation and transactional deletion; shared parent locks prevent reset/vote races.
- Real database rollback and concurrent vote/reset regression tests.
- Preserve the official iframe and existing direct API reads and per-station live feed.
- Tested PHP 8.1–8.6, WordPress 7.2, multiple MySQL/MariaDB configurations, real admin HTTP forms and Chromium interaction states.

## 1.6.1 — Upcoming Show labels

- Display Upcoming Show for future entries by default, with an optional label per station.

## 1.6.0 — Direct station data and broadcast labels

- Load Upcoming Show schedules and Now Playing snapshots directly from the configured AzuraCast server when available, with WordPress REST as a fallback.
- Customize Broadcast Mode labels per station while retaining AutoDJ and Live DJ defaults.

## 1.5.0 — Admin redesign

- Replaced the stations table with responsive station cards.
- Added a shortcode reference with a station selector, copy controls, and grouped examples.
- Separated diagnostic export and log management and added confirmation before clearing logs.

## 1.4.1 — Maintenance release

- Removed the manual administrator connection test and its station health indicators. Sanitized diagnostics continue to include station configuration and recent logs.
- Added loading and connection status to Playing Next and recovery for WebSocket connections that stop delivering updates.
- Refreshed Upcoming Show every five minutes through a shared request per station and skipped malformed track history entries.
- Kept the default station selector in sync with unsaved station edits and updated the shortcode reference.
- Bounded diagnostic logs to two 1 MiB files and added an optional private log directory.
- Added accessible names and keyboard focus handling to station settings.

## 1.4.0 — WordPress-native components and administration

- Added nine dynamic Gutenberg blocks for Player, Now Playing, Playing Next, History, Podcasts, Schedule, Upcoming Show, Listener Count and Broadcast Mode.
- Made the Gutenberg History limit functional with a native `song_history` list while preserving the existing History shortcode's official AzuraCast iframe behavior.
- Added a compact Upcoming Show shortcode and Gutenberg block backed by AzuraCast's public Schedule endpoint; it displays the first future entry returned by AzuraCast, or the current entry when no future entry is available.
- Added an administrator-only station connection test with nonce and capability checks.
- Added per-station health history with last check and last successful check timestamps.
- Added form feedback for invalid/duplicate station rows and invalid default-station selection.
- Added a sanitized diagnostics JSON export that omits server URLs and custom CSS and redacts secrets/URLs in log entries.
- Added listener-count and Live DJ/AutoDJ components using the existing Now Playing JSON/WebSocket feed.
- Shared one initial Now Playing REST snapshot and one WebSocket connection per station across all live components, with isolated feeds for different stations and a fresh snapshot on reconnect.
- Added an accessible artwork fallback for missing URLs and failed image loads, plus polite atomic live regions for changing track and listener data.
- Added reconnect/offline frontend regression cases, PHP shortcode render/accessibility tests and PHP tests for Gutenberg registration/server-render callbacks.
- Added PHP CLI regression coverage for station configuration, URL validation, API resource allow-listing, endpoint construction, cache TTLs, malformed responses and REST proxy status handling.
- Added the official WordPress Plugin Check workflow for clean release archives (general, security, performance and accessibility categories).
- Tightened station URL validation to reject numeric-only hosts.

## 1.3.4 — Playing Next reliability and automated checks

- Prevented a delayed Now Playing REST snapshot from overwriting a newer WebSocket publication.
- Prevented an older failed snapshot from replacing the live-feed state with an error message.
- Added Node.js regression tests for the Playing Next JSON/WebSocket flow.
- Added GitHub Actions PHP syntax checks for PHP 8.1 and 8.5, plus frontend syntax and behavior tests.

## 1.3.3 — Audit fixes

- Removed the built-in station seed; station entries are read exclusively from azns_settings.
- Hardened station URL parsing, malformed settings handling, and duplicate shortcode handling.
- Hardened administrator settings saves against malformed arrays and invalid station rows.
- Improved log-directory protection files for Apache 2.4+, legacy Apache, and IIS; documented the Nginx rule.
- Redacted credentials and secret-like values recursively in log context.
- Fixed Now Playing loading status remaining visible after a successful response.
- Improved artwork URL validation and WebSocket handling for installations served from a URL subdirectory.
- Reinitialized live widgets after browser back/forward-cache restoration.
- Disabled automatic HTTP redirect following for public proxy requests.

## 1.3.2

- Removed the “WebSocket connected” and “Now Playing data updated” status messages.

## 1.3.1 — WIP baseline

- Initial repository baseline imported from the AzuraCast Suite 1.3.1 package.
- Official AzuraCast public-page iframe embeds are used for Player, History, Podcasts, and Schedule.
- WordPress-rendered Now Playing and Playing Next components are included.
- Playing Next is intended to display only the queued track.

> A changelog entry records code intent; it does not replace live integration testing.
