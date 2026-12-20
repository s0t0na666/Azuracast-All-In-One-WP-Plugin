<?php
if (!defined('ABSPATH')) { exit; }

final class AZNS_API {
    private const MAX_RESPONSE_BYTES = 4194304;
    private const FAILURE_TTL = 15;
    private $stations;

    public function __construct($stations) { $this->stations = $stations; }

    private static function valid_podcast_id($value) {
        // AzuraCast uses opaque IDs (normally UUIDs); never allow path syntax.
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value);
    }

    private function failure($cache_key, $kind, $error) {
        // Cache only the fixed station endpoints; arbitrary public episode IDs
        // must not create an unbounded number of negative-cache options.
        if ($kind !== 'podcast_episodes') {
            set_transient($cache_key, new WP_Error('azns_upstream', 'AzuraCast API temporarily unavailable.'), self::FAILURE_TTL);
        }
        return $error;
    }

    public function fetch($station, $kind = 'nowplaying', $podcast_id = '') {
        $allowed = ['nowplaying', 'podcasts', 'schedule', 'podcast_episodes'];
        if (!in_array($kind, $allowed, true)) { return new WP_Error('azns_kind', 'Invalid resource'); }

        // The supplied 0.24.0 OpenAPI StationIdRequired schema accepts integer OR string values.
        // Use the station shortcode consistently; it is also the documented Now Playing identifier.
        $station_id = rawurlencode($station['shortcode']);
        if ($kind === 'nowplaying') {
            $path = '/api/nowplaying/' . rawurlencode($station['shortcode']);
        } elseif ($kind === 'podcasts') {
            // Public podcast listing, rather than the authenticated station-management endpoint.
            $path = '/api/station/' . $station_id . '/public/podcasts';
        } elseif ($kind === 'podcast_episodes') {
            if (!is_scalar($podcast_id)) return new WP_Error('azns_podcast_id', 'Podcast ID is required.');
            $podcast_id = trim((string) $podcast_id);
            if (!self::valid_podcast_id($podcast_id)) return new WP_Error('azns_podcast_id', 'Invalid podcast ID.');
            $path = '/api/station/' . $station_id . '/public/podcast/' . rawurlencode($podcast_id) . '/episodes';
        } else {
            $path = '/api/station/' . $station_id . '/schedule';
        }

        $cache_key = 'azns_' . md5($station['url'] . $path);
        $cached = get_transient($cache_key);
        if ($cached !== false) { return $cached; }

        $headers = ['Accept' => 'application/json'];
        $response = wp_remote_get($station['url'] . $path, [
            'timeout' => 12,
            // Do not follow public proxy requests to unrelated or private redirect targets.
            'redirection' => 0,
            'sslverify' => true,
            // WordPress validates the destination and rejects unsafe private IPs.
            // Trusted private deployments may explicitly allow the host through
            // WordPress HTTP API filters; do not disable validation globally.
            'reject_unsafe_urls' => true,
            'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
            'headers' => $headers,
        ]);

        if (is_wp_error($response)) {
            AZNS_Logger::log('error', 'API request failed', ['station' => $station['shortcode'], 'resource' => $kind, 'error' => $response->get_error_message()]);
            return $this->failure($cache_key, $kind, $response);
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = strlen($body) <= self::MAX_RESPONSE_BYTES ? json_decode($body, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            AZNS_Logger::log('warning', 'Invalid API response', ['station' => $station['shortcode'], 'resource' => $kind, 'http' => $status]);
            return $this->failure($cache_key, $kind, new WP_Error('azns_api', 'AzuraCast API returned an invalid response.'));
        }

        $ttl = ($kind === 'nowplaying') ? 5 : 300;
        set_transient($cache_key, $data, $ttl);
        return $data;
    }

    /** Do not let a page-cache/CDN store visitor-specific voting state or stale live metadata. */
    public static function rest_cache_headers($response, $server, $request) {
        if (str_starts_with($request->get_route(), '/azns/v1/')) {
            // LiteSpeed can use its own cache-control header instead of HTTP Cache-Control.
            // Its documented action is a no-op when LiteSpeed Cache is not installed.
            do_action('litespeed_control_set_nocache', 'AzuraCast Suite live REST response');
            $response->header('Cache-Control', 'private, no-store, no-cache, max-age=0, must-revalidate');
            $response->header('Expires', 'Wed, 11 Jan 1984 05:00:00 GMT');
            if (str_starts_with($request->get_route(), '/azns/v1/likes/')) $response->header('Vary', 'Cookie', false);
        }
        return $response;
    }

    public function routes() {
        register_rest_route('azns/v1', '/station/(?P<shortcode>[a-z0-9_-]+)/(?P<resource>nowplaying|podcasts|schedule|podcast-episodes)', [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => function ($request) {
                $station = $this->stations->get($request['shortcode']);
                if (!$station) { return new WP_Error('azns_station', 'Station not configured', ['status' => 404]); }
                $podcast_id = $request->get_param('podcast_id');
                if ($request['resource'] === 'podcast-episodes' && !self::valid_podcast_id($podcast_id)) {
                    return new WP_Error('azns_podcast_id', 'Invalid podcast ID.', ['status' => 400]);
                }
                $kind = ($request['resource'] === 'podcast-episodes') ? 'podcast_episodes' : $request['resource'];
                $data = $this->fetch($station, $kind, $podcast_id);
                return is_wp_error($data)
                    ? new WP_REST_Response(['error' => 'AzuraCast API temporarily unavailable.'], 502)
                    : rest_ensure_response($data);
            },
            'args' => [
                'podcast_id' => ['required' => false, 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);
    }
}
