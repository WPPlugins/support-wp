<?php

/**
 * Novamira (free + Pro) setup for the WP Supra MCP gateway.
 *
 * The panel installs Novamira through site/plugins/install (see plugins.php),
 * then configures it here: Pro license, AI Abilities (without them Novamira
 * registers no MCP server), an application password for the user who made the
 * WP Supra connection (the gateway authenticates with it) and Ghost Mode, so
 * Novamira stays hidden from all other administrators.
 *
 * Multisite (Novamira 2+): the panel activates Novamira for the whole network
 * and it is configured on the main site, where the connection lives. Ghost
 * Mode applies to the whole network; license, AI Abilities and the
 * confirmation settings are stored on the main site. Novamira only lets super
 * admins manage it, so the connected user must be one.
 *
 * Install and configure are separate requests: Pro loads its licensing and
 * Ghost Mode code on plugins_loaded, which a plugin activated mid-request
 * has missed.
 */
class SUPPORT_WP_NOVAMIRA {

    const FILES = [
        'free' => 'novamira/novamira.php',
        'pro'  => 'novamira-pro/novamira-pro.php',
    ];

    // Novamira only lists application passwords whose name starts with "Novamira"
    const APP_PASSWORD_NAME = 'Novamira Supra';

    // Novamira 2: approvals and held emails (see skip_approvals())
    const CONFIRMATION_SETTINGS_OPTION = 'novamira_confirmation_settings';

    const MIN_WP_VERSION = '6.9';
    const MIN_PHP_VERSION = '8.0';
    const MIN_MULTISITE_VERSION = '2.0';

    public static function status() {
        $connected_user = self::get_connected_user();

        $status = [
            'requirements' => self::requirements_error() ? self::requirements_error()->get_error_message() : 'ok',
            'free'         => self::package_status('free'),
            'pro'          => self::package_status('pro'),
            'license'      => function_exists('Novamira\\Pro\\is_license_active') && \Novamira\Pro\is_license_active() ? 'active' : 'inactive',
            'ghost_mode'   => 'unavailable',
            'ai_abilities' => function_exists('novamira_is_enabled') ? (novamira_is_enabled() ? 'on' : 'off') : 'unavailable',
            'app_password' => false,
            'user'         => $connected_user ? $connected_user->user_login : null,
        ];

        if (function_exists('Novamira\\GhostMode\\read_policy')) {
            $policy = \Novamira\GhostMode\read_policy();
            $status['ghost_mode'] = $policy['enabled'] ? 'on' : 'off';
        }

        if ($connected_user) {
            $status['app_password'] = self::find_app_password($connected_user->ID) !== null;
            $status['app_passwords_available'] = wp_is_application_passwords_available_for_user($connected_user);
            if (!$status['app_passwords_available']) {
                $status['app_passwords_blocked_by'] = self::application_password_blockers();
            }
        }

        return $status;
    }

