<?php

if (!defined('ABSPATH')) { exit; }

/**
 * The admin notices of the site for the Supra Panel.
 *
 * Plugins print their notices only when an administrator opens the admin
 * (admin_notices), there is no list of them. So the site opens its own
 * dashboard by a loopback request, as the administrator who connected WP
 * Supra, and records what each callback of admin_notices prints, with the
 * plugin, theme or core file it comes from.
 *
 * The loopback needs a real login cookie: wp-admin checks the cookie itself
 * (auth_redirect), not the current user. It is made safe like this:
 * - A session of its own, valid two minutes and destroyed right after the
 *   request, so the cookie is worthless even if it leaked.
 * - The cookie only exists in memory and is only sent to admin_url() of the
 *   site itself, never along a redirect.
 * - A random single use token (header) switches the request into capture
 *   mode: it records the notices and stops before the dashboard is rendered.
 * - It runs only in WP-Cron (every few hours); the panel gets the notices with the inventory.
 * - The notices are plain text in the payload; their HTML never leaves the site.
 */
class SUPPORT_WP_ADMIN_NOTICES {

    const OPTION = 'support_wp_admin_notices';
    const TOKEN_PREFIX = 'support_wp_notices_';
    const RUNNING_TRANSIENT = 'support_wp_admin_notices_running';
    const HEADER = 'X-Support-WP-Notices';

    // Only until the loopback arrives; it consumes the token right away
    const TOKEN_TTL = 2 * MINUTE_IN_SECONDS;
    const SESSION_TTL = 2 * MINUTE_IN_SECONDS;
    const TIMEOUT = 60;

    // A capture at least this often
    const INTERVAL = 6 * HOUR_IN_SECONDS;
    const HOOK = 'support_wp_admin_notices_capture';

    const MAX_NOTICES = 50;
    const MAX_TEXT = 1000;

    const MARKER_START = '<!--support-wp-notices-->';
    const MARKER_END = '<!--/support-wp-notices-->';

    // Core notices the panel knows better from its own data
    const SKIPPED_CALLBACKS = ['update_nag'];

    // Classes WordPress and the plugins give their notices
    const NOTICE_CLASSES = ['notice', 'updated', 'error', 'update-nag'];

    public function __construct() {
        if (self::posted_token() !== null) {
            // After every plugin registered its notices, right before they are printed
            add_action('in_admin_header', [self::class, 'capture_in_loopback'], PHP_INT_MAX);
        }

        // Twice daily in WP-Cron, as the update checks
        add_action('wp_update_plugins', [self::class, 'capture_if_due'], 30);
        add_action(self::HOOK, [self::class, 'capture_if_due']);

        add_action('support_wp_deactivate', [self::class, 'deactivate']);
        add_action('support_wp_uninstall', [self::class, 'uninstall']);
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public static function uninstall() {
        self::deactivate();
        delete_site_option(self::OPTION);
    }

    /* Data */

    private static function data() {
        $data = get_site_option(self::OPTION, []);
        return is_array($data) ? $data : [];
    }

    /**
     * The section of the inventory: the notices of the last capture.
     * A capture that is due runs in WP-Cron shortly after.
     */
    public static function inventory() {
        self::schedule_if_due();

        $data = self::data();

        return [
            'status'     => (string) ($data['status'] ?? 'never'),
            'checked_at' => !empty($data['checked_at']) ? gmdate('c', (int) $data['checked_at']) : null,
            'failed_at'  => !empty($data['failed_at']) ? gmdate('c', (int) $data['failed_at']) : null,
            'error'      => isset($data['error']) ? (string) $data['error'] : null,
            'notices'    => array_values(array_map(function ($notice) {
                $notice['first_seen_at'] = gmdate('c', (int) ($notice['first_seen_at'] ?? time()));
                return $notice;
            }, (array) ($data['notices'] ?? []))),
        ];
    }

    private static function is_due() {
        $data = self::data();
        $last = max((int) ($data['checked_at'] ?? 0), (int) ($data['failed_at'] ?? 0));

        return time() - $last >= self::INTERVAL;
    }

    public static function schedule_if_due() {
        if (self::is_due() && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time(), self::HOOK);
        }
    }

