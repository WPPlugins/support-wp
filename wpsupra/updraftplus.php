<?php

/**
 * UpdraftPlus Premium setup for the WP Supra backup storage (S3).
 *
 * The panel installs UpdraftPlus Premium through site/plugins/install (see
 * plugins.php), then configures it here: connects the plugin to the
 * UpdraftPlus account (licence, updates), imports the settings template
 * (UpdraftPlus' own settings export, "data" part) with the website's S3 key
 * as the only remote storage, and tests the storage first.
 *
 * Install and configure are separate requests: UpdraftPlus loads its add-ons
 * on plugins_loaded, which a plugin activated mid-request has missed.
 *
 * Multisite: UpdraftPlus backs up the whole network with one set of settings
 * (its multisite add-on keeps them in the network options) and must be
 * network-active; only a super admin may manage it. Any site of the network
 * can configure it, status() names the main site and all sites, so the panel
 * gives the network one storage folder.
 */
class SUPPORT_WP_UPDRAFTPLUS {

    const FILE = 'updraftplus/updraftplus.php';

    // Set per site by configure(), so these never come from the template
    const PROTECTED_OPTIONS = [
        'updraft_service',
        'updraft_s3generic',
        'updraft_sftp',
        'updraft_backup_history',
        'updraft_dir',
    ];

    // Hook names of UpdraftPlus' scheduled backups
    const HOOK_FILES = 'updraft_backup';
    const HOOK_DB = 'updraft_backup_database';

    public static function status() {
        $status = [
            'plugin'  => self::package_status(),
            'premium' => class_exists('UpdraftPlusAddons2'),
            'license' => self::license_status(),
            'network' => self::network_status(),
            'storage' => null,
            'last_backup' => null,
        ];

        if (!class_exists('UpdraftPlus_Options')) {
            return $status;
        }

        $s3 = self::s3_instance();
        $sftp = self::first_instance(UpdraftPlus_Options::get_updraft_option('updraft_sftp'));

        $status['storage'] = [
            'services' => self::services(),
            's3' => $s3 ? [
                'endpoint'   => $s3['endpoint'] ?? '',
                'path'       => $s3['path'] ?? '',
                'access_key' => $s3['accesskey'] ?? '',
                'has_secret' => !empty($s3['secretkey']),
            ] : null,
            // Old shared SFTP access still stored on the site
            'sftp_configured' => !empty($sftp['host']) || !empty($sftp['pass']),
        ];

        $status['schedule'] = self::schedule_status();

        $history = UpdraftPlus_Options::get_updraft_option('updraft_backup_history');
        if (is_array($history) && $history) {
            krsort($history);
            $time = (int) array_key_first($history);
            $set = reset($history);
            $status['last_backup'] = [
                'time'     => gmdate('c', $time),
                'nonce'    => $set['nonce'] ?? null,
                'services' => array_values((array) ($set['service'] ?? [])),
                'database' => isset($set['db']),
                'files'    => (bool) array_intersect(['plugins', 'themes', 'uploads', 'others'], array_keys($set)),
            ];
        }

        return $status;
    }

    /**
     * Body: {
     *   "s3": {"access_key", "secret_key", "endpoint", "path"},
     *   "settings": {...},                  // optional: "data" of an UpdraftPlus settings export
     *   "account": {"email", "password"}    // optional: only used if the licence is not connected
     * }
     */
    public static function configure($params) {
        $package = self::package_status();
        if (!$package['active'] || !class_exists('UpdraftPlus_Options')) {
            return new WP_Error('updraftplus_not_active', 'UpdraftPlus must be installed and active first', ['status' => 409]);
        }

        if (is_multisite() && !$package['network_active']) {
            return new WP_Error('updraftplus_not_network_active', 'UpdraftPlus must be network-active on a multisite', ['status' => 409]);
        }

        if (!class_exists('UpdraftPlusAddons2')) {
            return new WP_Error('updraftplus_not_premium', 'UpdraftPlus Premium is required', ['status' => 409]);
        }

        $params = is_array($params) ? $params : [];

        $s3 = self::parse_s3($params['s3'] ?? null);
        if (is_wp_error($s3)) {
            return $s3;
        }

        $settings = $params['settings'] ?? [];
        if (!is_array($settings) || ($settings && array_is_list($settings))) {
            return new WP_Error('bad_request', 'settings must be an object', ['status' => 400]);
        }

        foreach (array_keys($settings) as $name) {
            if (!is_string($name) || !preg_match('/^updraft_[a-z0-9_-]+$/', $name)) {
                return new WP_Error('bad_request', 'Invalid setting ' . $name, ['status' => 400]);
            }
        }

        $user = self::get_connected_user();
        if (!$user) {
            $role = is_multisite() ? 'a super admin' : 'an administrator';
            return new WP_Error('updraftplus_user_missing', 'The user who connected WP Supra no longer exists or is not ' . $role, ['status' => 409]);
        }

        // The import and the storage test check the capability of the current user
        wp_set_current_user($user->ID);

        // Test before anything is saved, so a wrong key never replaces a working storage
        $test = self::test_s3($s3);
        if (!$test['ok']) {
            return new WP_Error('updraftplus_storage_failed', 'S3 test failed: ' . $test['message'], ['status' => 502]);
        }

        $license = self::license_status();
        if (!$license['connected']) {
            $account = $params['account'] ?? null;
            if (!is_array($account) || !is_email($account['email'] ?? '') || !is_string($account['password'] ?? null) || $account['password'] === '') {
                return new WP_Error('bad_request', 'account (email, password) is required to connect the licence', ['status' => 400]);
            }

            $claimed = self::connect_license($account['email'], $account['password']);
            if (is_wp_error($claimed)) {
                return $claimed;
            }
        } else {
            self::forget_account_password();
        }

        self::complete_onboarding();

        $imported = self::import_settings($settings, $s3);
        if (is_wp_error($imported)) {
            return $imported;
        }

        return [
            'test'   => $test['message'],
            'status' => self::status(),
        ];
    }

