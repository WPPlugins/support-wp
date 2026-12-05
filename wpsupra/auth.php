<?php

class SUPPORT_WP_AUTH {

    const OPTION_KEY = 'support_wp_site_connection';
    private const ENCRYPTION_CIPHER = 'aes-256-gcm';

    // Upper bound for exp (seconds from now, plus clock skew), so a leaked
    // token can only be used briefly. Login tokens are one-time (jti) and
    // must be even shorter lived.
    const JWT_MAX_LIFETIME = HOUR_IN_SECONDS;
    const JWT_LOGIN_MAX_LIFETIME = 5 * MINUTE_IN_SECONDS;
    private const JWT_CLOCK_SKEW = 60;

    // "aud" of the tokens this plugin signs for the app (push events). App and
    // plugin share the secret, so such tokens must never authenticate a
    // request to the plugin itself.
    const JWT_AUDIENCE_APP = 'wpsupra-app';

    // "iss" every token sent to the plugin by the WP Supra panel must carry.
    const JWT_ISSUER_PANEL = 'wpsupra-panel';

    // Last answer of the app while the site runs under another URL than when
    // it was connected (see site_moved())
    const MOVED_CHECK_TRANSIENT = 'support_wp_site_url_check';
    const MOVED_CHECK_INTERVAL = 15 * MINUTE_IN_SECONDS;

    public static function site_is_connected() {
        return (bool) self::get_stored();
    }

    // On multisite the connection belongs to the network and is stored on the
    // main site, whatever domain or subsite a request comes in on (the network
    // admin runs in the context of the subsite of its domain)
    private static function on_main_site(callable $callback) {
        $switched = is_multisite() && !is_main_site();
        if ($switched) {
            switch_to_blog(get_main_site_id());
        }

        try {
            return $callback();
        } finally {
            if ($switched) {
                restore_current_blog();
            }
        }
    }

    // Stored connection, false when none (see on_main_site())
    public static function get_stored() {
        return self::on_main_site(function () {
            return get_option(self::OPTION_KEY);
        });
    }

    public static function store($value) {
        return self::on_main_site(function () use ($value) {
            return update_option(self::OPTION_KEY, $value, false);
        });
    }

    public static function forget() {
        self::forget_moved_check();

        return self::on_main_site(function () {
            return delete_option(self::OPTION_KEY);
        });
    }

    // URLs of the main site on multisite (see on_main_site())
    public static function site_url() {
        return get_site_url(is_multisite() ? get_main_site_id() : null);
    }

    public static function site_rest_url() {
        return get_rest_url(is_multisite() ? get_main_site_id() : null);
    }

    // Network-wide on multisite, like the connection
    private static function get_shared_transient($key) {
        return is_multisite() ? get_site_transient($key) : get_transient($key);
    }

    private static function set_shared_transient($key, $value, $expiration) {
        return is_multisite() ? set_site_transient($key, $value, $expiration) : set_transient($key, $value, $expiration);
    }

    private static function forget_moved_check() {
        return is_multisite() ? delete_site_transient(self::MOVED_CHECK_TRANSIENT) : delete_transient(self::MOVED_CHECK_TRANSIENT);
    }

    public static function connect_site(WP_User $user, $app_url = '', $website_id = '') {
        $site_id = wp_generate_uuid4();
        $site_secret = wp_generate_password(64, true, true);
        $encrypted = self::encrypt_site_secret($site_secret);

        self::store([
            'site_id'           => $site_id,
            'secret_ciphertext' => $encrypted['ciphertext'],
            'secret_iv'         => $encrypted['iv'],
            'secret_tag'        => $encrypted['tag'],
            'connected_by'      => $user->ID,
            'connected_at'      => time(),
            'app_url'           => esc_url_raw($app_url),
            'website_id'        => sanitize_text_field($website_id),
            'home_url'          => self::site_home(),
        ]);
        self::forget_moved_check();

        return [
            'site_id'     => $site_id,
            'site_secret' => $site_secret,
        ];
    }

