<?php

if (!defined('ABSPATH')) { exit; }

/**
 * Plugin updates from the packages WP Supra holds.
 *
 * Many premium plugins (WPML, MailPoet Premium, Eventin Pro, WP Rocket, ...)
 * only check for their updates where they are active and licensed. On a
 * multisite where such a plugin is active on one site only, the network wide
 * update check never runs their updater: WordPress offers no update and the
 * versions drift apart.
 *
 * The panel fetches the newest version of these plugins with WP Supra's
 * licences (lib/plugin-packages.ts). Support WP asks it which packages it
 * holds and offers a newer version itself, for every installed plugin,
 * active or not. The update's package URL points to the panel; when the
 * update is installed, it is exchanged there for a short lived download.
 */
class SUPPORT_WP_PANEL_PACKAGES {

    const OPTION = 'support_wp_panel_packages';
    const SCOPE = 'packages:read';

    // The list of packages is asked for again after this long (during an update check only)
    const REFRESH_INTERVAL = 3 * HOUR_IN_SECONDS;
    // After a failed request
    const RETRY_INTERVAL = HOUR_IN_SECONDS;

    const REQUEST_TIMEOUT = 10;
    const DOWNLOAD_TIMEOUT = 300;

    public function __construct() {
        // After the plugins' own updaters (10), before the remembered premium updates (admin loopback)
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'add_updates_from_check'], 100);
        // A transient written before the packages were known; before updates hidden in Support WP (1001)
        add_filter('site_transient_update_plugins', [self::class, 'add_updates'], 999);

        // After the other download filters (10): some vendor updaters (e.g. YITH) return false for packages that are not theirs and would discard our download
        add_filter('upgrader_pre_download', [self::class, 'download'], 15, 4);

        add_action('support_wp_uninstall', [self::class, 'uninstall']);
    }

    public static function uninstall() {
        delete_site_option(self::OPTION);
    }

    /* Packages */

    // URL of the package of an update this class offers: the panel's download route
    private static function package_url($slug) {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if ($app_url === '' || $website_id === '') {
            return '';
        }

        return $app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/packages/' . rawurlencode($slug) . '/download';
    }

    public static function is_package_url($url) {
        return is_string($url) && $url !== '' && preg_match('#/api/wp/sites/[^/]+/packages/[a-z0-9-]+/download$#', $url) === 1;
    }

    private static function stored() {
        $stored = get_site_option(self::OPTION, []);

        return is_array($stored) ? $stored : [];
    }

    private static function packages() {
        $stored = self::stored();

        return isset($stored['packages']) && is_array($stored['packages']) ? $stored['packages'] : [];
    }

    // Asks the panel when the list is due; keeps the known list when that fails
    private static function refresh_if_due() {
        $stored = self::stored();
        $due_at = (int) ($stored['due_at'] ?? 0);

        if ($due_at > time()) {
            return;
        }

        $packages = self::request_packages();
        $now = time();

        if (is_array($packages)) {
            update_site_option(self::OPTION, ['packages' => $packages, 'fetched_at' => $now, 'due_at' => $now + self::REFRESH_INTERVAL]);
            return;
        }

        $stored['due_at'] = $now + self::RETRY_INTERVAL;
        update_site_option(self::OPTION, $stored);
    }

    private static function request($method, $path) {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if ($app_url === '' || $website_id === '') {
            return new WP_Error('support_wp_not_connected', 'The website is not connected to WP Supra');
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt([self::SCOPE], ['jti' => wp_generate_uuid4()]);
        } catch (Exception $e) {
            return new WP_Error('support_wp_token', $e->getMessage());
        }

        $response = wp_remote_request($app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/' . $path, [
            'method'  => $method,
            'timeout' => self::REQUEST_TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept'        => 'application/json',
            ],
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $error = is_array($data) && !empty($data['error']) ? (string) $data['error'] : 'HTTP ' . $code;
            return new WP_Error('support_wp_panel_error', 'WP Supra answered: ' . $error);
        }

        return $data;
    }

    private static function request_packages() {
        $data = self::request('GET', 'packages');
        if (is_wp_error($data) || !isset($data['packages']) || !is_array($data['packages'])) {
            return null;
        }

        $packages = [];
        foreach ($data['packages'] as $package) {
            if (!is_array($package)) {
                continue;
            }

            $slug = (string) ($package['slug'] ?? '');
            $file = (string) ($package['file'] ?? '');
            $version = (string) ($package['version'] ?? '');
            if (!preg_match('/^[a-z0-9-]+$/', $slug) || strpos($file, '/') === false || $version === '') {
                continue;
            }

            $entry = [
                'slug'    => $slug,
                'file'    => $file,
                'version' => $version,
                'sha256'  => is_string($package['sha256'] ?? null) ? $package['sha256'] : '',
            ];

            $requires = $package['requires'] ?? null;
            if (is_array($requires) && !empty($requires['file']) && !empty($requires['version'])) {
                $entry['requires'] = ['file' => (string) $requires['file'], 'version' => (string) $requires['version']];
            }

            $packages[] = $entry;
        }

        return $packages;
    }

    /* Update transient */

    public static function add_updates_from_check($value) {
        if (is_object($value) && get_site_option('support_wp_disable_all_plugin_updates') !== 'yes') {
            self::refresh_if_due();
        }

        return self::add_updates($value);
    }

    /**
     * Offers the panel's version of each installed plugin that is older, unless
     * the plugin's own updater already offers this version or a newer one.
     */
    public static function add_updates($value) {
        if (!is_object($value) || get_site_option('support_wp_disable_all_plugin_updates') === 'yes') {
            return $value;
        }

        $packages = self::packages();
        if (!$packages) {
            return $value;
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = get_plugins();

        if (!isset($value->response) || !is_array($value->response)) {
            $value->response = [];
        }

        foreach ($packages as $package) {
            $file = self::installed_file($installed, $package['file']);
            if ($file === null) {
                continue;
            }

            $installed_version = (string) ($installed[$file]['Version'] ?? '');
            if ($installed_version === '' || version_compare($package['version'], $installed_version, '<=')) {
                continue;
            }

            if (!empty($package['requires'])) {
                $required = self::installed_file($installed, $package['requires']['file']);
                if ($required === null || version_compare((string) ($installed[$required]['Version'] ?? '0'), $package['requires']['version'], '<')) {
                    continue;
                }
            }

            $existing = $value->response[$file] ?? null;
            if (is_object($existing) && !empty($existing->package) && !self::is_package_url($existing->package)
                && version_compare((string) ($existing->new_version ?? '0'), $package['version'], '>=')) {
                continue;
            }

            $package_url = self::package_url($package['slug']);
            if ($package_url === '') {
                continue;
            }

            $update = is_object($existing) ? clone $existing : new stdClass();
            $update->id = $update->id ?? $file;
            $update->slug = dirname($file);
            $update->plugin = $file;
            $update->new_version = $package['version'];
            $update->package = $package_url;
            $update->url = $update->url ?? '';

            $value->response[$file] = $update;
            if (isset($value->no_update) && is_array($value->no_update)) {
                unset($value->no_update[$file]);
            }
            if (isset($value->checked) && is_array($value->checked)) {
                $value->checked[$file] = $installed_version;
            }
        }

        return $value;
    }

    // The installed main file of a package: the same file, else a plugin in the same folder
    private static function installed_file($installed, $file) {
        if (isset($installed[$file])) {
            return $file;
        }

        $folder = dirname($file);
        foreach (array_keys($installed) as $installed_file) {
            if (dirname($installed_file) === $folder) {
                return $installed_file;
            }
        }

        return null;
    }

    /* Download */

    /**
     * Installs an update this class offered: the panel answers its package URL
     * with a short lived download, the file must match the announced checksum.
     */
    public static function download($reply, $package, $upgrader = null, $hook_extra = []) {
        if ($reply !== false || !self::is_package_url($package)) {
            return $reply;
        }

        if (!preg_match('#/packages/([a-z0-9-]+)/download$#', $package, $match)) {
            return $reply;
        }

        // Only the panel this website is connected to
        if ($package !== self::package_url($match[1])) {
            return new WP_Error('support_wp_package_foreign', 'The package belongs to another WP Supra connection');
        }

        $data = self::request('POST', 'packages/' . $match[1] . '/download');
        if (is_wp_error($data)) {
            return $data;
        }
        if (empty($data['url']) || !is_string($data['url'])) {
            return new WP_Error('support_wp_package_missing', 'WP Supra sent no download for ' . $match[1]);
        }

        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $file = download_url($data['url'], self::DOWNLOAD_TIMEOUT);
        if (is_wp_error($file)) {
            return $file;
        }

        $sha256 = is_string($data['sha256'] ?? null) ? strtolower($data['sha256']) : '';
        if ($sha256 !== '' && !hash_equals($sha256, (string) hash_file('sha256', $file))) {
            wp_delete_file($file);
            return new WP_Error('support_wp_package_checksum', 'The downloaded package of ' . $match[1] . ' does not match its checksum');
        }

        return $file;
    }
}