    public static function capture_if_due() {
        if (!wp_doing_cron() || (is_multisite() && !is_main_site())) {
            return;
        }

        // Not while the panel updates the site
        if (!self::is_due() || (class_exists('SUPPORT_WP_SAFE_UPDATES') && SUPPORT_WP_SAFE_UPDATES::get_active_lock())) {
            return;
        }

        $before = self::notice_ids();
        self::capture();

        // The panel learns of new or gone notices before its next pull
        if (self::notice_ids() !== $before) {
            SUPPORT_WP_REST::queue_inventory_section('admin_notices');
        }
    }

    private static function notice_ids() {
        $ids = array_column((array) (self::data()['notices'] ?? []), 'id');
        sort($ids);
        return $ids;
    }

    /* Request */

    /**
     * Opens the dashboard as the connected administrator and stores the
     * notices it shows. On failure the last notices stay, with the error.
     */
    public static function capture() {
        // One at a time
        if (get_site_transient(self::RUNNING_TRANSIENT)) {
            return new WP_Error('admin_notices_running', 'A capture of the admin notices is already running');
        }
        set_site_transient(self::RUNNING_TRANSIENT, 1, self::TIMEOUT + 30);

        try {
            $notices = self::request();
        } finally {
            delete_site_transient(self::RUNNING_TRANSIENT);
        }

        $data = self::data();

        if (is_wp_error($notices)) {
            $data['status'] = 'failed';
            $data['failed_at'] = time();
            $data['error'] = $notices->get_error_message();
            update_site_option(self::OPTION, $data);

            return $notices;
        }

        // Since when a notice is shown
        $first_seen = [];
        foreach ((array) ($data['notices'] ?? []) as $notice) {
            if (isset($notice['id'])) {
                $first_seen[$notice['id']] = (int) ($notice['first_seen_at'] ?? time());
            }
        }
        foreach ($notices as &$notice) {
            $notice['first_seen_at'] = $first_seen[$notice['id']] ?? time();
        }
        unset($notice);

        update_site_option(self::OPTION, [
            'status'     => 'ok',
            'checked_at' => time(),
            'notices'    => $notices,
        ]);

        return true;
    }