    /**
     * Activates the Pro license, turns on AI Abilities and Ghost Mode, skips
     * Novamira 2's approvals and held emails and (re)creates the gateway's application password. Returns the application password –
     * the only time it is ever readable.
     */
    public static function configure($license_key) {
        $error = self::requirements_error();
        if ($error) {
            return $error;
        }

        if (!self::is_package_active('free') || !self::is_package_active('pro')) {
            return new WP_Error('novamira_not_active', 'Novamira and Novamira Pro must be installed and active first', ['status' => 409]);
        }

        // Novamira supports multisite from version 2
        $free_version = self::package_status('free')['version'];
        if (is_multisite() && $free_version && version_compare($free_version, self::MIN_MULTISITE_VERSION, '<')) {
            return new WP_Error('novamira_requirements', 'Novamira ' . self::MIN_MULTISITE_VERSION . ' or newer is required on multisite', ['status' => 409]);
        }

        if (!function_exists('Novamira\\Pro\\activate_new_license_key') || !function_exists('Novamira\\GhostMode\\save_policy') || !function_exists('novamira_enable_ai_abilities')) {
            return new WP_Error('novamira_api_missing', 'This Novamira version does not provide the expected functions', ['status' => 501]);
        }

        $user = self::get_connected_user();
        if (!$user) {
            return new WP_Error('novamira_user_missing', 'The user who connected WP Supra no longer exists or is not an administrator' . (is_multisite() ? ' (super admin)' : ''), ['status' => 409]);
        }

        if (!wp_is_application_passwords_available_for_user($user)) {
            $blockers = self::application_password_blockers();
            $message = $blockers
                ? 'Application passwords are disabled by: ' . implode(', ', $blockers)
                : 'Application passwords are disabled on this site';

            return new WP_Error('novamira_app_passwords_unavailable', $message, ['status' => 409]);
        }

        if (!\Novamira\Pro\is_license_active()) {
            if (!preg_match('/^[a-z0-9._-]{8,200}$/i', $license_key)) {
                return new WP_Error('bad_request', 'A valid license key is required', ['status' => 400]);
            }

            [$success, $message] = \Novamira\Pro\activate_new_license_key($license_key);
            if (!$success) {
                return new WP_Error('novamira_license_failed', 'License activation failed: ' . wp_strip_all_tags((string) $message), ['status' => 502]);
            }
        }

        // Without AI Abilities Novamira registers no MCP server (/mcp/novamira answers 404)
        if (!novamira_is_enabled() && !novamira_enable_ai_abilities()) {
            $dependency_error = function_exists('novamira_get_mcp_dependency_error') ? novamira_get_mcp_dependency_error() : null;
            $message = $dependency_error ? wp_strip_all_tags($dependency_error->get_error_message()) : 'Unknown error';

            return new WP_Error('novamira_ai_abilities_failed', 'AI Abilities could not be turned on: ' . $message, ['status' => 500]);
        }

        $ghost_mode = self::enable_ghost_mode($user->ID);
        if (is_wp_error($ghost_mode)) {
            return $ghost_mode;
        }

        self::skip_approvals();

        $created = WP_Application_Passwords::create_new_application_password($user->ID, [
            'name' => self::APP_PASSWORD_NAME,
        ]);

        if (is_wp_error($created)) {
            return new WP_Error('novamira_app_password_failed', $created->get_error_message(), ['status' => 500]);
        }

        // Rotate: the new password replaces the previous ones (only after it
        // exists, so a failure never leaves Supra without a working one)
        self::delete_app_password($user->ID, $created[1]['uuid']);

        return [
            'username'     => $user->user_login,
            'app_password' => $created[0],
            'mcp_url'      => rest_url('mcp/novamira'),
            'status'       => self::status(),
        ];
    }

    /**
     * Revokes the gateway's application password. Novamira itself stays
     * installed.
     */
    public static function disconnect() {
        $user = self::get_connected_user();

        return [
            'revoked' => $user ? self::delete_app_password($user->ID) : false,
        ];
    }

    /**
     * Revokes the gateway's application password, then deactivates and
     * deletes Novamira Pro and free (their uninstall routines run).
     */
    public static function uninstall() {
        $revoked = self::disconnect()['revoked'];

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';

        // Pro first, it depends on free
        $files = [];
        foreach (['pro', 'free'] as $package) {
            $file = self::FILES[$package];
            if (file_exists(WP_PLUGIN_DIR . '/' . $file)) {
                $files[] = $file;
            }
        }

        if ($files) {
            // Same restriction as the install (plugins.php): no FTP credentials available here
            if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
                return new WP_Error('novamira_filesystem', 'The site cannot write plugin files directly (FTP credentials required)', ['status' => 409]);
            }

            // Multisite: also when network-activated (network_wide null)
            deactivate_plugins($files);

            $deleted = delete_plugins($files);
            if (is_wp_error($deleted)) {
                return new WP_Error('novamira_uninstall_failed', $deleted->get_error_message(), ['status' => 500]);
            }

            if ($deleted !== true) {
                return new WP_Error('novamira_uninstall_failed', 'Novamira could not be deleted', ['status' => 500]);
            }
        }

