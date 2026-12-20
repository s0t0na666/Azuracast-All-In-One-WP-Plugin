=== AzuraCast Suite ===
Contributors: s0t0na666
Tags: azuracast, radio, player, streaming, shortcode
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.9.0
License: GPL-2.0-or-later

Embeds AzuraCast public pages and provides WordPress components for now playing, Playing Next, playback history, podcasts and schedule.

== Description ==

AzuraCast Suite connects a WordPress site to one or more AzuraCast stations.

Public AzuraCast pages are embedded for the player, playback history, podcasts and schedule. WordPress-rendered components provide now playing and Playing Next information using public AzuraCast API endpoints and the live WebSocket feed.

Stations are configured in the plugin settings and stored in the `azns_settings` WordPress option. The plugin does not require a station to be hardcoded into the source.

== 1.9.0 ==

Native player remembers station and volume, supports Media Session where available, reconnects with bounded retries, and allows only one native stream per page. Customize the sticky palette with a preview. Charts support previous completed calendar periods, rank movement, artist and combined rankings, compact and bar styles. Settings JSON export/import excludes voting history. Live REST responses are not cacheable; exclude plugin routes from host/CDN caches. Real mobile OS and cache plugin configurations still require environment-specific verification.

== 1.8.0 ==

Admin CSV exports and Vote Analytics, bounded hourly cleanup of expired IP voting windows (historical likes retained), Top Tracks Gutenberg block and opt-in sticky player. Enable seamless native sticky playback in Stations or [azura_player sticky="yes"]. The public-style inline player shares one audio element with the rotating-record mini player. Use player="iframe" to retain the official embed or sticky="no" to disable the dock. Sticky playback does not persist across full page navigation. CSV is limited to 5,000 filtered rows and excludes voter/IP identifiers. Experimental native Elementor, Beaver Builder and Divi 5 controls are available in this version; real-builder testing is pending.

== Track Likes & Charts ==
Enable voting under AzuraCast > Track Likes & Charts and select stations. The existing [azura_player] automatically adds controls in the same WordPress wrapper, as a compact overlay that preserves the full iframe width. Use show_likes="no" to hide them for an individual embed. Set one heart color in Player appearance, applied to the outline and filled heart on all enabled stations. The button background stays transparent including on hover.

[azura_top_tracks station="all" limit="10" period="7d" show_filters="yes"]

Periods: 24h, 7d, 30d, 90d, 365d, last-week, last-month, all. Limit: 1–50. Select a configured station instead of all; station-specific chart entries remain separate. Options: show_art, show_votes, show_filters (yes/no), theme (light/dark).

Votes are stored in per-site WordPress tables. One vote per IP address, station and song.id in a rolling 24-hour window for all visitors; unlike/re-like preserves the original timestamp. Historical votes remain in charts. A pseudonymous cookie and salted IP fingerprint are used, not the raw IP address. The Vote Log admin screen provides sortable history and track rankings. Server verified mode requires WordPress to reach the configured AzuraCast API. If it cannot, administrators can opt into Browser compatibility mode, which uses unverified browser metadata; duplicate-vote protection remains, but authenticity cannot be guaranteed. Only the heart is shown on the player; counts remain available in charts.

In Vote Log, administrators can reset one track, one station shortcode, or all votes. The reset confirmation requires typing RESET and removes historical votes and matching IP windows without changing station settings. The player wrapper uses compact vertical spacing; the official iframe dimensions remain unchanged.

== Installation ==

1. Upload the `azuracast-native-suite` plugin folder to `/wp-content/plugins/`, or upload the plugin ZIP through the WordPress Plugins screen.
2. Activate **AzuraCast Suite**.
3. Open the **AzuraCast** menu in the WordPress administration area.
4. Add each station using its station shortcode and AzuraCast server URL, then save.
5. Select the default station and add the required shortcode to a page or post.

== Shortcodes ==

Replace `your_station_shortcode` with a shortcode configured in the plugin settings.

