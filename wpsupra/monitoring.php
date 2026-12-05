<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Matomo and Pulsetic as managed by the WP Supra app: the app finds or creates the instance,
 * sends its id here and deletes it itself. The plugin keeps no token; it prints the tracking
 * code / meta tag and reads the figures of its dashboard widgets from the app.
 * Cloudflare likewise: the app keeps the website's own API token and only sends the zone id and
 * name, so the plugin knows whether to show the Cloudflare widgets.
 */
class SUPPORT_WP_MONITORING {

    const PROVIDERS = ['pulsetic', 'matomo', 'cloudflare'];

    public static function status() {
        return [
            'pulsetic' => self::provider_status('pulsetic', [
                'id' => get_option('support_wp_pulsetic_id'),
                'url' => get_option('support_wp_pulsetic_url'),
            ]),
            'matomo' => self::provider_status('matomo', [
                'id' => get_option('support_wp_matomo_id'),
                'url' => get_option('support_wp_matomo_url'),
                'host' => get_option('support_wp_matomo_host'),
            ]),
            'cloudflare' => self::provider_status('cloudflare', [
                'id' => get_option('support_wp_cloudflare_id'),
            ]),
        ];
    }

    public static function connect($provider, $params = []) {
        self::assert_provider($provider);

        if ($provider === 'cloudflare') {
            return self::connect_cloudflare($params);
        }

        // The app found or created the instance and only sends its id
        $id = isset($params['id']) ? (string) $params['id'] : '';
        if (!preg_match('/^\d+$/', $id)) {
            throw new InvalidArgumentException('id is required');
        }
        $url = isset($params['url']) && $params['url'] !== '' ? esc_url_raw((string) $params['url']) : SUPPORT_WP_AUTH::site_home();

        if ($provider === 'pulsetic') {
            return self::connect_pulsetic($id, $url);
        }

        $host = isset($params['host']) ? esc_url_raw((string) $params['host']) : '';
        if ($host === '') {
            throw new InvalidArgumentException('host is required');
        }

        return self::connect_matomo($id, $host, $url);
    }

    public static function disconnect($provider, $delete_instance = false) {
        self::assert_provider($provider);

        if ($provider === 'pulsetic') {
            return self::disconnect_pulsetic((bool) $delete_instance);
        }

        if ($provider === 'cloudflare') {
            return self::disconnect_cloudflare();
        }

        return self::disconnect_matomo((bool) $delete_instance);
    }

    // Zone id (32 hex characters) and zone name; nothing is created or deleted on Cloudflare
    private static function connect_cloudflare($params) {
        $id = isset($params['id']) ? strtolower((string) $params['id']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            throw new InvalidArgumentException('id is required');
        }
        $name = isset($params['name']) ? sanitize_text_field((string) $params['name']) : '';

        update_option('support_wp_cloudflare_id', $id);
        update_option('support_wp_cloudflare_name', $name);

        return self::connected_response('cloudflare', $id, null, null, 'Cloudflare zone connected');
    }

    private static function disconnect_cloudflare() {
        update_option('support_wp_cloudflare_id', '');
        update_option('support_wp_cloudflare_name', '');

        $response = self::disconnected_response('cloudflare', '', false);
        $response['message'] = 'Cloudflare disconnected. The zone on Cloudflare is not changed.';
        return $response;
    }

    private static function provider_status($provider, $data) {
        $id = isset($data['id']) ? (string) $data['id'] : '';
        $url = isset($data['url']) ? (string) $data['url'] : '';
        $host = isset($data['host']) ? (string) $data['host'] : '';
        $connected = $id !== '' && ($provider !== 'matomo' || $host !== '');

        return [
            'provider' => $provider,
            'status' => $connected ? 'connected' : 'disconnected',
            'externalId' => $connected ? $id : null,
            'url' => $url !== '' ? $url : null,
            'host' => $host !== '' ? $host : null,
            'token_present' => false,
            'canDeleteInstance' => true,
            'message' => $connected ? self::provider_label($provider).' connected' : 'No connection yet.',
            'error' => null,
        ];
    }

    private static function connect_pulsetic($id, $url) {
        update_option('support_wp_pulsetic_id', $id);
        update_option('support_wp_pulsetic_url', $url);

        return self::connected_response('pulsetic', $id, $url, null, 'Pulsetic monitor connected');
    }