        return [
            'revoked' => $revoked,
            'free'    => self::package_status('free'),
            'pro'     => self::package_status('pro'),
        ];
    }

    // The gateway's application password exists, i.e. disconnect() has something to revoke
    public static function is_connected() {
        $user = self::get_connected_user();

        return $user && self::find_app_password($user->ID) !== null;
    }

    private static function requirements_error() {
        if (version_compare(get_bloginfo('version'), self::MIN_WP_VERSION, '<')) {
            return new WP_Error('novamira_requirements', 'Novamira requires WordPress ' . self::MIN_WP_VERSION . ' or newer', ['status' => 409]);
        }

        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '<')) {
            return new WP_Error('novamira_requirements', 'Novamira requires PHP ' . self::MIN_PHP_VERSION . ' or newer', ['status' => 409]);
        }

        return null;
    }

    private static function package_status($package) {
        $file = self::FILES[$package];
        $path = WP_PLUGIN_DIR . '/' . $file;

        if (!file_exists($path)) {
            return ['installed' => false, 'active' => false, 'network_active' => false, 'version' => null];
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $data = get_plugin_data($path, false, false);

        return [
            'installed'      => true,
            'active'         => is_plugin_active($file),
            'network_active' => is_multisite() && is_plugin_active_for_network($file),
            'version'        => $data['Version'] ?? null,
        ];
    }

    private static function is_package_active($package) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        return is_plugin_active(self::FILES[$package]);
    }

    // The user who made the WP Supra connection, if still an administrator
    // (multisite: a super admin, the only ones Novamira lets manage it)
    private static function get_connected_user() {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $user = !empty($connection['connected_by']) ? get_user_by('id', (int) $connection['connected_by']) : false;

        if (!$user) {
            return null;
        }

        return (is_multisite() ? is_super_admin($user->ID) : user_can($user, 'manage_options')) ? $user : null;
    }

    // Keeps an existing Ghost Mode (and its owners), only adds the user
    private static function enable_ghost_mode($user_id) {
        $policy = \Novamira\GhostMode\read_policy();

        if ($policy['state'] === 'ok' && $policy['enabled']) {
            $error = \Novamira\GhostMode\add_owner($user_id, 0, 'cli');
        } else {
            $error = \Novamira\GhostMode\save_policy(
                enabled: true,
                visible_to: [$user_id],
                user_id: 0,
                source: 'cli',
                pro_version: defined('NOVAMIRA_PRO_VERSION') ? NOVAMIRA_PRO_VERSION : '',
            );
        }

        if (is_wp_error($error)) {
            return new WP_Error('novamira_ghost_mode_failed', $error->get_error_message(), ['status' => 500]);
        }

        return true;
    }

    /**
     * Novamira 2 waits for a person before changes it rates as important and
     * holds emails WordPress sends during AI work, both on its AI Activity page.
     * With Ghost Mode nobody sees that page, and WP Supra controls write access
     * with its own MCP rights, so approvals are skipped and emails go out as
     * usual. Other confirmation settings are kept; older Novamira versions
     * have no such setting.
     */
    private static function skip_approvals() {
        if (!function_exists('Novamira\\Confirmations\\settings')) {
            return;
        }

        $settings = get_option(self::CONFIRMATION_SETTINGS_OPTION, []);
        $settings = is_array($settings) ? $settings : [];
        $settings['skip_approvals'] = true;
        $settings['hold_emails'] = false;

        update_option(self::CONFIRMATION_SETTINGS_OPTION, $settings, false);
    }

    /**
     * Names of the plugins (or mu-plugins/theme) hooked into the filters
     * that switch application passwords off, so the panel can say which
     * setting to change (e.g. Wordfence Login Security).
     */
    private static function application_password_blockers() {
        global $wp_filter;

        $blockers = [];
        foreach (['wp_is_application_passwords_available', 'wp_is_application_passwords_available_for_user'] as $hook) {
            if (empty($wp_filter[$hook])) {
                continue;
            }

            foreach ($wp_filter[$hook]->callbacks as $callbacks) {
                foreach ($callbacks as $callback) {
                    $source = self::callback_source($callback['function']);
                    if ($source !== null && !in_array($source, $blockers, true)) {
                        $blockers[] = $source;
                    }
                }
            }
        }

        return $blockers;
    }

    private static function callback_source($function) {
        if ($function === '__return_false') {
            return 'a plugin (__return_false)';
        }

        try {
            if (is_array($function)) {
                $reflection = new ReflectionMethod($function[0], $function[1]);
            } elseif (is_string($function) && str_contains($function, '::')) {
                $reflection = new ReflectionMethod($function);
            } elseif (is_string($function) || $function instanceof Closure) {
                $reflection = new ReflectionFunction($function);
            } elseif (is_object($function) && method_exists($function, '__invoke')) {
                $reflection = new ReflectionMethod($function, '__invoke');
            } else {
                return null;
            }
        } catch (ReflectionException $e) {
            return null;
        }

        $file = (string) $reflection->getFileName();
        if ($file === '') {
            return null;
        }

        $source = SUPPORT_WP_HELPER::get_source_for_file($file);
        if ($source['type'] === 'core') {
            return null;
        }

        if ($source['type'] === 'mu-plugin' || $source['type'] === 'theme') {
            return $source['type'] . ' ' . $source['slug'];
        }

        return $source['name'];
    }

    private static function find_app_password($user_id, $except_uuid = '') {
        foreach (WP_Application_Passwords::get_user_application_passwords($user_id) as $item) {
            if (($item['name'] ?? '') === self::APP_PASSWORD_NAME && ($item['uuid'] ?? '') !== $except_uuid) {
                return $item;
            }
        }

        return null;
    }

    private static function delete_app_password($user_id, $except_uuid = '') {
        $deleted = false;

        while ($item = self::find_app_password($user_id, $except_uuid)) {
            $result = WP_Application_Passwords::delete_application_password($user_id, $item['uuid']);
            if (is_wp_error($result)) {
                break;
            }
            $deleted = true;
        }

        return $deleted;
    }
}
