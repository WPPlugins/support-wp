<?php

class SUPPORT_WP_REST {

    /**
     * Sections of the site inventory. Each one is available on its own
     * endpoint (/site/<route>, scope <scope>) and as a field of
     * /site/inventory (scope inventory:read) with identical content.
     */
    const SITE_SECTIONS = [
        'core' => ['route' => 'core', 'scope' => 'core:read', 'callback' => 'get_site_core'],
        'php' => ['route' => 'php', 'scope' => 'php:read', 'callback' => 'get_site_php'],
        'plugins' => ['route' => 'plugins', 'scope' => 'plugins:read', 'callback' => 'get_site_plugins'],
        'themes' => ['route' => 'themes', 'scope' => 'themes:read', 'callback' => 'get_site_themes'],
        'users' => ['route' => 'users', 'scope' => 'users:read', 'callback' => 'get_site_users'],
        'woocommerce_templates' => ['route' => 'woocommerce-templates', 'scope' => 'woocommerce_templates:read', 'callback' => 'get_site_woocommerce_templates'],
        'cron' => ['route' => 'cron', 'scope' => 'cron:read', 'callback' => 'get_site_cron'],
        'notes' => ['route' => 'notes', 'scope' => 'notes:read', 'callback' => 'get_site_notes'],
        'monitoring' => ['route' => 'monitoring', 'scope' => 'monitoring:read', 'callback' => 'get_site_monitoring'],
        'defender' => ['route' => 'defender', 'scope' => 'defender:read', 'callback' => 'get_site_defender'],
        'hints' => ['route' => 'hints', 'scope' => 'hints:read', 'callback' => 'get_site_hints'],
        'hosting' => ['route' => 'hosting', 'scope' => 'hosting:read', 'callback' => 'get_site_hosting'],
        'mail' => ['route' => 'mail', 'scope' => 'mail:read', 'callback' => 'get_site_mail'],
        'errors' => ['route' => 'errors', 'scope' => 'errors:read', 'callback' => 'get_site_errors'],
        'site_mode' => ['route' => 'mode', 'scope' => 'mode:read', 'callback' => 'get_site_mode'],
        'admin_notices' => ['route' => 'admin-notices', 'scope' => 'admin_notices:read', 'callback' => 'get_site_admin_notices'],
        'options' => ['route' => 'options', 'scope' => 'options:read', 'callback' => 'get_site_options'],
    ];

