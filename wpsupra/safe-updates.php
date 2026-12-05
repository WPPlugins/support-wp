<?php

if (!defined('ABSPATH')) { exit; }

/**
 * Safe updates run by the panel (site/updates/*).
 *
 * The panel drives an update run step by step. This class provides the
 * read-only groundwork for a run:
 *
 * - lock: one run per site at a time. While a run holds the lock, WordPress
 *   background updates are paused so they cannot interfere.
 * - state: plugins, themes and core with versions and activation status,
 *   the baseline the panel compares against after the run.
 * - preflight: everything that would make a run fail, checked before
 *   anything is changed.
 * - targets: the pages the panel checks before and after the run (home, a
 *   random content page and, with WooCommerce, a product, cart and checkout).
 *
 * And runs it, one item per request:
 *
 * - item: backs up the files of a plugin, theme or core (zip) and updates
 *   it. If the update fails half way, the backup is put back right away.
 * - rollback-item: puts the backed up files back.
 * - finalize: database upgrades, rewrite rules, caches.
 *
 * The page checks ask with ?swp_check=, which bypasses page caches. Their
 * response carries the time WordPress took for the page (Server-Timing), so
 * the panel compares server time and not the network in between.
 *
 * While a run holds the lock, a must-use plugin (rescue) keeps all other
 * plugins and the theme out of the requests that roll back or restore. A
 * plugin that breaks every request after its update can still be rolled
 * back this way.
 *
 * A run with a check token (lock) puts the site into maintenance mode while
 * its items are updated: the first item writes .maintenance, finalize removes
 * it. The file lets requests through that carry the token, the cookie of the
 * page checks (CHECK_COOKIE) or the header of the panel's requests
 * (CHECK_HEADER), so the checks after each item still see the site. PHP
 * errors of requests with the cookie are counted as caused by the checks
 * (SUPPORT_WP_ERRORS_CAPTURE::is_update_check()).
 */
class SUPPORT_WP_SAFE_UPDATES {

    // Page checks of the panel; the error capture counts their errors (check_count)
    const CHECK_COOKIE = 'swp_run';
    // Requests of the panel and the admin loopback: through maintenance mode, not counted
    const CHECK_HEADER = 'X-Supra-Run';

    // First line of the .maintenance file written by a run
    const MAINTENANCE_MARKER = '// Support WP safe update run';

    const LOCK_OPTION = 'support_wp_safe_updates_lock';
    const LOCK_TTL_DEFAULT = 30 * MINUTE_IN_SECONDS;
    const LOCK_TTL_MAX = 3 * HOUR_IN_SECONDS;

    // A .maintenance file older than this is left over from a broken update
    const MAINTENANCE_STALE = 10 * MINUTE_IN_SECONDS;

    // Free space kept on top of the estimated need
    const DISK_MARGIN = 50 * MB_IN_BYTES;

    // Rough size of a core update (download, unpacked files, backup)
    const CORE_UPDATE_SIZE = 150 * MB_IN_BYTES;

    // Random candidates fetched per target, then filtered
    const TARGET_CANDIDATES = 20;

    // Multisite: home pages and content pages checked across the sites with a theme
    const MULTISITE_HOMES = 2;
    const MULTISITE_CONTENTS = 4;

    const MAX_ITEMS = 100;

    const RESCUE_FILE = 'support-wp-rescue.php';

    // Routes the rescue plugin loads without other plugins and the theme
    const RESCUE_ROUTES = '#/support-wp/v1/site/(?:updates/(?:lock|unlock|rollback-item)|backup/(?:status|db/restore-start|db/restore-step))(?:[/?&]|$)#';

    public function __construct() {
        add_filter('automatic_updater_disabled', [$this, 'pause_background_updates'], 100);

        if (isset($_GET['swp_check'])) {
            ob_start([self::class, 'server_timing']);
        }

        add_action('support_wp_deactivate', [self::class, 'remove_rescue']);
        add_action('support_wp_uninstall', [self::class, 'uninstall']);
    }

    public static function uninstall() {
        self::remove_rescue();
        delete_site_option(self::LOCK_OPTION);
    }

    /**
     * WordPress background updates (core, plugins, themes, translations)
     * must not run while the panel is updating the site.
     */
    public function pause_background_updates($disabled) {
        return self::get_active_lock() ? true : $disabled;
    }

    /**
     * Output handler of a page check: adds the time since the request started
     * and the database queries as Server-Timing header. The page is buffered
     * until WordPress is done (wp_ob_end_flush_all), so headers can still be
     * sent here.
     */
    public static function server_timing($buffer) {
        static $sent = false;

        if (!$sent && !headers_sent()) {
            global $wpdb;
            $started = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
            $duration = round((microtime(true) - $started) * 1000, 1);
            $queries = isset($wpdb->num_queries) ? (int) $wpdb->num_queries : 0;
            header('Server-Timing: wp;dur='.$duration.', db;desc="'.$queries.' queries"', false);
        }
        $sent = true;

        return $buffer;
    }

    /* Lock */

    public static function get_active_lock() {
        $lock = get_site_option(self::LOCK_OPTION);

        if (!is_array($lock) || empty($lock['run_id']) || (int) ($lock['expires_at'] ?? 0) <= time()) {
            return null;
        }

        return $lock;
    }

    /**
     * Takes the lock for a run, or extends it when the run already holds it.
     */
    public static function acquire_lock($run_id, $ttl, $check_token = null) {
        $run_id = self::sanitize_run_id($run_id);
        if ($run_id === null) {
            return new WP_Error('bad_request', 'run_id must be 1-64 characters (letters, digits, - and _)', ['status' => 400]);
        }

        if ($check_token !== null && (!is_string($check_token) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $check_token))) {
            return new WP_Error('bad_request', 'check_token must be 16-128 characters (letters, digits, - and _)', ['status' => 400]);
        }

        $ttl = is_numeric($ttl) ? (int) $ttl : self::LOCK_TTL_DEFAULT;
        $ttl = max(MINUTE_IN_SECONDS, min(self::LOCK_TTL_MAX, $ttl));

        $lock = self::get_active_lock();
        if ($lock && $lock['run_id'] !== $run_id) {
            return new WP_Error('locked', 'Another update run holds the lock', [
                'status' => 409,
                'lock'   => self::format_lock($lock),
            ]);
        }

        // A .maintenance file of an earlier run that never finished
        if (!$lock) {
            self::remove_own_maintenance_file();
        }

        $now = time();
        $token = $check_token ?? ($lock['check_token'] ?? null);
        $lock = [
            'run_id'      => $run_id,
            'acquired_at' => $lock ? (int) $lock['acquired_at'] : $now,
            'expires_at'  => $now + $ttl,
        ];
        if (is_string($token) && $token !== '') {
            $lock['check_token'] = $token;
        }
        update_site_option(self::LOCK_OPTION, $lock);

