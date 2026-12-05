<?php

/**
 * Plugin installs and uninstalls requested by the panel (site/plugins/install,
 * site/plugins/uninstall).
 *
 * The panel names each plugin with a download URL and the expected plugin
 * file. Packages are only fetched from ALLOWED_HOSTS: the panel's own storage
 * (signed URLs) and wordpress.org. The plugins are handled in the given
 * order; the first error stops the list.
 *
 * - Not installed: installed.
 * - Installed with the same or an older version than the package: overwritten.
 * - Installed with a newer version than the package: left as it is.
 *
 * After each plugin, its options (if any) are written as given. With
 * "network" a multisite activates it for the whole network.
 */
class SUPPORT_WP_PLUGINS {

    const ALLOWED_HOSTS = [
        'supabase.wpsupra.com',
        'downloads.wordpress.org',
    ];

    const MAX_PLUGINS = 20;

    // Plugin currently being installed, read by check_package_source()
    private static $current = null;

    public static function install($items) {
        if (!is_array($items) || !$items || !array_is_list($items)) {
            return new WP_Error('bad_request', 'plugins must be a non-empty list', ['status' => 400]);
        }

        if (count($items) > self::MAX_PLUGINS) {
            return new WP_Error('bad_request', 'At most ' . self::MAX_PLUGINS . ' plugins per request', ['status' => 400]);
        }

        // Everything is checked before the first plugin is touched
        $plugins = [];
        foreach ($items as $index => $item) {
            $plugin = self::parse_item($item);
            if (is_wp_error($plugin)) {
                return new WP_Error($plugin->get_error_code(), 'Plugin ' . ($index + 1) . ': ' . $plugin->get_error_message(), ['status' => 400]);
            }
            $plugins[] = $plugin;
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        // Hosts that need FTP credentials for plugin installs cannot be
        // handled without someone entering them in the admin
        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('plugins_filesystem', 'The site cannot write plugin files directly (FTP credentials required)', ['status' => 409]);
        }

        $results = [];
        foreach ($plugins as $index => $plugin) {
            $result = self::install_plugin($plugin);

            if (is_wp_error($result)) {
                $data = (array) $result->get_error_data();

                return new WP_Error($result->get_error_code(), $plugin['file'] . ': ' . $result->get_error_message(), [
                    'status'  => $data['status'] ?? 500,
                    'file'    => $plugin['file'],
                    'index'   => $index,
                    'results' => $results,
                ]);
            }

            $results[] = $result;
        }

        return ['results' => $results];
    }

    /**
     * Deactivates and deletes the given plugins ("folder/file.php"), their
     * uninstall routines run. A plugin that is not installed counts as done.
     * support-wp itself cannot be removed this way.
     */
    public static function uninstall($files) {
        if (!is_array($files) || !$files || !array_is_list($files)) {
            return new WP_Error('bad_request', 'plugins must be a non-empty list', ['status' => 400]);
        }

        if (count($files) > self::MAX_PLUGINS) {
            return new WP_Error('bad_request', 'At most ' . self::MAX_PLUGINS . ' plugins per request', ['status' => 400]);
        }

        $own = plugin_basename(SUPPORT_WP_DIR . '/support-wp.php');
        foreach ($files as $index => $file) {
            if (!is_string($file) || !preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\.php$#', $file) || str_contains($file, '..')) {
                return new WP_Error('bad_request', 'Plugin ' . ($index + 1) . ': file must look like folder/plugin.php', ['status' => 400]);
            }
            if ($file === $own) {
                return new WP_Error('bad_request', 'support-wp cannot uninstall itself', ['status' => 400]);
            }
        }

        if (is_multisite()) {
            return new WP_Error('plugins_multisite', 'Multisite is not supported yet', ['status' => 409]);
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';

        $installed = array_values(array_filter(array_unique($files), fn($file) => file_exists(WP_PLUGIN_DIR . '/' . $file)));

        if ($installed) {
            // Same restriction as the install
            if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
                return new WP_Error('plugins_filesystem', 'The site cannot write plugin files directly (FTP credentials required)', ['status' => 409]);
            }

            foreach ($installed as $file) {
                self::prepare_uninstall($file);
            }

            deactivate_plugins($installed);

            $deleted = delete_plugins($installed);
            if (is_wp_error($deleted)) {
                return new WP_Error('plugins_uninstall_failed', $deleted->get_error_message(), ['status' => 500]);
            }

            if ($deleted !== true) {
                return new WP_Error('plugins_uninstall_failed', 'The plugins could not be deleted', ['status' => 500]);
            }

            wp_clean_plugins_cache();
        }

        return [
            'results' => array_map(fn($file) => [
                'file'   => $file,
                'action' => in_array($file, $installed, true) ? 'deleted' : 'not_installed',
            ], array_values(array_unique($files))),
        ];
    }

    /**
     * Plugins that keep their data unless told otherwise: switched to
     * removing it on deactivation, so an uninstall leaves nothing behind.
     */
    private static function prepare_uninstall($file) {
        try {
            if ($file === 'wordfence/wordfence.php') {
                if (class_exists('wfConfig') && method_exists('wfConfig', 'set')) {
                    wfConfig::set('deleteTablesOnDeact', 1);
                }
                if (class_exists('\WordfenceLS\Controller_Settings')) {
                    \WordfenceLS\Controller_Settings::shared()->set(\WordfenceLS\Controller_Settings::OPTION_DELETE_ON_DEACTIVATION, true);
                }
            }
        } catch (Throwable $e) {
            // The uninstall goes on, the data may stay
        }
    }

