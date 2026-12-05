<?php

if (!defined('ABSPATH')) { exit; }

/**
 * Website mode: live (shown as Production), development (a new website, not yet
 * in production) or staging (a copy of the production website for tests). WP
 * Supra leads: in development and staging it runs fewer checks and switches the
 * PHP and JS error capture off (modules/errors) when the mode changes. The
 * plugin keeps a copy, so a WordPress admin can switch it here as well (pushed
 * to the app, see push_to_app()) and the app reads it with the inventory
 * (section "site_mode"); the newer change wins.
 *
 * A change can come with options applied on the website: discourage search
 * engines, simulate emails (FluentSMTP), WP_ENVIRONMENT_TYPE in wp-config.php,
 * the admin color scheme "Sunrise" and, when staging is left, UpdraftPlus.
 */
class SUPPORT_WP_SITE_MODE {

    const OPTION_KEY = 'support_wp_site_mode';

    const MODES = ['live', 'development', 'staging'];

    const OPTIONS = ['noindex', 'mailSimulation', 'environmentType', 'colorScheme', 'updraftplus'];

    // WP_ENVIRONMENT_TYPE per mode
    const ENVIRONMENT_TYPES = [
        'live' => 'production',
        'development' => 'development',
        'staging' => 'staging',
    ];

    const UPDRAFTPLUS_PLUGIN = 'updraftplus/updraftplus.php';

    public function __construct() {
        add_action('admin_bar_menu', [$this, 'admin_bar_badge'], 5);
        add_action('admin_head', [$this, 'badge_style']);
        add_action('wp_head', [$this, 'badge_style']);
        // The color scheme follows the mode instead of being stored per user
        add_filter('get_user_option_admin_color', [$this, 'admin_color'], 20);
    }

    public static function get(): array {
        $stored = get_option(self::OPTION_KEY);
        $stored = is_array($stored) ? $stored : [];

        return [
            'mode' => in_array($stored['mode'] ?? '', self::MODES, true) ? $stored['mode'] : 'live',
            'changed_at' => is_string($stored['changed_at'] ?? null) ? $stored['changed_at'] : null,
            'changed_by' => is_string($stored['changed_by'] ?? null) ? $stored['changed_by'] : null,
            // false: a change made here has not reached WP Supra yet
            'synced' => ($stored['synced'] ?? true) !== false,
            'color_scheme' => !empty($stored['color_scheme']),
        ];
    }

    public static function mode(): string {
        return self::get()['mode'];
    }

    // Dev or staging
    public static function is_quiet(): bool {
        return self::mode() !== 'live';
    }

    public static function is_mode($mode): bool {
        return is_string($mode) && in_array($mode, self::MODES, true);
    }

    private static function store(array $values) {
        update_option(self::OPTION_KEY, array_merge(self::get(), $values), false);
    }

    /**
     * What the website looks like now (sent with the mode, shown in the go-live
     * dialog of WP Supra).
     */
    public static function settings(): array {
        global $supportWpHelper;

        $fluent = get_option('fluentmail-settings');
        $environment_fixed = defined('WP_ENVIRONMENT_TYPE') && $supportWpHelper && !$supportWpHelper->wp_config_defines('WP_ENVIRONMENT_TYPE');

        return [
            'noindex' => (string) get_option('blog_public') === '0',
            'mail_simulation' => is_array($fluent) ? (($fluent['misc']['simulate_emails'] ?? 'no') === 'yes') : null,
            'environment_type' => function_exists('wp_get_environment_type') ? wp_get_environment_type() : null,
            'environment_type_fixed' => $environment_fixed,
        ];
    }

    // Inventory section "site_mode"
    public static function inventory(): array {
        $state = self::get();

        return [
            'mode' => $state['mode'],
            'changed_at' => $state['changed_at'],
            'changed_by' => $state['changed_by'],
            'settings' => self::settings(),
        ];
    }

    /**
     * Stores the mode and applies the chosen options. $apply: [option => bool],
     * only true ones are applied. Returns [option => 'done' | 'skipped: …' | 'failed: …'].
     */
    public static function change(string $mode, string $changed_at, string $changed_by, bool $synced, array $apply = []): array {
        $from = self::mode();
        $values = [
            'mode' => $mode,
            'changed_at' => $changed_at,
            'changed_by' => $changed_by,
            'synced' => $synced,
        ];
        if (!empty($apply['colorScheme'])) {
            $values['color_scheme'] = $mode !== 'live';
        }
        self::store($values);

        $applied = [];
        foreach (self::OPTIONS as $option) {
            if (empty($apply[$option]) || $option === 'colorScheme') {
                continue;
            }
            try {
                $applied[$option] = self::apply_option($option, $from, $mode);
            } catch (Throwable $e) {
                $applied[$option] = 'failed: ' . $e->getMessage();
            }
        }
        if (!empty($apply['colorScheme'])) {
            $applied['colorScheme'] = 'done';
        }

        return $applied;
    }