    private static function request() {
        $user = SUPPORT_WP_ADMIN_LOOPBACK::connected_admin();
        if (!$user) {
            return new WP_Error('admin_notices_no_user', 'No administrator connected WP Supra');
        }

        require_once ABSPATH . WPINC . '/class-wp-session-tokens.php';

        $token = bin2hex(random_bytes(16));
        set_site_transient(self::TOKEN_PREFIX . $token, ['user' => $user->ID], self::TOKEN_TTL);

        // A session of its own, recognisable in the user's sessions while it exists
        $mark = function ($info) {
            $info['support_wp'] = 'admin_notices';
            return $info;
        };
        add_filter('attach_session_information', $mark);
        $sessions = WP_Session_Tokens::get_instance($user->ID);
        $expiration = time() + self::SESSION_TTL;
        $session = $sessions->create($expiration);
        remove_filter('attach_session_information', $mark);

        try {
            // Both schemes: whether wp-admin sees the request as https depends on the host (proxies)
            $cookies = [
                AUTH_COOKIE        => wp_generate_auth_cookie($user->ID, $expiration, 'auth', $session),
                SECURE_AUTH_COOKIE => wp_generate_auth_cookie($user->ID, $expiration, 'secure_auth', $session),
                LOGGED_IN_COOKIE   => wp_generate_auth_cookie($user->ID, $expiration, 'logged_in', $session),
            ];

            $response = wp_remote_get(admin_url('index.php'), [
                'timeout'     => self::TIMEOUT,
                // The cookie never follows a redirect, wherever it leads
                'redirection' => 0,
                // As WordPress does for its own loopbacks (cron, site health)
                'sslverify'   => apply_filters('https_local_ssl_verify', false),
                'cookies'     => $cookies,
                'headers'     => [
                    'Cache-Control' => 'no-cache',
                    self::HEADER    => $token,
                ],
            ]);
        } finally {
            // Worthless from now on, also if the request is still running
            $sessions->destroy($session);
            delete_site_transient(self::TOKEN_PREFIX . $token);
            unset($cookies);
        }

        if (is_wp_error($response)) {
            return new WP_Error('admin_notices_failed', 'The admin of the site did not answer: ' . $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $payload = self::extract_payload(wp_remote_retrieve_body($response));

        if (!is_array($payload)) {
            if ($code >= 300 && $code < 400) {
                return new WP_Error('admin_notices_redirect', 'The admin of the site redirected to ' . self::redacted_location(wp_remote_retrieve_header($response, 'location')));
            }
            return new WP_Error('admin_notices_failed', 'HTTP ' . $code . ' without an answer of Support WP');
        }

        if (empty($payload['ok'])) {
            return new WP_Error('admin_notices_failed', (string) ($payload['error'] ?? 'The capture failed in the admin'));
        }

        return self::sanitize_notices((array) ($payload['notices'] ?? []));
    }

    // Path of a redirect for the error, without its query (tokens of login pages)
    private static function redacted_location($location) {
        $location = is_array($location) ? (string) reset($location) : (string) $location;
        $path = (string) wp_parse_url($location, PHP_URL_PATH);

        return $path !== '' ? $path : 'another page';
    }

    private static function extract_payload($body) {
        $body = (string) $body;
        $start = strpos($body, self::MARKER_START);
        $end = $start === false ? false : strpos($body, self::MARKER_END, $start);

        if ($start === false || $end === false) {
            return null;
        }

        $start += strlen(self::MARKER_START);
        $payload = json_decode(substr($body, $start, $end - $start), true);

        return is_array($payload) ? $payload : null;
    }

    // The answer of the loopback is checked again, it came over HTTP
    private static function sanitize_notices(array $notices) {
        $levels = ['error', 'warning', 'success', 'info'];
        $types = ['plugin', 'mu-plugin', 'theme', 'core', 'other'];
        $result = [];

        foreach ($notices as $notice) {
            if (!is_array($notice) || empty($notice['id']) || !isset($notice['text'])) {
                continue;
            }

            $source = is_array($notice['source'] ?? null) ? $notice['source'] : [];
            $result[] = [
                'id'          => substr(preg_replace('/[^a-f0-9]/', '', (string) $notice['id']), 0, 32),
                'level'       => in_array($notice['level'] ?? '', $levels, true) ? $notice['level'] : 'info',
                'text'        => mb_substr(sanitize_textarea_field((string) $notice['text']), 0, self::MAX_TEXT),
                'source'      => [
                    'type' => in_array($source['type'] ?? '', $types, true) ? $source['type'] : 'other',
                    'slug' => sanitize_key((string) ($source['slug'] ?? '')),
                    'name' => sanitize_text_field((string) ($source['name'] ?? '')),
                ],
                'dismissible' => !empty($notice['dismissible']),
                'hidden'      => !empty($notice['hidden']),
            ];

            if (count($result) >= self::MAX_NOTICES) {
                break;
            }
        }

        return $result;
    }

    /* Loopback */

    private static function posted_token() {
        $token = isset($_SERVER['HTTP_X_SUPPORT_WP_NOTICES']) ? (string) wp_unslash($_SERVER['HTTP_X_SUPPORT_WP_NOTICES']) : '';

        return preg_match('/^[a-f0-9]{32}$/', $token) ? $token : null;
    }

    /**
     * In the loopback, right before the notices are printed: records them
     * and stops, the dashboard itself is not rendered.
     */
    public static function capture_in_loopback() {
        $token = self::posted_token();
        $request = $token ? get_site_transient(self::TOKEN_PREFIX . $token) : false;

        // Not ours: the page is shown as usual
        if (!is_array($request)) {
            return;
        }

        // Single use
        delete_site_transient(self::TOKEN_PREFIX . $token);

        if ((int) ($request['user'] ?? 0) !== get_current_user_id()) {
            self::respond(['ok' => false, 'error' => 'The loopback ran as another user']);
        }

        try {
            $notices = self::collect();
        } catch (Throwable $e) {
            self::respond(['ok' => false, 'error' => $e->getMessage()]);
        }

        self::respond(['ok' => true, 'notices' => $notices]);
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

    /**
     * Runs each callback of the notice hooks on its own, so every notice
     * knows the file it comes from.
     */
    private static function collect() {
        global $wp_filter, $wp_current_filter;

        $notices = [];

        foreach (['admin_notices', 'all_admin_notices'] as $hook) {
            if (empty($wp_filter[$hook]) || !($wp_filter[$hook] instanceof WP_Hook)) {
                continue;
            }

            // A copy: callbacks may add or remove others
            $priorities = $wp_filter[$hook]->callbacks;
            ksort($priorities);

            foreach ($priorities as $callbacks) {
                foreach ($callbacks as $callback) {
                    $function = $callback['function'] ?? null;
                    if (!is_callable($function) || (is_string($function) && in_array($function, self::SKIPPED_CALLBACKS, true))) {
                        continue;
                    }

                    $source = self::source_of(self::callback_file($function));
                    // Support WP itself (its notice hider, its own notices)
                    if ($source === null) {
                        continue;
                    }

                    $html = self::render($hook, $function, (int) ($callback['accepted_args'] ?? 1));

                    foreach (self::split($html) as $notice) {
                        $notice['source'] = $source;
                        $notice['id'] = md5($source['type'] . '|' . $source['slug'] . '|' . $notice['level'] . '|' . $notice['text']);
                        $notices[$notice['id']] = $notice;

                        if (count($notices) >= self::MAX_NOTICES) {
                            break 4;
                        }
                    }
                }
            }
        }

        return array_values($notices);
    }

    private static function render($hook, $function, $accepted_args) {
        global $wp_current_filter;

        $level = ob_get_level();
        $wp_current_filter[] = $hook;
        ob_start();

        try {
            call_user_func_array($function, array_slice([''], 0, max(0, $accepted_args)));
        } catch (Throwable $e) {
            // A broken notice must not stop the others
        }

        // Buffers the callback left open go into ours
        while (ob_get_level() > $level + 1) {
            ob_end_flush();
        }
        $html = ob_get_level() > $level ? (string) ob_get_clean() : '';
        array_pop($wp_current_filter);

        return $html;
    }

    /**
     * The notices in the output of one callback: the outermost divs with a
     * notice class (at any depth: WooCommerce wraps them). Without such a
     * div, the whole output when it has text.
     */
    private static function split($html) {
        if (trim(wp_strip_all_tags($html)) === '') {
            return [];
        }

        $blocks = [];

        if (preg_match_all('/<div\b[^>]*>|<\/div>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            $stack = [];
            $inside = 0;

            foreach ($matches[0] as $tag) {
                list($text, $offset) = $tag;

                if (strtolower(substr($text, 0, 2)) !== '</') {
                    $marked = $inside === 0 && self::is_notice_tag($text);
                    if ($marked) {
                        $inside++;
                    }
                    $stack[] = ['start' => $offset, 'tag' => $text, 'marked' => $marked];
                    continue;
                }

                $entry = array_pop($stack);
                if ($entry && $entry['marked']) {
                    $inside--;
                    $end = $offset + strlen($text);
                    $blocks[] = ['tag' => $entry['tag'], 'html' => substr($html, $entry['start'], $end - $entry['start'])];
                }
            }
        }

        if (!$blocks) {
            $blocks[] = ['tag' => '', 'html' => $html];
        }

        $notices = [];
        foreach ($blocks as $block) {
            // Templates the plugin only shows by JavaScript
            if (preg_match('/\bstyle\s*=\s*(["\'])[^"\']*display\s*:\s*none/i', $block['tag']) || in_array('hidden', self::classes($block['tag']), true)) {
                continue;
            }

            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $block['html'])), ENT_QUOTES, 'UTF-8')));
            // "Dismiss this notice." of the dismiss button
            $text = trim(str_replace(__('Dismiss this notice.'), '', $text));
            if ($text === '') {
                continue;
            }

            $notices[] = [
                'level'       => self::level(self::classes($block['tag'])),
                'text'        => mb_substr($text, 0, self::MAX_TEXT),
                'dismissible' => in_array('is-dismissible', self::classes($block['tag']), true) || str_contains($block['html'], 'notice-dismiss'),
                'hidden'      => class_exists('SUPPORT_WP_NOTICE_HIDER') && SUPPORT_WP_NOTICE_HIDER::hides_text($text),
            ];
        }