        return [
            'lock'   => self::format_lock($lock),
            'rescue' => self::install_rescue(),
        ];
    }

    /**
     * Releases the lock of a run. Releasing a lock that has already expired
     * or was never taken is not an error, so the panel can always clean up.
     *
     * The plugin snapshot (Plugins tab in the admin) belongs to the admin
     * alone; the panel compares a run with its own baseline.
     */
    public static function release_lock($run_id) {
        $run_id = self::sanitize_run_id($run_id);
        if ($run_id === null) {
            return new WP_Error('bad_request', 'run_id must be 1-64 characters (letters, digits, - and _)', ['status' => 400]);
        }

        $stored = get_site_option(self::LOCK_OPTION);
        $lock = self::get_active_lock();
        if ($lock && $lock['run_id'] !== $run_id) {
            return new WP_Error('locked', 'Another update run holds the lock', [
                'status' => 409,
                'lock'   => self::format_lock($lock),
            ]);
        }

        // A .maintenance file left by this run (or long expired) would keep the site offline
        $since = is_array($stored) && ($stored['run_id'] ?? null) === $run_id ? (int) $stored['acquired_at'] : time() - self::MAINTENANCE_STALE;
        self::remove_maintenance_file($since);
        self::remove_own_maintenance_file();

        delete_site_option(self::LOCK_OPTION);
        self::remove_rescue();

        // The software inventory events held back during the run
        SUPPORT_WP_REST::push_queued_software_inventory_soon();

        return ['released' => true];
    }

    /**
     * The lock of the run, for every step that changes the site.
     */
    private static function require_lock($run_id) {
        $run_id = self::sanitize_run_id($run_id);
        if ($run_id === null) {
            return new WP_Error('bad_request', 'run_id must be 1-64 characters (letters, digits, - and _)', ['status' => 400]);
        }

        $lock = self::get_active_lock();
        if (!$lock || $lock['run_id'] !== $run_id) {
            return new WP_Error('not_locked', 'This run does not hold the lock', [
                'status' => 409,
                'lock'   => self::format_lock($lock),
            ]);
        }

        return $run_id;
    }

    /**
     * Removes .maintenance if it was written since $since: WordPress writes
     * it during core updates and leaves it behind when an update breaks.
     */
    private static function remove_maintenance_file($since) {
        $file = ABSPATH . '.maintenance';

        if (file_exists($file) && ((int) filemtime($file) >= $since - 5 || time() - (int) filemtime($file) > self::MAINTENANCE_STALE)) {
            @unlink($file);
        }
    }

    /* Maintenance mode of a run */

    // The check token of the running run, null without a run or for runs without one
    public static function check_token() {
        $lock = self::get_active_lock();

        return $lock && is_string($lock['check_token'] ?? null) && $lock['check_token'] !== '' ? $lock['check_token'] : null;
    }

    // Header for requests of the site to itself (admin loopback) while a run holds the lock
    public static function check_headers() {
        $token = self::check_token();

        return $token ? [self::CHECK_HEADER => $token] : [];
    }

    /**
     * Writes .maintenance (or renews its time, WordPress ignores it after
     * 10 minutes). Visitors get the maintenance page of WordPress (503),
     * requests with the token of the run go through. Returns false for a
     * run without a check token or when the file cannot be written.
     */
    private static function write_maintenance_file() {
        $token = self::check_token();
        if ($token === null) {
            return false;
        }

        $hash = hash('sha256', $token);
        $server_key = 'HTTP_' . strtoupper(str_replace('-', '_', self::CHECK_HEADER));

        // Included by wp_is_maintenance_mode() before anything else is loaded: plain PHP only
        $code = "<?php\n"
            . self::MAINTENANCE_MARKER . " (written " . gmdate('c') . ", removed after the last item)\n"
            . '$support_wp_run = $_COOKIE[' . var_export(self::CHECK_COOKIE, true) . '] ?? $_SERVER[' . var_export($server_key, true) . "] ?? '';\n"
            . '$upgrading = is_string($support_wp_run) && hash_equals(' . var_export($hash, true) . ", hash('sha256', \$support_wp_run)) ? 0 : " . time() . ";\n"
            . "unset(\$support_wp_run);\n";

        return file_put_contents(ABSPATH . '.maintenance', $code) !== false;
    }

    private static function is_own_maintenance_file() {
        $file = ABSPATH . '.maintenance';
        if (!file_exists($file)) {
            return false;
        }

        $head = (string) @file_get_contents($file, false, null, 0, 200);

        return strpos($head, self::MAINTENANCE_MARKER) !== false;
    }

    private static function remove_own_maintenance_file() {
        if (self::is_own_maintenance_file()) {
            @unlink(ABSPATH . '.maintenance');
        }
    }

    /* Rescue */

    /**
     * Writes the rescue must-use plugin. Returns whether it is in place;
     * without it a run still works, but a plugin that breaks every request
     * cannot be rolled back from the panel.
     */
    public static function install_rescue() {
        if (!defined('WPMU_PLUGIN_DIR')) {
            return false;
        }

        if (!is_dir(WPMU_PLUGIN_DIR) && !wp_mkdir_p(WPMU_PLUGIN_DIR)) {
            return false;
        }

        $own = plugin_basename(SUPPORT_WP_DIR . '/support-wp.php');
        $code = <<<'PHP'
<?php
/*
 * Plugin Name: Support WP Rescue
 * Description: Written by Support WP while the panel updates this site and removed afterwards. Loads the rollback and restore requests of the panel without other plugins and the theme.
 */

if (!defined('ABSPATH')) { exit; }

(function () {
    $own = %OWN%;
    $uri = rawurldecode((string) ($_SERVER['REQUEST_URI'] ?? ''));

    if (!preg_match(%ROUTES%, $uri)) {
        return;
    }

    $plugins = fn($active) => in_array($own, (array) $active, true) ? [$own] : [];
    $sitewide = fn($active) => isset(((array) $active)[$own]) ? [$own => ((array) $active)[$own]] : [];
    $no_theme = fn() => WP_CONTENT_DIR . '/support-wp-rescue-no-theme';

    add_filter('option_active_plugins', $plugins, PHP_INT_MAX);
    add_filter('site_option_active_sitewide_plugins', $sitewide, PHP_INT_MAX);
    add_filter('template_directory', $no_theme, PHP_INT_MAX);
    add_filter('stylesheet_directory', $no_theme, PHP_INT_MAX);

    // Only while plugins and theme load: later reads see the real values
    add_action('plugins_loaded', function () use ($plugins, $sitewide) {
        remove_filter('option_active_plugins', $plugins, PHP_INT_MAX);
        remove_filter('site_option_active_sitewide_plugins', $sitewide, PHP_INT_MAX);
    }, PHP_INT_MIN);

    add_action('after_setup_theme', function () use ($no_theme) {
        remove_filter('template_directory', $no_theme, PHP_INT_MAX);
        remove_filter('stylesheet_directory', $no_theme, PHP_INT_MAX);
    }, PHP_INT_MIN);
})();

PHP;

        $code = str_replace(
            ['%OWN%', '%ROUTES%'],
            [var_export($own, true), var_export(self::RESCUE_ROUTES, true)],
            $code
        );

        $file = WPMU_PLUGIN_DIR . '/' . self::RESCUE_FILE;
        if (file_exists($file) && file_get_contents($file) === $code) {
            return true;
        }

        return file_put_contents($file, $code) !== false;
    }

    public static function remove_rescue() {
        if (defined('WPMU_PLUGIN_DIR') && file_exists(WPMU_PLUGIN_DIR . '/' . self::RESCUE_FILE)) {
            @unlink(WPMU_PLUGIN_DIR . '/' . self::RESCUE_FILE);
        }
    }

    private static function sanitize_run_id($run_id) {
        return is_string($run_id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $run_id) ? $run_id : null;
    }

    private static function format_lock($lock) {
        if (!$lock) {
            return null;
        }

        return [
            'run_id'      => $lock['run_id'],
            'acquired_at' => gmdate('c', (int) $lock['acquired_at']),
            'expires_at'  => gmdate('c', (int) $lock['expires_at']),
        ];
    }

    /* State */

    public static function state() {
        return [
            'generated_at'   => gmdate('c'),
            'plugin_version' => SUPPORT_WP_VERSION,
            'multisite'      => is_multisite(),
            'php_version'    => PHP_VERSION,
            'wp_version'     => get_bloginfo('version'),
            'core'           => SUPPORT_WP_REST::get_site_core(),
            'plugins'        => SUPPORT_WP_REST::get_site_plugins(),
            'themes'         => SUPPORT_WP_REST::get_site_themes(),
            'active_theme'   => [
                'stylesheet' => get_stylesheet(),
                'template'   => get_template(),
            ],
            'lock'           => self::format_lock(self::get_active_lock()),
        ];
    }

    /* Preflight */

    /**
     * Checks the site and the planned items before a run. Nothing is
     * changed. Each check has a status: ok, warning (the run may go on) or
     * error (the run must not start). Items that cannot be updated are
     * reported per item, so the panel can skip them and update the rest.
     *
     * $items: [{type: plugin|theme|core, slug, version?}]. For plugins, slug
     * is the plugin file (e.g. "akismet/akismet.php"); version is the target
     * version the panel expects, if any. $run_id is the run that will hold
     * the lock; a lock held by another run is an error.
     *
     * The response lists all offered updates as well (offered), so the panel
     * can add those of its plan and check them in a second call without
     * $refresh (the versions were just asked for).
     */
    public static function preflight($items, $run_id = null, $refresh = true) {
        if (!is_array($items) || !array_is_list($items)) {
            return new WP_Error('bad_request', 'items must be a list', ['status' => 400]);
        }

        if (count($items) > self::MAX_ITEMS) {
            return new WP_Error('bad_request', 'At most ' . self::MAX_ITEMS . ' items per request', ['status' => 400]);
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';

        // The versions offered now: the run updates to the newest, not to what the panel knew
        if ($refresh) {
            SUPPORT_WP_REST::refresh_update_checks();
        }

        $parsed = [];
        foreach ($items as $index => $item) {
            $parsed_item = self::parse_item($item);
            if (is_wp_error($parsed_item)) {
                return new WP_Error('bad_request', 'Item ' . ($index + 1) . ': ' . $parsed_item->get_error_message(), ['status' => 400]);
            }
            $parsed[] = $parsed_item;
        }

        // Plugins and themes that need a newer WordPress can still be updated
        // after a core update in the same run
        $with_core = in_array('core', array_column($parsed, 'type'), true);
        $item_results = array_map(fn($item) => self::check_item($item, $with_core), $parsed);

        $checks = [
            self::check_lock(is_string($run_id) ? $run_id : null),
            self::check_extensions(),
            self::check_rescue(),
            self::check_filesystem($parsed),
            self::check_maintenance_file(),
            self::check_updater_locks(),
            self::check_disk_space($item_results),
            self::check_admin_loopback(),
        ];

        $ok = true;
        foreach ($checks as $check) {
            if ($check['status'] === 'error') {
                $ok = false;
            }
        }

        return [
            'ok'       => $ok,
            'checks'   => $checks,
            'items'    => array_map(function ($result) {
                unset($result['size']);
                return $result;
            }, $item_results),
            'database' => [
                'size' => self::get_database_size(),
            ],
            'lock'     => self::format_lock(self::get_active_lock()),
            'offered'  => self::offered_updates(),
        ];
    }

    /**
     * Every update WordPress offers now, except those disabled on the site:
     * [{type, slug, name, new_version}], slug as an item takes it.
     */
    private static function offered_updates() {
        $offered = [];

        foreach (get_plugin_updates() as $file => $plugin) {
            if (!SUPPORT_WP_REST::is_software_update_disabled('plugin', $file)) {
                $offered[] = [
                    'type'        => 'plugin',
                    'slug'        => $file,
                    'name'        => $plugin->Name ?? $file,
                    'new_version' => $plugin->update->new_version ?? null,
                ];
            }
        }

        foreach (get_theme_updates() as $slug => $theme) {
            if (!SUPPORT_WP_REST::is_software_update_disabled('theme', $slug)) {
                $offered[] = [
                    'type'        => 'theme',
                    'slug'        => $slug,
                    'name'        => $theme->get('Name') ?: $slug,
                    'new_version' => $theme->update['new_version'] ?? null,
                ];
            }
        }

        $core = SUPPORT_WP_REST::get_core_inventory_item();
        if (!empty($core['update_available']) && empty($core['update_disabled'])) {
            $offered[] = [
                'type'        => 'core',
                'slug'        => 'wordpress-core',
                'name'        => 'WordPress',
                'new_version' => $core['latest_version'],
            ];
        }

        return $offered;
    }

    private static function parse_item($item) {
        if (!is_array($item)) {
            return new WP_Error('bad_request', 'must be an object');
        }

        $type = $item['type'] ?? null;
        if (!in_array($type, ['plugin', 'theme', 'core'], true)) {
            return new WP_Error('bad_request', 'type must be plugin, theme or core');
        }

        $slug = $type === 'core' ? 'wordpress-core' : ($item['slug'] ?? null);
        if (!is_string($slug) || $slug === '' || strlen($slug) > 200 || str_contains($slug, '..')) {
            return new WP_Error('bad_request', 'slug is missing or invalid');
        }

        if ($type === 'plugin' && !preg_match('/^[A-Za-z0-9._\/-]+\.php$/', $slug)) {
            return new WP_Error('bad_request', 'slug of a plugin must be its plugin file');
        }

        if ($type === 'theme' && !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
            return new WP_Error('bad_request', 'slug of a theme must be its directory name');
        }

        $version = $item['version'] ?? null;
        if ($version !== null && (!is_string($version) || $version === '' || strlen($version) > 50)) {
            return new WP_Error('bad_request', 'version must be a string');
        }

        return [
            'type'    => $type,
            'slug'    => $slug,
            'version' => $version,
        ];
    }

    /**
     * Whether a single item can be updated: installed, update offered with
     * a package, not disabled, compatible with this PHP and WordPress.
     */
    private static function check_item($item, $with_core) {
        $result = [
            'type'            => $item['type'],
            'slug'            => $item['slug'],
            'status'          => 'ok',
            'reasons'         => [],
            'current_version' => null,
            'new_version'     => null,
            'requires_php'    => null,
            'requires_wp'     => null,
            'tested_wp'       => null,
            'is_major'        => false,
            'is_active'       => false,
            'size'            => 0,
        ];

        if ($item['type'] === 'plugin') {
            $result = self::check_plugin_item($item, $result);
        } elseif ($item['type'] === 'theme') {
            $result = self::check_theme_item($item, $result);
        } else {
            $result = self::check_core_item($item, $result);
        }

        if ($result['status'] === 'ok' && $item['version'] !== null && $result['new_version'] !== null && $item['version'] !== $result['new_version']) {
            $result['status'] = 'warning';
            $result['reasons'][] = 'version_changed';
        }

        if ($result['status'] !== 'error' && $result['requires_php'] && version_compare(PHP_VERSION, $result['requires_php'], '<')) {
            $result['status'] = 'error';
            $result['reasons'][] = 'requires_php';
        }

        if ($result['status'] !== 'error' && $item['type'] !== 'core' && $result['requires_wp'] && version_compare(get_bloginfo('version'), $result['requires_wp'], '<')) {
            // With a core update in the run, the panel updates core first
            $result['status'] = $with_core ? 'warning' : 'error';
            $result['reasons'][] = 'requires_wp';
        }

        if ($result['status'] === 'ok' && $result['tested_wp'] && version_compare(self::major_wp_version(get_bloginfo('version')), self::major_wp_version($result['tested_wp']), '>')) {
            $result['status'] = 'warning';
            $result['reasons'][] = 'not_tested_with_wp';
        }

        return $result;
    }

    private static function check_plugin_item($item, $result) {
        $file = $item['slug'];
        $plugins = get_plugins();

        if (!isset($plugins[$file])) {
            $result['status'] = 'error';
            $result['reasons'][] = 'not_installed';
            return $result;
        }

        $result['current_version'] = $plugins[$file]['Version'] ?? null;
        $result['is_active'] = is_plugin_active($file);
        $result['is_major'] = SUPPORT_WP_REST::is_major_plugin($file);
        $result['size'] = self::path_size(self::plugin_path($file));

        // The panel updates this plugin itself (plugin packages)
        if ($file === plugin_basename(SUPPORT_WP_DIR . '/support-wp.php')) {
            $result['status'] = 'error';
            $result['reasons'][] = 'managed_by_panel';
            return $result;
        }

        if (SUPPORT_WP_REST::is_software_update_disabled('plugin', $file)) {
            $result['status'] = 'error';
            $result['reasons'][] = 'update_disabled';
            return $result;
        }

        $transient = get_site_transient('update_plugins');
        $update = is_object($transient) && isset($transient->response[$file]) ? $transient->response[$file] : null;

        if (!$update) {
            $result['status'] = 'error';
            $result['reasons'][] = 'no_update';
            return $result;
        }

        $result['new_version'] = $update->new_version ?? null;
        $result['requires_php'] = !empty($update->requires_php) ? (string) $update->requires_php : null;
        $result['requires_wp'] = !empty($update->requires) ? (string) $update->requires : null;
        $result['tested_wp'] = !empty($update->tested) ? (string) $update->tested : null;

        if (empty($update->package)) {
            // Usually a premium plugin without a valid license
            $result['status'] = 'error';
            $result['reasons'][] = 'no_package';
        } elseif (self::is_expired_package($update->package)) {
            $result['status'] = 'error';
            $result['reasons'][] = 'license_expired';
        }

        return $result;
    }

    /**
     * WooCommerce.com extensions with an expired subscription: the WooCommerce
     * helper offers the update with a placeholder package and refuses the
     * download (woocommerce_subscription_expired).
     */
    private static function is_expired_package($package) {
        return is_string($package) && strpos($package, 'woocommerce-com-expired-') === 0;
    }

    private static function check_theme_item($item, $result) {
        $slug = $item['slug'];
        $theme = wp_get_theme($slug);

        if (!$theme->exists()) {
            $result['status'] = 'error';
            $result['reasons'][] = 'not_installed';
            return $result;
        }

        $result['current_version'] = $theme->get('Version') ?: null;
        $result['is_active'] = $slug === get_stylesheet() || $slug === get_template();
        $result['size'] = self::path_size($theme->get_stylesheet_directory());

        if (SUPPORT_WP_REST::is_software_update_disabled('theme', $slug)) {
            $result['status'] = 'error';
            $result['reasons'][] = 'update_disabled';
            return $result;
        }

        $transient = get_site_transient('update_themes');
        $update = is_object($transient) && isset($transient->response[$slug]) ? (array) $transient->response[$slug] : null;

        if (!$update) {
            $result['status'] = 'error';
            $result['reasons'][] = 'no_update';
            return $result;
        }

        $result['new_version'] = $update['new_version'] ?? null;
        $result['requires_php'] = !empty($update['requires_php']) ? (string) $update['requires_php'] : null;
        $result['requires_wp'] = !empty($update['requires']) ? (string) $update['requires'] : null;

        if (empty($update['package'])) {
            $result['status'] = 'error';
            $result['reasons'][] = 'no_package';
        } elseif (self::is_expired_package($update['package'])) {
            $result['status'] = 'error';
            $result['reasons'][] = 'license_expired';
        }

        return $result;
    }

    private static function check_core_item($item, $result) {
        $result['current_version'] = get_bloginfo('version');
        $result['is_active'] = true;
        $result['size'] = self::CORE_UPDATE_SIZE;

        if (SUPPORT_WP_REST::is_core_update_disabled()) {
            $result['status'] = 'error';
            $result['reasons'][] = 'update_disabled';
            return $result;
        }

        $update = null;
        foreach ((array) get_core_updates() as $candidate) {
            if (!empty($candidate->response) && $candidate->response === 'upgrade') {
                $update = $candidate;
                break;
            }
        }

        if (!$update) {
            $result['status'] = 'error';
            $result['reasons'][] = 'no_update';
            return $result;
        }

        $result['new_version'] = $update->current ?? null;
        $result['requires_php'] = !empty($update->php_version) ? (string) $update->php_version : null;
        $result['is_major'] = $result['new_version'] !== null
            && self::major_wp_version($result['new_version']) !== self::major_wp_version($result['current_version']);

        if (empty($update->packages->full) && empty($update->download)) {
            $result['status'] = 'error';
            $result['reasons'][] = 'no_package';
        }

        return $result;
    }

    // "6.8.1" -> "6.8"
    private static function major_wp_version($version) {
        $parts = explode('.', (string) $version);
        return $parts[0] . '.' . ($parts[1] ?? '0');
    }

    private static function check_lock($run_id) {
        $lock = self::get_active_lock();
        $foreign = $lock && $lock['run_id'] !== $run_id;

        return [
            'key'     => 'lock',
            'status'  => $foreign ? 'error' : 'ok',
            'message' => $lock ? ($foreign ? 'Another update run holds the lock: ' : 'Held by run ') . $lock['run_id'] : 'Not held',
            'data'    => ['lock' => self::format_lock($lock)],
        ];
    }

    // Backups need ZipArchive (files) and zlib (database)
    private static function check_extensions() {
        $missing = [];
        if (!class_exists('ZipArchive')) {
            $missing[] = 'zip';
        }
        if (!function_exists('gzopen')) {
            $missing[] = 'zlib';
        }

        return [
            'key'     => 'extensions',
            'status'  => $missing ? 'error' : 'ok',
            'message' => $missing ? 'Missing PHP extensions: ' . implode(', ', $missing) : 'Available',
            'data'    => ['missing' => $missing],
        ];
    }

    private static function check_rescue() {
        $dir = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : '';
        $writable = $dir !== '' && (is_dir($dir) ? wp_is_writable($dir) : wp_is_writable(dirname($dir)));

        return [
            'key'     => 'rescue',
            'status'  => $writable ? 'ok' : 'warning',
            'message' => $writable
                ? 'The rescue plugin can be written'
                : 'mu-plugins is not writable: a plugin that breaks every request cannot be rolled back from the panel',
            'data'    => ['writable' => $writable],
        ];
    }

    /**
     * Updates need direct file access (no FTP credentials) and write access
     * to the folders they replace and to uploads (backups).
     */
    private static function check_filesystem($items) {
        $method = get_filesystem_method();

        if ($method !== 'direct') {
            return [
                'key'     => 'filesystem',
                'status'  => 'error',
                'message' => 'The site cannot write files directly (filesystem method ' . $method . ')',
                'data'    => ['method' => $method],
            ];
        }

        $uploads = wp_upload_dir(null, false);
        $paths = [
            'wp-content' => WP_CONTENT_DIR,
            'uploads'    => $uploads['basedir'] ?? '',
            'upgrade'    => WP_CONTENT_DIR . '/upgrade',
        ];

        $types = array_unique(array_column($items, 'type'));
        if (in_array('plugin', $types, true)) {
            $paths['plugins'] = WP_PLUGIN_DIR;
        }
        if (in_array('theme', $types, true)) {
            $paths['themes'] = get_theme_root();
        }
        if (in_array('core', $types, true)) {
            $paths['wordpress'] = ABSPATH;
            $paths['wp-admin'] = ABSPATH . 'wp-admin';
            $paths['wp-includes'] = ABSPATH . WPINC;
        }

        $not_writable = [];
        foreach ($paths as $key => $path) {
            // The upgrade folder is created by WordPress when missing
            if ($key === 'upgrade' && !file_exists($path)) {
                continue;
            }

            if ($path === '' || !wp_is_writable($path)) {
                $not_writable[] = $key;
            }
        }

        return [
            'key'     => 'filesystem',
            'status'  => $not_writable ? 'error' : 'ok',
            'message' => $not_writable ? 'Not writable: ' . implode(', ', $not_writable) : 'Writable',
            'data'    => ['method' => $method, 'not_writable' => $not_writable],
        ];
    }

    /**
     * WordPress puts the site into maintenance mode with a .maintenance file
     * during updates. A fresh one means an update is running; an old one was
     * left behind by a broken update and keeps the site offline.
     */
    private static function check_maintenance_file() {
        $file = ABSPATH . '.maintenance';

        if (!file_exists($file)) {
            return [
                'key'     => 'maintenance_file',
                'status'  => 'ok',
                'message' => 'No .maintenance file',
                'data'    => ['exists' => false],
            ];
        }

        $age = time() - (int) filemtime($file);
        $stale = $age > self::MAINTENANCE_STALE;

        // Written by the run that holds the lock now
        if (self::is_own_maintenance_file() && self::check_token() !== null && !$stale) {
            return [
                'key'     => 'maintenance_file',
                'status'  => 'ok',
                'message' => 'Maintenance mode of this run',
                'data'    => ['exists' => true, 'age' => $age, 'stale' => false, 'own' => true],
            ];
        }

        return [
            'key'     => 'maintenance_file',
            'status'  => 'error',
            'message' => $stale ? 'A .maintenance file from a broken update is left over' : 'An update is running right now',
            'data'    => ['exists' => true, 'age' => $age, 'stale' => $stale],
        ];
    }

    /**
     * Locks WordPress itself takes while updating core or running background
     * updates.
     */
    private static function check_updater_locks() {
        $held = [];

        foreach (['core_updater.lock', 'auto_updater.lock'] as $option) {
            $since = (int) get_option($option, 0);

            // WordPress releases these locks after 15 minutes at the latest
            if ($since > 0 && time() - $since < 15 * MINUTE_IN_SECONDS) {
                $held[] = $option;
            }
        }

        return [
            'key'     => 'updater_locks',
            'status'  => $held ? 'error' : 'ok',
            'message' => $held ? 'WordPress is updating right now: ' . implode(', ', $held) : 'Not held',
            'data'    => ['held' => $held],
        ];
    }

    /**
     * Premium plugins are checked and updated in the admin of the site
     * (loopback to admin-ajax.php). Without it they may be missing from the
     * offered updates or fail to download.
     */
    private static function check_admin_loopback() {
        $working = SUPPORT_WP_ADMIN_LOOPBACK::is_working();
        $status = SUPPORT_WP_ADMIN_LOOPBACK::status();

        return [
            'key'     => 'admin_loopback',
            'status'  => $working ? 'ok' : 'warning',
            'message' => $working
                ? 'The admin of the site can be reached'
                : 'The admin of the site cannot be reached: updates of premium plugins may be missing or fail' . (!empty($status['error']) ? ' (' . $status['error'] . ')' : ''),
            'data'    => [
                'working'   => $working,
                'ok_at'     => !empty($status['ok_at']) ? gmdate('c', (int) $status['ok_at']) : null,
                'failed_at' => !empty($status['failed_at']) ? gmdate('c', (int) $status['failed_at']) : null,
                'premium'   => [
                    'plugins' => array_keys(SUPPORT_WP_ADMIN_LOOPBACK::premium_updates('plugin')),
                    'themes'  => array_keys(SUPPORT_WP_ADMIN_LOOPBACK::premium_updates('theme')),
                ],
            ],
        ];
    }

    /**
     * Free space for the database export, the backup copy of each item and
     * its download. Unknown free space is a warning, not an error: many
     * hosts disable disk_free_space().
     */
    private static function check_disk_space($item_results) {
        $database_size = self::get_database_size();

        $items_size = 0;
        foreach ($item_results as $result) {
            if ($result['status'] !== 'error') {
                // Backup copy and the unpacked download
                $items_size += 2 * (int) $result['size'];
            }
        }

        $required = (int) $database_size + $items_size + self::DISK_MARGIN;
        $free = function_exists('disk_free_space') ? @disk_free_space(WP_CONTENT_DIR) : false;

        if ($free === false) {
            return [
                'key'     => 'disk_space',
                'status'  => 'warning',
                'message' => 'Free disk space is unknown',
                'data'    => ['free' => null, 'required' => $required],
            ];
        }

        $free = (int) $free;

        return [
            'key'     => 'disk_space',
            'status'  => $free >= $required ? 'ok' : 'error',
            'message' => $free >= $required
                ? size_format($free) . ' free'
                : 'Not enough free disk space: ' . size_format($free) . ' free, ' . size_format($required) . ' needed',
            'data'    => ['free' => $free, 'required' => $required],
        ];
    }

    /**
     * Size of this site's tables in bytes (data and indexes), the upper
     * bound of an uncompressed export.
     */
    public static function get_database_size() {
        global $wpdb;

        $size = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s",
            DB_NAME,
            $wpdb->esc_like($wpdb->base_prefix) . '%'
        ));

        return $size === null ? null : (int) $size;
    }

    private static function plugin_path($file) {
        $dir = dirname($file);
        return $dir === '.' ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . $dir;
    }

    private static function path_size($path) {
        if (is_file($path)) {
            return (int) filesize($path);
        }

        if (!is_dir($path)) {
            return 0;
        }

        $size = 0;
        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                }
            }
        } catch (Throwable $e) {
            // Unreadable folders count with what was read so far
        }

        return $size;
    }

    /* Run */

    /**
     * Updates one item. Its files are zipped first. If the update fails and
     * left the files changed, the zip is put back right away.
     *
     * The response says whether the item was updated (ok). Plugins stay
     * active while their files are swapped (upgrade_plugin).
     */
    public static function update_item($run_id, $item) {
        $run_id = self::require_lock($run_id);
        if (is_wp_error($run_id)) {
            return $run_id;
        }

        $parsed = self::parse_item($item);
        if (is_wp_error($parsed)) {
            return new WP_Error('bad_request', $parsed->get_error_message(), ['status' => 400]);
        }

        self::load_upgrader();

        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('updates_filesystem', 'The site cannot write files directly (FTP credentials required)', ['status' => 409]);
        }

        // The preflight asked the update servers and the upgraders keep their answer
        // (clear_update_cache false): asked again only when the offer is missing or
        // not the approved version, and always for core
        $check = $parsed['type'] === 'core' ? null : self::check_item($parsed, false);
        if (!$check || $check['status'] === 'error' || ($parsed['version'] !== null && $check['new_version'] !== $parsed['version'])) {
            if ($parsed['type'] === 'plugin') {
                wp_update_plugins();
            } elseif ($parsed['type'] === 'theme') {
                wp_update_themes();
            } else {
                wp_version_check();
            }

            $check = self::check_item($parsed, false);
        }
        if ($check['status'] === 'error') {
            return new WP_Error('item_not_updatable', 'The item cannot be updated: ' . implode(', ', $check['reasons']), [
                'status' => 409,
                'item'   => self::item_payload($check),
            ]);
        }

        // The panel approved this version; a newer release is a new decision
        if ($parsed['version'] !== null && $check['new_version'] !== $parsed['version']) {
            return new WP_Error('version_changed', 'The offered version is ' . $check['new_version'] . ', not ' . $parsed['version'], [
                'status' => 409,
                'item'   => self::item_payload($check),
            ]);
        }

        $network_active = $parsed['type'] === 'plugin' && is_multisite() && is_plugin_active_for_network($parsed['slug']);

        $backup = SUPPORT_WP_SAFE_UPDATES_BACKUP::backup_item($run_id, $parsed, $check['current_version'], $check['is_active'], $network_active);
        if (is_wp_error($backup)) {
            return $backup;
        }

        $started = time();
        @set_time_limit(600);
        wp_raise_memory_limit('admin');

        // Visitors stay out while the files are swapped (until finalize)
        $maintenance = self::write_maintenance_file();

        $messages = [];
        if ($parsed['type'] !== 'core' && SUPPORT_WP_ADMIN_LOOPBACK::is_premium_update($parsed['type'], $parsed['slug']) && SUPPORT_WP_ADMIN_LOOPBACK::is_working()) {
            // Premium updaters (download, license) are loaded in the admin only
            $result = self::run_upgrader_in_admin($parsed, $check['new_version'], $messages);
        } else {
            $result = self::run_upgrader($parsed, $check['new_version'], $messages);
        }

        if ($maintenance) {
            // A core update writes and removes its own .maintenance: ours goes back in place
            self::write_maintenance_file();
        } else {
            self::remove_maintenance_file($started);
        }

        $version = self::installed_version($parsed);

        if (is_wp_error($result)) {
            $status = 'failed';
            $rollback_error = null;

            // WordPress restores its own temporary backup in most cases; if the files still changed, ours goes back
            if ($version !== $check['current_version']) {
                $restored = SUPPORT_WP_SAFE_UPDATES_BACKUP::restore_item($run_id, $parsed);
                $status = is_wp_error($restored) ? 'failed_broken' : 'failed_restored';
                $rollback_error = is_wp_error($restored) ? $restored->get_error_message() : null;
                $version = self::installed_version($parsed);
            }

            SUPPORT_WP_SAFE_UPDATES_BACKUP::update_item_entry($run_id, $parsed, ['status' => $status, 'error' => $result->get_error_message()]);

            return [
                'ok'             => false,
                'status'         => $status,
                'error'          => $result->get_error_message(),
                // Code of WordPress or the vendor (e.g. woocommerce_subscription_expired): the panel tells the causes apart by it
                'error_code'     => (string) $result->get_error_code(),
                'rollback_error' => $rollback_error,
                'from_version'   => $check['current_version'],
                'version'        => $version,
                'was_active'     => $check['is_active'],
                'active'         => self::is_item_active($parsed),
                'messages'       => $messages,
            ];
        }

        $active = self::is_item_active($parsed);

        SUPPORT_WP_SAFE_UPDATES_BACKUP::update_item_entry($run_id, $parsed, ['status' => 'updated', 'to_version' => $version]);

        return [
            'ok'               => true,
            'status'           => 'updated',
            'from_version'     => $check['current_version'],
            'version'          => $version,
            'expected_version' => $check['new_version'],
            'was_active'       => $check['is_active'],
            'active'           => $active,
            'messages'         => $messages,
        ];
    }

    private static function item_payload($check) {
        unset($check['size']);
        return $check;
    }

    private static function load_upgrader() {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    }

    private static function run_upgrader($item, $new_version, &$messages) {
        $skin = new WP_Ajax_Upgrader_Skin();

        // Upgraders and update_core() may print; the REST response must stay clean
        ob_start();

        try {
            if ($item['type'] === 'plugin') {
                $result = self::upgrade_plugin($skin, $item['slug']);
            } elseif ($item['type'] === 'theme') {
                $result = (new Theme_Upgrader($skin))->upgrade($item['slug'], ['clear_update_cache' => false]);
            } else {
                $update = find_core_update($new_version, get_locale());
                if (!$update) {
                    foreach ((array) get_core_updates() as $candidate) {
                        if (($candidate->current ?? null) === $new_version) {
                            $update = $candidate;
                            break;
                        }
                    }
                }

                $result = $update
                    ? (new Core_Upgrader($skin))->upgrade($update)
                    : new WP_Error('no_update', 'The core update ' . $new_version . ' is not offered');
            }
        } catch (Throwable $e) {
            $result = new WP_Error('update_exception', $e->getMessage());
        } finally {
            ob_end_clean();
        }

        $messages = array_values(array_filter(array_map(
            fn($message) => trim(wp_strip_all_tags((string) $message)),
            (array) $skin->get_upgrade_messages()
        )));

        if (is_wp_error($result)) {
            return $result;
        }

        $errors = $skin->get_errors();
        if ($result === false || $result === null || (is_wp_error($errors) && $errors->has_errors())) {
            $has_errors = is_wp_error($errors) && $errors->has_errors();
            $message = $has_errors ? $errors->get_error_message() : 'The update did not complete';
            return new WP_Error($has_errors && $errors->get_error_code() ? $errors->get_error_code() : 'update_failed', $message);
        }

        return true;
    }

    /**
     * Swaps the files of a plugin like the update in the admin does
     * (wp_ajax_update_plugin): bulk_upgrade() leaves the plugin active.
     * upgrade() would deactivate it first, and a theme or plugin that calls
     * its functions without checking would then break every request, also
     * the one that should activate it again.
     */
    private static function upgrade_plugin($skin, $slug) {
        // The offered updates stay for the next items of the run (finalize asks again)
        $result = (new Plugin_Upgrader($skin))->bulk_upgrade([$slug], ['clear_update_cache' => false]);

        if ($result === false || is_wp_error($result)) {
            return $result;
        }
        if (is_wp_error($skin->result)) {
            return $skin->result;
        }

        $plugin = is_array($result) ? ($result[$slug] ?? null) : null;
        if (is_wp_error($plugin)) {
            return $plugin;
        }
        // true: no update was offered; null/false: the upgrader stopped
        if (!is_array($plugin)) {
            return new WP_Error('update_failed', $plugin === true ? 'No update was offered for this plugin' : 'The update did not complete');
        }

        return $plugin;
    }

    /**
     * Runs the upgrader in the admin of the site (SUPPORT_WP_ADMIN_LOOPBACK).
     * Backup, rollback and the checks stay in this request.
     */
    private static function run_upgrader_in_admin($item, $new_version, &$messages) {
        $answer = SUPPORT_WP_ADMIN_LOOPBACK::run('upgrade', [
            'item'        => $item,
            'new_version' => $new_version,
        ], SUPPORT_WP_ADMIN_LOOPBACK::UPGRADE_TIMEOUT);

        if (is_wp_error($answer)) {
            return $answer;
        }

        $messages = array_values(array_filter((array) ($answer['messages'] ?? []), 'is_string'));

        return !empty($answer['ok'])
            ? true
            : new WP_Error(
                !empty($answer['error_code']) && is_string($answer['error_code']) ? $answer['error_code'] : 'update_failed',
                (string) ($answer['error'] ?? 'The update did not complete')
            );
    }

    /**
     * The upgrade task of the admin loopback: runs the upgrader in this
     * (admin) request and answers with its result.
     */
    public static function upgrade_here($item, $new_version) {
        $parsed = self::parse_item($item);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        self::load_upgrader();

        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('updates_filesystem', 'The site cannot write files directly (FTP credentials required)');
        }

        @set_time_limit(600);
        wp_raise_memory_limit('admin');

        $messages = [];
        $result = self::run_upgrader($parsed, is_string($new_version) ? $new_version : null, $messages);

        return [
            'ok'       => !is_wp_error($result),
            'error'      => is_wp_error($result) ? $result->get_error_message() : null,
            'error_code' => is_wp_error($result) ? (string) $result->get_error_code() : null,
            'messages'   => $messages,
        ];
    }

    // Version as installed on disk now, not as loaded into this request
    private static function installed_version($item) {
        if ($item['type'] === 'plugin') {
            $file = WP_PLUGIN_DIR . '/' . $item['slug'];
            if (!file_exists($file)) {
                return null;
            }
            $version = get_file_data($file, ['Version' => 'Version'])['Version'] ?? '';
        } elseif ($item['type'] === 'theme') {
            $file = get_theme_root($item['slug']) . '/' . $item['slug'] . '/style.css';
            if (!file_exists($file)) {
                return null;
            }
            $version = get_file_data($file, ['Version' => 'Version'])['Version'] ?? '';
        } else {
            $contents = (string) @file_get_contents(ABSPATH . WPINC . '/version.php');
            $version = preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $contents, $match) ? $match[1] : '';
        }

        $version = trim((string) $version);

        return $version === '' ? null : $version;
    }

    private static function is_item_active($item) {
        if ($item['type'] === 'plugin') {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            return is_plugin_active($item['slug']) || (is_multisite() && is_plugin_active_for_network($item['slug']));
        }

        if ($item['type'] === 'theme') {
            return $item['slug'] === get_stylesheet() || $item['slug'] === get_template();
        }

        return true;
    }

    /**
     * Puts the files of an item back as they were before the run. The
     * activation of plugins is not touched.
     */
    public static function rollback_item($run_id, $item) {
        $run_id = self::require_lock($run_id);
        if (is_wp_error($run_id)) {
            return $run_id;
        }

        $parsed = self::parse_item($item);
        if (is_wp_error($parsed)) {
            return new WP_Error('bad_request', $parsed->get_error_message(), ['status' => 400]);
        }

        $entry = SUPPORT_WP_SAFE_UPDATES_BACKUP::get_item_entry($run_id, $parsed);
        if (is_wp_error($entry)) {
            return $entry;
        }
        if (!$entry) {
            return new WP_Error('not_found', 'This item has no backup in this run', ['status' => 404]);
        }

        // Also after finalize (rollback of the whole run): until the lock is released
        self::write_maintenance_file();

        $restored = SUPPORT_WP_SAFE_UPDATES_BACKUP::restore_item($run_id, $parsed);
        if (is_wp_error($restored)) {
            return $restored;
        }

        $active = self::is_item_active($parsed);

        return [
            'ok'           => true,
            'status'       => 'rolled_back',
            'from_version' => $entry['from_version'],
            'version'      => self::installed_version($parsed),
            'active'       => $active,
        ];
    }

    /**
     * After all items: database upgrades of the new code, rewrite rules and
     * caches. Runs in its own request, so the new code is loaded.
     */
    public static function finalize($run_id) {
        $run_id = self::require_lock($run_id);
        if (is_wp_error($run_id)) {
            return $run_id;
        }

        @set_time_limit(300);

        $database = SUPPORT_WP_SITE_MAINTENANCE::run_database_upgrades();
        $rewrite = SUPPORT_WP_SITE_MAINTENANCE::flush_rewrite_rules();

        // All items are done: visitors are let in again, before the caches are emptied
        self::remove_own_maintenance_file();

        // The items kept the offered updates of the preflight: the next WP-Cron run asks
        // the update servers again (the versions changed), outside this request
        foreach (['wp_update_plugins', 'wp_update_themes'] as $hook) {
            wp_schedule_single_event(time(), $hook);
        }

        return [
            'database' => $database,
            'rewrite'  => $rewrite,
            'caches'   => SUPPORT_WP_SITE_MAINTENANCE::flush_caches(),
        ];
    }

    /* Targets */

    /**
     * Pages the panel checks before and after a run. Random pages are picked
     * here once; the panel keeps them for the whole run so before and after
     * compare the same URLs.
     */
    public static function targets() {
        if (is_multisite()) {
            return self::multisite_targets();
        }

        $targets = [
            'home'        => [
                'url' => home_url('/'),
            ],
            'content'     => self::random_content_target(),
            'woocommerce' => null,
        ];

        if (class_exists('WooCommerce') && function_exists('wc_get_page_id')) {
            $targets['woocommerce'] = [
                'product'  => self::random_product_target(),
                'cart'     => self::woocommerce_page_target('cart', 'woocommerce/cart'),
                'checkout' => self::woocommerce_page_target('checkout', 'woocommerce/checkout'),
            ];
        }

        return $targets;
    }

    /**
     * Multisite: random home pages and content pages of the sites with a
     * theme (the main site too), no WooCommerce. `pages` lists them all;
     * `home` and `content` hold the first of each for older panels.
     */
    private static function multisite_targets() {
        $site_ids = get_sites([
            'fields'   => 'ids',
            'number'   => 0,
            'archived' => 0,
            'deleted'  => 0,
            'spam'     => 0,
        ]);
        shuffle($site_ids);

        // Enough sites for one content page each; a smaller network gives several from one site
        $themed = [];
        foreach ($site_ids as $site_id) {
            if (self::site_has_theme($site_id)) {
                $themed[] = (int) $site_id;
            }
            if (count($themed) >= max(self::MULTISITE_HOMES, self::MULTISITE_CONTENTS)) {
                break;
            }
        }

        $homes = [];
        foreach (array_slice($themed, 0, self::MULTISITE_HOMES) as $site_id) {
            $homes[] = [
                'target'  => 'home:' . $site_id,
                'blog_id' => $site_id,
                'url'     => get_home_url($site_id, '/'),
            ];
        }

        $contents = [];
        $urls = [];
        for ($attempt = 0; $themed && count($contents) < self::MULTISITE_CONTENTS && $attempt < self::MULTISITE_CONTENTS * 2; $attempt++) {
            $site_id = $themed[$attempt % count($themed)];
            switch_to_blog($site_id);
            $content = self::random_content_target();
            restore_current_blog();
            if ($content && !isset($urls[$content['url']])) {
                $urls[$content['url']] = true;
                $contents[] = array_merge(['target' => 'content:' . (count($contents) + 1), 'blog_id' => $site_id], $content);
            }
        }

        return [
            'home'        => ['url' => $homes ? $homes[0]['url'] : home_url('/')],
            'content'     => $contents ? $contents[0] : null,
            'woocommerce' => null,
            'pages'       => array_merge($homes, $contents),
        ];
    }

    // The site's theme is set and installed
    private static function site_has_theme($site_id) {
        $stylesheet = get_blog_option($site_id, 'stylesheet');
        return is_string($stylesheet) && $stylesheet !== '' && wp_get_theme($stylesheet)->exists();
    }

    /**
     * A published, public page or post that is not the front page, not a
     * WooCommerce page, not password protected and not set to noindex.
     */
    private static function random_content_target() {
        // Only posts and pages: other public post types are often no real page (ads,
        // redirects, forms)
        $post_types = ['post', 'page'];

        $exclude = array_filter([
            (int) get_option('page_on_front'),
            (int) get_option('page_for_posts'),
        ]);

        if (function_exists('wc_get_page_id')) {
            foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
                $exclude[] = (int) wc_get_page_id($page);
            }
        }

        $ids = get_posts([
            'post_type'        => $post_types,
            'post_status'      => 'publish',
            'has_password'     => false,
            'post__not_in'     => array_values(array_filter($exclude, fn($id) => $id > 0)),
            'orderby'          => 'rand',
            'posts_per_page'   => self::TARGET_CANDIDATES,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => false,
        ]);

        foreach ($ids as $id) {
            if (self::is_noindex($id)) {
                continue;
            }

            $url = get_permalink($id);
            if (!$url) {
                continue;
            }

            return [
                'id'        => (int) $id,
                'post_type' => get_post_type($id),
                'title'     => html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8'),
                'url'       => $url,
            ];
        }

        return null;
    }

    // noindex set in Yoast, Rank Math or SEOPress
    private static function is_noindex($post_id) {
        if (get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true) === '1') {
            return true;
        }

        $rank_math = get_post_meta($post_id, 'rank_math_robots', true);
        if (is_array($rank_math) && in_array('noindex', $rank_math, true)) {
            return true;
        }

        return get_post_meta($post_id, '_seopress_robots_index', true) === 'yes';
    }

    /**
     * A simple product that can be added to the cart: published, visible in
     * the catalog, in stock, with a price.
     */
    private static function random_product_target() {
        if (!function_exists('wc_get_products')) {
            return null;
        }

        $ids = wc_get_products([
            'status'       => 'publish',
            'type'         => 'simple',
            'stock_status' => 'instock',
            'visibility'   => 'catalog',
            'orderby'      => 'rand',
            'limit'        => self::TARGET_CANDIDATES,
            'return'       => 'ids',
        ]);

        foreach ((array) $ids as $id) {
            $product = wc_get_product($id);

            if (!$product || !$product->is_purchasable() || !$product->is_in_stock() || $product->get_price() === '' || post_password_required($id)) {
                continue;
            }

            return [
                'id'    => (int) $id,
                'title' => html_entity_decode($product->get_name(), ENT_QUOTES, 'UTF-8'),
                'url'   => $product->get_permalink(),
            ];
        }

        return null;
    }

    /**
     * Cart or checkout page. "block" when the page uses the WooCommerce
     * block, "classic" for the shortcode.
     */
    private static function woocommerce_page_target($page, $block) {
        $id = (int) wc_get_page_id($page);

        if ($id <= 0 || get_post_status($id) !== 'publish') {
            return null;
        }

        return [
            'id'   => $id,
            'url'  => get_permalink($id),
            'type' => has_block($block, $id) ? 'block' : 'classic',
        ];
    }
}
