<?php
if (!defined('ABSPATH')) { exit; }
final class AZNS_Stations {
    const OPT = 'azns_settings';
    const DISPLAY_LABELS = ['autodj_label' => 'AutoDJ', 'live_label' => 'Live DJ', 'upcoming_label' => 'Upcoming Show'];
    const PALETTE = ['accent'=>'#62f9a1','accent-end'=>'#54d5df','background'=>'#091510','foreground'=>'#f1f7f3','muted'=>'#a0aaa7'];
    /** An omitted color inherits the existing theme palette. */
    public static function palette($value) {
        $result = [];
        foreach (self::PALETTE as $key => $fallback) {
            $color = is_array($value) ? ($value[$key] ?? '') : '';
            if (is_string($color) && preg_match('/^#[a-fA-F0-9]{6}$/D', $color)) $result[$key] = strtolower($color);
        }
        return $result;
    }

    public static function url($value) {
        if (!is_scalar($value)) return '';
        $value = trim((string) $value);
        if ($value === '' || strlen($value) > 2048) return '';
        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $value)) $value = 'https://' . $value;
        $parts = wp_parse_url($value);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
            || preg_match('/^\d+$/', (string) ($parts['host'] ?? ''))
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || isset($parts['fragment']) || preg_match('/\s/', (string) $parts['host'])) return '';
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) return '';
        $url = esc_url_raw($value, ['http', 'https']);
        if ($url === '') return '';
        $validated = wp_parse_url($url);
        if (!is_array($validated) || empty($validated['host'])) return '';
        return untrailingslashit($url);
    }
    public static function display_labels($row) {
        $labels = [];
        foreach (array_keys(self::DISPLAY_LABELS) as $field) {
            $value = $row[$field] ?? '';
            $value = is_string($value) ? trim(sanitize_text_field($value)) : '';
            if ($value !== '') $labels[$field] = $value;
        }
        return $labels;
    }

    public function all($use_shortcode_as_name = true) {
        $settings = get_option(self::OPT, []);
        if (!is_array($settings) || !isset($settings['stations']) || !is_array($settings['stations'])) return [];
        $stations = [];
        foreach ($settings['stations'] as $row) {
            if (!is_array($row)) continue;
            $raw_shortcode = $row['shortcode'] ?? '';
            if (!is_scalar($raw_shortcode)) continue;
            $shortcode = sanitize_title((string) $raw_shortcode);
            $server = self::url($row['url'] ?? '');
            if (!$shortcode || !$server || isset($stations[$shortcode])) continue;
            $raw_name = $row['name'] ?? '';
            $name = is_scalar($raw_name) ? sanitize_text_field((string) $raw_name) : '';
            $raw_theme = $row['theme'] ?? 'dark';
            $theme = is_string($raw_theme) && in_array($raw_theme, ['dark', 'light'], true) ? $raw_theme : 'dark';
            $raw_css = $row['css'] ?? '';
            $css = is_scalar($raw_css) ? sanitize_textarea_field((string) $raw_css) : '';
            $stations[$shortcode] = [
                'name' => ($name === '' && $use_shortcode_as_name) ? $shortcode : $name,
                'url' => $server, 'shortcode' => $shortcode, 'theme' => $theme,
                'css' => $css, 'art' => !empty($row['art']),
            ] + self::display_labels($row);
        }
        return $stations;
    }
    public function get($identifier = '') {
        $all = $this->all();
        if (!$all) return null;
        $identifier = is_scalar($identifier) ? sanitize_title((string) $identifier) : '';
        if ($identifier !== '' && isset($all[$identifier])) return $all[$identifier];
        if ($identifier !== '') return null;
        $settings = get_option(self::OPT, []);
        $raw_default = is_array($settings) ? ($settings['default'] ?? '') : '';
        $default = is_scalar($raw_default) ? sanitize_title((string) $raw_default) : '';
        if (isset($all[$default])) return $all[$default];
        return reset($all) ?: null;
    }
}
