# WP Azura Shortcode

WordPress plugin for embedding AzuraCast public pages and displaying radio components.

Development: 1.9.0 (unreleased).

## Development status

Current stable: [1.8.0](https://github.com/s0t0na666/Azuracast-All-In-One-WP-Plugin/releases/tag/v1.8.0).

The plugin uses AzuraCast public-page embeds for the full Player, History shortcode, Podcasts, and Schedule interfaces. The Gutenberg History block is a native WordPress list sourced from AzuraCast's `song_history` data and applies its own display limit. A compact Upcoming Show component reads AzuraCast's public Schedule endpoint and displays the next returned schedule entry. Standalone Now Playing/Playing Next components consume AzuraCast's own Now Playing data instead of creating or estimating metadata in WordPress.

**Playing Next data flow:** the browser reads the initial state directly from the configured AzuraCast server’s public `/api/nowplaying/{station_shortcode}` endpoint. The Upcoming Show widget likewise reads the public Schedule endpoint. If a direct request fails, the plugin tries its WordPress REST proxy. Real-time updates arrive over AzuraCast's `/api/live/nowplaying/websocket` connection, in the `pub.data.np.playing_next` field. If the WebSocket drops, the plugin refreshes the JSON snapshot while reconnecting. A `playing_next: null` response means AzuraCast currently has no next item to show; it is not treated as an API parsing error. A late REST response cannot overwrite a newer WebSocket publication.

AzuraCast 0.24.0 does not provide a dedicated public Player/Next embed, although its Now Playing data contains the `playing_next` field. The standalone shortcode therefore uses that authoritative data feed; it does not guess the next song from history.

The public AzuraCast demo's static Now Playing JSON was checked and contains `playing_next.song.artist`, `playing_next.song.title`, and `playing_next.song.art`. This confirms the documented data shape, but does **not** replace live testing against the target station.

Automated checks are configured for pushes to `development` and pull requests targeting `development` or `main`:
- PHP syntax lint and CLI regression scripts on PHP 8.1–8.6. PHP 8.1 is retained for backwards compatibility, not recommended for production. The PHP tests cover station configuration and URL validation, the public API resource allow-list, proxy endpoint construction, cache TTLs, upstream failures, diagnostics privacy.
- JavaScript syntax checking and Node.js regression tests for all ten Gutenberg block registrations, initial Now Playing JSON, real-time WebSocket updates, an empty Playing Next queue, stale-response ordering, listener counts, Live DJ/AutoDJ states and shared per-station feed lifecycle.
- The official WordPress Plugin Check action runs against a clean installable archive, covering general, security, performance and accessibility checks.

The source has been reviewed against the AzuraCast 0.24.0 OpenAPI schema and public route definitions. CI includes PHP CLI regression tests for station settings and URL validation, API proxy behavior, Gutenberg registration/server-render callbacks and attributes, shortcode output/accessibility attributes, diagnostics privacy. The official WordPress Plugin Check and database integration jobs report their results in GitHub Actions. Source review and CI tests do **not** replace runtime integration tests against the target AzuraCast instance and a staging WordPress site. See [TODO.md](TODO.md) for the remaining checks.

## Hosting compatibility

CI runs disposable WordPress installations with a database user scoped to its own database: PHP 8.3 / MariaDB 10.6, PHP 8.4 / MySQL 5.7, PHP 8.5 / MySQL 8.0, and PHP 8.6 / MySQL 8.4. The integration suite checks activation, schema migration, existing vote history, REST voting and undo, IP windows, charts, admin sorting, and simulated upstream success/failure. These are compatibility test targets, not a certification of any commercial hosting plan. Consult the current Actions results. Use a WordPress release that officially supports the installed PHP version.

On cPanel/shared or Managed WordPress, no shell access, Node.js, background worker or Docker is required by the installed plugin. The WordPress DB user must be allowed to create/alter the plugin's InnoDB tables and perform normal transactional reads/writes. Confirm the following on staging:

- WordPress REST requests, including cookie-bearing GET requests and JSON POST requests, are allowed. Exclude the likes REST routes from any full-page cache/CDN and verify the host preserves their no-store headers.
- The web server supplies the actual client IP in REMOTE_ADDR; the plugin deliberately does not trust arbitrary forwarded headers. Shared IP addresses share a voting window.
- Server verification needs working outbound HTTPS/DNS to the configured AzuraCast server; the browser compatibility setting can work when the host blocks that access, but cannot independently authenticate the current track. The listener browser needs direct HTTPS/CORS and WebSocket access for live data.
- Server-side HTTP requests use WordPress safe URL validation, TLS verification, no redirects, a 12-second timeout and a 4 MiB response limit. Fixed station endpoints briefly cache failures (15 seconds) to reduce load during outages. Private/LAN stations and nonstandard ports may require narrowly scoped WordPress HTTP API allowlisting by the administrator; never disable URL validation globally. Browser compatibility remains available for hosts that cannot resolve or reach the station.
- The diagnostics directory is writable and inaccessible over HTTP; on Nginx configure a deny rule or use AZNS_LOG_DIR outside the document root.
- Validate the exact PHP/WordPress/database versions, host caching, REST/WAF policy and upstream connectivity on the actual plan before deploying. Older EOL database versions are not recommended.

## Track Likes & Charts (1.7.0)

- In **AzuraCast → Track Likes & Charts**, enable voting and select stations. Existing player embeds gain a heart inside a single WordPress wrapper, as a compact overlay at the top or lower right; the original iframe width and control layout are preserved. Top right is recommended, as the cross-origin player may change its control positions at narrow widths. Custom CSS can adjust the offsets with `--azns-like-right`, `--azns-like-top` and `--azns-like-bottom`. The cross-origin iframe itself is unchanged. Configure one heart color for all enabled stations: outline before a vote, filled after a vote. The button background stays transparent in all states, including hover, active, and focus; earlier test-build hover settings are ignored. Only the heart is visible in the player; chart vote counts remain available. Use `show_likes="no"` to opt out for an individual embed.
- Top tracks: `[azura_top_tracks station="mugadavanje" limit="10" period="7d"]`. Use `station="all"` for a combined ranking of enabled stations (station-specific entries remain distinct). Periods: `24h`, `7d`, `30d`, `90d`, `365d`, `all`. Limit 1–50. Optional `show_art`, `show_votes`, `show_filters` (yes/no), and `theme` (light/dark).
- Votes are scoped by configured server URL, station shortcode and AzuraCast `now_playing.song.id`; `sh_id` is not used. One vote per station, track and IP address per rolling 24 hours, for logged-in and anonymous listeners alike. UTC timestamps represent when the vote was created. The original browser may undo or restore the vote within the same window without moving its timestamp. Historical votes remain in charts after the window expires.
- The module uses a first-party, pseudonymous browser cookie (one year), a CSRF token, origin validation, best-effort per-browser and hashed-IP throttling, and a unique database key. Clearing cookies does not reset the IP window. Changing IP/VPN can bypass the rule; shared/public IPs share a window. The plugin uses server REMOTE_ADDR and ignores client-supplied forwarding headers; hosting must configure trusted reverse proxies correctly. No raw IP addresses are persisted by this module (salted IP fingerprints only). Administrators should disclose the voting cookie and retention in their privacy policy. Votes persist if the module is disabled.
- Public reads use the existing browser snapshot/WebSocket. Server verified mode (default) requires a successful server-side current-track check (existing API proxy cache is five seconds). If hosting cannot reach AzuraCast, an administrator can explicitly choose Browser compatibility mode under Track Likes & Charts. It uses browser-submitted song ID and bounded metadata without an upstream call, so track authenticity cannot be guaranteed. Duplicate prevention, CSRF and throttling remain active. Browser metadata cannot overwrite existing track records. No AzuraCast API key or core modification is needed.
- Upgrade creates/migrates three per-site InnoDB tables with dbDelta and preserves legacy vote history; existing cookie-only votes cannot be linked retroactively to IP windows. **AzuraCast → Vote Log** provides administrator-only individual vote history and grouped track rankings, filters, search, sorting and pagination. Test on staging: upgrade from 1.6.1; enable each station; open two player blocks; verify like/unlike, heart state sync, track changes, filters, mobile layout, no duplicate votes, and upstream failures. Confirm cache/CDN excludes the voting REST routes. The standalone AzuraCast public page is not modified by this feature.

### Reset votes and player spacing

In **AzuraCast → Vote Log**, use **Reset track**, **Reset station**, or **Reset all votes**. Expand the appropriate inline reset panel; it identifies the scope and requires typing RESET. Confirmations submit directly via WordPress admin-post with a nonce. The same saved heart color is applied to each enabled player, even if another station supplies custom CSS. Reset permanently deletes historical votes, matching IP windows and track records; it does not alter settings. A station reset covers all stored server URLs for its shortcode. Date/search filters do not limit the reset. Voting and reset acquire the same track lock and writes are transactional. A new vote may arrive after a successful reset. Refresh charts/player to see current state (automatic refresh every 60/30 seconds).

The WordPress player wrapper now uses a compact 4px vertical margin (customize with `--azns-player-spacing`). Player iframe size, overlay and audio controls are unchanged. The embedded AzuraCast page and builder container can have independent padding; confirm actual layout on staging.

## 1.8.0 features

- **Vote Log → Download CSV:** export the selected station, period, artist/title/song ID search and individual-vote/ranking view. Exports are administrator-only, nonce protected, spreadsheet-escaped, UTF-8, and omit IP fingerprints and voter identifiers. Maximum 5,000 rows; narrow the filters if the export exceeds that limit. Individual votes are newest first; rankings are by vote count.
- **Vote Analytics:** select a station and time period for totals, distinct tracks, activity over time (UTC), station comparisons and Top 10. Historical station shortcodes remain included in the all-stations summary.
- **IP window cleanup:** schema 3 adds an expiry index. WP-Cron removes at most 500 expired windows per hourly execution, preserving historical vote rows (including their existing salted IP fingerprints) and track metadata. On hosts that disable WP-Cron, arrange a regular WordPress cron runner; delayed cleanup does not extend the voting restriction. No separate worker is required.
- **Sticky player:** enable in **AzuraCast → Stations → Playback defaults**, or use `[azura_player sticky="yes"]` / the builder Player toggle. Sticky mode defaults to a native public-style card (square artwork, track metadata, transparent background, shared gradient and play/volume colors, like), sharing one HTML5 audio element with the dock. Scrolling in either direction keeps the stream and controls synchronized, including station changes and likes. `[azura_player player="native" sticky="no"]` renders only the native card. `[azura_player player="iframe" sticky="no"]` retains the official embed; `player="iframe" sticky="yes"` keeps the prior separate mini player with explicit playback handoff (no seamless transfer). Old shortcodes with no sticky enabled still use the unchanged iframe. No AzuraCast server modifications or audio proxy required; public Now Playing and HTTPS listen URL must be reachable. Full-page navigation still stops playback. Both players now use the existing `--azns-sticky-*` palette for transport, volume and the multicolor progress gradient; the native card background is transparent. Native text and border overrides remain available via `--azns-native-foreground`, `--azns-native-muted`, and `--azns-native-border`. Actual third-party station/browser playback and exact station custom styling must be checked on staging.
- **AzuraCast Top Tracks** Gutenberg block: select all enabled stations or a single station, chart period, maximum 1–50 tracks, artwork, vote counts and the period filter.

- Experimental native **AzuraCast Radio** widgets/modules for Elementor, Beaver Builder and Divi 5. Pick a component and the saved station (Divi 5 uses the station shortcode), with related history/chart/player options. They reuse the same frontend renderer, and the editing surface intentionally shows a static selection preview to avoid opening streams/extra feeds in edit mode. Test in each actual builder before using in production. Divi 4 receives no native module; use the existing shortcodes.

Real-builder, large-volume and real-host testing remain in the development backlog.

## Gutenberg blocks

Version 1.4.0 added nine dynamic Gutenberg blocks:

- AzuraCast Player
- AzuraCast Now Playing
- AzuraCast Playing Next
- AzuraCast History (native recent-track list with a configurable display limit)
- AzuraCast Podcasts
- AzuraCast Schedule
- AzuraCast Upcoming Show (from the next public schedule entry)
- AzuraCast Listener Count
- AzuraCast Broadcast Mode (Live DJ / AutoDJ)

Each block can use the default station or select a configured station in the block sidebar. Blocks reuse the existing shortcode renderer on the server. The Gutenberg History block selects a native list renderer so its maximum-entry control works; the existing `[azura_history]` shortcode remains the official AzuraCast History iframe. The native list can show fewer entries than its selected maximum when the station's public API history setting returns fewer rows. The Upcoming Show component uses the first non-current entry returned by AzuraCast's already ordered schedule response; when there is no future entry, it shows the current entry if one exists. It does not calculate or invent schedule entries.

## WordPress administration and diagnostics

Use **AzuraCast → Stations** to manage stations and their appearance. Open **Shortcodes** to select a saved station and copy examples for the player, live data, history, podcasts, or schedule. The default station option produces unqualified shortcodes that follow the current playback default.

The **Logs & Diagnostics** screen can download a JSON report for support. It includes plugin, WordPress and PHP versions, configured station shortcodes, display theme/artwork settings, and sanitized recent log entries. It deliberately omits station server URLs and custom CSS. Complete URLs are removed from exported log messages, and credential/token fields and values are redacted. Download requires a WordPress administrator and a valid nonce.

Diagnostics retain the active log and one archive, up to 1 MiB each. By default they are stored under the WordPress uploads directory in `azuracast-logs`. To log outside the web root, define `AZNS_LOG_DIR` in `wp-config.php` as an absolute directory writable by PHP. Changing the directory directs subsequent logging there. Existing files stay in their original directory.

The administration form also reports skipped invalid shortcode rows, duplicate shortcodes, invalid server URLs and correction of an invalid default-station selection.

Set station-specific labels under **AzuraCast → Stations → Display labels**. Blank entries use **AutoDJ**, **Live DJ**, and **Upcoming Show**. The corresponding shortcodes and Gutenberg blocks use the same labels.

## Additional station indicators

Two lightweight components use the fields already included in AzuraCast's Now Playing JSON/WebSocket payload:

- `[azura_listeners station="your_station_shortcode"]` displays the current listener count from `listeners.current` (with `listeners.total` as a fallback).
- `[azura_broadcast_mode station="your_station_shortcode"]` displays **Live DJ** with the streamer name when `live.is_live` is true, or **AutoDJ** when it is false. If AzuraCast does not return a boolean live flag, the component reports that broadcast mode is unavailable instead of guessing.

Matching Gutenberg blocks are available as **AzuraCast Listener Count** and **AzuraCast Broadcast Mode**. Now Playing, Playing Next, History, Listener Count and Broadcast Mode components for the same station share one initial REST snapshot request and one browser-side WebSocket connection. Reconnects refresh one snapshot for that station; other configured stations keep independent connections.

## Artwork fallback

When artwork display is enabled, Now Playing and Playing Next show a consistent placeholder if AzuraCast does not provide a valid HTTP(S) artwork URL or the image cannot be loaded. The placeholder is removed once the image loads successfully and includes an accessible label for assistive technology. Now Playing, Playing Next and the listener/broadcast indicators also use polite, atomic live regions so screen readers can announce changed values.

## Configuration

All stations are managed in the WordPress `azns_settings` option through the plugin's administration screen. Station shortcodes and server URLs are not hardcoded into the plugin source.

See [`readme.txt`](readme.txt) for installation and shortcode details, and [`CHANGELOG.md`](CHANGELOG.md) for the audit changes.


## 1.9.0 development candidate

- Native player remembers its last selected station and volume in browser storage (no autoplay). Preferences are scoped to the initial station REST address. Media Session metadata/buttons work where browser/OS support them. Retry uses exponential backoff, up to six consecutive attempts, and pauses on user stop; the original cross-origin iframe cannot coordinate independently playing embeds.
- Optional custom sticky palette on Stations, with live illustrative preview. Unchecked colors inherit the approved theme.
- Top chart shortcode and Gutenberg options: `period="last-week"` / `period="last-month"` (completed UTC calendar periods); `group="artist"` or `group="combined"` with `station="all"` (exact normalized artist/title across enabled stations; track IDs remain distinct in default mode), `chart_style="compact"` or `chart_style="bars"`, `show_movement="no"` to disable rank changes. Movement compares the previous equivalent period's top 50; a dash means not ranked there, and all-time has no comparison.
- Settings backup and restore under Stations: JSON contains station URLs, display/custom CSS, playback and voting settings but no votes, IP hashes, cookies or logs. Import replaces settings (not votes); changes to station identity can alter chart visibility. Export before import.
- REST cache-control guard covers plugin routes, including errors, and calls the documented LiteSpeed Cache no-cache action. Do not force-cache these routes. On WP Rocket, LiteSpeed Cache, W3 Total Cache or host/CDN caches, exclude `/wp-json/azns/v1/*` (including query-string REST equivalents), preserve no-store and never cache visitor voting responses. If script delay/combine causes issues, exclude `azns` and `azns-sticky` assets and their inline configuration; cached HTML itself contains no voter token. Actual commercial plugin/hosting combinations require separate staging tests.
- Legacy Playing Next aliases are hidden from the catalog but kept functional until existing WordPress content can be verified.