    private static function parse_item($item) {
        if (!is_array($item)) {
            return new WP_Error('bad_request', 'must be an object');
        }

        $url = is_string($item['url'] ?? null) ? trim($item['url']) : '';
        $parts = wp_parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || !in_array(strtolower($parts['host'] ?? ''), self::ALLOWED_HOSTS, true)) {
            return new WP_Error('plugins_url_not_allowed', 'url must be https on one of ' . implode(', ', self::ALLOWED_HOSTS));
        }

        // Only "folder/file.php": the folder is what the package must unpack to
        $file = is_string($item['file'] ?? null) ? trim($item['file']) : '';
        if (!preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\.php$#', $file) || str_contains($file, '..')) {
            return new WP_Error('bad_request', 'file must look like folder/plugin.php');
        }

        $options = $item['options'] ?? [];
        if (!is_array($options) || ($options && array_is_list($options))) {
            return new WP_Error('bad_request', 'options must be an object');
        }

        foreach ($options as $name => $value) {
            if (!is_string($name) || $name === '' || strlen($name) > 191) {
                return new WP_Error('bad_request', 'invalid option name');
            }

            // A serialized string would be unserialized again when the option is read
            if (is_string($value) && is_serialized($value)) {
                return new WP_Error('bad_request', 'option ' . $name . ' must not be a serialized string');
            }
        }

        return [
            'url'      => $url,
            'file'     => $file,
            'activate' => !empty($item['activate']),
            // Multisite: activate for the whole network (ignored on single sites)
            'network'  => !empty($item['network']) && is_multisite(),
            'options'  => $options,
        ];
    }

    private static function install_plugin(array $plugin) {
        $file = $plugin['file'];
        $path = WP_PLUGIN_DIR . '/' . $file;
        $installed = file_exists($path);
        $old_version = $installed ? self::file_version($path) : null;

        self::$current = $plugin + ['installed_version' => $old_version];
        add_filter('upgrader_source_selection', [self::class, 'check_package_source'], 10, 4);

        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        // Also overwrites a leftover folder without the plugin file
        $result = $upgrader->install($plugin['url'], ['overwrite_package' => is_dir(dirname($path))]);

        remove_filter('upgrader_source_selection', [self::class, 'check_package_source'], 10);
        $package_version = self::$current['package_version'] ?? null;
        self::$current = null;

        if (is_wp_error($result) && $result->get_error_code() === 'plugins_package_older') {
            $action = 'skipped_newer';
        } elseif (is_wp_error($result)) {
            return new WP_Error('plugins_install_failed', $result->get_error_message(), ['status' => 502]);
        } elseif ($result !== true) {
            $errors = $skin->get_errors();
            $message = $errors->has_errors() ? $errors->get_error_message() : 'Unknown error';
            return new WP_Error('plugins_install_failed', 'Installing failed: ' . $message, ['status' => 502]);
        } elseif ($upgrader->plugin_info() !== $file) {
            // check_package_source() makes this unlikely, the file is checked again after the install
            return new WP_Error('plugins_install_failed', 'Unexpected plugin in package', ['status' => 502]);
        } else {
            $action = $installed ? 'updated' : 'installed';
        }

        wp_clean_plugins_cache();

        // Network: also when it is only active on this site so far
        $active = $plugin['network'] ? is_plugin_active_for_network($file) : is_plugin_active($file);
        if ($plugin['activate'] && !$active) {
            $activated = activate_plugin($file, '', $plugin['network']);
            if (is_wp_error($activated)) {
                return new WP_Error('plugins_activation_failed', $activated->get_error_message(), ['status' => 500]);
            }
        }

        $written = self::write_options($plugin['options']);
        if (is_wp_error($written)) {
            return $written;
        }

        return [
            'file'            => $file,
            'action'          => $action,
            'old_version'     => $old_version,
            'version'         => self::file_version($path),
            'package_version' => $package_version,
            'active'          => is_plugin_active($file),
            'network_active'  => is_multisite() && is_plugin_active_for_network($file),
            'options'         => $written,
        ];
    }

    /**
     * Runs once the package is unpacked, before anything in the plugins folder
     * changes: the package must contain the expected plugin file, and must
     * not be older than the installed version.
     */
    public static function check_package_source($source, $remote_source, $upgrader, $hook_extra) {
        if (is_wp_error($source) || self::$current === null) {
            return $source;
        }

        [$folder, $main] = explode('/', self::$current['file'], 2);
        $main_path = trailingslashit($source) . $main;

        if (basename(untrailingslashit($source)) !== $folder || !file_exists($main_path)) {
            return new WP_Error('plugins_package_mismatch', 'The package does not contain ' . self::$current['file']);
        }

        $package_version = self::file_version($main_path);
        if ($package_version === null) {
            return new WP_Error('plugins_package_mismatch', 'The package has no plugin version');
        }

        self::$current['package_version'] = $package_version;

        $installed_version = self::$current['installed_version'];
        if ($installed_version !== null && version_compare($package_version, $installed_version, '<')) {
            return new WP_Error('plugins_package_older', 'Installed version ' . $installed_version . ' is newer than ' . $package_version);
        }

        return $source;
    }

    // Names of the written options; values are replaced as a whole
    private static function write_options(array $options) {
        $written = [];

        foreach ($options as $name => $value) {
            // update_option() also returns false for an unchanged value
            $unchanged = maybe_serialize(get_option($name)) === maybe_serialize($value);

            if (!$unchanged && !update_option($name, $value)) {
                return new WP_Error('plugins_option_failed', 'Option ' . $name . ' could not be written', ['status' => 500]);
            }

            $written[] = $name;
        }

        return $written;
    }

    private static function file_version($path) {
        $data = get_plugin_data($path, false, false);
        $version = trim((string) ($data['Version'] ?? ''));

        return $version === '' ? null : $version;
    }
}