    /**
     * Removes the S3 storage (and any old SFTP access) from UpdraftPlus. The
     * plugin and its backups stay; it backs up locally until configured again.
     */
    public static function disconnect() {
        if (!class_exists('UpdraftPlus_Options')) {
            return ['removed' => false];
        }

        UpdraftPlus_Options::update_updraft_option('updraft_service', []);
        UpdraftPlus_Options::delete_updraft_option('updraft_s3generic');
        UpdraftPlus_Options::delete_updraft_option('updraft_sftp');

        return [
            'removed' => true,
            'status'  => self::status(),
        ];
    }

    /**
     * Body: {"db_time": "HH:MM", "files_day": 1-28, "files_time": "HH:MM"}
     *
     * Start of the scheduled backups in the site's time zone, set per site by
     * the panel so not all websites back up at the same time: the database at
     * db_time, the files (monthly) on files_day at files_time. Only the start
     * times change, the intervals and all other settings stay.
     *
     * UpdraftPlus Premium (fixtime add-on) takes the start times from $_POST
     * when it schedules, as on its settings page, so they are put there for
     * the rescheduling. A network schedules on its main site.
     */
    public static function schedule($params) {
        $package = self::package_status();
        if (!$package['active'] || !class_exists('UpdraftPlus_Options')) {
            return new WP_Error('updraftplus_not_active', 'UpdraftPlus must be installed and active first', ['status' => 409]);
        }

        if (!class_exists('UpdraftPlus_AddOn_FixTime')) {
            return new WP_Error('updraftplus_not_premium', 'UpdraftPlus Premium is required to set the start times', ['status' => 409]);
        }

        global $updraftplus;
        if (!is_object($updraftplus) || !method_exists($updraftplus, 'schedule_backup') || !method_exists($updraftplus, 'schedule_backup_database')) {
            return new WP_Error('updraftplus_api_missing', 'The UpdraftPlus scheduler is not available', ['status' => 501]);
        }

        $params = is_array($params) ? $params : [];
        $db_time = self::parse_time($params['db_time'] ?? null);
        $files_time = self::parse_time($params['files_time'] ?? null);
        $files_day = $params['files_day'] ?? null;

        if ($db_time === null) {
            return new WP_Error('bad_request', 'db_time must be HH:MM', ['status' => 400]);
        }
        if ($files_time === null) {
            return new WP_Error('bad_request', 'files_time must be HH:MM', ['status' => 400]);
        }
        if (!is_int($files_day) || $files_day < 1 || $files_day > 28) {
            return new WP_Error('bad_request', 'files_day must be a day from 1 to 28', ['status' => 400]);
        }

        $values = [
            'updraft_starttime_db'    => $db_time,
            'updraft_starttime_files' => $files_time,
            'updraft_startday_files'  => (string) $files_day,
        ];

        foreach ($values as $name => $value) {
            UpdraftPlus_Options::update_updraft_option($name, $value);
        }

        $interval = (string) UpdraftPlus_Options::get_updraft_option('updraft_interval', 'manual');
        $interval_db = (string) UpdraftPlus_Options::get_updraft_option('updraft_interval_database', $interval);

        $switched = is_multisite() && !is_main_site() && switch_to_blog(get_main_site_id());
        $post = $_POST;
        $_POST = array_merge($_POST, $values, [
            'updraft_interval'          => $interval,
            'updraft_interval_database' => $interval_db,
        ]);

        try {
            $updraftplus->schedule_backup($interval);
            $updraftplus->schedule_backup_database($interval_db);
        } finally {
            $_POST = $post;
            if ($switched) {
                restore_current_blog();
            }
        }

        return ['status' => self::status()];
    }