    private static function connect_matomo($id, $host, $url) {
        $host = untrailingslashit($host);
        update_option('support_wp_matomo_id', $id);
        update_option('support_wp_matomo_host', $host);
        update_option('support_wp_matomo_url', $url);

        return self::connected_response('matomo', $id, $url, $host, 'Matomo site connected');
    }

    // The app deletes the instance itself before (it has the token); the plugin only forgets the id
    private static function disconnect_pulsetic($delete_instance) {
        $url = get_option('support_wp_pulsetic_url');

        update_option('support_wp_pulsetic_id', '');
        update_option('support_wp_pulsetic_url', '');

        return self::disconnected_response('pulsetic', $url, $delete_instance);
    }

    private static function disconnect_matomo($delete_instance) {
        $url = get_option('support_wp_matomo_url');

        update_option('support_wp_matomo_host', '');
        update_option('support_wp_matomo_url', '');
        update_option('support_wp_matomo_id', '');

        return self::disconnected_response('matomo', $url, $delete_instance);
    }

    private static function connected_response($provider, $id, $url, $host, $message) {
        return [
            'provider' => $provider,
            'status' => 'connected',
            'externalId' => (string) $id,
            'url' => $url,
            'host' => $host,
            'token_present' => false,
            'canDeleteInstance' => true,
            'message' => $message,
            'error' => null,
        ];
    }

    private static function disconnected_response($provider, $url, $deleted) {
        return [
            'provider' => $provider,
            'status' => 'disconnected',
            'externalId' => null,
            'url' => $url !== '' ? $url : null,
            'host' => null,
            'token_present' => false,
            'canDeleteInstance' => true,
            'message' => $deleted
                ? self::provider_label($provider).' disconnected and instance deleted.'
                : self::provider_label($provider).' disconnected. Provider instance kept.',
            'error' => null,
        ];
    }

    /**
     * Figures for the Matomo / Pulsetic / Cloudflare dashboard widgets, read from the app (the
     * plugin has no token). The app always answers for the instance stored for this website; only
     * the month / year offsets of the widgets are sent. Cached for 15 minutes per instance and offset.
     *
     * @return array|WP_Error Matomo: summary, visitsByDay, visitsByMonth, pages, referrers;
     *                        Pulsetic: snapshots, events;
     *                        Cloudflare: month, summary, requestsByDay, countries
     */
    public static function get_app_stats($provider, $month_offset = 0, $year_offset = 0) {
        $month_offset = max(0, (int) $month_offset);
        $year_offset = max(0, (int) $year_offset);
        // The id is part of the key: after connecting another instance the old figures are not used
        $cache_key = 'support_wp_stats_'.$provider.'_'.get_option('support_wp_'.$provider.'_id').'_'.$month_offset.'_'.$year_offset;
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';
        if (empty($app_url) || empty($website_id)) {
            return new WP_Error('not_connected', __('The website is not connected to WP Supra.', 'support-wp'));
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['monitoring:read']);
        } catch (Exception $e) {
            return new WP_Error('not_connected', __('The website is not connected to WP Supra.', 'support-wp'));
        }

        $endpoint = $app_url.'/api/wp/sites/'.rawurlencode($website_id).'/monitoring/'.rawurlencode($provider).'?'.http_build_query([
            'monthOffset' => $month_offset,
            'yearOffset' => $year_offset,
        ]);
        $response = wp_remote_get($endpoint, [
            'timeout' => 20,
            'headers' => [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
            ],
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ((int) wp_remote_retrieve_response_code($response) !== 200 || !is_array($data) || !isset($data['stats']) || !is_array($data['stats'])) {
            $message = is_array($data) && isset($data['error']) ? (string) $data['error'] : 'Request failed with status '.wp_remote_retrieve_response_code($response);
            return new WP_Error('app_stats_failed', $message);
        }

        set_transient($cache_key, $data['stats'], 15 * MINUTE_IN_SECONDS);

        return $data['stats'];
    }

    private static function provider_label($provider) {
        $labels = [
            'pulsetic' => 'Pulsetic',
            'matomo' => 'Matomo',
            'cloudflare' => 'Cloudflare',
        ];

        return isset($labels[$provider]) ? $labels[$provider] : $provider;
    }

    private static function assert_provider($provider) {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException('Unsupported monitoring provider');
        }
    }
}
