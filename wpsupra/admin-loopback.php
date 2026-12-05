<?php

if (!defined('ABSPATH')) { exit; }

/**
 * Update checks and premium plugin and theme updates in the admin of the site.
 *
 * Many premium plugins and themes (Elementor Pro, MailPoet Premium, Meow Apps,
 * EDD based updaters, ...) register their updater only in wp-admin or for a
 * user who may update plugins. The panel's REST requests are neither:
 * WordPress offers no update for them there, and a check that runs there
 * (REST, WP-Cron) drops them from the update transient again.
 *
 * A loopback request to admin-ajax.php, as the user who connected WP Supra,
 * loads them as when updating in the admin (WPMU DEV Dashboard does the same).
 * The request carries only a random single use token; the task and its
 * arguments wait in a site transient on the server.
 *
 * The updates found there for plugins that do not come from wordpress.org are
 * remembered. Outside the admin they are put back into the update transient
 * as long as the installed version has not changed, so the inventory, the
 * preflight and the upgrader keep seeing them.
 */
class SUPPORT_WP_ADMIN_LOOPBACK {

    const ACTION = 'support_wp_admin_loopback';
    const TOKEN_PREFIX = 'support_wp_loopback_';

    // Only until the loopback arrives; it consumes the token right away
    const TOKEN_TTL = 5 * MINUTE_IN_SECONDS;

    const PREMIUM_OPTION = 'support_wp_premium_plugin_updates';
    const STATUS_OPTION = 'support_wp_admin_loopback_status';

    // A check in the admin at least this often (WordPress checks every 12 hours)
    const CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;
    const CHECK_HOOK = 'support_wp_admin_loopback_check';

    const CHECK_TIMEOUT = 90;
    const UPGRADE_TIMEOUT = 600;

    // Loopbacks count as working this long after the last success
    const WORKING_FOR = DAY_IN_SECONDS;

    const MARKER_START = '<!--support-wp-loopback-->';
    const MARKER_END = '<!--/support-wp-loopback-->';