    private static function parse_time($value) {
        if (!is_string($value) || !preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $value)) {
            return null;
        }
        return $value;
    }

    // Start times and the next runs as WordPress has them scheduled (null: not scheduled)
    private static function schedule_status() {
        $switched = is_multisite() && !is_main_site() && switch_to_blog(get_main_site_id());
        $next_files = wp_next_scheduled(self::HOOK_FILES);
        $next_db = wp_next_scheduled(self::HOOK_DB);
        if ($switched) {
            restore_current_blog();
        }

        $day = UpdraftPlus_Options::get_updraft_option('updraft_startday_files');

        return [
            'interval_files' => (string) UpdraftPlus_Options::get_updraft_option('updraft_interval', 'manual'),
            'interval_db'    => (string) UpdraftPlus_Options::get_updraft_option('updraft_interval_database', ''),
            'db_time'        => (string) UpdraftPlus_Options::get_updraft_option('updraft_starttime_db', ''),
            'files_time'     => (string) UpdraftPlus_Options::get_updraft_option('updraft_starttime_files', ''),
            'files_day'      => is_numeric($day) ? (int) $day : null,
            'next_files'     => $next_files ? gmdate('c', $next_files) : null,
            'next_db'        => $next_db ? gmdate('c', $next_db) : null,
        ];
    }

    private static function parse_s3($s3) {
        if (!is_array($s3)) {
            return new WP_Error('bad_request', 's3 must be an object', ['status' => 400]);
        }

        $access_key = is_string($s3['access_key'] ?? null) ? trim($s3['access_key']) : '';
        $secret_key = is_string($s3['secret_key'] ?? null) ? trim($s3['secret_key']) : '';
        $endpoint = is_string($s3['endpoint'] ?? null) ? trim($s3['endpoint']) : '';
        $path = is_string($s3['path'] ?? null) ? trim($s3['path'], " /") : '';

        if (!preg_match('/^[A-Za-z0-9._-]{3,128}$/', $access_key)) {
            return new WP_Error('bad_request', 's3.access_key is invalid', ['status' => 400]);
        }

        if (!preg_match('/^\S{8,128}$/', $secret_key)) {
            return new WP_Error('bad_request', 's3.secret_key is invalid', ['status' => 400]);
        }

        // Host with an optional port, no scheme (UpdraftPlus always uses HTTPS)
        if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/i', $endpoint)) {
            return new WP_Error('bad_request', 's3.endpoint must be a host name', ['status' => 400]);
        }

        // bucket/folder
        if (!preg_match('#^[a-z0-9.-]{3,63}/[A-Za-z0-9._-]+$#', $path) || str_contains($path, '..')) {
            return new WP_Error('bad_request', 's3.path must look like bucket/folder', ['status' => 400]);
        }

        return [
            'accesskey'           => $access_key,
            'secretkey'           => $secret_key,
            'endpoint'            => $endpoint,
            'path'                => $path,
            'bucket_access_style' => 'path_style',
            'signature_version'   => 'v4',
        ];
    }

    // UpdraftPlus' own "Test S3-Compatible settings", which writes a file
    private static function test_s3(array $s3) {
        updraft_try_include_file('methods/s3generic.php', 'require_once');

        if (!class_exists('UpdraftPlus_BackupModule_s3generic')) {
            return ['ok' => false, 'message' => 'S3-Compatible storage is not available in this UpdraftPlus version'];
        }

        $method = new UpdraftPlus_BackupModule_s3generic();

        ob_start();
        try {
            $method->credentials_test($s3 + ['server_side_encryption' => 0]);
        } catch (Throwable $e) {
            echo 'Failure: ' . $e->getMessage();
        }
        $message = trim(wp_strip_all_tags((string) ob_get_clean()));

        // The message is translated; "Success" starts it in every language
        return [
            'ok'      => str_starts_with($message, __('Success', 'updraftplus')),
            'message' => $message,
        ];
    }

    /**
     * Imports the template the same way as UpdraftPlus' settings import, with
     * the S3 key as the only remote storage and the old SFTP access emptied.
     * The S3 instance keeps its id, so existing backups stay linked to it.
     */
    private static function import_settings(array $settings, array $s3) {
        $current = self::current_options_for_import();

        $data = array_diff_key($settings, array_flip(self::PROTECTED_OPTIONS)) + $current;

        $instance_id = self::s3_instance_id() ?: 's-' . md5(wp_generate_uuid4());
        $data['updraft_service'] = ['s3generic'];
        $data['updraft_s3generic'] = [
            'version'  => '1',
            'settings' => [
                $instance_id => [
                    'instance_enabled'           => '1',
                    'instance_conditional_logic' => ['type' => ''],
                    'instance_label'             => 'WP Supra Backup',
                ] + $s3,
            ],
        ];
        $data['updraft_sftp'] = ['version' => '1', 'settings' => []];

        updraft_try_include_file('includes/class-commands.php', 'include_once');
        if (!class_exists('UpdraftPlus_Commands')) {
            return new WP_Error('updraftplus_api_missing', 'This UpdraftPlus version does not provide the settings import', ['status' => 501]);
        }

        global $updraftplus;
        $commands = new UpdraftPlus_Commands(null);
        $result = $commands->import_settings([
            'settings'            => wp_json_encode($data),
            'updraftplus_version' => $updraftplus->version ?? '',
        ]);

        if (is_wp_error($result)) {
            return new WP_Error('updraftplus_import_failed', 'Settings import failed: ' . $result->get_error_message(), ['status' => 500]);
        }

        // The import keeps instances it does not know: make sure no SFTP access is left
        UpdraftPlus_Options::delete_updraft_option('updraft_sftp');

        return true;
    }

    /**
     * A fresh install starts UpdraftPlus' setup wizard in the admin. Leaving it with "Exit"
     * (skipped) deletes updraft_service and the storage settings, so it is marked completed.
     */
    private static function complete_onboarding() {
        delete_site_option('updraftplus_start_onboarding');
        delete_site_option('updraftplus_skipped_onboarding');
        update_site_option('updraftplus_completed_onboarding', true);
    }

    // Values the template does not set stay as they are (directory, exclusions of this site)
    private static function current_options_for_import() {
        return [
            'updraft_dir' => UpdraftPlus_Options::get_updraft_option('updraft_dir', 'updraft'),
        ];
    }

    /**
     * Connects UpdraftPlus to the account like its own login form does:
     * claims the add-ons for this site, after which UpdraftPlus authenticates
     * with the site id and removes the password again.
     */
    private static function connect_license($email, $password) {
        global $updraftplus_addons2;

        if (!is_object($updraftplus_addons2) || !method_exists($updraftplus_addons2, 'update_option')) {
            return new WP_Error('updraftplus_api_missing', 'The UpdraftPlus licence functions are not available', ['status' => 501]);
        }

        $credentials = [
            'email'    => $email,
            'password' => $password,
        ];
        $updraftplus_addons2->update_option('updraftplus-addons_options', $credentials);

        try {
            // Since UpdraftPlus 2.26.16 the claim reads the account from authentication_data instead of
            // the options, like its own login form we set it and connect first (else: BADAUTH, email not recognised)
            if (method_exists($updraftplus_addons2, 'set_authentication_data')) {
                $updraftplus_addons2->set_authentication_data($credentials);
                if (method_exists($updraftplus_addons2, 'connection_status')) {
                    $connected = $updraftplus_addons2->connection_status();
                    if ($connected !== true) {
                        self::forget_account_password();
                        $errors = is_wp_error($connected) ? [$connected->get_error_message()] : (array) ($updraftplus_addons2->connection_errors ?? []);
                        $message = wp_strip_all_tags(implode(' ', array_map('strval', $errors)));

                        return new WP_Error('updraftplus_license_failed', trim('Licence: connecting the account failed ' . $message), ['status' => 502]);
                    }
                }
            }


            $claim = new ReflectionMethod($updraftplus_addons2, 'claim_addon');
            $claim->setAccessible(true);
            $response = $claim->invoke($updraftplus_addons2, 'all');
        } catch (Throwable $e) {
            self::forget_account_password();
            return new WP_Error('updraftplus_api_missing', 'The UpdraftPlus licence functions are not available: ' . $e->getMessage(), ['status' => 501]);
        }

        // Never leave the account password on the site, also not after a failure
        self::forget_account_password();

        if (is_wp_error($response)) {
            return new WP_Error('updraftplus_license_failed', 'Licence: ' . $response->get_error_message(), ['status' => 502]);
        }

        if (!is_object($response) || ($response->code ?? '') !== 'OK') {
            $code = is_object($response) ? (string) ($response->code ?? '') : '';
            $message = is_object($response) && !empty($response->msg) ? wp_strip_all_tags((string) $response->msg) : '';

            return new WP_Error('updraftplus_license_failed', trim('Licence not granted ' . $code . ' ' . $message), ['status' => 502]);
        }

        // Fresh update info, so the status shows the connection right away
        if (is_object($updraftplus_addons2->plug_updatechecker ?? null) && method_exists($updraftplus_addons2->plug_updatechecker, 'checkForUpdates')) {
            $updraftplus_addons2->plug_updatechecker->checkForUpdates();
        }

        return true;
    }

    // UpdraftPlus keeps the password in the options until a claim succeeded
    private static function forget_account_password() {
        global $updraftplus_addons2;

        if (!is_object($updraftplus_addons2) || !method_exists($updraftplus_addons2, 'get_option')) {
            return;
        }

        $options = $updraftplus_addons2->get_option('updraftplus-addons_options');
        if (is_array($options) && array_key_exists('password', $options)) {
            unset($options['password']);
            $updraftplus_addons2->update_option('updraftplus-addons_options', $options);
        }
    }

    // From the last update check (once a day): connected = the account knows this site id
    private static function license_status() {
        $options = get_site_option('updraftplus-addons_options');
        $site_id = (string) get_site_option('updraftplus-addons_siteid');
        $check = get_site_option('external_updates-updraftplus');
        $extra = is_object($check) && is_object($check->update ?? null) ? (array) ($check->update->extraProperties ?? []) : [];

        return [
            'email'               => is_array($options) ? ($options['email'] ?? null) : null,
            'password_stored'     => is_array($options) && !empty($options['password']),
            'connected'           => $site_id !== '' && ($extra['x-spm-connected'] ?? '') === $site_id,
            'subscription_active' => isset($extra['x-spm-subscription-active']) ? (bool) $extra['x-spm-subscription-active'] : null,
            'checked_at'          => is_object($check) && !empty($check->lastCheck) ? gmdate('c', (int) $check->lastCheck) : null,
        ];
    }

    private static function services() {
        $services = UpdraftPlus_Options::get_updraft_option('updraft_service');
        $services = is_array($services) ? $services : [$services];

        return array_values(array_filter($services, fn($service) => is_string($service) && $service !== '' && $service !== '0' && $service !== 'none'));
    }

    private static function s3_instance_id() {
        $option = UpdraftPlus_Options::get_updraft_option('updraft_s3generic');
        $instances = is_array($option) && is_array($option['settings'] ?? null) ? $option['settings'] : [];

        return $instances ? (string) array_key_first($instances) : null;
    }

    private static function s3_instance() {
        return self::first_instance(UpdraftPlus_Options::get_updraft_option('updraft_s3generic'));
    }

    private static function first_instance($option) {
        $instances = is_array($option) && is_array($option['settings'] ?? null) ? $option['settings'] : [];
        $first = reset($instances);

        return is_array($first) ? $first : null;
    }

    private static function package_status() {
        $path = WP_PLUGIN_DIR . '/' . self::FILE;

        if (!file_exists($path)) {
            return ['installed' => false, 'active' => false, 'network_active' => false, 'version' => null];
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $data = get_plugin_data($path, false, false);

        return [
            'installed'      => true,
            'active'         => is_plugin_active(self::FILE),
            'network_active' => is_multisite() && is_plugin_active_for_network(self::FILE),
            'version'        => $data['Version'] ?? null,
        ];
    }

    // Multisite: this site, the main site and the home URLs of all sites (one backup for all)
    private static function network_status() {
        if (!is_multisite()) {
            return null;
        }

        $sites = get_sites(['number' => 1000, 'deleted' => 0, 'fields' => 'ids']);

        return [
            'main_site' => is_main_site(),
            'main_url'  => get_home_url(get_main_site_id()),
            'sites'     => array_values(array_map(fn($id) => get_home_url((int) $id), $sites)),
        ];
    }

    // The user who made the WP Supra connection, if still allowed to manage UpdraftPlus
    // (an administrator, on a multisite a super admin)
    private static function get_connected_user() {
        $connection = SUPPORT_WP_AUTH::get_connection();
        $user = !empty($connection['connected_by']) ? get_user_by('id', (int) $connection['connected_by']) : false;

        if (!$user) {
            return null;
        }

        return (is_multisite() ? is_super_admin($user->ID) : user_can($user, 'manage_options')) ? $user : null;
    }
}