* `[azura_player station="your_station_shortcode"]`
* `[azura_nowplaying station="your_station_shortcode"]`
* `[azura_next_track station="your_station_shortcode"]`
* `[azura_history station="your_station_shortcode"]`
* `[azura_podcasts station="your_station_shortcode"]`
* `[azura_schedule station="your_station_shortcode"]`
* `[azura_upcoming_show station="your_station_shortcode"]`
* `[azura_listeners station="your_station_shortcode"]`
* `[azura_broadcast_mode station="your_station_shortcode"]`

Legacy Playing Next aliases are also supported:

* `[azuracast_playing_next]`
* `[azura_playing_next]`

== Configuration ==

Configure each station with its shortcode, display name, AzuraCast server URL, public-page theme (dark or light), artwork preference and optional custom CSS.

The plugin uses public AzuraCast endpoints and does not require an API key in the browser. The station URL may include a reverse-proxy subdirectory. The `[azura_history]` shortcode embeds AzuraCast's official History page; the Gutenberg History block instead renders a native list and lets you limit how many returned history entries are displayed. The `[azura_upcoming_show]` shortcode and its Gutenberg block show the next entry supplied by AzuraCast's public Schedule endpoint without calculating schedule times in WordPress.

== Logs ==

Logs are stored in `wp-content/uploads/azuracast-logs`. Apache/LiteSpeed and IIS protection files are generated automatically. Nginx does not read `.htaccess`; add a deny rule for the actual uploads URL path. For the default uploads path:

```nginx
location ^~ /wp-content/uploads/azuracast-logs/ {
    deny all;
}
```

== Changelog ==

= 1.7.0 =
* Opt-in track likes inside the official player, with one configurable heart color, transparent background and adjustable position.
* One vote per track, station and IP per rolling 24 hours; historical charts and anonymous or logged-in voting.
* Top Tracks shortcode with station, period and count controls.
* Sortable administrator vote log and confirmed transactional reset for one track, one station or all stations.
* Shared admin navigation, responsive settings panels, browser compatibility mode for restricted hosting and PHP 8.1–8.6 regression coverage.

= 1.6.1 =
* Display Upcoming Show by default for future entries and allow a custom label per station.

= 1.6.0 =
* Load Upcoming Show and Now Playing directly from AzuraCast with WordPress REST fallback.
* Customize AutoDJ and Live DJ labels per station.

= 1.5.0 =
* Redesigned the Stations, Shortcodes, and Logs & Diagnostics screens.
* Added station-specific shortcode examples and copy buttons.

= 1.4.1 =
* Removed the manual connection test and its diagnostic status indicators.
* Improved live feed recovery, Playing Next status and Upcoming Show refresh.
* Improved station settings accessibility and added bounded diagnostic log rotation.

= 1.4.0 =
* Added dynamic Gutenberg blocks for all nine station components, including Upcoming Show; the History block renders a native recent-track list with a configurable limit while the legacy History shortcode retains the official AzuraCast iframe.
* Added an administrator-only station connection test, per-station health history and a sanitized diagnostics export.
* Added listener-count and Live DJ/AutoDJ display components.
* Shared the Now Playing REST snapshot and WebSocket connection across live components for each station, while keeping multiple stations isolated.
* Added an accessible fallback for missing or unavailable album artwork and polite screen-reader announcements for live metadata.
* Added regression checks for WebSocket reconnects, unavailable API responses, shortcode output/accessibility and dynamic Gutenberg server rendering.
* Expanded PHP CLI and JavaScript regression tests for station configuration, API proxy behavior and frontend updates.
* Added the official WordPress Plugin Check workflow for clean release archives.

= 1.3.4 =
* Prevented a delayed Now Playing REST snapshot from overwriting a newer WebSocket update.
* Added automated frontend regression tests and PHP syntax-check CI for the development branch.

= 1.3.3 =
* Hardened settings validation, logging and public API proxy behavior.
* Fixed Now Playing status and browser back/forward-cache reconnection behavior.
* Removed the built-in station default; configured stations remain dynamic.

= 1.3.2 =
* Removed WebSocket connected and metadata-updated status messages.