    public function __construct() {
        add_action('wp_ajax_' . self::ACTION, [self::class, 'handle']);
        add_action('wp_ajax_nopriv_' . self::ACTION, [self::class, 'handle']);

        // Before the plugins resolve the current user (usually on init)
        add_filter('determine_current_user', [self::class, 'loopback_user'], 100);

        add_filter('pre_set_site_transient_update_plugins', [self::class, 'restore_premium_plugin_updates'], PHP_INT_MAX);
        add_filter('pre_set_site_transient_update_themes', [self::class, 'restore_premium_theme_updates'], PHP_INT_MAX);
        // Before the updates disabled in Support WP are hidden (1001)
        add_filter('site_transient_update_plugins', [self::class, 'restore_premium_plugin_updates'], 1000);
        add_filter('site_transient_update_themes', [self::class, 'restore_premium_theme_updates'], 1000);
        add_action('set_site_transient_update_plugins', [self::class, 'remember_premium_plugin_updates'], 10, 1);
        add_action('set_site_transient_update_themes', [self::class, 'remember_premium_theme_updates'], 10, 1);

        // The twice daily checks of WordPress run outside the admin
        add_action('wp_update_plugins', [self::class, 'check_if_due'], 20);
        add_action('wp_update_themes', [self::class, 'check_if_due'], 20);
        add_action(self::CHECK_HOOK, [self::class, 'check_if_due']);

        add_action('support_wp_deactivate', [self::class, 'deactivate']);
        add_action('support_wp_uninstall', [self::class, 'uninstall']);
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::CHECK_HOOK);
    }

    public static function uninstall() {
        self::deactivate();
        delete_site_option(self::PREMIUM_OPTION);
        delete_site_option(self::STATUS_OPTION);
    }

    /* Request */

    /**
     * Runs a task in the admin of the site. Returns the task's result or a
     * WP_Error when the loopback did not answer or the task failed.
     */
    public static function run($task, $args = [], $timeout = self::CHECK_TIMEOUT) {
        $token = bin2hex(random_bytes(16));
        set_site_transient(self::TOKEN_PREFIX . $token, ['task' => $task, 'args' => $args], self::TOKEN_TTL);

        $response = wp_remote_post(admin_url('admin-ajax.php'), [
            'timeout'   => $timeout,
            'blocking'  => true,
            // As WordPress does for its own loopbacks (cron, site health)
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            // Through the maintenance mode of a running update
            'headers'   => ['Cache-Control' => 'no-cache'] + SUPPORT_WP_SAFE_UPDATES::check_headers(),
            'body'      => ['action' => self::ACTION, 'token' => $token],
        ]);

        // Not consumed when the loopback never arrived
        delete_site_transient(self::TOKEN_PREFIX . $token);

        $payload = is_wp_error($response) ? null : self::extract_payload(wp_remote_retrieve_body($response));

        if (!is_array($payload)) {
            $error = is_wp_error($response)
                ? $response->get_error_message()
                : 'HTTP ' . wp_remote_retrieve_response_code($response) . ' without an answer of Support WP';
            self::record_status(false, $error);

            return new WP_Error('admin_loopback_failed', 'The admin of the site did not answer: ' . $error);
        }

        self::record_status(true);

        // Options the other request changed, read fresh from now on
        self::forget_cached_options();

        if (empty($payload['ok'])) {
            return new WP_Error('admin_loopback_task_failed', (string) ($payload['error'] ?? 'The task failed in the admin'));
        }

        return $payload['result'] ?? null;
    }

    // Plugins may print before or after the answer
    private static function extract_payload($body) {
        $start = strpos((string) $body, self::MARKER_START);
        $end = $start === false ? false : strpos($body, self::MARKER_END, $start);

        if ($start === false || $end === false) {
            return null;
        }

        $start += strlen(self::MARKER_START);
        $payload = json_decode(substr($body, $start, $end - $start), true);

        return is_array($payload) ? $payload : null;
    }

    private static function record_status($ok, $error = null) {
        $status = self::status();

        if ($ok) {
            $status['ok_at'] = time();
        } else {
            $status['failed_at'] = time();
            $status['error'] = $error;
        }

        update_site_option(self::STATUS_OPTION, $status);
    }

    public static function status() {
        $status = get_site_option(self::STATUS_OPTION, []);
        return is_array($status) ? $status : [];
    }

    /**
     * Whether loopbacks worked last time and recently. Without, premium
     * plugins are updated in the request itself as before.
     */
    public static function is_working() {
        $status = self::status();
        $ok_at = (int) ($status['ok_at'] ?? 0);

        return $ok_at > 0 && $ok_at >= (int) ($status['failed_at'] ?? 0) && time() - $ok_at < self::WORKING_FOR;
    }

    /**
     * The request runs in another PHP process: options it changed (update
     * transients, active plugins) are still cached in this one.
     */
    public static function forget_cached_options() {
        $names = [
            'active_plugins',
            '_site_transient_update_plugins',
            '_site_transient_timeout_update_plugins',
            '_site_transient_update_themes',
            '_site_transient_timeout_update_themes',
        ];

        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        foreach ($names as $name) {
            wp_cache_delete($name, 'options');
        }

        if (is_multisite()) {
            $network_id = get_current_network_id();
            wp_cache_delete($network_id . ':notoptions', 'site-options');
            foreach (array_merge($names, ['active_sitewide_plugins', self::PREMIUM_OPTION, self::STATUS_OPTION]) as $name) {
                wp_cache_delete($network_id . ':' . $name, 'site-options');
            }
        } else {
            wp_cache_delete(self::PREMIUM_OPTION, 'options');
            wp_cache_delete(self::STATUS_OPTION, 'options');
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        wp_clean_plugins_cache(false);
        wp_clean_themes_cache(false);
    }

    /* Loopback */

    private static function posted_token() {
        $token = isset($_POST['token']) ? (string) wp_unslash($_POST['token']) : ''; // phpcs:ignore WordPress.Security.NonceVerification

        return preg_match('/^[a-f0-9]{32}$/', $token) ? $token : null;
    }

    private static function is_loopback_request() {
        return wp_doing_ajax() && ($_POST['action'] ?? null) === self::ACTION; // phpcs:ignore WordPress.Security.NonceVerification
    }

    /**
     * The loopback runs as the user who connected WP Supra, so updaters that
     * check the user's capabilities load. Only with a token of a pending task.
     */
    public static function loopback_user($user_id) {
        // Reading the transient may ask for the current user again (plugins
        // filtering options per user): without this, the request recurses
        // until PHP crashes (HTTP 500 without an answer)
        static $resolving = false;
        static $resolved = null;

        if ($user_id || $resolving || !self::is_loopback_request()) {
            return $user_id;
        }

        if ($resolved !== null) {
            return $resolved ?: $user_id;
        }

        $resolving = true;
        try {
            $token = self::posted_token();
            $user = $token && is_array(get_site_transient(self::TOKEN_PREFIX . $token)) ? self::connected_admin() : null;
            $resolved = $user ? $user->ID : 0;
        } finally {
            $resolving = false;
        }

        return $resolved ?: $user_id;
    }

    public static function connected_admin() {
        if (!class_exists('SUPPORT_WP_AUTH')) {
            return null;
        }

        $connection = SUPPORT_WP_AUTH::get_connection();
        $user = !empty($connection['connected_by']) ? get_user_by('id', (int) $connection['connected_by']) : false;

        if (!$user) {
            return null;
        }

        return (is_multisite() ? is_super_admin($user->ID) : user_can($user, 'manage_options')) ? $user : null;
    }

    public static function handle() {
        $token = self::posted_token();
        $request = $token ? get_site_transient(self::TOKEN_PREFIX . $token) : false;

        if (!is_array($request)) {
            self::respond(['ok' => false, 'error' => 'invalid_token']);
        }

        // Single use
        delete_site_transient(self::TOKEN_PREFIX . $token);

        // An update goes on when the caller gave up waiting
        ignore_user_abort(true);

        ob_start();
        try {
            $result = self::run_task((string) ($request['task'] ?? ''), (array) ($request['args'] ?? []));
        } catch (Throwable $e) {
            $result = new WP_Error('admin_loopback_exception', $e->getMessage());
        }
        ob_end_clean();

        if (is_wp_error($result)) {
            self::respond(['ok' => false, 'error' => $result->get_error_message()]);
        }

        self::respond(['ok' => true, 'result' => $result]);
    }

    private static function respond($payload) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            nocache_headers();
            header('Content-Type: text/html; charset=utf-8');
        }

        echo self::MARKER_START . wp_json_encode($payload) . self::MARKER_END;
        exit;
    }

    private static function run_task($task, $args) {
        switch ($task) {
            case 'check_updates':
                return self::task_check_updates(!empty($args['force']));
            case 'upgrade':
                return SUPPORT_WP_SAFE_UPDATES::upgrade_here($args['item'] ?? null, $args['new_version'] ?? null);
            default:
                return new WP_Error('bad_request', 'Unknown task');
        }
    }

    /**
     * Checks for updates in the admin, as the update screen does. $force
     * asks the update servers even when the last check is recent.
     */
    private static function task_check_updates($force) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';

        if ($force) {
            foreach (['update_plugins', 'update_themes'] as $transient) {
                $current = get_site_transient($transient);
                if (is_object($current)) {
                    $current->last_checked = 0;
                    set_site_transient($transient, $current);
                }
            }
        }

        wp_update_plugins();
        wp_update_themes();

        // As the admin sees it: some updaters add their update only when it is read
        $premium = [];
        foreach (self::TYPES as $type => $config) {
            $entries = self::premium_entries($type, get_site_transient($config['transient']));
            self::store_premium_updates($type, $entries, true);
            $premium[$config['key']] = array_keys($entries);
        }
        self::mark_checked();

        return ['premium' => $premium];
    }

    /* Checks */

    /**
     * Checks in the admin now. Returns whether it worked; without, the
     * caller checks in its own request.
     */
    public static function check_updates($force) {
        if (self::is_loopback_request()) {
            return false;
        }

        return !is_wp_error(self::run('check_updates', ['force' => (bool) $force], self::CHECK_TIMEOUT));
    }

    /**
     * Checks in the admin when the last check there is older than the
     * interval. Runs in WP-Cron, not in the panel's requests.
     */
    public static function check_if_due() {
        if (is_admin() || !wp_doing_cron()) {
            return;
        }

        // Not while the panel updates the site: the run checks itself
        if (!self::is_check_due() || SUPPORT_WP_SAFE_UPDATES::get_active_lock()) {
            return;
        }

        // Also when it fails: no new attempt with every cron request
        self::mark_checked();

        self::check_updates(false);
    }

    public static function is_check_due() {
        return time() - (int) (self::premium_updates_data()['checked_at'] ?? 0) >= self::CHECK_INTERVAL;
    }

    /**
     * For requests that must not wait for the check (inventory): it runs
     * in WP-Cron shortly after.
     */
    public static function schedule_check_if_due() {
        if (self::is_check_due() && !wp_next_scheduled(self::CHECK_HOOK)) {
            wp_schedule_single_event(time(), self::CHECK_HOOK);
        }
    }

    /* Premium updates */

    // Key in the option and in the update transient (update_plugins / update_themes) per type
    const TYPES = [
        'plugin' => ['key' => 'plugins', 'transient' => 'update_plugins', 'disable_all' => 'support_wp_disable_all_plugin_updates'],
        'theme'  => ['key' => 'themes', 'transient' => 'update_themes', 'disable_all' => 'support_wp_disable_all_theme_updates'],
    ];

    private static function premium_updates_data() {
        $data = get_site_option(self::PREMIUM_OPTION, []);
        if (!is_array($data)) {
            $data = [];
        }
        foreach (self::TYPES as $type) {
            if (!isset($data[$type['key']]) || !is_array($data[$type['key']])) {
                $data[$type['key']] = [];
            }
        }

        return $data;
    }

    /**
     * Plugin file or theme directory => update offered in the admin, for the
     * plugins and themes that do not come from wordpress.org.
     */
    public static function premium_updates($type = 'plugin') {
        return isset(self::TYPES[$type]) ? self::premium_updates_data()[self::TYPES[$type]['key']] : [];
    }

    public static function is_premium_update($type, $slug) {
        return isset(self::premium_updates($type)[$slug]);
    }

    // Plugins: objects. Themes: arrays.
    private static function field($update, $name) {
        return (string) (is_object($update) ? ($update->$name ?? '') : (is_array($update) ? ($update[$name] ?? '') : ''));
    }

    private static function is_wordpress_org($update) {
        return str_starts_with(self::field($update, 'id'), 'w.org/')
            || str_contains(self::field($update, 'package'), '//downloads.wordpress.org/');
    }

    // Version installed now, null when not installed
    private static function installed_versions($type) {
        $versions = [];

        if ($type === 'plugin') {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            foreach (get_plugins() as $file => $plugin) {
                $versions[$file] = (string) ($plugin['Version'] ?? '');
            }
        } else {
            foreach (wp_get_themes() as $slug => $theme) {
                $versions[$slug] = (string) $theme->get('Version');
            }
        }

        return $versions;
    }

    private static function premium_entries($type, $value) {
        if (!is_object($value) || empty($value->response) || !is_array($value->response)) {
            return [];
        }

        $installed = self::installed_versions($type);
        $entries = [];

        foreach ($value->response as $slug => $update) {
            if (!isset($installed[$slug]) || self::field($update, 'new_version') === '' || self::is_wordpress_org($update)
                // Offered from WP Supra's packages on every check (packages.php)
                || SUPPORT_WP_PANEL_PACKAGES::is_package_url(self::field($update, 'package'))) {
                continue;
            }

            // Plain data with arrays inside, as WordPress stores its own updates
            // (icons, banners); the class of an updater may be missing when the option is read
            $plain = json_decode(wp_json_encode($update), true);
            if (!is_array($plain)) {
                continue;
            }

            $entries[$slug] = [
                'from'    => $installed[$slug],
                // As the transient holds them: plugins as objects, themes as arrays
                'update'  => $type === 'plugin' ? (object) $plain : $plain,
                'seen_at' => time(),
            ];
        }

        return $entries;
    }

    /**
     * $replace: the complete result of a check in the admin. Otherwise the
     * entries are added to the known ones (a check in the admin may run
     * without some updaters, e.g. without a user).
     */
    private static function store_premium_updates($type, $entries, $replace) {
        $data = self::premium_updates_data();
        $key = self::TYPES[$type]['key'];

        $data[$key] = $replace ? $entries : array_merge($data[$key], $entries);

        update_site_option(self::PREMIUM_OPTION, $data);
    }

    private static function mark_checked() {
        $data = self::premium_updates_data();
        $data['checked_at'] = time();
        update_site_option(self::PREMIUM_OPTION, $data);
    }

    /**
     * Admin: remembers the premium updates a check found.
     */
    public static function remember_premium_plugin_updates($value) {
        self::remember_premium_updates('plugin', $value);
    }

    public static function remember_premium_theme_updates($value) {
        self::remember_premium_updates('theme', $value);
    }

    private static function remember_premium_updates($type, $value) {
        if (!is_admin()) {
            return;
        }

        $entries = self::premium_entries($type, $value);
        if ($entries) {
            self::store_premium_updates($type, $entries, false);
        }
    }

    /**
     * Outside the admin: puts the remembered premium updates back into the
     * update transient, as long as the plugin or theme was not updated since.
     */
    public static function restore_premium_plugin_updates($value) {
        return self::restore_premium_updates('plugin', $value);
    }

    public static function restore_premium_theme_updates($value) {
        return self::restore_premium_updates('theme', $value);
    }

    private static function restore_premium_updates($type, $value) {
        if (is_admin() || !is_object($value) || get_site_option(self::TYPES[$type]['disable_all']) === 'yes') {
            return $value;
        }

        $remembered = self::premium_updates($type);
        if (!$remembered) {
            return $value;
        }

        $installed = self::installed_versions($type);

        if (!isset($value->response) || !is_array($value->response)) {
            $value->response = [];
        }

        foreach ($remembered as $slug => $entry) {
            if (isset($value->response[$slug]) || !isset($installed[$slug]) || !is_array($entry) || !isset($entry['update'])) {
                continue;
            }

            $update = $entry['update'];
            if ($type === 'plugin' ? !is_object($update) : !is_array($update)) {
                continue;
            }

            // Updated since: the next check in the admin decides
            if (($entry['from'] ?? null) !== $installed[$slug] || version_compare(self::field($update, 'new_version'), $installed[$slug], '<=')) {
                continue;
            }

            $value->response[$slug] = is_object($update) ? clone $update : $update;
            if (isset($value->no_update) && is_array($value->no_update)) {
                unset($value->no_update[$slug]);
            }
        }

        return $value;
    }
}