    public static function refresh_site_secret(WP_User $user, $app_url = '', $website_id = '', $replace_app_url = false) {
        $connection = self::get_connection();

        if (empty($connection)) {
            throw new Exception('Site not connected');
        }

        $site_id = !empty($connection['site_id'])
            ? sanitize_text_field($connection['site_id'])
            : wp_generate_uuid4();
        $site_secret = wp_generate_password(64, true, true);
        $encrypted = self::encrypt_site_secret($site_secret);

        self::store([
            'site_id'           => $site_id,
            'secret_ciphertext' => $encrypted['ciphertext'],
            'secret_iv'         => $encrypted['iv'],
            'secret_tag'        => $encrypted['tag'],
            'connected_by'      => !empty($connection['connected_by']) ? (int) $connection['connected_by'] : $user->ID,
            'connected_at'      => !empty($connection['connected_at']) ? (int) $connection['connected_at'] : time(),
            'app_url'           => !empty($connection['app_url']) && !$replace_app_url ? esc_url_raw($connection['app_url']) : esc_url_raw($app_url),
            'website_id'        => !empty($connection['website_id']) ? sanitize_text_field($connection['website_id']) : sanitize_text_field($website_id),
            // Refreshed by the app under the URL it has for the site
            'home_url'          => self::site_home(),
        ]);
        self::forget_moved_check();

        return [
            'site_id'     => $site_id,
            'site_secret' => $site_secret,
        ];
    }

    public static function validate_jwt_from_request(WP_REST_Request $request) {
        $jwt = self::get_jwt_from_request($request);

        if (empty($jwt)) {
            throw new Exception('Missing auth token');
        }

        $connection = self::get_stored();

        if (!$connection) {
            throw new Exception('Site not connected');
        }

        $payload = SUPPORT_WP_JWT::decode($jwt, self::get_site_secret());

        if ((int) $payload['exp'] > time() + self::JWT_MAX_LIFETIME + self::JWT_CLOCK_SKEW) {
            throw new Exception('JWT lifetime too long');
        }

        if (in_array(self::JWT_AUDIENCE_APP, (array) ($payload['aud'] ?? []), true)) {
            throw new Exception('Invalid audience');
        }

        if (($payload['iss'] ?? '') !== self::JWT_ISSUER_PANEL) {
            throw new Exception('Invalid issuer');
        }

        return $payload;
    }

    // /connect and /connect/refresh return the site secret in plain text
    public static function connection_transport_is_secure() {
        return is_ssl();
    }

    // One-time use for tokens that grant a session (login:user): requires a
    // short exp and a jti, which is remembered until the token expires.
    public static function consume_jwt_once(array $payload) {
        if ((int) $payload['exp'] > time() + self::JWT_LOGIN_MAX_LIFETIME + self::JWT_CLOCK_SKEW) {
            throw new Exception('JWT lifetime too long');
        }

        $jti = isset($payload['jti']) && is_string($payload['jti']) ? $payload['jti'] : '';
        if ($jti === '') {
            throw new Exception('JWT jti missing');
        }

        $key = 'support_wp_jwt_jti_' . md5($jti);
        if (self::get_shared_transient($key)) {
            throw new Exception('JWT already used');
        }

        self::set_shared_transient($key, 1, max(1, (int) $payload['exp'] - time()) + self::JWT_CLOCK_SKEW);
    }

    // The user who made the connection. Only they may refresh it by password;
    // falls back to any administrator if that user is gone or no longer one.
    public static function may_refresh_connection(WP_User $user) {
        $connection = self::get_connection();
        $connected_by = !empty($connection['connected_by']) ? get_user_by('id', (int) $connection['connected_by']) : false;

        if (!$connected_by || !user_can($connected_by, 'administrator')) {
            return true;
        }

        return (int) $connected_by->ID === (int) $user->ID;
    }

    // false when the stored secret can no longer be decrypted, e.g. after
    // WPSUPRA_JWT_ENCRYPTION_KEY was rotated: the connection is then dead
    public static function site_secret_is_readable() {
        try {
            self::get_site_secret();
            return true;
        } catch (Exception $e) {
            return false;
        }
    }

    // The connection was made by this app for this website
    public static function connection_belongs_to($app_url, $website_id) {
        $connection = self::get_connection();

        return !empty($connection['app_url']) && !empty($connection['website_id'])
            && $app_url !== '' && $website_id !== ''
            && untrailingslashit($app_url) === untrailingslashit($connection['app_url'])
            && $website_id === (string) $connection['website_id'];
    }