        return $notices;
    }

    private static function classes($tag) {
        return preg_match('/class\s*=\s*(["\'])(.*?)\1/i', (string) $tag, $match) ? preg_split('/\s+/', trim($match[2])) : [];
    }

    private static function is_notice_tag($tag) {
        return (bool) array_intersect(self::classes($tag), self::NOTICE_CLASSES);
    }

    private static function level(array $classes) {
        if (array_intersect($classes, ['notice-error', 'error'])) {
            return 'error';
        }
        if (array_intersect($classes, ['notice-warning', 'update-nag'])) {
            return 'warning';
        }
        if (array_intersect($classes, ['notice-success', 'updated'])) {
            return 'success';
        }
        return 'info';
    }

    /* Source */

    private static function callback_file($callback) {
        try {
            if (is_string($callback) && str_contains($callback, '::')) {
                $callback = explode('::', $callback, 2);
            }

            if (is_array($callback) && count($callback) === 2) {
                $reflection = new ReflectionMethod(is_object($callback[0]) ? $callback[0] : (string) $callback[0], (string) $callback[1]);
            } elseif ($callback instanceof Closure || is_string($callback)) {
                $reflection = new ReflectionFunction($callback);
            } elseif (is_object($callback) && method_exists($callback, '__invoke')) {
                $reflection = new ReflectionMethod($callback, '__invoke');
            } else {
                return null;
            }

            return $reflection->getFileName() ?: null;
        } catch (ReflectionException $e) {
            return null;
        }
    }

    /**
     * Plugin, theme or core a file belongs to; plugins by their directory
     * (the slug on wordpress.org). Null for Support WP itself.
     */
    private static function source_of($file) {
        if (!$file) {
            return ['type' => 'other', 'slug' => '', 'name' => ''];
        }

        $file = wp_normalize_path($file);

        if (str_starts_with($file, trailingslashit(wp_normalize_path(SUPPORT_WP_DIR)))) {
            return null;
        }

        $roots = [
            'plugin'    => trailingslashit(wp_normalize_path(WP_PLUGIN_DIR)),
            'mu-plugin' => trailingslashit(wp_normalize_path(WPMU_PLUGIN_DIR)),
            'theme'     => trailingslashit(wp_normalize_path(get_theme_root())),
        ];

        foreach ($roots as $type => $root) {
            if (!str_starts_with($file, $root)) {
                continue;
            }

            $relative = substr($file, strlen($root));
            $slug = str_contains($relative, '/') ? strstr($relative, '/', true) : basename($relative, '.php');

            return ['type' => $type, 'slug' => $slug, 'name' => self::name_of($type, $slug, $relative)];
        }

        $abspath = trailingslashit(wp_normalize_path(ABSPATH));
        if (str_starts_with($file, $abspath . 'wp-admin/') || str_starts_with($file, $abspath . WPINC . '/')) {
            return ['type' => 'core', 'slug' => 'wordpress', 'name' => 'WordPress'];
        }

        return ['type' => 'other', 'slug' => '', 'name' => ''];
    }

    private static function name_of($type, $slug, $relative) {
        if ($type === 'theme') {
            $theme = wp_get_theme($slug);
            return $theme->exists() ? (string) $theme->get('Name') : $slug;
        }

        if ($type === 'plugin') {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            foreach (get_plugins() as $file => $plugin) {
                if ($file === $relative || str_starts_with($file, $slug . '/')) {
                    return (string) ($plugin['Name'] ?? $slug);
                }
            }
        }

        return $slug;
    }
}
