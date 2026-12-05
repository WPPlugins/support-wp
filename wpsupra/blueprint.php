<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Maintenance flows of the Supra Panel ("Wartung einrichten" / "Wartung
 * beenden"): the panel runs a flow step by step and asks the site for each
 * step through site/blueprint/action. The site only knows a fixed set of
 * actions, each with checked parameters; which ones run and in which order
 * is the panel's business.
 *
 * status() is the preflight: what the panel needs to decide which steps
 * apply (hosting, plugins, themes, settings, admins, WPMU DEV).
 *
 * Plugin installs and uninstalls stay in site/plugins/install and
 * site/plugins/uninstall (plugins.php).
 */
class SUPPORT_WP_BLUEPRINT {

    const ACTIONS = [
        'options',
        'wp_config',
        'settings',
        'user_ensure',
        'user_remove',
        'themes_delete_inactive',
        'paths_delete',
        'updraftplus_backup',
        'license_revoke',
        'wpmudev_connect',
        'theme_install',
        'theme_delete',
        'access_remove',
        'smush_bulk',
        'smush_status',
    ];

    // Theme packages are only fetched from the panel's storage and wordpress.org
    const THEME_HOSTS = ['supabase.wpsupra.com', 'downloads.wordpress.org'];

    // Application passwords the panel and its tools create (names), removed by access_remove
    const OWN_APP_PASSWORD_NAMES = '/wp ?supra|supra ?panel|novamira|pr24/i';

    // Theme being installed, read by check_theme_source()
    private static $theme_install = null;

    // wp-content folders that are never deleted by paths_delete
    const PROTECTED_PATHS = ['plugins', 'themes', 'uploads', 'mu-plugins', 'languages', 'upgrade', 'cache', 'support-wp'];

    const MAX_OPTIONS = 100;

    // WPMU DEV Dashboard (project 119)
    const WPMUDEV_DASHBOARD = 'wpmudev-updates/update-notifications.php';

    public static function status() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins = [];
        foreach (get_plugins() as $file => $data) {
            $plugins[] = [
                'file'           => $file,
                'name'           => (string) ($data['Name'] ?? $file),
                'version'        => (string) ($data['Version'] ?? ''),
                'active'         => is_plugin_active($file),
                'network_active' => is_multisite() && is_plugin_active_for_network($file),
            ];
        }

        $stylesheet = get_stylesheet();
        $template = get_template();
        $themes = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $themes[] = [
                'slug'   => (string) $slug,
                'name'   => (string) $theme->get('Name'),
                'active' => $slug === $stylesheet || $slug === $template,
            ];
        }

        // posts: contents of the user on this site (public post types), for the reassignment when it is deleted
        $post_types = array_values(get_post_types(['public' => true]));
        $admins = [];
        foreach (get_users(['role' => 'administrator', 'fields' => ['ID', 'user_login', 'user_email'], 'number' => 200]) as $user) {
            $admins[] = ['id' => (int) $user->ID, 'login' => $user->user_login, 'email' => $user->user_email, 'posts' => (int) count_user_posts($user->ID, $post_types)];
        }
        if (is_multisite()) {
            foreach (get_super_admins() as $login) {
                $user = get_user_by('login', $login);
                if ($user && !in_array($login, array_column($admins, 'login'), true)) {
                    $admins[] = ['id' => (int) $user->ID, 'login' => $login, 'email' => $user->user_email, 'super_admin' => true, 'posts' => (int) count_user_posts($user->ID, $post_types)];
                }
            }
        }

        return [
            'multisite' => is_multisite(),
            'main_site' => is_main_site(),
            'hosting'   => self::hosting(),
            'woocommerce' => class_exists('WooCommerce'),
            'plugins'   => $plugins,
            'themes'    => $themes,
            'admins'    => $admins,
            'settings'  => [
                'timezone_string'        => (string) get_option('timezone_string'),
                'gmt_offset'             => (float) get_option('gmt_offset'),
                'default_comment_status' => (string) get_option('default_comment_status'),
                'permalink_structure'    => (string) get_option('permalink_structure'),
                'admin_email'            => (string) get_option('admin_email'),
            ],
            'constants' => [
                'WP_MEMORY_LIMIT'     => defined('WP_MEMORY_LIMIT') ? (string) WP_MEMORY_LIMIT : null,
                'WP_MAX_MEMORY_LIMIT' => defined('WP_MAX_MEMORY_LIMIT') ? (string) WP_MAX_MEMORY_LIMIT : null,
            ],
            'wpmudev'   => self::wpmudev_status(),
            'licenses'  => self::license_status(),
            // Since 151: real comments on this site (no spam, no trash) and the Support WP tweak that switches them off
            'comments'  => self::comment_status(),
            // Previews of steps that delete (the panel lets the person choose)
            'content_dirs' => self::content_dirs(),
            'access'    => [
                'temp_logins'         => isset($GLOBALS['support_wp_temp_login']) && method_exists($GLOBALS['support_wp_temp_login'], 'list_logins') ? $GLOBALS['support_wp_temp_login']->list_logins() : [],
                'app_passwords'       => array_map(function ($item) {
                    return ['user_id' => $item['user_id'], 'user' => $item['user'], 'uuid' => $item['uuid'], 'name' => $item['name']];
                }, self::own_app_passwords()),
                'defender_recipients' => self::defender_recipient_emails(),
            ],
        ];
    }

    private static function comment_status() {
        $counts = wp_count_comments();
        return [
            'approved' => (int) $counts->approved,
            'pending'  => (int) $counts->moderated,
            'disabled' => get_option('support_wp_admin_disable_comments') === 'yes',
            'open'     => get_option('default_comment_status') !== 'closed',
        ];
    }

    // Folders directly in wp-content that paths_delete may delete (not the protected ones)
    private static function content_dirs() {
        $dirs = [];
        foreach ((array) @scandir(WP_CONTENT_DIR) as $name) {
            if (!is_string($name) || $name === '' || $name[0] === '.' || in_array(strtolower($name), self::PROTECTED_PATHS, true)) {
                continue;
            }
            if (is_dir(trailingslashit(WP_CONTENT_DIR) . $name)) {
                $dirs[] = $name;
            }
            if (count($dirs) >= 200) {
                break;
            }
        }
        return $dirs;
    }

    public static function run($params) {
        if (!is_array($params)) {
            return new WP_Error('bad_request', 'Invalid request', ['status' => 400]);
        }

        $action = is_string($params['action'] ?? null) ? $params['action'] : '';
        if (!in_array($action, self::ACTIONS, true)) {
            return new WP_Error('bad_request', 'Unknown action', ['status' => 400]);
        }

        $args = $params['params'] ?? [];
        if (!is_array($args)) {
            return new WP_Error('bad_request', 'params must be an object', ['status' => 400]);
        }

        $result = call_user_func([self::class, 'action_' . $action], $args);
        if (is_wp_error($result)) {
            return $result;
        }

        return ['action' => $action, 'result' => $result];
    }

    /* Hosting */

    private static function hosting() {
        $pressable = defined('IS_PRESSABLE') && IS_PRESSABLE;
        $wpcom = defined('IS_ATOMIC') || defined('WPCOMSH_VERSION') || defined('IS_WPCOM');

        return [
            'pressable' => (bool) $pressable,
            'wpcom'     => (bool) $wpcom && !$pressable,
            'flywp'     => defined('FLYWP_VERSION') || class_exists('FlyWP\\Plugin') || is_dir(WP_PLUGIN_DIR . '/flywp-helper') || is_dir(WPMU_PLUGIN_DIR . '/flywp'),
        ];
    }

    /* options */

    /**
     * Writes options. With "merge" an existing array option keeps the keys
     * the given value does not name (recursively); "network" writes network
     * options on a multisite. "users" names WordPress users for placeholders
     * in the values (see resolve_placeholders), e.g. {"sso_user": "admin.pr24"}.
     */
    private static function action_options(array $args) {
        $options = $args['options'] ?? null;
        if (!is_array($options) || !$options || array_is_list($options) || count($options) > self::MAX_OPTIONS) {
            return new WP_Error('bad_request', 'options must be a non-empty object', ['status' => 400]);
        }

        // All placeholders are resolved before anything is written
        $users = self::placeholder_users($args['users'] ?? []);
        if (is_wp_error($users)) {
            return $users;
        }
        $options = self::resolve_placeholders($options, $users);
        if (is_wp_error($options)) {
            return $options;
        }

        $merge = !empty($args['merge']);
        $network = !empty($args['network']) && is_multisite();
        // dry_run: only names the options that would change (preview in the panel)
        $dry_run = !empty($args['dry_run']);
        $written = [];
        $unchanged = [];

        foreach ($options as $name => $value) {
            if (!is_string($name) || $name === '' || strlen($name) > 191) {
                return new WP_Error('bad_request', 'invalid option name', ['status' => 400]);
            }
            if (is_string($value) && is_serialized($value)) {
                return new WP_Error('bad_request', 'option ' . $name . ' must not be a serialized string', ['status' => 400]);
            }

            $current = $network ? get_site_option($name) : get_option($name);
            if ($merge) {
                $value = self::merge_value($current, $value);
            }

            if (maybe_serialize($current) === maybe_serialize($value)) {
                $unchanged[] = $name;
                continue;
            }

            if ($dry_run) {
                $written[] = $name;
                continue;
            }

            $saved = $network ? update_site_option($name, $value) : update_option($name, $value);
            if (!$saved) {
                return new WP_Error('blueprint_option_failed', 'Option ' . $name . ' could not be written', ['status' => 500]);
            }
            $written[] = $name;
        }

        return ['written' => $written, 'unchanged' => $unchanged, 'dry_run' => $dry_run];
    }

    /* Placeholders in option values */

    // {{name}} or {{name.field}}; name is a key of "users"
    const PLACEHOLDER_PATTERN = '/\{\{\s*([a-z0-9_]+)(?:\.([a-z_]+))?\s*\}\}/';

    // "users": placeholder name => login or email of a WordPress user, looked up like the SSO login
    private static function placeholder_users($value) {
        if (!is_array($value) || ($value && array_is_list($value))) {
            return new WP_Error('bad_request', 'users must be an object', ['status' => 400]);
        }

        $users = [];
        foreach ($value as $name => $login) {
            if (!is_string($name) || !preg_match('/^[a-z0-9_]{1,40}$/', $name) || !is_string($login) || trim($login) === '') {
                return new WP_Error('bad_request', 'invalid placeholder user ' . $name, ['status' => 400]);
            }
            $login = trim($login);
            $user = get_user_by('login', sanitize_user($login));
            if (!$user && is_email($login)) {
                $user = get_user_by('email', $login);
            }
            if (!$user) {
                return new WP_Error('blueprint_user_not_found', 'User ' . $login . ' (' . $name . ') not found', ['status' => 404]);
            }
            $users[$name] = $user;
        }

        return $users;
    }

    /**
     * Replaces placeholders in the values, keys stay as they are. A string that is only a
     * placeholder takes the field's value as it is (an array for defender_recipient); within
     * longer text the field is inserted as text. Fields: login (default), id, email, name,
     * role, defender_recipient (a recipient of a Defender report or notification). Names
     * not given in "users" stay unchanged.
     */
    private static function resolve_placeholders($value, array $users) {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $item = self::resolve_placeholders($item, $users);
                if (is_wp_error($item)) {
                    return $item;
                }
                $value[$key] = $item;
            }
            return $value;
        }

        if (!is_string($value) || strpos($value, '{{') === false) {
            return $value;
        }

        if (preg_match(self::PLACEHOLDER_PATTERN, $value, $match) && trim($value) === $match[0] && isset($users[$match[1]])) {
            return self::placeholder_field($users, $match[1], $match[2] ?? '');
        }

        $error = null;
        $text = preg_replace_callback(self::PLACEHOLDER_PATTERN, function ($match) use ($users, &$error) {
            // Names not given in "users" stay as they are (text of other plugins may use {{...}})
            if (!isset($users[$match[1]])) {
                return $match[0];
            }
            $field = self::placeholder_field($users, $match[1], $match[2] ?? '');
            if (is_wp_error($field)) {
                $error = $error ?: $field;
                return '';
            }
            if (!is_scalar($field)) {
                $error = $error ?: new WP_Error('bad_request', 'Placeholder ' . $match[0] . ' must be the whole value', ['status' => 400]);
                return '';
            }
            return (string) $field;
        }, $value);

        return $error ?: $text;
    }

    private static function placeholder_field(array $users, string $name, string $field) {
        if (!isset($users[$name])) {
            return new WP_Error('bad_request', 'Unknown placeholder {{' . $name . '}}', ['status' => 400]);
        }

        $user = $users[$name];
        switch ($field ?: 'login') {
            case 'login':
                return $user->user_login;
            case 'id':
                return (string) $user->ID;
            case 'email':
                return $user->user_email;
            case 'name':
                return $user->display_name;
            case 'role':
                return self::user_role_name($user);
            case 'defender_recipient':
                // As Defender stores the recipients picked in its settings (in_house_recipients)
                return [
                    'name'   => $user->display_name,
                    'id'     => (string) $user->ID,
                    'email'  => $user->user_email,
                    'role'   => self::user_role_name($user),
                    'avatar' => (string) get_avatar_url($user->ID),
                    'status' => 'subscribed',
                ];
            default:
                return new WP_Error('bad_request', 'Unknown placeholder field ' . $name . '.' . $field, ['status' => 400]);
        }
    }

    private static function user_role_name(WP_User $user) {
        $role = $user->roles ? reset($user->roles) : '';
        $names = wp_roles()->get_names();
        return $role && isset($names[$role]) ? translate_user_role($names[$role]) : (string) $role;
    }

    // Options stored as JSON strings (e.g. Defender) are merged as JSON
    private static function merge_value($current, $value) {
        if (is_string($current) && is_array($value)) {
            $decoded = json_decode($current, true);
            if (is_array($decoded)) {
                return wp_json_encode(self::merge_arrays($decoded, $value));
            }
        }

        if (is_object($current)) {
            $current = (array) $current;
        }

        return is_array($current) && is_array($value) ? self::merge_arrays($current, $value) : $value;
    }

    private static function merge_arrays(array $base, array $value) {
        if (array_is_list($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $base[$key] = isset($base[$key]) && is_array($base[$key]) && is_array($item) ? self::merge_arrays($base[$key], $item) : $item;
        }

        return $base;
    }

    /* wp_config */

    // Only what the helper allows (memory limits among others)
    private static function action_wp_config(array $args) {
        global $supportWpHelper;

        $constants = $args['constants'] ?? null;
        if (!is_array($constants) || !$constants || array_is_list($constants)) {
            return new WP_Error('bad_request', 'constants must be a non-empty object', ['status' => 400]);
        }

        if (!is_object($supportWpHelper) || !method_exists($supportWpHelper, 'put_into_wp_config')) {
            return new WP_Error('blueprint_unavailable', 'The wp-config.php helper is not available', ['status' => 501]);
        }

        $result = [];
        foreach ($constants as $constant => $value) {
            if (!in_array($constant, ['WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT'], true)) {
                return new WP_Error('bad_request', 'Constant ' . $constant . ' is not allowed', ['status' => 400]);
            }

            if (defined($constant) && (string) constant($constant) === (string) $value) {
                $result[$constant] = 'unchanged';
                continue;
            }

            if ($supportWpHelper->put_into_wp_config($constant, $value) !== 'success') {
                return new WP_Error('blueprint_wp_config_failed', 'wp-config.php could not be updated (' . $constant . ')', ['status' => 500]);
            }
            $result[$constant] = 'written';
        }

        return $result;
    }

    /* settings */

    private static function action_settings(array $args) {
        $done = [];

        if (isset($args['timezone'])) {
            $timezone = (string) $args['timezone'];
            if (!in_array($timezone, timezone_identifiers_list(), true)) {
                return new WP_Error('bad_request', 'Unknown time zone', ['status' => 400]);
            }
            if (get_option('timezone_string') !== $timezone) {
                update_option('timezone_string', $timezone);
                update_option('gmt_offset', '');
                $done[] = 'timezone';
            }
        }

        if (!empty($args['close_comments'])) {
            foreach (['default_comment_status', 'default_ping_status'] as $name) {
                if (get_option($name) !== 'closed') {
                    update_option($name, 'closed');
                    $done[] = $name;
                }
            }
        }

        if (isset($args['permalink_structure'])) {
            $structure = (string) $args['permalink_structure'];
            if ($structure === '' || $structure[0] !== '/' || strlen($structure) > 200) {
                return new WP_Error('bad_request', 'Invalid permalink structure', ['status' => 400]);
            }
            // Only when there are none yet ("Plain"), an existing structure stays
            if ((string) get_option('permalink_structure') === '') {
                global $wp_rewrite;
                $wp_rewrite->set_permalink_structure($structure);
                flush_rewrite_rules(false);
                $done[] = 'permalink_structure';
            }
        }

        if (isset($args['admin_email'])) {
            $email = sanitize_email((string) $args['admin_email']);
            if (!is_email($email)) {
                return new WP_Error('bad_request', 'Invalid admin email', ['status' => 400]);
            }
            // Right away, without the confirmation mail of the settings page
            if (get_option('admin_email') !== $email) {
                update_option('admin_email', $email);
                delete_option('adminhash');
                delete_option('new_admin_email');
                $done[] = 'admin_email';
            }
        }

        return ['changed' => $done];
    }

    /* users */

    // An administrator for the agency; a new one gets a random password (login via SSO)
    private static function action_user_ensure(array $args) {
        $login = sanitize_user((string) ($args['login'] ?? ''), true);
        $email = sanitize_email((string) ($args['email'] ?? ''));
        if ($login === '' || !is_email($email)) {
            return new WP_Error('bad_request', 'login and email are required', ['status' => 400]);
        }

        $user = get_user_by('login', $login);
        if (!$user) {
            $by_email = get_user_by('email', $email);
            if ($by_email) {
                return new WP_Error('blueprint_user_email_taken', 'The email is used by user ' . $by_email->user_login, ['status' => 409]);
            }

            $user_id = wp_insert_user([
                'user_login' => $login,
                'user_email' => $email,
                'user_pass'  => wp_generate_password(32, true, true),
                'role'       => 'administrator',
            ]);
            if (is_wp_error($user_id)) {
                return new WP_Error('blueprint_user_failed', $user_id->get_error_message(), ['status' => 500]);
            }
            $user = get_user_by('id', $user_id);
            $action = 'created';
        } else {
            $action = 'exists';
            if (!in_array('administrator', (array) $user->roles, true)) {
                $user->set_role('administrator');
                $action = 'promoted';
            }
        }

        if (is_multisite() && !is_super_admin($user->ID)) {
            grant_super_admin($user->ID);
        }

        return ['login' => $user->user_login, 'action' => $action];
    }

    // Content of the user goes to another user: "reassign" (login, chosen in the panel) or the
    // first other administrator. On a multisite the content of every site is reassigned before the
    // user is deleted (wpmu_delete_user would delete it).
    private static function action_user_remove(array $args) {
        $login = sanitize_user((string) ($args['login'] ?? ''), true);
        $user = $login !== '' ? get_user_by('login', $login) : false;
        if (!$user) {
            return ['login' => $login, 'action' => 'not_found'];
        }

        require_once ABSPATH . 'wp-admin/includes/user.php';

        $reassign = null;
        if (isset($args['reassign']) && $args['reassign'] !== '') {
            $target = get_user_by('login', sanitize_user((string) $args['reassign'], true));
            if (!$target || (int) $target->ID === (int) $user->ID) {
                return new WP_Error('bad_request', 'The user for the content (' . (string) $args['reassign'] . ') does not exist', ['status' => 400]);
            }
            $reassign = (int) $target->ID;
        } else {
            foreach (get_users(['role' => 'administrator', 'fields' => 'ID', 'exclude' => [$user->ID], 'number' => 1, 'orderby' => 'ID']) as $id) {
                $reassign = (int) $id;
            }
        }

        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            if (!$reassign) {
                return new WP_Error('blueprint_user_no_reassign', 'No other user takes over the content', ['status' => 409]);
            }
            foreach (array_keys(get_blogs_of_user($user->ID, true)) as $blog_id) {
                remove_user_from_blog($user->ID, (int) $blog_id, $reassign);
            }
            revoke_super_admin($user->ID);
            $deleted = wpmu_delete_user($user->ID);
        } else {
            $deleted = wp_delete_user($user->ID, $reassign);
        }

        if (!$deleted) {
            return new WP_Error('blueprint_user_failed', 'The user could not be deleted', ['status' => 500]);
        }

        $target = $reassign ? get_user_by('id', $reassign) : null;
        return ['login' => $login, 'action' => 'deleted', 'reassigned_to' => $target ? $target->user_login : null];
    }

    /* themes */

    private static function action_themes_delete_inactive(array $args) {
        if (is_multisite()) {
            return new WP_Error('blueprint_multisite', 'Not on a multisite network (themes may be active on other sites)', ['status' => 409]);
        }

        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';

        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('blueprint_filesystem', 'The site cannot write files directly (FTP credentials required)', ['status' => 409]);
        }

        $keep = [get_stylesheet(), get_template()];
        $deleted = [];
        foreach (array_keys(wp_get_themes()) as $slug) {
            if (in_array($slug, $keep, true)) {
                continue;
            }
            $result = delete_theme($slug);
            if (is_wp_error($result) || !$result) {
                return new WP_Error('blueprint_theme_failed', 'Theme ' . $slug . ' could not be deleted', ['status' => 500, 'deleted' => $deleted]);
            }
            $deleted[] = $slug;
        }

        return ['deleted' => $deleted];
    }

    /* themes */

    private static function theme_slug($value) {
        $slug = is_string($value) ? trim($value) : '';
        return preg_match('/^[A-Za-z0-9._-]{1,100}$/', $slug) && !str_contains($slug, '..') ? $slug : null;
    }

    /**
     * Installs a theme from a ZIP (panel storage or wordpress.org): the package must unpack to
     * the folder "slug" with a style.css. An installed theme is overwritten by the same or a
     * newer version and left as it is by an older one. "activate" switches the site to it.
     */
    private static function action_theme_install(array $args) {
        $slug = self::theme_slug($args['slug'] ?? null);
        if (!$slug) {
            return new WP_Error('bad_request', 'slug must be a theme folder', ['status' => 400]);
        }
        $url = is_string($args['url'] ?? null) ? trim($args['url']) : '';
        $parts = wp_parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || !in_array(strtolower($parts['host'] ?? ''), self::THEME_HOSTS, true)) {
            return new WP_Error('bad_request', 'url must be https on one of ' . implode(', ', self::THEME_HOSTS), ['status' => 400]);
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('blueprint_filesystem', 'The site cannot write files directly (FTP credentials required)', ['status' => 409]);
        }

        $existing = wp_get_theme($slug);
        $old_version = $existing->exists() ? (string) $existing->get('Version') : null;

        self::$theme_install = ['slug' => $slug, 'installed_version' => $old_version];
        add_filter('upgrader_source_selection', [self::class, 'check_theme_source'], 10, 4);
        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Theme_Upgrader($skin);
        $result = $upgrader->install($url, ['overwrite_package' => $existing->exists()]);
        remove_filter('upgrader_source_selection', [self::class, 'check_theme_source'], 10);
        $package_version = self::$theme_install['package_version'] ?? null;
        self::$theme_install = null;

        if (is_wp_error($result) && $result->get_error_code() === 'theme_package_older') {
            $action = 'skipped_newer';
        } elseif (is_wp_error($result)) {
            return new WP_Error('blueprint_theme_install_failed', $result->get_error_message(), ['status' => 502]);
        } elseif ($result !== true) {
            $errors = $skin->get_errors();
            return new WP_Error('blueprint_theme_install_failed', $errors->has_errors() ? $errors->get_error_message() : 'Installing failed', ['status' => 502]);
        } else {
            $action = $old_version !== null ? 'updated' : 'installed';
        }

        wp_clean_themes_cache();
        $activated = false;
        if (!empty($args['activate']) && get_stylesheet() !== $slug) {
            switch_theme($slug);
            $activated = get_stylesheet() === $slug;
        }

        $theme = wp_get_theme($slug);
        return [
            'slug'            => $slug,
            'action'          => $action,
            'old_version'     => $old_version,
            'version'         => $theme->exists() ? (string) $theme->get('Version') : null,
            'package_version' => $package_version,
            'activated'       => $activated,
        ];
    }

    // Runs once the package is unpacked: the expected folder with a style.css, not older than installed
    public static function check_theme_source($source, $remote_source, $upgrader, $hook_extra) {
        if (is_wp_error($source) || self::$theme_install === null) {
            return $source;
        }
        $style = trailingslashit($source) . 'style.css';
        if (basename(untrailingslashit($source)) !== self::$theme_install['slug'] || !file_exists($style)) {
            return new WP_Error('theme_package_mismatch', 'The package does not contain the theme ' . self::$theme_install['slug']);
        }
        $data = get_file_data($style, ['Version' => 'Version']);
        $version = trim((string) ($data['Version'] ?? ''));
        self::$theme_install['package_version'] = $version !== '' ? $version : null;
        $installed = self::$theme_install['installed_version'];
        if ($installed && $version !== '' && version_compare($version, $installed, '<')) {
            return new WP_Error('theme_package_older', 'Installed version ' . $installed . ' is newer than ' . $version);
        }
        return $source;
    }

    // Deletes one theme; never the active theme or its parent, not on a multisite network
    private static function action_theme_delete(array $args) {
        $slug = self::theme_slug($args['slug'] ?? null);
        if (!$slug) {
            return new WP_Error('bad_request', 'slug must be a theme folder', ['status' => 400]);
        }
        if (is_multisite()) {
            return new WP_Error('blueprint_multisite', 'Not on a multisite network (themes may be active on other sites)', ['status' => 409]);
        }
        if (in_array($slug, [get_stylesheet(), get_template()], true)) {
            return new WP_Error('blueprint_theme_active', 'Theme ' . $slug . ' is active (or the parent of the active theme)', ['status' => 409]);
        }
        if (!wp_get_theme($slug)->exists()) {
            return ['slug' => $slug, 'deleted' => false, 'missing' => true];
        }

        require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('blueprint_filesystem', 'The site cannot write files directly (FTP credentials required)', ['status' => 409]);
        }
        $result = delete_theme($slug);
        if (is_wp_error($result) || !$result) {
            return new WP_Error('blueprint_theme_failed', 'Theme ' . $slug . ' could not be deleted', ['status' => 500]);
        }
        return ['slug' => $slug, 'deleted' => true, 'missing' => false];
    }

    /* access */

    /**
     * Removes the access the maintenance gave us, only what the panel chose from the preview of
     * status(): "temp_logins" (user ids of temporary logins), "app_passwords" (uuids of
     * application passwords named after the panel and its tools) and "emails" (recipients of
     * Defender reports and notifications); each a list, empty for none. The agency admin user goes
     * with user_remove.
     */
    private static function action_access_remove(array $args) {
        foreach (['temp_logins', 'app_passwords', 'emails'] as $key) {
            if (!isset($args[$key]) || !is_array($args[$key]) || !array_is_list($args[$key]) || count($args[$key]) > 200) {
                return new WP_Error('bad_request', $key . ' must be a list', ['status' => 400]);
            }
        }
        $emails = array_values(array_filter(array_map(function ($email) {
            return is_string($email) && is_email(trim($email)) ? strtolower(trim($email)) : null;
        }, $args['emails'])));
        $chosen_logins = array_values(array_filter(array_map('intval', $args['temp_logins'])));
        $chosen_passwords = array_values(array_filter($args['app_passwords'], 'is_string'));

        // Temporary logins (modules/temp-login)
        $temp_logins = 0;
        $module = $GLOBALS['support_wp_temp_login'] ?? null;
        if ($chosen_logins && is_object($module) && method_exists($module, 'revoke_ids')) {
            $temp_logins = (int) $module->revoke_ids($chosen_logins);
        }

        // Own application passwords of any user
        $app_passwords = [];
        foreach (self::own_app_passwords() as $item) {
            if (!in_array($item['uuid'], $chosen_passwords, true)) {
                continue;
            }
            WP_Application_Passwords::delete_application_password($item['user_id'], $item['uuid']);
            $app_passwords[] = $item['name'];
        }

        $recipients = $emails ? self::remove_defender_recipients($emails) : 0;

        return [
            'temp_logins'         => $temp_logins,
            'app_passwords'       => $app_passwords,
            'defender_recipients' => $recipients,
        ];
    }

    // Application passwords of any user named after the panel and its tools
    private static function own_app_passwords() {
        $list = [];
        if (!class_exists('WP_Application_Passwords')) {
            return $list;
        }
        $users = get_users(['meta_key' => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, 'fields' => ['ID', 'user_login'], 'number' => 500, 'blog_id' => 0]);
        foreach ($users as $user) {
            foreach (WP_Application_Passwords::get_user_application_passwords((int) $user->ID) as $item) {
                $name = (string) ($item['name'] ?? '');
                if (preg_match(self::OWN_APP_PASSWORD_NAMES, $name)) {
                    $list[] = ['user_id' => (int) $user->ID, 'user' => $user->user_login, 'uuid' => (string) $item['uuid'], 'name' => $name];
                }
            }
        }
        return $list;
    }

    // Email addresses of all recipients of Defender reports and notifications
    private static function defender_recipient_emails() {
        global $wpdb;
        $emails = [];
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('wd_') . '%'));
        foreach ($names as $name) {
            $value = get_option($name);
            $json = is_string($value) ? json_decode($value, true) : null;
            $data = is_array($json) ? $json : $value;
            if (is_array($data)) {
                self::collect_recipients($data, $emails);
            }
        }
        return array_values(array_unique($emails));
    }

    private static function collect_recipients(array $data, array &$emails) {
        foreach ($data as $key => $item) {
            if (in_array($key, ['in_house_recipients', 'out_house_recipients'], true) && is_array($item)) {
                foreach ($item as $recipient) {
                    $email = is_array($recipient) ? strtolower(trim((string) ($recipient['email'] ?? ''))) : '';
                    if ($email !== '') {
                        $emails[] = $email;
                    }
                }
            } elseif (is_array($item)) {
                self::collect_recipients($item, $emails);
            }
        }
    }

    // Defender keeps its reports and notifications in wd_* options (in_house_recipients,
    // out_house_recipients); the recipients with one of the emails are taken out
    private static function remove_defender_recipients(array $emails) {
        global $wpdb;
        $removed = 0;
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('wd_') . '%'));
        foreach ($names as $name) {
            $value = get_option($name);
            $json = is_string($value) ? json_decode($value, true) : null;
            $data = is_array($json) ? $json : $value;
            if (!is_array($data)) {
                continue;
            }
            $count = 0;
            $cleaned = self::filter_recipients($data, $emails, $count);
            if ($count > 0) {
                update_option($name, is_array($json) ? wp_json_encode($cleaned) : $cleaned);
                $removed += $count;
            }
        }
        return $removed;
    }

    private static function filter_recipients(array $data, array $emails, &$count) {
        foreach ($data as $key => $item) {
            if (in_array($key, ['in_house_recipients', 'out_house_recipients'], true) && is_array($item)) {
                $kept = [];
                foreach ($item as $recipient) {
                    $email = is_array($recipient) ? strtolower(trim((string) ($recipient['email'] ?? ''))) : '';
                    if ($email !== '' && in_array($email, $emails, true)) {
                        $count++;
                        continue;
                    }
                    $kept[] = $recipient;
                }
                $data[$key] = $kept;
            } elseif (is_array($item)) {
                $data[$key] = self::filter_recipients($item, $emails, $count);
            }
        }
        return $data;
    }

    /* paths */

    // Folders directly in wp-content (e.g. updraft, smush-webp)
    private static function action_paths_delete(array $args) {
        $paths = $args['paths'] ?? null;
        if (!is_array($paths) || !$paths || !array_is_list($paths) || count($paths) > 20) {
            return new WP_Error('bad_request', 'paths must be a non-empty list', ['status' => 400]);
        }

        foreach ($paths as $path) {
            if (!is_string($path) || !preg_match('/^[A-Za-z0-9._-]+$/', $path) || $path[0] === '.' || in_array(strtolower($path), self::PROTECTED_PATHS, true)) {
                return new WP_Error('bad_request', 'Path not allowed: ' . (is_string($path) ? $path : '?'), ['status' => 400]);
            }
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (get_filesystem_method() !== 'direct' || !WP_Filesystem()) {
            return new WP_Error('blueprint_filesystem', 'The site cannot write files directly (FTP credentials required)', ['status' => 409]);
        }

        global $wp_filesystem;
        $result = [];
        foreach ($paths as $path) {
            $full = trailingslashit(WP_CONTENT_DIR) . $path;
            if (!file_exists($full)) {
                $result[$path] = 'not_found';
                continue;
            }
            if (!$wp_filesystem->delete($full, true)) {
                return new WP_Error('blueprint_path_failed', $path . ' could not be deleted', ['status' => 500]);
            }
            $result[$path] = 'deleted';
        }

        return $result;
    }

    /* UpdraftPlus */

    /**
     * Starts a full backup (database and files) like "Backup now" in
     * UpdraftPlus. It runs in the background; the panel watches the last
     * backup in site/updraftplus.
     */
    private static function action_updraftplus_backup(array $args) {
        global $updraftplus;

        if (!is_object($updraftplus) || !class_exists('UpdraftPlus_Options')) {
            return new WP_Error('blueprint_updraftplus_missing', 'UpdraftPlus is not active', ['status' => 409]);
        }

        $options = [
            'nocloud'          => 0,
            'use_nonce'        => substr(md5(wp_generate_password(20, false)), 0, 12),
            'always_keep'      => !empty($args['keep']),
            'label'            => 'WP Supra',
            'incremental'      => 0,
        ];

        $scheduled = wp_schedule_single_event(time(), 'updraft_backupnow_backup_all', [$options]);
        if ($scheduled === false) {
            return new WP_Error('blueprint_backup_failed', 'The backup could not be scheduled', ['status' => 500]);
        }

        spawn_cron();

        return ['nonce' => $options['use_nonce'], 'started_at' => gmdate('c')];
    }

    /* Smush */

    // Bulk Smush of the media library through Smush's own background processes (as its admin
    // page does, without the nonce and capability checks of the AJAX handlers). The lists of
    // images to smush come from Smush's media library scan: an outdated or missing scan runs
    // first and starts the bulk smush itself when it is done (optimize_on_scan_completed).
    private static function smush_parts() {
        $bulk_class = '\Smush\Core\Bulk\Background_Bulk_Smush_Controller';
        $scan_class = '\Smush\Core\Media_Library\Background_Media_Library_Scanner';
        if (!class_exists('WP_Smush') || !class_exists($bulk_class) || !class_exists($scan_class)) {
            return new WP_Error('blueprint_smush_missing', 'Smush is not active (or too old for background bulk smush)', ['status' => 409]);
        }
        $bulk = $bulk_class::get_instance();
        $scan = $scan_class::get_instance();
        if (!method_exists($bulk, 'start_bulk_smush_direct') || !method_exists($scan, 'start_background_scan_direct')) {
            return new WP_Error('blueprint_smush_missing', 'This Smush version cannot start the bulk smush from outside', ['status' => 409]);
        }
        $stats_class = '\Smush\Core\Stats\Global_Stats';
        // No answer from the stats: scan first (a scan is never wrong, only slower)
        $outdated = true;
        try {
            if (class_exists($stats_class) && method_exists($stats_class, 'get')) {
                $outdated = (bool) $stats_class::get()->is_outdated();
            }
        } catch (\Throwable $error) {
            $outdated = true;
        }
        return ['bulk' => $bulk, 'scan' => $scan, 'outdated' => $outdated];
    }

    private static function smush_state(array $parts) {
        return [
            'outdated' => $parts['outdated'],
            'scan'     => $parts['scan']->get_background_process()->get_status()->to_array(),
            'bulk'     => $parts['bulk']->get_background_process()->get_status()->to_array(),
        ];
    }

    private static function action_smush_bulk(array $args) {
        $parts = self::smush_parts();
        if (is_wp_error($parts)) {
            return $parts;
        }
        $state = self::smush_state($parts);
        if (!empty($state['scan']['in_processing']) || !empty($state['bulk']['in_processing'])) {
            return ['phase' => !empty($state['scan']['in_processing']) ? 'scan' : 'bulk', 'already_running' => true] + $state;
        }

        if ($parts['outdated']) {
            // Smush reads the flag from the request; the bulk smush starts when the scan is done
            $_REQUEST['optimize_on_scan_completed'] = 1;
            $started = $parts['scan']->start_background_scan_direct();
            unset($_REQUEST['optimize_on_scan_completed']);
            if (is_wp_error($started)) {
                return new WP_Error('blueprint_smush_failed', $started->get_error_message(), ['status' => 409]);
            }
            return ['phase' => 'scan', 'already_running' => false] + self::smush_state($parts);
        }

        $started = $parts['bulk']->start_bulk_smush_direct();
        if ($started === false) {
            // Hub access required (lossy level without WPMU DEV) or no loopback requests on this server
            return new WP_Error('blueprint_smush_failed', 'Smush did not start the bulk smush (WPMU DEV Hub access or loopback requests missing)', ['status' => 409]);
        }
        return ['phase' => 'bulk', 'already_running' => false] + self::smush_state(self::smush_parts());
    }

    private static function action_smush_status(array $args) {
        $parts = self::smush_parts();
        return is_wp_error($parts) ? $parts : self::smush_state($parts);
    }

    /* Licences */

    private static function license_status() {
        $rocket = get_option('wp_rocket_settings');

        return [
            'wp-rocket'   => defined('WP_ROCKET_KEY') || (is_array($rocket) && !empty($rocket['consumer_key'])),
            'updraftplus' => (string) get_site_option('updraftplus-addons_siteid') !== '' && is_array(get_site_option('updraftplus-addons_options')) && !empty(get_site_option('updraftplus-addons_options')['email']),
            'wpmudev'     => (string) get_site_option('wpmudev_apikey') !== '',
        ];
    }

    /**
     * Removes the licence of a plugin from the site. What the vendor counts
     * (domains in the account) is only released where the plugin offers it;
     * "note" tells the panel what is left to do by hand.
     */
    private static function action_license_revoke(array $args) {
        $plugin = (string) ($args['plugin'] ?? '');

        switch ($plugin) {
            case 'wp-rocket':
                $settings = get_option('wp_rocket_settings');
                if (is_array($settings)) {
                    unset($settings['consumer_key'], $settings['consumer_email'], $settings['secret_key']);
                    update_option('wp_rocket_settings', $settings);
                }
                delete_transient('wp_rocket_customer_data');
                return [
                    'plugin' => $plugin,
                    'action' => 'removed',
                    'note'   => defined('WP_ROCKET_KEY') ? 'WP_ROCKET_KEY is defined in wp-config.php' : 'Remove the domain in the WP Rocket account',
                ];

            case 'updraftplus':
                // UpdraftPlus has no public disconnect: the account is removed from the site
                delete_site_option('updraftplus-addons_options');
                delete_site_option('updraftplus-addons_siteid');
                delete_site_option('external_updates-updraftplus');
                return [
                    'plugin' => $plugin,
                    'action' => 'removed',
                    'note'   => 'Release the site in the UpdraftPlus account',
                ];

            case 'wpmudev':
                return self::wpmudev_logout();
        }

        return new WP_Error('bad_request', 'Unknown licence', ['status' => 400]);
    }

    /* WPMU DEV */

    private static function wpmudev_loaded() {
        return class_exists('WPMUDEV_Dashboard') && is_object(WPMUDEV_Dashboard::$api ?? null);
    }

    private static function wpmudev_status() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $installed = file_exists(WP_PLUGIN_DIR . '/' . self::WPMUDEV_DASHBOARD);
        $status = [
            'installed' => $installed,
            'active'    => $installed && (is_plugin_active(self::WPMUDEV_DASHBOARD) || (is_multisite() && is_plugin_active_for_network(self::WPMUDEV_DASHBOARD))),
            'connected' => (string) get_site_option('wpmudev_apikey') !== '',
            'sso'       => null,
            'autoupdate_dashboard' => null,
        ];

        if (self::wpmudev_loaded() && is_object(WPMUDEV_Dashboard::$settings ?? null) && method_exists(WPMUDEV_Dashboard::$settings, 'get')) {
            try {
                $status['sso'] = (bool) WPMUDEV_Dashboard::$settings->get('enable_sso', 'flags');
                $status['autoupdate_dashboard'] = (bool) WPMUDEV_Dashboard::$settings->get('autoupdate_dashboard', 'flags');
            } catch (Throwable $e) {
                // Unknown Dashboard version: left unknown
            }
        }

        return $status;
    }

    /**
     * Logs the WPMU DEV Dashboard in with the API key (the site joins the
     * Hub), installs the given projects through the Dashboard and sets SSO
     * and the Dashboard's own auto update. The Dashboard plugin itself must
     * be installed and active before (site/plugins/install).
     */
    private static function action_wpmudev_connect(array $args) {
        $key = is_string($args['api_key'] ?? null) ? trim($args['api_key']) : '';
        if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $key)) {
            return new WP_Error('bad_request', 'Invalid API key', ['status' => 400]);
        }

        if (!self::wpmudev_loaded()) {
            return new WP_Error('blueprint_wpmudev_missing', 'The WPMU DEV Dashboard is not active', ['status' => 409]);
        }

        $api = WPMUDEV_Dashboard::$api;
        $result = ['connected' => false, 'projects' => [], 'settings' => []];

        try {
            if (!method_exists($api, 'set_key')) {
                return new WP_Error('blueprint_wpmudev_api', 'Unknown WPMU DEV Dashboard version', ['status' => 501]);
            }

            if ((string) get_site_option('wpmudev_apikey') !== $key) {
                $api->set_key($key);
            }

            if (method_exists($api, 'hub_sync')) {
                $api->hub_sync(false, true);
            } elseif (method_exists($api, 'refresh_membership_data')) {
                $api->refresh_membership_data();
            }

            if (method_exists($api, 'get_membership_status')) {
                $membership = $api->get_membership_status();
                if (in_array($membership, ['free', 'expired', 'paused', ''], true)) {
                    return new WP_Error('blueprint_wpmudev_membership', 'WPMU DEV membership: ' . ($membership ?: 'unknown'), ['status' => 409]);
                }
            }
            $result['connected'] = (string) get_site_option('wpmudev_apikey') === $key;
        } catch (Throwable $e) {
            return new WP_Error('blueprint_wpmudev_failed', 'Login: ' . $e->getMessage(), ['status' => 502]);
        }

        $settings = WPMUDEV_Dashboard::$settings ?? null;
        $flags = [];
        if (array_key_exists('sso', $args)) {
            $flags['enable_sso'] = (bool) $args['sso'];
        }
        if (array_key_exists('autoupdate_dashboard', $args)) {
            $flags['autoupdate_dashboard'] = (bool) $args['autoupdate_dashboard'];
        }
        foreach ($flags as $name => $value) {
            try {
                if (is_object($settings) && method_exists($settings, 'set')) {
                    $settings->set($name, $value, 'flags');
                    $result['settings'][$name] = $value;
                }
            } catch (Throwable $e) {
                $result['settings'][$name] = 'failed: ' . $e->getMessage();
            }
        }
        // SSO logs in as the connecting admin: the first administrator
        if (!empty($flags['enable_sso']) && is_object($settings) && method_exists($settings, 'set')) {
            $admin = get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1, 'orderby' => 'ID']);
            if ($admin) {
                try {
                    $settings->set('sso_userid', (int) $admin[0], 'general');
                } catch (Throwable $e) {
                    // Older Dashboard: SSO picks the user itself
                }
            }
        }

        $projects = $args['projects'] ?? [];
        if (!is_array($projects) || !array_is_list($projects) || count($projects) > 20) {
            return new WP_Error('bad_request', 'projects must be a list', ['status' => 400]);
        }

        $upgrader = WPMUDEV_Dashboard::$upgrader ?? null;
        foreach ($projects as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0) {
                continue;
            }
            if (!is_object($upgrader) || !method_exists($upgrader, 'install')) {
                $result['projects'][$pid] = 'failed: Unknown WPMU DEV Dashboard version';
                continue;
            }

            try {
                if (method_exists($upgrader, 'is_project_installed') && $upgrader->is_project_installed($pid)) {
                    $result['projects'][$pid] = 'installed_before';
                    continue;
                }
                $ok = $upgrader->install($pid);
                if ($ok) {
                    $result['projects'][$pid] = 'installed';
                } else {
                    $error = method_exists($upgrader, 'get_error') ? $upgrader->get_error() : null;
                    $message = is_array($error) ? ($error['message'] ?? 'unknown') : 'unknown';
                    $result['projects'][$pid] = 'failed: ' . wp_strip_all_tags((string) $message);
                }
            } catch (Throwable $e) {
                $result['projects'][$pid] = 'failed: ' . $e->getMessage();
            }
        }

        // Install leaves the projects inactive
        if (!function_exists('activate_plugin')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $activate = $args['activate'] ?? [];
        if (is_array($activate) && array_is_list($activate)) {
            wp_clean_plugins_cache();
            foreach ($activate as $file) {
                if (!is_string($file) || !preg_match('#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\.php$#', $file) || !file_exists(WP_PLUGIN_DIR . '/' . $file)) {
                    continue;
                }
                if (!is_plugin_active($file)) {
                    $activated = activate_plugin($file, '', is_multisite());
                    $result['activated'][$file] = is_wp_error($activated) ? 'failed: ' . $activated->get_error_message() : 'activated';
                }
            }
        }

        return $result;
    }

    // Leaves the Hub: the site's API key is removed
    private static function wpmudev_logout() {
        $note = null;

        if (self::wpmudev_loaded()) {
            try {
                $site = WPMUDEV_Dashboard::$site ?? null;
                if (is_object($site) && method_exists($site, 'logout')) {
                    $site->logout(false);
                } elseif (method_exists(WPMUDEV_Dashboard::$api, 'set_key')) {
                    WPMUDEV_Dashboard::$api->set_key('');
                }
            } catch (Throwable $e) {
                $note = 'Logout: ' . $e->getMessage();
            }
        }

        delete_site_option('wpmudev_apikey');

        return [
            'plugin' => 'wpmudev',
            'action' => 'removed',
            'note'   => $note ?? 'Check that the site is gone from the WPMU DEV Hub',
        ];
    }
}