    private static function apply_option(string $option, string $from, string $to): string {
        global $supportWpHelper;
        $quiet = $to !== 'live';

        switch ($option) {
            case 'noindex':
                update_option('blog_public', $quiet ? '0' : '1');
                return 'done';

            case 'mailSimulation':
                $settings = get_option('fluentmail-settings');
                if (!is_array($settings)) {
                    return 'skipped: FluentSMTP is not set up';
                }
                if (!isset($settings['misc']) || !is_array($settings['misc'])) {
                    $settings['misc'] = [];
                }
                $settings['misc']['simulate_emails'] = $quiet ? 'yes' : 'no';
                update_option('fluentmail-settings', $settings);
                return 'done';

            case 'environmentType':
                if (defined('WP_ENVIRONMENT_TYPE') && !$supportWpHelper->wp_config_defines('WP_ENVIRONMENT_TYPE')) {
                    return 'skipped: set by the hosting (' . WP_ENVIRONMENT_TYPE . ')';
                }
                $status = $supportWpHelper->put_into_wp_config('WP_ENVIRONMENT_TYPE', self::ENVIRONMENT_TYPES[$to]);
                return $status === 'success' ? 'done' : 'failed: wp-config.php could not be written';

            case 'updraftplus':
                if ($from !== 'staging' || $to === 'staging') {
                    return 'skipped';
                }
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
                if (!file_exists(WP_PLUGIN_DIR . '/' . self::UPDRAFTPLUS_PLUGIN)) {
                    return 'skipped: UpdraftPlus is not installed';
                }
                if (is_plugin_active(self::UPDRAFTPLUS_PLUGIN)) {
                    return 'done';
                }
                $result = activate_plugin(self::UPDRAFTPLUS_PLUGIN);
                return is_wp_error($result) ? 'failed: ' . $result->get_error_message() : 'done';
        }

        return 'skipped';
    }

    /**
     * A WordPress admin switched the mode here: stored right away and sent to
     * WP Supra, which takes it over (monitoring, checks). Returns the applied
     * options and whether WP Supra got it.
     */
    public static function change_locally(string $mode, array $apply, string $user_login): array {
        $changed_at = gmdate('c');
        $connected = self::is_connected();
        $applied = self::change($mode, $changed_at, $user_login, false, $apply);

        $pushed = $connected ? self::push_to_app() : false;
        if ($pushed) {
            self::store(['synced' => true]);
        }

        return [
            'applied' => $applied,
            'connected' => $connected,
            'pushed' => $pushed,
        ];
    }

    public static function is_connected(): bool {
        $connection = SUPPORT_WP_AUTH::get_connection();

        return !empty($connection['app_url']) && !empty($connection['website_id']);
    }

    /**
     * Tells WP Supra the mode (POST /api/wp/sites/{id}/mode). Blocking, so the
     * admin is told whether WP Supra got it; the inventory sync settles it
     * otherwise.
     */
    public static function push_to_app(): bool {
        // The search engine hints depend on the mode
        SUPPORT_WP_REST::queue_inventory_section('hints');

        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['mode:write'], ['jti' => wp_generate_uuid4()]);
        } catch (Exception $e) {
            return false;
        }

        $state = self::get();
        $response = wp_remote_post($app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/mode', [
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode([
                'mode' => $state['mode'],
                'changed_at' => $state['changed_at'],
                'changed_by' => $state['changed_by'],
            ]),
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        return $code >= 200 && $code < 300;
    }

    public static function label(string $mode): string {
        if ($mode === 'development') {
            return __('Development', 'support-wp');
        }
        if ($mode === 'staging') {
            return __('Staging', 'support-wp');
        }

        return __('Production', 'support-wp');
    }

    // "DEV" / "STAGING" in the admin bar, so nobody mistakes the website for the live one
    function admin_bar_badge($wp_admin_bar) {
        if (!is_user_logged_in() || !self::is_quiet()) {
            return;
        }

        $mode = self::mode();
        $wp_admin_bar->add_node([
            'id' => 'support_wp_site_mode',
            'title' => '<span class="support-wp-site-mode-badge support-wp-site-mode-' . esc_attr($mode) . '">' . esc_html(strtoupper(self::label($mode))) . '</span>',
            'href' => current_user_can('manage_options') ? admin_url('tools.php?page=support_wp&tab=staging') : false,
            'parent' => 'top-secondary',
        ]);
    }

    function badge_style() {
        if (!is_user_logged_in() || !is_admin_bar_showing() || !self::is_quiet()) {
            return;
        }

        echo '<style>#wpadminbar .support-wp-site-mode-badge{display:inline-block;padding:0 8px;border-radius:3px;font-weight:600;line-height:24px;color:#1d2327;}'
            . '#wpadminbar .support-wp-site-mode-development{background:#f0b849;}'
            . '#wpadminbar .support-wp-site-mode-staging{background:#f08a49;}</style>';
    }

    function admin_color($color) {
        $state = self::get();

        return $state['mode'] !== 'live' && $state['color_scheme'] ? 'sunrise' : $color;
    }
}