    // Software inventory items pushed later (push_software_inventory_event)
    const INVENTORY_PUSH_PENDING_OPTION = 'support_wp_inventory_push_pending';
    const INVENTORY_PUSH_HOOK = 'support_wp_inventory_push';
    const INVENTORY_PUSH_DELAY = 30;
    // Inventory sections pushed when they change (queue_inventory_section()), the others only come with the pull
    const PUSHED_SECTIONS = ['users', 'mail', 'hints', 'admin_notices'];

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action(self::INVENTORY_PUSH_HOOK, [self::class, 'push_queued_software_inventory']);
        add_filter('rest_authentication_errors', [$this, 'allow_own_routes_for_guests'], 100);
    }

    /**
     * Plugins like Force Login reject every REST request without a logged-in
     * user. Our routes authenticate themselves (JWT, password, login token),
     * so that block is lifted for this namespace only. Runs after Force Login
     * (priority 99) and keeps errors of other plugins.
     */
    public function allow_own_routes_for_guests($result) {
        if (!is_wp_error($result) || $result->get_error_code() !== 'rest_unauthorized') {
            return $result;
        }

        $route = isset($GLOBALS['wp']->query_vars['rest_route']) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

        if (str_starts_with('/' . ltrim($route, '/'), '/support-wp/v1/')) {
            return null;
        }

        return $result;
    }

    public function register_routes() {
        register_rest_route('support-wp/v1', '/connect', [
            'methods'  => 'POST',
            'callback' => [$this, 'connect_site'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/connect/refresh', [
            'methods'  => 'POST',
            'callback' => [$this, 'refresh_site_connection'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/disconnect', [
            'methods'  => 'POST',
            'callback' => [$this, 'disconnect_site'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/sso/login', [
            'methods'  => 'POST',
            'callback' => [$this, 'sso_login'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/ping', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_ping'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/inventory', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_inventory'],
            'permission_callback' => '__return_true',
        ]);

        foreach (self::SITE_SECTIONS as $section => $config) {
            register_rest_route('support-wp/v1', '/site/' . $config['route'], [
                'methods'  => 'GET',
                'callback' => function (WP_REST_Request $request) use ($section) {
                    return $this->site_section($request, $section);
                },
                'permission_callback' => '__return_true',
            ]);
        }

        register_rest_route('support-wp/v1', '/site/monitoring/(?P<provider>[a-z0-9-]+)/connect', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_monitoring_connect'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/monitoring/(?P<provider>[a-z0-9-]+)/disconnect', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_monitoring_disconnect'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/errors/settings', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_errors_settings'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/mode', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_mode_change'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/errors/clear', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_errors_clear'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/options/settings', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_options_settings'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/options/clear', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_options_clear'],
            'permission_callback' => '__return_true',
        ]);

        // Public: the JS error collector of the website's pages posts here
        register_rest_route('support-wp/v1', '/errors/js', [
            'methods'  => 'POST',
            'callback' => ['SUPPORT_WP_ERRORS', 'rest_js_error'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/wp-cron', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_wp_cron'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/temp-login', [
            'methods'  => 'GET',
            'callback' => [$this, 'temp_login'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/novamira', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_novamira_status'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/plugins/install', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_plugins_install'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/plugins/uninstall', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_plugins_uninstall'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updraftplus', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_updraftplus_status'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updraftplus/configure', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updraftplus_configure'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updraftplus/schedule', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updraftplus_schedule'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updraftplus/disconnect', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updraftplus_disconnect'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/blueprint', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_blueprint_status'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/audit', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_audit'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/blueprint/action', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_blueprint_action'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/novamira/configure', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_novamira_configure'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/novamira/disconnect', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_novamira_disconnect'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/novamira/uninstall', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_novamira_uninstall'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updates/state', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_updates_state'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updates/preflight', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updates_preflight'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updates/targets', [
            'methods'  => 'GET',
            'callback' => [$this, 'site_updates_targets'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updates/lock', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updates_lock'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/updates/unlock', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updates_unlock'],
            'permission_callback' => '__return_true',
        ]);

        // Run steps that change the site: all need the run's lock
        $update_steps = [
            'item'          => 'update_item',
            'rollback-item' => 'rollback_item',
        ];
        foreach ($update_steps as $route => $method) {
            register_rest_route('support-wp/v1', '/site/updates/' . $route, [
                'methods'  => 'POST',
                'callback' => function (WP_REST_Request $request) use ($method) {
                    return $this->site_updates_item_step($request, $method);
                },
                'permission_callback' => '__return_true',
            ]);
        }

        register_rest_route('support-wp/v1', '/site/updates/finalize', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_updates_finalize'],
            'permission_callback' => '__return_true',
        ]);

        $backup_steps = [
            'db/export-start'  => 'site_backup_export_start',
            'db/export-step'   => 'site_backup_export_step',
            'db/restore-start' => 'site_backup_restore_start',
            'db/restore-step'  => 'site_backup_restore_step',
            'delete'           => 'site_backup_delete',
        ];
        foreach ($backup_steps as $route => $callback) {
            register_rest_route('support-wp/v1', '/site/backup/' . $route, [
                'methods'  => 'POST',
                'callback' => [$this, $callback],
                'permission_callback' => '__return_true',
            ]);
        }

        // POST too: run_id as JSON, for clients that build the route without a query string
        register_rest_route('support-wp/v1', '/site/backup/status', [
            'methods'  => ['GET', 'POST'],
            'callback' => [$this, 'site_backup_status'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/cache/flush', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_cache_flush'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('support-wp/v1', '/site/rewrite/flush', [
            'methods'  => 'POST',
            'callback' => [$this, 'site_rewrite_flush'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Auto-login for a SUPPORT_WP_TEMP_LOGIN account (see modules/temp-login).
     * uid + token together are the only secret; no password is involved.
     */
    public function temp_login(WP_REST_Request $request) {

        $user_id = (int) $request->get_param('uid');
        $token = (string) $request->get_param('token');

        $user = $user_id > 0 ? get_user_by('id', $user_id) : false;

        if (!$user || get_user_meta($user_id, 'support_wp_temp_login', true) !== '1') {
            wp_die(esc_html__('This login link is invalid or has already been revoked.', 'support-wp'), '', ['response' => 403]);
        }

        $stored_token = (string) get_user_meta($user_id, 'support_wp_temp_login_token', true);

        if ($token === '' || $stored_token === '' || !hash_equals($stored_token, $token)) {
            wp_die(esc_html__('This login link is invalid or has already been revoked.', 'support-wp'), '', ['response' => 403]);
        }

        $expires = (int) get_user_meta($user_id, 'support_wp_temp_login_expires', true);

        if ($expires > 0 && time() > $expires) {
            wp_die(esc_html__('This login link has expired.', 'support-wp'), '', ['response' => 403]);
        }

        wp_clear_auth_cookie();
        wp_set_current_user($user_id);
        wp_set_auth_cookie($user_id, false, is_ssl());

        nocache_headers();
        wp_safe_redirect(admin_url());
        exit;
    }

    public static function get_temp_login_url($user_id, $token) {

        // Avoid rest_url() here so the link keeps working even if pretty permalinks are broken.
        return add_query_arg(
            [
                'rest_route' => '/support-wp/v1/temp-login',
                'uid' => (int) $user_id,
                'token' => (string) $token,
            ],
            trailingslashit((string) get_option('home'))
        );
    }

    /**
     * Initiale Verbindung (Admin Login)
     */
    public function connect_site(WP_REST_Request $request) {

        if (!SUPPORT_WP_AUTH::connection_transport_is_secure()) {
            return new WP_Error('https_required', 'HTTPS is required to connect', ['status' => 403]);
        }

        $app_url = esc_url_raw($request->get_param('app_url'));
        $website_id = sanitize_text_field($request->get_param('website_id'));

        // An existing connection blocks a new one, unless it is dead (secret no
        // longer decryptable) or the same app reconnects this website after it
        // dropped its copy of the secret – then the admin password re-issues it.
        $reconnect = false;
        if (SUPPORT_WP_AUTH::site_is_connected()) {
            $secret_readable = SUPPORT_WP_AUTH::site_secret_is_readable();
            $reconnect = $secret_readable && SUPPORT_WP_AUTH::connection_belongs_to($app_url, $website_id);

            if ($secret_readable && !$reconnect) {
                return [
                    'status' => 'already_connected',
                ];
            }
        }

        $user = $this->authenticate_admin($request);

        if (is_wp_error($user)) {
            return $user;
        }

        if ($reconnect && !SUPPORT_WP_AUTH::may_refresh_connection($user)) {
            return new WP_Error('forbidden', 'Only the user who connected the site may refresh the connection', ['status' => 403]);
        }

        // Without the key the secret can neither be stored nor read back – try to
        // create it, only after authentication so anonymous calls never write wp-config.php
        if (!SUPPORT_WP_AUTH::ensure_encryption_key()) {
            return new WP_Error('encryption_key_missing', 'WPSUPRA_JWT_ENCRYPTION_KEY is not defined in wp-config.php and could not be added automatically', ['status' => 500]);
        }

        try {
            $connection = $reconnect
                ? SUPPORT_WP_AUTH::refresh_site_secret($user, $app_url, $website_id)
                : SUPPORT_WP_AUTH::connect_site($user, $app_url, $website_id);
        } catch (Exception $e) {
            return new WP_Error('connect_failed', $e->getMessage(), ['status' => 500]);
        }

        return [
            'status'        => 'connected',
            'site_id'       => $connection['site_id'],
            'site_secret'   => $connection['site_secret'],
            'site_url'      => SUPPORT_WP_AUTH::site_url(),
            'rest_url'      => SUPPORT_WP_AUTH::site_rest_url(),
        ];
    }

    public function refresh_site_connection(WP_REST_Request $request) {

        if (!SUPPORT_WP_AUTH::connection_transport_is_secure()) {
            return new WP_Error('https_required', 'HTTPS is required to connect', ['status' => 403]);
        }

        if (!SUPPORT_WP_AUTH::site_is_connected()) {
            return new WP_Error('not_connected', 'Site not connected', ['status' => 409]);
        }

        $current = SUPPORT_WP_AUTH::get_connection();
        $app_url = esc_url_raw($request->get_param('app_url'));
        $website_id = sanitize_text_field($request->get_param('website_id'));

        // Either the connected app itself (valid JWT with the dedicated
        // site:refresh scope – any other token, e.g. a leaked inventory:read
        // one, must not be able to rotate and obtain the secret), or the user
        // who made the connection (password).
        $has_valid_jwt = false;
        try {
            $payload = SUPPORT_WP_AUTH::validate_jwt_from_request($request);
            $has_valid_jwt = in_array('site:refresh', $payload['scope'] ?? [], true);
        } catch (Exception $e) {
            $has_valid_jwt = false;
        }

        // A refresh must not move the connection to another app – that needs
        // a disconnect + new connect. Only the app holding the secret (valid
        // JWT) may update its own URL, e.g. after it was connected from a
        // development server.
        $app_url_changed = !empty($current['app_url']) && $app_url !== '' && untrailingslashit($app_url) !== untrailingslashit($current['app_url']);
        $website_id_changed = !empty($current['website_id']) && $website_id !== '' && $website_id !== (string) $current['website_id'];

        if ($website_id_changed || ($app_url_changed && !$has_valid_jwt)) {
            return new WP_Error('connection_mismatch', 'The connection belongs to another app', ['status' => 409]);
        }

        if ($has_valid_jwt) {
            $user = get_user_by('id', (int) ($current['connected_by'] ?? 0));
            if (!$user) {
                $user = new WP_User(0);
            }
        } else {
            $user = $this->authenticate_admin($request);

            if (is_wp_error($user)) {
                return $user;
            }

            if (!SUPPORT_WP_AUTH::may_refresh_connection($user)) {
                return new WP_Error('forbidden', 'Only the user who connected the site may refresh the connection', ['status' => 403]);
            }
        }

        // only after authentication, see connect_site()
        if (!SUPPORT_WP_AUTH::ensure_encryption_key()) {
            return new WP_Error('encryption_key_missing', 'WPSUPRA_JWT_ENCRYPTION_KEY is not defined in wp-config.php and could not be added automatically', ['status' => 500]);
        }

        try {
            $connection = SUPPORT_WP_AUTH::refresh_site_secret($user, $app_url, $website_id, $app_url_changed);
        } catch (Exception $e) {
            return new WP_Error('connect_failed', $e->getMessage(), ['status' => 500]);
        }

        return [
            'status'        => 'connected',
            'site_id'       => $connection['site_id'],
            'site_secret'   => $connection['site_secret'],
            'site_url'      => SUPPORT_WP_AUTH::site_url(),
            'rest_url'      => SUPPORT_WP_AUTH::site_rest_url(),
        ];
    }

    /**
     * Connection check of the app (e.g. before an SSO login). Returns the
     * REST root under which the app should call this site, so it can store
     * it and skip redirects like example.com → www.example.com from then on.
     * Any valid JWT is accepted, since nothing but these URLs is revealed.
     */
    public function site_ping(WP_REST_Request $request) {
        try {
            SUPPORT_WP_AUTH::validate_jwt_from_request($request);
        } catch (Exception $e) {
            return self::jwt_error($e);
        }

        return [
            'status'         => 'ok',
            'rest_url'       => rest_url(),
            'home_url'       => SUPPORT_WP_AUTH::site_home(),
            'plugin_version' => SUPPORT_WP_VERSION,
        ];
    }

    private const AUTH_MAX_FAILURES = 5;
    private const AUTH_LOCKOUT = 15 * MINUTE_IN_SECONDS;

    /**
     * Username/password check for /connect and /connect/refresh.
     *
     * These endpoints sit outside wp-login.php, so login captchas, renamed
     * login URLs or IP rules on wp-login.php do not protect them: failures
     * are rate limited per IP and per username here. Only the real account
     * password is accepted: application passwords are scoped API credentials
     * and must not yield the site secret, and 2FA/login plugins hooked into
     * wp_authenticate() are bypassed on purpose.
     */
    private function authenticate_admin(WP_REST_Request $request) {

        $username = (string) $request->get_param('username');
        $password = (string) $request->get_param('password');

        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $keys = [
            'support_wp_connect_fail_ip_' . md5($ip),
            'support_wp_connect_fail_user_' . md5(strtolower($username)),
        ];

        foreach ($keys as $key) {
            if ((int) get_transient($key) >= self::AUTH_MAX_FAILURES) {
                return new WP_Error('too_many_attempts', 'Too many failed attempts, please try again later', ['status' => 429]);
            }
        }

        // Check the password directly instead of wp_authenticate(): its "authenticate"
        // filter runs 2FA plugins (e.g. Defender), which email an OTP and print their
        // form into this REST response. The per-IP/user rate limit above protects the
        // endpoint; application passwords never match user_pass, so they stay refused.
        $user = get_user_by('login', $username);
        if (!$user && is_email($username)) {
            $user = get_user_by('email', $username);
        }

        if (!$user || !wp_check_password($password, $user->user_pass, $user->ID)) {
            foreach ($keys as $key) {
                set_transient($key, (int) get_transient($key) + 1, self::AUTH_LOCKOUT);
            }

            return new WP_Error('auth_failed', 'Invalid credentials', ['status' => 401]);
        }

        if (!user_can($user, 'administrator')) {
            return new WP_Error('forbidden', 'Admin rights required', ['status' => 403]);
        }

        // Multisite: the connection belongs to the whole network (see
        // SUPPORT_WP_AUTH::on_main_site()), an admin of a single site must not make it
        if (is_multisite() && !is_super_admin($user->ID)) {
            return new WP_Error('forbidden', 'Super admin rights required', ['status' => 403]);
        }

        foreach ($keys as $key) {
            delete_transient($key);
        }

        return $user;
    }

    /**
     * Verbindung zur App trennen (Revoke)
     */
    public function disconnect_site(WP_REST_Request $request) {

        // Nothing to disconnect (e.g. a clone that was never connected): the app
        // may drop its stored connection. Answered before the token check, which
        // cannot succeed without a stored secret; /connect reveals the same.
        if (!SUPPORT_WP_AUTH::site_is_connected()) {
            return [
                'status' => 'not_connected',
            ];
        }

        try {
            $payload = Support_WP_Auth::validate_jwt_from_request($request);
        } catch (Exception $e) {
            return self::jwt_error($e);
        }

        if (!in_array('site:disconnect', $payload['scope'] ?? [], true)) {
            return new WP_Error('forbidden', 'Missing scope site:disconnect', ['status' => 403]);
        }

        SUPPORT_WP_AUTH::forget();

        return [
            'status' => 'disconnected',
            'message' => 'The site has been successfully disconnected from wpsupra.',
        ];
    }

    /**
     * SSO Login
     */
    public function sso_login(WP_REST_Request $request) {

        try {
            $payload = SUPPORT_WP_AUTH::validate_jwt_from_request($request);
        } catch (Exception $e) {
            return self::jwt_error($e);
        }

        if (!in_array('login:user', $payload['scope'] ?? [], true)) {
            return new WP_Error('forbidden', 'Missing scope', ['status' => 403]);
        }

        // The user to log in comes only from the signed token ("sub"), never
        // from a request param: with transport=form the request passes through
        // the browser of the person logging in, who could otherwise swap the
        // account (e.g. for an administrator).
        $subject = isset($payload['sub']) && is_string($payload['sub']) ? $payload['sub'] : '';
        $username = sanitize_user($subject);

        if ($username === '') {
            return new WP_Error('unauthorized', 'JWT sub missing', ['status' => 401]);
        }

        // a login token grants a session: short lived and single use
        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        // same lookup as connect: the stored admin username may be the email
        $user = get_user_by('login', $username);
        if (!$user && is_email($subject)) {
            $user = get_user_by('email', $subject);
        }

        if (!$user) {
            return new WP_Error('not_found', 'User not found', ['status' => 404]);
        }

        // Multisite: one connection for the whole network, made by a super admin
        // (connections from before version 143 may come from a site admin). It
        // must only log into accounts of the site of this domain – and into a
        // super admin only if a (still) super admin made the connection.
        if (is_multisite()) {
            if (is_super_admin($user->ID)) {
                $connection = SUPPORT_WP_AUTH::get_connection();
                $connected_by = (int) ($connection['connected_by'] ?? 0);

                if ($connected_by <= 0 || !is_super_admin($connected_by)) {
                    return new WP_Error('forbidden', 'Login as a super admin is not allowed for this connection', ['status' => 403]);
                }
            } elseif (!is_user_member_of_blog($user->ID, get_current_blog_id())) {
                return new WP_Error('forbidden', 'User is not a member of this site', ['status' => 403]);
            }
        }

        wp_clear_auth_cookie();
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, false, is_ssl());

        if ($request->get_param('transport') === 'form') {
            wp_safe_redirect(admin_url());
            exit;
        }

        return [
            'status'   => 'logged_in',
            'redirect'=> admin_url(),
        ];
    }

    // A rejected token. Without any stored connection the app gets the code
    // not_connected, so it knows a new connect is needed instead of a refresh;
    // the message stays "Site not connected" for older app versions.
    private static function jwt_error(Exception $e) {
        if (!SUPPORT_WP_AUTH::site_is_connected()) {
            return new WP_Error('not_connected', 'Site not connected', ['status' => 409]);
        }

        return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
    }

    private static function authorize_request(WP_REST_Request $request, $scope) {
        try {
            $payload = SUPPORT_WP_AUTH::validate_jwt_from_request($request);
        } catch (Exception $e) {
            return self::jwt_error($e);
        }

        if (!in_array($scope, $payload['scope'] ?? [], true)) {
            return new WP_Error('forbidden', 'Missing scope ' . $scope, ['status' => 403]);
        }

        return $payload;
    }

    public function site_inventory(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'inventory:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $inventory = [
            'generated_at' => gmdate('c'),
            'site_url' => SUPPORT_WP_AUTH::site_url(),
            'multisite' => is_multisite(),
        ];

        foreach (array_keys(self::SITE_SECTIONS) as $section) {
            $inventory[$section] = self::get_site_section($section);
        }

        return $inventory;
    }

    public function site_section(WP_REST_Request $request, $section) {
        $payload = self::authorize_request($request, self::SITE_SECTIONS[$section]['scope']);
        if (is_wp_error($payload)) {
            return $payload;
        }

        $data = self::get_site_section($section);
        if ($data === null) {
            return new WP_Error('section_unavailable', 'Could not determine ' . $section, ['status' => 500]);
        }

        return $data;
    }

    /**
     * Returns null if the section fails, so a single broken section does not
     * break the whole inventory.
     */
    public static function get_site_section($section) {
        try {
            $data = call_user_func([self::class, self::SITE_SECTIONS[$section]['callback']]);
        } catch (Throwable $e) {
            error_log('support-wp: inventory section ' . $section . ' failed: ' . $e->getMessage());
            return null;
        }

        return is_wp_error($data) ? null : $data;
    }

    /**
     * Asks wordpress.org (and the update servers of premium plugins) for the
     * offered versions now. WordPress itself checks at most every 12 hours
     * outside the admin. The last result stays when a request fails.
     *
     * Plugins and themes are checked in the admin of the site, where premium
     * plugins register their updaters; in this request when it cannot be
     * reached.
     */
    public static function refresh_update_checks() {
        require_once ABSPATH . 'wp-admin/includes/update.php';

        if (!SUPPORT_WP_ADMIN_LOOPBACK::check_updates(true)) {
            foreach (['update_plugins', 'update_themes'] as $transient) {
                $current = get_site_transient($transient);
                if (is_object($current)) {
                    $current->last_checked = 0;
                    set_site_transient($transient, $current);
                }
            }

            wp_update_plugins();
            wp_update_themes();
        }

        wp_version_check([], true);
    }

    public static function get_site_core() {
        require_once ABSPATH . 'wp-admin/includes/update.php';

        wp_version_check();

        return self::get_core_inventory_item();
    }

    public static function get_site_php() {
        return [
            self::get_php_inventory_item(),
        ];
    }

    public static function get_site_plugins() {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';

        wp_update_plugins();

        // Premium updates come from a check in the admin; a due one runs in WP-Cron, not here
        SUPPORT_WP_ADMIN_LOOPBACK::schedule_check_if_due();

        $active_plugins = (array) get_option('active_plugins', []);
        $network_active_plugins = is_multisite()
            ? array_keys((array) get_site_option('active_sitewide_plugins', []))
            : [];
        $plugin_updates = get_plugin_updates();
        $disabled_plugin_updates = array_flip(self::get_disabled_update_slugs('plugin'));
        $major_plugins = array_flip(self::get_major_plugin_slugs());
        $plugins = [];

        foreach (get_plugins() as $file => $plugin) {
            $network_active = in_array($file, $network_active_plugins, true);
            $active = in_array($file, $active_plugins, true) || $network_active;
            $update = $plugin_updates[$file] ?? null;
            $plugins[] = [
                'source' => 'plugin',
                'slug' => dirname($file) === '.' ? preg_replace('/\.php$/', '', basename($file)) : dirname($file),
                'file' => $file,
                'name' => $plugin['Name'] ?? $file,
                'version' => $plugin['Version'] ?? null,
                'status' => $active ? 'active' : 'inactive',
                'is_active' => $active,
                'is_installed' => true,
                'latest_version' => $update->update->new_version ?? null,
                'update_available' => !empty($update),
                'update_disabled' => isset($disabled_plugin_updates[$file]),
                'is_major' => isset($major_plugins[$file]),
                'requires_wp' => $plugin['RequiresWP'] ?? null,
                'requires_php' => $plugin['RequiresPHP'] ?? null,
                'author' => isset($plugin['Author']) ? wp_strip_all_tags($plugin['Author']) : null,
                'homepage' => $plugin['PluginURI'] ?? null,
                'network_active' => $network_active,
            ];
        }

        return $plugins;
    }

    public static function get_site_themes() {
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';

        wp_update_themes();

        $theme_updates = get_theme_updates();
        $disabled_theme_updates = array_flip(self::get_disabled_update_slugs('theme'));
        $active_stylesheet = get_stylesheet();
        $active_template = get_template();
        $themes = [];

        foreach (wp_get_themes() as $slug => $theme) {
            $active = $slug === $active_stylesheet || $slug === $active_template;
            $update = $theme_updates[$slug] ?? null;
            $themes[] = [
                'source' => 'theme',
                'slug' => $slug,
                'file' => null,
                'name' => $theme->get('Name') ?: $slug,
                'version' => $theme->get('Version') ?: null,
                'status' => $active ? 'active' : 'inactive',
                'is_active' => $active,
                'is_installed' => true,
                'latest_version' => $update->update['new_version'] ?? null,
                'update_available' => !empty($update),
                'update_disabled' => isset($disabled_theme_updates[$slug]),
                'is_major' => false,
                'requires_wp' => $theme->get('RequiresWP') ?: null,
                'requires_php' => $theme->get('RequiresPHP') ?: null,
                'author' => wp_strip_all_tags($theme->get('Author')),
                'homepage' => $theme->get('ThemeURI') ?: null,
                'network_active' => false,
            ];
        }

        return $themes;
    }

    public static function get_site_users() {
        // Administrators only: shops would otherwise send every customer
        // (with email address) to the app
        $users = get_users([
            'role' => 'administrator',
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);

        return array_map(function($user) {
            // user_registered is stored in UTC
            $registered = strtotime($user->user_registered . ' UTC');

            return [
                'id' => (int) $user->ID,
                'login' => (string) $user->user_login,
                'name' => (string) $user->display_name,
                'email' => (string) $user->user_email,
                'roles' => array_values((array) $user->roles),
                'registered' => $registered > 0 ? gmdate('c', $registered) : null,
            ];
        }, $users);
    }

    /**
     * Template overrides of the active (child) theme, detected the same way
     * as in the WooCommerce system status report.
     */
    public static function get_site_woocommerce_templates() {
        if (!class_exists('WooCommerce') || !function_exists('WC')) {
            return [
                'is_active' => false,
                'version' => null,
                'has_outdated' => false,
                'overrides' => [],
            ];
        }

        if (!class_exists('WC_Admin_Status')) {
            include_once WC()->plugin_path() . '/includes/admin/class-wc-admin-status.php';
        }

        $core_path = WC()->plugin_path() . '/templates/';
        $template_path = WC()->template_path();
        $theme_root = trailingslashit(wp_normalize_path(get_theme_root()));

        $scan_files = WC_Admin_Status::scan_template_files($core_path);

        // *-product_<cat|tag> templates are still honoured for backwards compatibility
        $scan_files[] = 'content-product_cat.php';
        $scan_files[] = 'taxonomy-product_cat.php';
        $scan_files[] = 'taxonomy-product_tag.php';

        $overrides = [];
        $has_outdated = false;

        foreach ($scan_files as $file) {
            $candidates = [
                apply_filters('wc_get_template', $file, $file, [], $template_path, $core_path),
                get_stylesheet_directory() . '/' . $file,
                get_stylesheet_directory() . '/' . $template_path . $file,
                get_template_directory() . '/' . $file,
                get_template_directory() . '/' . $template_path . $file,
            ];

            $theme_file = null;
            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $candidate !== '' && file_exists($candidate)) {
                    $theme_file = $candidate;
                    break;
                }
            }

            if ($theme_file === null) {
                continue;
            }

            $core_file = $file;
            if (strpos($core_file, '-product_cat') !== false || strpos($core_file, '-product_tag') !== false) {
                $core_file = str_replace(['_cat', '_tag'], '', $core_file);
            }

            $core_version = WC_Admin_Status::get_file_version($core_path . $core_file);
            $theme_version = WC_Admin_Status::get_file_version($theme_file);
            $is_outdated = !empty($core_version)
                && (empty($theme_version) || version_compare($theme_version, $core_version, '<'));

            if ($is_outdated) {
                $has_outdated = true;
            }

            $overrides[] = [
                'file' => str_replace($theme_root, '', wp_normalize_path($theme_file)),
                'template' => $file,
                'version' => $theme_version ?: null,
                'core_version' => $core_version ?: null,
                'is_outdated' => $is_outdated,
            ];
        }

        return [
            'is_active' => true,
            'version' => WC()->version,
            'has_outdated' => $has_outdated,
            'overrides' => $overrides,
        ];
    }

    public static function get_plugin_inventory_item($file) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';

        $plugins = get_plugins();
        if (!isset($plugins[$file])) {
            return [
                'source' => 'plugin',
                'slug' => dirname($file) === '.' ? preg_replace('/\.php$/', '', basename($file)) : dirname($file),
                'file' => $file,
                'name' => $file,
                'status' => 'not_installed',
                'is_active' => false,
                'is_installed' => false,
                'update_disabled' => self::is_software_update_disabled('plugin', $file),
                'is_major' => self::is_major_plugin($file),
            ];
        }

        $network_active = is_multisite() && is_plugin_active_for_network($file);
        $active = is_plugin_active($file) || $network_active;
        $plugin_updates = get_plugin_updates();
        $update = $plugin_updates[$file] ?? null;
        $plugin = $plugins[$file];

        return [
            'source' => 'plugin',
            'slug' => dirname($file) === '.' ? preg_replace('/\.php$/', '', basename($file)) : dirname($file),
            'file' => $file,
            'name' => $plugin['Name'] ?? $file,
            'version' => $plugin['Version'] ?? null,
            'status' => $active ? 'active' : 'inactive',
            'is_active' => $active,
            'is_installed' => true,
            'latest_version' => $update->update->new_version ?? null,
            'update_available' => !empty($update),
            'update_disabled' => self::is_software_update_disabled('plugin', $file),
            'is_major' => self::is_major_plugin($file),
            'requires_wp' => $plugin['RequiresWP'] ?? null,
            'requires_php' => $plugin['RequiresPHP'] ?? null,
            'author' => isset($plugin['Author']) ? wp_strip_all_tags($plugin['Author']) : null,
            'homepage' => $plugin['PluginURI'] ?? null,
            'network_active' => $network_active,
        ];
    }

    public static function get_theme_inventory_item($slug) {
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';

        $theme = wp_get_theme($slug);
        $active = $slug === get_stylesheet() || $slug === get_template();
        $theme_updates = get_theme_updates();
        $update = $theme_updates[$slug] ?? null;

        return [
            'source' => 'theme',
            'slug' => $slug,
            'file' => null,
            'name' => $theme->exists() ? ($theme->get('Name') ?: $slug) : $slug,
            'version' => $theme->exists() ? ($theme->get('Version') ?: null) : null,
            'status' => $theme->exists() ? ($active ? 'active' : 'inactive') : 'not_installed',
            'is_active' => $theme->exists() ? $active : false,
            'is_installed' => $theme->exists(),
            'latest_version' => $update->update['new_version'] ?? null,
            'update_available' => !empty($update),
            'update_disabled' => self::is_software_update_disabled('theme', $slug),
            'is_major' => false,
            'requires_wp' => $theme->exists() ? ($theme->get('RequiresWP') ?: null) : null,
            'requires_php' => $theme->exists() ? ($theme->get('RequiresPHP') ?: null) : null,
            'author' => $theme->exists() ? wp_strip_all_tags($theme->get('Author')) : null,
            'homepage' => $theme->exists() ? ($theme->get('ThemeURI') ?: null) : null,
            'network_active' => false,
        ];
    }

    public static function get_core_inventory_item() {
        require_once ABSPATH . 'wp-admin/includes/update.php';

        $core_updates = get_core_updates();
        $core_update = null;
        foreach ($core_updates as $candidate) {
            if (!empty($candidate->response) && $candidate->response === 'upgrade') {
                $core_update = $candidate;
                break;
            }
        }

        return [
            'source' => 'core',
            'slug' => 'wordpress-core',
            'name' => 'WordPress Core',
            'version' => get_bloginfo('version'),
            'status' => 'active',
            'is_active' => true,
            'is_installed' => true,
            'latest_version' => $core_update->current ?? null,
            'update_available' => !empty($core_update),
            'update_disabled' => self::is_core_update_disabled(),
            'is_major' => false,
            'requires_php' => PHP_VERSION,
        ];
    }

    public static function get_php_inventory_item() {
        return [
            'source' => 'core',
            'slug' => 'php-runtime',
            'name' => 'PHP',
            'version' => PHP_VERSION,
            'status' => 'active',
            'is_active' => true,
            'is_installed' => true,
            'latest_version' => null,
            'update_available' => false,
            'update_disabled' => false,
            'is_major' => false,
            'requires_php' => PHP_VERSION,
        ];
    }

    public static function get_disabled_update_slugs($source) {
        global $wpdb;

        $table = $source === 'theme'
            ? $wpdb->base_prefix . 'support_wp_auto_updates_themes'
            : $wpdb->base_prefix . 'support_wp_auto_updates_plugins';

        $slugs = $wpdb->get_col($wpdb->prepare("SELECT slug FROM %i", [$table]));
        return is_array($slugs) ? $slugs : [];
    }

    public static function is_software_update_disabled($source, $slug) {
        if ($source === 'plugin' && self::is_all_plugin_updates_disabled()) {
            return true;
        }

        if ($source === 'theme' && self::is_all_theme_updates_disabled()) {
            return true;
        }

        return in_array($slug, self::get_disabled_update_slugs($source), true);
    }

    public static function is_core_update_disabled() {
        $value = is_multisite()
            ? get_site_option('support_wp_disable_core_updates', 'no')
            : get_option('support_wp_disable_core_updates', 'no');

        return $value === 'yes';
    }

    public static function is_all_plugin_updates_disabled() {
        $value = is_multisite()
            ? get_site_option('support_wp_disable_all_plugin_updates', 'no')
            : get_option('support_wp_disable_all_plugin_updates', 'no');

        return $value === 'yes';
    }

    public static function is_all_theme_updates_disabled() {
        $value = is_multisite()
            ? get_site_option('support_wp_disable_all_theme_updates', 'no')
            : get_option('support_wp_disable_all_theme_updates', 'no');

        return $value === 'yes';
    }

    public static function get_major_plugin_slugs() {
        global $wpdb;

        $table = $wpdb->base_prefix . 'support_wp_major_plugins';
        $slugs = $wpdb->get_col($wpdb->prepare("SELECT slug FROM %i", [$table]));
        return is_array($slugs) ? $slugs : [];
    }

    public static function is_major_plugin($plugin_file) {
        return in_array($plugin_file, self::get_major_plugin_slugs(), true);
    }

    /**
     * While an update run of the panel holds the lock, nothing is pushed: its
     * updates and the new offered versions would send a stream of events the run records anyway.
     * The items are remembered and pushed once with their state after the run
     * (or when its lock expired).
     */
    public static function push_software_inventory_event($event_type, $source, $item = []) {
        // The hints depend on the plugins and themes (unwanted, recommended, their settings)
        self::queue_inventory_section('hints');

        if (SUPPORT_WP_SAFE_UPDATES::get_active_lock()) {
            $slug = $source === 'plugin' ? ($item['file'] ?? null) : ($item['slug'] ?? null);
            if (is_string($slug) && $slug !== '') {
                self::queue_software_inventory_push($source, $slug);
            }
            return true;
        }

        return self::send_software_inventory_event($event_type, $source, $item);
    }

    /**
     * Pushes an item later with its state at that time (several changes of
     * the same item are sent once): after a short delay, or after the update
     * run that holds the lock.
     */
    public static function queue_software_inventory_push($source, $slug) {
        // Not connected to WP Supra: there is no one to tell
        $connection = SUPPORT_WP_AUTH::get_connection();
        if (empty($connection['app_url']) || empty($connection['website_id'])) {
            return;
        }

        if ($source !== 'section') {
            self::queue_inventory_section('hints');
        }

        $key = $source . '|' . $slug;
        $pending = (array) get_site_option(self::INVENTORY_PUSH_PENDING_OPTION, []);
        if (!in_array($key, $pending, true)) {
            $pending[] = $key;
            update_site_option(self::INVENTORY_PUSH_PENDING_OPTION, $pending);
        }

        if (!wp_next_scheduled(self::INVENTORY_PUSH_HOOK)) {
            $lock = SUPPORT_WP_SAFE_UPDATES::get_active_lock();
            wp_schedule_single_event(($lock ? (int) $lock['expires_at'] : time()) + self::INVENTORY_PUSH_DELAY, self::INVENTORY_PUSH_HOOK);
        }
    }

    /**
     * Pushes a section of the inventory (see PUSHED_SECTIONS) later, the
     * same data the pull gets: users, mail and hints change on the site
     * between two pulls (new administrators, sender addresses, unwanted
     * plugins). Queued like the software items, so a burst of changes sends
     * it once and an update run holds it back.
     */
    public static function queue_inventory_section($section) {
        if (in_array($section, self::PUSHED_SECTIONS, true)) {
            self::queue_software_inventory_push('section', $section);
        }
    }

    // The end of an update run: what it changed goes out now instead of when its lock would have expired
    public static function push_queued_software_inventory_soon() {
        if (!get_site_option(self::INVENTORY_PUSH_PENDING_OPTION)) {
            return;
        }
        wp_clear_scheduled_hook(self::INVENTORY_PUSH_HOOK);
        wp_schedule_single_event(time() + 5, self::INVENTORY_PUSH_HOOK);
    }

    public static function push_queued_software_inventory() {
        // Still running (its lock was extended): after the run
        $lock = SUPPORT_WP_SAFE_UPDATES::get_active_lock();
        if ($lock) {
            wp_schedule_single_event((int) $lock['expires_at'] + self::INVENTORY_PUSH_DELAY, self::INVENTORY_PUSH_HOOK);
            return;
        }

        $pending = (array) get_site_option(self::INVENTORY_PUSH_PENDING_OPTION, []);
        delete_site_option(self::INVENTORY_PUSH_PENDING_OPTION);

        $sections = [];
        foreach ($pending as $entry) {
            list($source, $slug) = array_pad(explode('|', (string) $entry, 2), 2, '');
            if ($source === 'section') {
                $sections[] = $slug;
                continue;
            }

            if ($source === 'plugin' && $slug !== '') {
                $item = self::get_plugin_inventory_item($slug);
            } elseif ($source === 'theme' && $slug !== '') {
                $item = self::get_theme_inventory_item($slug);
            } elseif ($source === 'core' && $slug === 'wordpress-core') {
                $item = self::get_core_inventory_item();
            } else {
                continue;
            }

            self::send_software_inventory_event(empty($item['is_installed']) ? 'uninstalled' : 'software_changed', $source, $item);
        }

        // After the software items, so the hints are evaluated with the plugins as they are now
        if ($sections) {
            self::send_inventory_sections($sections);
        }
    }

    // One request with all queued sections; blocking (it runs in the cron), a list of users can be long
    private static function send_inventory_sections(array $sections) {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        // The app pulls the main site of a network, a push from the cron of another site is read from there too
        $switched = is_multisite() && !is_main_site();
        if ($switched) {
            switch_to_blog(get_main_site_id());
        }

        $data = [];
        foreach (array_intersect(self::PUSHED_SECTIONS, $sections) as $section) {
            // null when the section failed on the site: the app keeps what it has
            $data[$section] = self::get_site_section($section);
        }

        if ($switched) {
            restore_current_blog();
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['inventory:write']);
        } catch (Exception $e) {
            return false;
        }

        $response = wp_remote_post($app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/sections', [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode(['generated_at' => gmdate('c'), 'sections' => $data]),
        ]);

        return !is_wp_error($response);
    }

    private static function send_software_inventory_event($event_type, $source, $item) {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        $event_id = wp_generate_uuid4();
        $payload = [
            'event_id' => $event_id,
            'event_type' => $event_type,
            'action' => $event_type,
            'source' => $source,
            'occurred_at' => gmdate('c'),
            'item' => $item,
        ];

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['software:write']);
        } catch (Exception $e) {
            return false;
        }

        $endpoint = $app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/software-events';
        $response = wp_remote_post($endpoint, [
            'timeout' => 5,
            'blocking' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode($payload),
        ]);

        return !is_wp_error($response);
    }

    /**
     * Tells the app that the connection is being removed on the site (Connect
     * tab). Must run before the connection option is deleted – the token is
     * signed with the site secret. Blocking, so the admin can be told whether
     * the app got it.
     */
    public static function push_site_disconnect(WP_User $user, $novamira_revoked = false) {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['site:disconnect'], ['jti' => wp_generate_uuid4()]);
        } catch (Exception $e) {
            return false;
        }

        $endpoint = $app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/disconnect';
        $response = wp_remote_post($endpoint, [
            'timeout' => 5,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode([
                'site_id' => $connection['site_id'] ?? '',
                'site_url' => SUPPORT_WP_AUTH::site_url(),
                'disconnected_at' => gmdate('c'),
                'disconnected_by' => [
                    'id' => $user->ID,
                    'login' => $user->user_login,
                ],
                'novamira_revoked' => (bool) $novamira_revoked,
            ]),
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        return $code >= 200 && $code < 300;
    }

    public static function normalize_note_status($status) {
        $status = sanitize_key((string) $status);
        if ($status === 'info') {
            return 'information';
        }

        return in_array($status, ['default', 'information', 'success', 'warning', 'error'], true)
            ? $status
            : 'default';
    }

    public static function get_site_notes_payload() {
        global $wpdb;

        $table_name = $wpdb->prefix.'support_wp_notes';
        $notes = $wpdb->get_results($wpdb->prepare("SELECT id, note, status, time_created FROM %i WHERE is_deleted='no' ORDER BY time_created DESC", [
            $table_name
        ]), OBJECT);

        if (!is_array($notes)) {
            return [];
        }

        return array_map(function($note) {
            $date = !empty($note->time_created)
                ? get_gmt_from_date($note->time_created, 'c')
                : gmdate('c');

            return [
                'id' => (int) $note->id,
                'text' => (string) $note->note,
                'type' => self::normalize_note_status($note->status ?? 'default'),
                'date' => $date,
            ];
        }, $notes);
    }

    public static function push_site_notes() {
        // Notes suppress hints
        self::queue_inventory_section('hints');

        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['notes:write']);
        } catch (Exception $e) {
            return false;
        }

        $endpoint = $app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/notes';
        $response = wp_remote_post($endpoint, [
            'timeout' => 5,
            'blocking' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode([
                'notes' => self::get_site_notes_payload(),
            ]),
        ]);

        return !is_wp_error($response);
    }

    public static function get_site_notes() {
        return [
            'notes' => self::get_site_notes_payload(),
        ];
    }

    /**
     * Cron Monitoring Status (reduced, normalized)
     */
    public static function get_site_cron() {

        $hook = 'support_wp_cron_monitor_execution';
        $next_scheduled_utc = wp_next_scheduled($hook);

        // Who triggers wp-cron.php: WP Supra (panel) and whether WordPress' own trigger is off
        $wpsupra_cron = SUPPORT_WP_CRONJOB::get_wpsupra_cron();
        $trigger = [
            'wpsupra_cron' => $wpsupra_cron['enabled'],
            'wpsupra_cron_interval' => $wpsupra_cron['interval'],
            'disable_wp_cron' => SUPPORT_WP_CRONJOB::is_disable_wp_cron_set(),
        ];

        /**
         * Cron fehlt komplett
         */
        if (!$next_scheduled_utc) {
            return [
                'status'  => 'missing',
                'runs'    => null,
                'message' => __('The cron job required for monitoring is not scheduled.', 'support-wp'),
            ] + $trigger;
        }

        /**
         * Normalisierte Zeiten
         */
        $dt_utc = new DateTimeImmutable(
            '@' . $next_scheduled_utc,
            new DateTimeZone('UTC')
        );

        $wp_timezone = wp_timezone();
        $dt_local = $dt_utc->setTimezone($wp_timezone);

        /**
         * Overdue-Check (90 Minuten Toleranz)
         */
        $now_utc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $is_overdue = $now_utc->getTimestamp() > ($next_scheduled_utc + 5400);

        return [
            'status' => $is_overdue ? 'overdue' : 'ok',
            'runs' => [
                'utc'      => $dt_utc->format(DATE_ATOM),
                'local'    => $dt_local->format(DATE_ATOM),
                'timezone' => $wp_timezone->getName(),
            ],
            'message' => $is_overdue
                ? sprintf(
                    __('The cron job is overdue. It should have run at %s.', 'support-wp'),
                    $dt_local->format('d.m.Y - H:i')
                )
                : __('The cron job is scheduled and running as expected.', 'support-wp'),
        ] + $trigger;
    }

    /**
     * Switches the WP Supra cron on or off: the panel calls wp-cron.php every
     * interval minutes, so DISABLE_WP_CRON is set in wp-config.php (removed
     * again when switching off). Body: {"enabled": bool, "interval": 1|5|15}
     */
    public function site_wp_cron(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'cron:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();
        if (!is_array($params) || !is_bool($params['enabled'] ?? null)) {
            return new WP_Error('bad_request', 'enabled (boolean) is required', ['status' => 400]);
        }

        $interval = null;
        if ($params['enabled']) {
            $interval = (int) ($params['interval'] ?? 0);
            if (!in_array($interval, [1, 5, 15], true)) {
                return new WP_Error('bad_request', 'interval must be 1, 5 or 15', ['status' => 400]);
            }
        }

        return SUPPORT_WP_CRONJOB::set_wpsupra_cron($params['enabled'], $interval);
    }

    public static function get_site_monitoring() {
        return [
            'status' => 'ok',
            'providers' => SUPPORT_WP_MONITORING::status(),
            // The app registers Matomo / Pulsetic with this URL, as the plugin did before.
            // Unfiltered: WPML & co. would add the language directory (e.g. /de)
            'home_url' => SUPPORT_WP_AUTH::site_home(),
        ];
    }

    public static function get_site_defender() {
        return SUPPORT_WP_DEFENDER::get_inventory();
    }

    public static function get_site_hints() {
        return SUPPORT_WP_HINTS::get_inventory();
    }

    // Admin notices of the last capture (see SUPPORT_WP_ADMIN_NOTICES)
    public static function get_site_admin_notices() {
        return SUPPORT_WP_ADMIN_NOTICES::inventory();
    }

    // Website mode (see SUPPORT_WP_SITE_MODE)
    public static function get_site_mode() {
        return SUPPORT_WP_SITE_MODE::inventory();
    }

    /**
     * WP Supra switched the website mode: {mode, changed_at, changed_by, apply}.
     * apply: [option => bool] applied on the website (see SUPPORT_WP_SITE_MODE::OPTIONS).
     * Answers with the stored mode, what was applied and the resulting settings.
     */
    public function site_mode_change(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'mode:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();
        if (!is_array($params) || !SUPPORT_WP_SITE_MODE::is_mode($params['mode'] ?? null)) {
            return new WP_Error('bad_request', 'mode must be live, development or staging', ['status' => 400]);
        }

        $changed_at = is_string($params['changed_at'] ?? null) && strtotime($params['changed_at']) !== false
            ? gmdate('c', strtotime($params['changed_at']))
            : gmdate('c');

        $apply = [];
        if (isset($params['apply']) && is_array($params['apply'])) {
            foreach (SUPPORT_WP_SITE_MODE::OPTIONS as $option) {
                $apply[$option] = ($params['apply'][$option] ?? false) === true;
            }
        }

        $applied = SUPPORT_WP_SITE_MODE::change($params['mode'], $changed_at, 'panel', true, $apply);
        $state = SUPPORT_WP_SITE_MODE::get();

        return [
            'mode' => $state['mode'],
            'changed_at' => $state['changed_at'],
            'changed_by' => $state['changed_by'],
            'applied' => $applied,
            'settings' => SUPPORT_WP_SITE_MODE::settings(),
        ];
    }

    // PHP fatal errors and JS errors, grouped per error (see modules/errors)
    public static function get_site_errors() {
        return SUPPORT_WP_ERRORS::get_inventory();
    }

    /**
     * Switches PHP and/or JS error tracking: {php?: bool, js?: bool}.
     * Answers with the resulting state.
     */
    public function site_errors_settings(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'errors:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = [];
        }

        $changed = false;
        foreach (['php', 'js'] as $kind) {
            if (!array_key_exists($kind, $params)) {
                continue;
            }
            if (!is_bool($params[$kind])) {
                return new WP_Error('bad_request', $kind . ' must be a boolean', ['status' => 400]);
            }

            SUPPORT_WP_ERRORS::set_enabled($kind, $params[$kind]);
            $changed = true;
        }

        if (!$changed) {
            return new WP_Error('bad_request', 'php or js is required', ['status' => 400]);
        }

        return [
            'php_enabled' => SUPPORT_WP_ERRORS::is_enabled('php'),
            'js_enabled' => SUPPORT_WP_ERRORS::is_enabled('js'),
            'early_capture' => SUPPORT_WP_ERRORS::is_enabled('php') && SUPPORT_WP_ERRORS::install_loader() === '',
        ];
    }

    // Deletes the given errors {fingerprints: string[]}, or all without fingerprints
    public function site_errors_clear(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'errors:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();
        $fingerprints = is_array($params) && array_key_exists('fingerprints', $params) ? $params['fingerprints'] : null;

        if ($fingerprints !== null && !is_array($fingerprints)) {
            return new WP_Error('bad_request', 'fingerprints must be an array', ['status' => 400]);
        }

        return [
            'deleted' => SUPPORT_WP_ERRORS::clear($fingerprints),
        ];
    }

    // Option sampling and priming: state and the last weekly report
    public static function get_site_options() {
        return SUPPORT_WP_DATABASE_OPTION::get_inventory();
    }

    /**
     * Switches the option sampling/priming mode and/or runs the analysis now:
     * {mode?: 'auto'|'collect'|'prime'|'off', analyze?: bool}.
     * Answers with the resulting section.
     */
    public function site_options_settings(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'options:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        if (!SUPPORT_WP_OPTION_COLLECTOR::is_supported()) {
            return new WP_Error('not_supported', 'Option sampling needs a single site with WordPress 6.6 or newer', ['status' => 409]);
        }

        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = [];
        }

        $mode = $params['mode'] ?? null;
        $analyze = $params['analyze'] ?? false;

        if ($mode === null && $analyze !== true) {
            return new WP_Error('bad_request', 'mode or analyze is required', ['status' => 400]);
        }
        if ($mode !== null && (!is_string($mode) || !in_array($mode, SUPPORT_WP_OPTION_COLLECTOR::MODES, true))) {
            return new WP_Error('bad_request', 'mode must be one of ' . implode(', ', SUPPORT_WP_OPTION_COLLECTOR::MODES), ['status' => 400]);
        }
        if (!is_bool($analyze)) {
            return new WP_Error('bad_request', 'analyze must be a boolean', ['status' => 400]);
        }

        if ($mode !== null) {
            SUPPORT_WP_DATABASE_OPTION::set_mode($mode);
        }

        if ($analyze && SUPPORT_WP_DATABASE_OPTION::is_collecting()) {
            SUPPORT_WP_OPTION_ANALYZER::run();
        }

        return SUPPORT_WP_DATABASE_OPTION::get_inventory();
    }

    // Deletes the collected samples, the report and the priming lists
    public function site_options_clear(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'options:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        if (!SUPPORT_WP_OPTION_COLLECTOR::is_supported()) {
            return new WP_Error('not_supported', 'Option sampling needs a single site with WordPress 6.6 or newer', ['status' => 409]);
        }

        SUPPORT_WP_DATABASE_OPTION::clear();

        return SUPPORT_WP_DATABASE_OPTION::get_inventory();
    }

    // Managed hosting the site runs on: 'pressable', 'wpcom' or null
    public static function get_site_hosting() {
        return [
            'provider' => SUPPORT_WP_HELPER::get_hosting_provider(),
        ];
    }

    /**
     * How the site sends emails (FluentSMTP): per connection the provider, SMTP host and sender.
     * The app finds the Emailit sending domain by the sender and watches the delivery there.
     * No usernames, passwords or keys.
     */
    public static function get_site_mail() {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        $active = is_plugin_active('fluent-smtp/fluent-smtp.php');
        $settings = get_option('fluentmail-settings');
        $settings = is_array($settings) ? $settings : [];
        $connections = [];

        foreach ((array) ($settings['connections'] ?? []) as $key => $connection) {
            $provider_settings = is_array($connection['provider_settings'] ?? null) ? $connection['provider_settings'] : [];
            $connections[] = [
                'id' => (string) $key,
                'title' => (string) ($connection['title'] ?? ''),
                'provider' => (string) ($provider_settings['provider'] ?? ''),
                'host' => (string) ($provider_settings['host'] ?? ''),
                'sender_email' => (string) ($provider_settings['sender_email'] ?? ''),
            ];
        }

        return [
            'fluent_smtp' => $active,
            'connections' => $connections,
            'default_connection' => (string) ($settings['misc']['default_connection'] ?? ''),
            'fallback_connection' => (string) ($settings['misc']['fallback_connection'] ?? ''),
            'recipients' => self::get_site_mail_recipients(),
        ];
    }

    /**
     * Addresses the site itself sends to (the admin email, the recipients of the WooCommerce emails
     * to the shop). An email to them that bounces gets lost unnoticed, so the app flags it at once.
     * Each address once, with the purposes it is used for ('admin', 'woocommerce').
     */
    private static function get_site_mail_recipients() {
        $recipients = [];
        $add = function ($emails, $purpose) use (&$recipients) {
            foreach (explode(',', (string) $emails) as $email) {
                $email = strtolower(trim($email));
                if ($email === '' || !is_email($email)) {
                    continue;
                }
                $recipients[$email] = $recipients[$email] ?? [];
                if (!in_array($purpose, $recipients[$email], true)) {
                    $recipients[$email][] = $purpose;
                }
            }
        };

        $admin_email = (string) get_option('admin_email');
        $add($admin_email, 'admin');

        if (class_exists('WooCommerce')) {
            // Emails WooCommerce sends to the shop; an empty recipient means the admin email
            foreach (['new_order', 'cancelled_order', 'failed_order'] as $email_id) {
                $email_settings = get_option('woocommerce_' . $email_id . '_settings');
                $email_settings = is_array($email_settings) ? $email_settings : [];
                if (($email_settings['enabled'] ?? 'yes') === 'no') {
                    continue;
                }
                $recipient = trim((string) ($email_settings['recipient'] ?? ''));
                $add($recipient !== '' ? $recipient : $admin_email, 'woocommerce');
            }
        }

        $result = [];
        foreach ($recipients as $email => $purposes) {
            $result[] = ['email' => $email, 'purposes' => $purposes];
        }
        return $result;
    }

    public function site_monitoring_connect(WP_REST_Request $request) {

        try {
            $payload = SUPPORT_WP_AUTH::validate_jwt_from_request($request);
        } catch (Exception $e) {
            return self::jwt_error($e);
        }

        if (!in_array('monitoring:write', $payload['scope'] ?? [], true)) {
            return new WP_Error('forbidden', 'Missing scope monitoring:write', ['status' => 403]);
        }

        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = [];
        }

        $provider = sanitize_key((string) $request['provider']);

        try {
            $connection = SUPPORT_WP_MONITORING::connect($provider, $params);
        } catch (InvalidArgumentException $e) {
            return new WP_Error('bad_request', $e->getMessage(), ['status' => 400]);
        } catch (Exception $e) {
            return new WP_Error('monitoring_provider_error', $e->getMessage(), ['status' => 502]);
        }

        return [
            'status' => 'connected',
            'provider' => $provider,
            'connection' => $connection,
            'providers' => SUPPORT_WP_MONITORING::status(),
        ];
    }

    public function site_monitoring_disconnect(WP_REST_Request $request) {

        try {
            $payload = SUPPORT_WP_AUTH::validate_jwt_from_request($request);
        } catch (Exception $e) {
            return self::jwt_error($e);
        }

        if (!in_array('monitoring:write', $payload['scope'] ?? [], true)) {
            return new WP_Error('forbidden', 'Missing scope monitoring:write', ['status' => 403]);
        }

        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = [];
        }

        $provider = sanitize_key((string) $request['provider']);
        // instanceDeleted: the app already deleted the instance (Matomo, Pulsetic), only for the message
        $delete_instance = !empty($params['deleteInstance']) || !empty($params['instanceDeleted']);

        try {
            $connection = SUPPORT_WP_MONITORING::disconnect($provider, $delete_instance);
        } catch (InvalidArgumentException $e) {
            return new WP_Error('bad_request', $e->getMessage(), ['status' => 400]);
        } catch (Exception $e) {
            return new WP_Error('monitoring_provider_error', $e->getMessage(), ['status' => 502]);
        }

        return [
            'status' => 'disconnected',
            'provider' => $provider,
            'connection' => $connection,
            'providers' => SUPPORT_WP_MONITORING::status(),
        ];
    }

    public function site_novamira_status(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'novamira:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return SUPPORT_WP_NOVAMIRA::status();
    }

    // Installs and overwrites plugin code and writes options: own scope and a
    // one-time token, like configure
    public function site_plugins_install(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'plugins:install');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        $params = $request->get_json_params();

        return SUPPORT_WP_PLUGINS::install(is_array($params) ? ($params['plugins'] ?? null) : null);
    }

    // Deletes plugin code (uninstall routines run): own scope and a one-time token
    public function site_plugins_uninstall(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'plugins:uninstall');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        $params = $request->get_json_params();

        return SUPPORT_WP_PLUGINS::uninstall(is_array($params) ? ($params['plugins'] ?? null) : null);
    }

    public function site_updraftplus_status(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updraftplus:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return SUPPORT_WP_UPDRAFTPLUS::status();
    }

    // Carries the storage key and possibly the UpdraftPlus account password:
    // HTTPS and a one-time token only, like the Novamira configure
    public function site_updraftplus_configure(WP_REST_Request $request) {
        if (!is_ssl()) {
            return new WP_Error('https_required', 'HTTPS is required', ['status' => 403]);
        }

        $payload = self::authorize_request($request, 'updraftplus:configure');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        return SUPPORT_WP_UPDRAFTPLUS::configure($request->get_json_params());
    }

    public function site_updraftplus_schedule(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updraftplus:configure');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        return SUPPORT_WP_UPDRAFTPLUS::schedule($request->get_json_params());
    }

    public function site_updraftplus_disconnect(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updraftplus:configure');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        return SUPPORT_WP_UPDRAFTPLUS::disconnect();
    }

    // Preflight of a maintenance flow (wpsupra/blueprint.php)
    public function site_blueprint_status(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'blueprint:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return SUPPORT_WP_BLUEPRINT::status();
    }

    // Server address for the domain check of the panel (wpsupra/audit.php), read only
    public function site_audit(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'audit:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            return SUPPORT_WP_AUDIT::get();
        } catch (Throwable $e) {
            error_log('support-wp: audit failed: ' . $e->getMessage());
            return new WP_Error('audit_failed', 'Could not read the audit data', ['status' => 500]);
        }
    }

    // One step of a maintenance flow: HTTPS (API keys) and a one-time token
    public function site_blueprint_action(WP_REST_Request $request) {
        if (!is_ssl()) {
            return new WP_Error('https_required', 'HTTPS is required', ['status' => 403]);
        }

        $payload = self::authorize_request($request, 'blueprint:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        return SUPPORT_WP_BLUEPRINT::run($request->get_json_params());
    }

    // Returns an application password with administrator rights: HTTPS and
    // a short lived, one-time token only, like a login.
    public function site_novamira_configure(WP_REST_Request $request) {
        if (!is_ssl()) {
            return new WP_Error('https_required', 'HTTPS is required', ['status' => 403]);
        }

        $payload = self::authorize_request($request, 'novamira:configure');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        $params = $request->get_json_params();
        $license_key = is_array($params) && is_string($params['license_key'] ?? null) ? trim($params['license_key']) : '';

        return SUPPORT_WP_NOVAMIRA::configure($license_key);
    }

    public function site_novamira_disconnect(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'novamira:configure');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return SUPPORT_WP_NOVAMIRA::disconnect();
    }

    // Irreversible: own scope and a one-time token, like configure
    public function site_novamira_uninstall(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'novamira:uninstall');
        if (is_wp_error($payload)) {
            return $payload;
        }

        try {
            SUPPORT_WP_AUTH::consume_jwt_once($payload);
        } catch (Exception $e) {
            return new WP_Error('unauthorized', $e->getMessage(), ['status' => 401]);
        }

        return SUPPORT_WP_NOVAMIRA::uninstall();
    }

    public function site_updates_state(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return SUPPORT_WP_SAFE_UPDATES::state();
    }

    public function site_updates_preflight(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();

        return SUPPORT_WP_SAFE_UPDATES::preflight(
            is_array($params) ? ($params['items'] ?? null) : null,
            is_array($params) ? ($params['run_id'] ?? null) : null,
            !is_array($params) || !array_key_exists('refresh', $params) || rest_sanitize_boolean($params['refresh'])
        );
    }

    public function site_updates_targets(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return SUPPORT_WP_SAFE_UPDATES::targets();
    }

    public function site_updates_lock(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();

        return SUPPORT_WP_SAFE_UPDATES::acquire_lock(
            is_array($params) ? ($params['run_id'] ?? null) : null,
            is_array($params) ? ($params['ttl'] ?? null) : null,
            is_array($params) ? ($params['check_token'] ?? null) : null
        );
    }

    public function site_updates_unlock(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();

        // mark_good of older panels is ignored: a run no longer replaces the plugin snapshot of the admin
        return SUPPORT_WP_SAFE_UPDATES::release_lock(is_array($params) ? ($params['run_id'] ?? null) : null);
    }

    // item and rollback-item: {run_id, item: {type, slug, version?}}
    public function site_updates_item_step(WP_REST_Request $request, $method) {
        $payload = self::authorize_request($request, 'updates:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();

        return call_user_func(
            [SUPPORT_WP_SAFE_UPDATES::class, $method],
            is_array($params) ? ($params['run_id'] ?? null) : null,
            is_array($params) ? ($params['item'] ?? null) : null
        );
    }

    public function site_updates_finalize(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();

        return SUPPORT_WP_SAFE_UPDATES::finalize(is_array($params) ? ($params['run_id'] ?? null) : null);
    }

    public function site_backup_export_start(WP_REST_Request $request) {
        return $this->site_backup_step($request, fn($run_id, $params) => SUPPORT_WP_SAFE_UPDATES_BACKUP::export_start($run_id, $params['skip_tables'] ?? []));
    }

    public function site_backup_export_step(WP_REST_Request $request) {
        return $this->site_backup_step($request, fn($run_id, $params) => SUPPORT_WP_SAFE_UPDATES_BACKUP::export_step($run_id, $params['budget'] ?? null));
    }

    public function site_backup_restore_start(WP_REST_Request $request) {
        return $this->site_backup_step($request, fn($run_id, $params) => SUPPORT_WP_SAFE_UPDATES_BACKUP::restore_start($run_id));
    }

    public function site_backup_restore_step(WP_REST_Request $request) {
        return $this->site_backup_step($request, fn($run_id, $params) => SUPPORT_WP_SAFE_UPDATES_BACKUP::restore_step($run_id, $params['budget'] ?? null));
    }

    // Deleting needs no lock: the panel may clean up after a run ended
    public function site_backup_delete(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();
        $run_id = self::backup_run_id(is_array($params) ? ($params['run_id'] ?? null) : null);
        if (is_wp_error($run_id)) {
            return $run_id;
        }

        $lock = SUPPORT_WP_SAFE_UPDATES::get_active_lock();
        if ($lock && $lock['run_id'] === $run_id) {
            return new WP_Error('locked', 'The backup of a running run cannot be deleted', ['status' => 409]);
        }

        return SUPPORT_WP_SAFE_UPDATES_BACKUP::delete_run($run_id);
    }

    public function site_backup_status(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'updates:read');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $run_id = self::backup_run_id($request->get_param('run_id'));
        if (is_wp_error($run_id)) {
            return $run_id;
        }

        return SUPPORT_WP_SAFE_UPDATES_BACKUP::status($run_id);
    }

    // Export and restore steps need the run's lock
    private function site_backup_step(WP_REST_Request $request, callable $step) {
        $payload = self::authorize_request($request, 'updates:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        $params = $request->get_json_params();
        $params = is_array($params) ? $params : [];

        $run_id = self::backup_run_id($params['run_id'] ?? null);
        if (is_wp_error($run_id)) {
            return $run_id;
        }

        $lock = SUPPORT_WP_SAFE_UPDATES::get_active_lock();
        if (!$lock || $lock['run_id'] !== $run_id) {
            return new WP_Error('not_locked', 'This run does not hold the lock', ['status' => 409]);
        }

        return $step($run_id, $params);
    }

    private static function backup_run_id($run_id) {
        if (!is_string($run_id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $run_id)) {
            return new WP_Error('bad_request', 'run_id must be 1-64 characters (letters, digits, - and _)', ['status' => 400]);
        }

        return $run_id;
    }

    public function site_cache_flush(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'cache:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return ['caches' => SUPPORT_WP_SITE_MAINTENANCE::flush_caches()];
    }

    public function site_rewrite_flush(WP_REST_Request $request) {
        $payload = self::authorize_request($request, 'rewrite:write');
        if (is_wp_error($payload)) {
            return $payload;
        }

        return ['rewrite' => SUPPORT_WP_SITE_MAINTENANCE::flush_rewrite_rules()];
    }
}