    // Home URL as stored, without the filters of home_url() (language plugins
    // may add a language path there). On multisite the one of the main site:
    // the network is one website in WP Supra.
    public static function site_home() {
        return untrailingslashit((string) self::on_main_site(function () {
            return get_option('home');
        }));
    }

    // Host without "www." and path; protocol and case do not count (same as
    // comparableSiteUrl of the app)
    public static function comparable_url($url) {
        $parts = wp_parse_url((string) $url);
        if (empty($parts['host'])) {
            return '';
        }

        $host = preg_replace('/^www\./', '', strtolower($parts['host']));
        $path = isset($parts['path']) ? strtolower(untrailingslashit($parts['path'])) : '';

        return $host . $path;
    }

    // Home URL when the site was connected. Connections from before version 131
    // take the current one once.
    public static function connected_home_url() {
        $connection = self::get_connection();
        if (empty($connection)) {
            return '';
        }

        if (empty($connection['home_url'])) {
            $connection['home_url'] = self::site_home();
            self::store($connection);
        }

        return $connection['home_url'];
    }

    // The site runs under another URL than when it was connected: it was moved
    // (migration, new domain) or copied with its connection (e.g. staging).
    // Nothing is sent to the app then until it has the site under this URL.
    public static function site_moved() {
        $connected = self::connected_home_url();

        return $connected !== '' && self::comparable_url($connected) !== self::comparable_url(self::site_home());
    }

    // Asks the app whether it now has the site under the current URL (a WP Supra
    // admin took it over). If so, the current URL becomes the connected one;
    // until then the app shows the URL on the website. At most every 15 minutes
    // unless forced. Returns true when the site is no longer moved.
    public static function check_moved_site($force = false) {
        if (!self::site_moved()) {
            return true;
        }

        $last = self::get_shared_transient(self::MOVED_CHECK_TRANSIENT);
        if (!$force && is_array($last) && ($last['home'] ?? '') === self::site_home()) {
            return false;
        }

        $connection = self::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';
        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        try {
            $token = self::app_jwt(['site:url'], [], true);
        } catch (Exception $e) {
            return false;
        }

        $response = wp_remote_post($app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/site-url', [
            'timeout' => 5,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ]);

        $data = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        $matches = is_array($data) && !empty($data['matches']);

        self::set_shared_transient(self::MOVED_CHECK_TRANSIENT, [
            'home'       => self::site_home(),
            'checked_at' => time(),
            'reached'    => is_array($data) && !empty($data['success']),
            'app_url'    => is_array($data) && isset($data['url']) ? esc_url_raw($data['url']) : '',
        ], self::MOVED_CHECK_INTERVAL);

        if (!$matches) {
            return false;
        }

        $connection['home_url'] = self::site_home();
        self::store($connection);
        self::forget_moved_check();

        return true;
    }

    // Last answer of check_moved_site() for the Connect tab, or null
    public static function moved_check_state() {
        $state = self::get_shared_transient(self::MOVED_CHECK_TRANSIENT);

        return is_array($state) ? $state : null;
    }

    // Token for a request to the app, signed with the site secret. "home" tells
    // the app under which URL the site runs: it takes nothing from a moved or
    // copied site. Throws when not connected or when the site moved (unless
    // $allow_moved, for the check itself).
    public static function app_jwt(array $scope, array $claims = [], $allow_moved = false) {
        if (!$allow_moved && self::site_moved() && !self::check_moved_site()) {
            throw new Exception('Site runs under another URL than when it was connected');
        }

        return SUPPORT_WP_JWT::encode(array_merge([
            'iss'   => '',
            'aud'   => self::JWT_AUDIENCE_APP,
            'iat'   => time(),
            'exp'   => time() + 300,
            'scope' => $scope,
            'home'  => self::site_home(),
        ], $claims), self::get_site_secret());
    }

    public static function get_connection() {
        $connection = self::get_stored();
        return is_array($connection) ? $connection : [];
    }

    public static function get_site_secret() {
        $connection = self::get_stored();

        if (!$connection || !is_array($connection)) {
            throw new Exception('Site secret missing or invalid');
        }

        return self::decrypt_site_secret($connection);
    }

    private static function get_jwt_from_request(WP_REST_Request $request) {
        $supra_token = $request->get_header('X-Supra-Token');
        if (is_string($supra_token) && $supra_token !== '') {
            return sanitize_text_field(wp_unslash($supra_token));
        }

        $auth = (string) $request->get_header('Authorization');
        if (str_starts_with($auth, 'Bearer ')) {
            return sanitize_text_field(wp_unslash(substr($auth, 7)));
        }

        // Fallback for form posts (sso transport=form) – request body only,
        // never the query string, so tokens do not end up in access logs.
        $body = array_merge((array) $request->get_json_params(), (array) $request->get_body_params());
        $token = $body['token'] ?? '';

        return is_string($token) ? sanitize_text_field(wp_unslash($token)) : '';
    }

    public static function encryption_key_is_configured() {
        return defined('WPSUPRA_JWT_ENCRYPTION_KEY') && trim((string) WPSUPRA_JWT_ENCRYPTION_KEY) !== '';
    }

    // Writes a new key to wp-config.php when none is configured yet and defines
    // it for the current request, so a connect works right away. Never touches
    // an existing key – rotating it would make the stored secret unreadable.
    public static function ensure_encryption_key() {
        if (self::encryption_key_is_configured()) {
            return true;
        }

        global $supportWpHelper;

        if (!isset($supportWpHelper) || !method_exists($supportWpHelper, 'put_into_wp_config')) {
            return false;
        }

        $key = wp_generate_password(64, true, true);

        if ($supportWpHelper->put_into_wp_config('WPSUPRA_JWT_ENCRYPTION_KEY', $key) !== 'success') {
            return false;
        }

        if (!defined('WPSUPRA_JWT_ENCRYPTION_KEY')) {
            define('WPSUPRA_JWT_ENCRYPTION_KEY', $key);
        }

        return self::encryption_key_is_configured();
    }

    private static function get_encryption_key() {
        if (!self::encryption_key_is_configured()) {
            throw new Exception('JWT encryption key missing');
        }

        return hash('sha256', WPSUPRA_JWT_ENCRYPTION_KEY, true);
    }

    // Other secrets of the plugin (e.g. an own Matomo token), encrypted like
    // the site secret. Throw when the key is missing or the value is unreadable.
    public static function encrypt_value($value) {
        return self::encrypt_site_secret($value);
    }

    public static function decrypt_value($encrypted) {
        return self::decrypt_site_secret([
            'secret_ciphertext' => $encrypted['ciphertext'] ?? null,
            'secret_iv'         => $encrypted['iv'] ?? null,
            'secret_tag'        => $encrypted['tag'] ?? null,
        ]);
    }

    private static function encrypt_site_secret($secret) {
        $iv_length = openssl_cipher_iv_length(self::ENCRYPTION_CIPHER);
        if ($iv_length === false) {
            throw new Exception('Secret encryption unavailable');
        }

        $iv = random_bytes($iv_length);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $secret,
            self::ENCRYPTION_CIPHER,
            self::get_encryption_key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($ciphertext === false || $tag === '') {
            throw new Exception('Failed to encrypt site secret');
        }

        return [
            'ciphertext' => base64_encode($ciphertext),
            'iv'         => base64_encode($iv),
            'tag'        => base64_encode($tag),
        ];
    }

    private static function decrypt_site_secret($connection) {
        $ciphertext = isset($connection['secret_ciphertext']) ? base64_decode($connection['secret_ciphertext'], true) : false;
        $iv = isset($connection['secret_iv']) ? base64_decode($connection['secret_iv'], true) : false;
        $tag = isset($connection['secret_tag']) ? base64_decode($connection['secret_tag'], true) : false;

        if ($ciphertext === false || $iv === false || $tag === false) {
            throw new Exception('Site secret missing or invalid');
        }

        $secret = openssl_decrypt(
            $ciphertext,
            self::ENCRYPTION_CIPHER,
            self::get_encryption_key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if (!is_string($secret) || $secret === '') {
            throw new Exception('Site secret missing or invalid');
        }

        return $secret;
    }
}
