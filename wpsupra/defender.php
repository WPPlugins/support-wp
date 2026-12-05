<?php

if(!defined('ABSPATH')) { exit; }

/**
 * WP Defender data for the Supra Panel: the summary Defender sends to the
 * WPMU DEV Hub (build_stats_to_hub), the hardening tweaks and every scan issue
 * of the last scan (active and ignored) as raw data – the panel classifies
 * them. Defender has no public API for this, so every call into its internals
 * is guarded – an unknown Defender version only loses fields.
 */
class SUPPORT_WP_DEFENDER {

    const TWEAK_STATUSES = ['issues', 'ignore', 'fixed'];

    const PUSH_HOOK = 'support_wp_defender_push';

    // Pushes are bundled, Defender queues its Hub sync after every change
    const PUSH_DELAY = 30;

    // Defender continues a scan by Action Scheduler actions, each one queues
    // the next. When the host kills one of them, nothing queues the next and
    // the scan stays active forever, Defender starts no scheduled scan any more.
    // Such a scan is resumed from its checkpoint; only if that does not help
    // or it runs this long, it is cancelled.
    const STUCK_AFTER = DAY_IN_SECONDS;
    const STUCK_OPTION = 'support_wp_defender_stuck_scans';
    const STALL_AFTER = 10 * MINUTE_IN_SECONDS;
    const MAX_RESUMES = 3;
    const WATCH_OPTION = 'support_wp_defender_scan_watch';
    const SCAN_HOOK = 'defender/async_scan';
    const SCAN_GROUP = 'defender';

    // Defender's own cron (every 30 minutes) that starts the scheduled scan
    const REPORT_HOOK = 'wdf_maybe_send_report';

    public function __construct() {
        // Before Defender's callback, so the scheduled scan starts in the same run
        add_action(self::REPORT_HOOK, [self::class, 'watch_active_scan'], 1);
        add_action('support_wp_uninstall', [self::class, 'uninstall']);
        add_action('defender_hub_sync', [self::class, 'schedule_push'], 20);
        add_action('defender_notify', [self::class, 'on_defender_notify'], 20, 1);
        add_action('wpdef_fixed_scan_issue', [self::class, 'schedule_push'], 20);
        add_action('activated_plugin', [self::class, 'on_plugin_toggled'], 20, 1);
        add_action('deactivated_plugin', [self::class, 'on_plugin_toggled'], 20, 1);
        add_action(self::PUSH_HOOK, [self::class, 'push']);
    }

    public static function is_active() {
        return class_exists('WP_Defender\\Behavior\\WPMUDEV') && function_exists('wd_di');
    }

    public static function get_inventory() {
        if (!self::is_active()) {
            return ['installed' => false];
        }

        $data = [
            'installed' => true,
            'version' => defined('DEFENDER_VERSION') ? (string) DEFENDER_VERSION : self::get_plugin_version(),
            'is_pro' => self::call(function() {
                return (bool) (new \WP_Defender\Behavior\WPMUDEV())->is_pro();
            }, false),
            'summary' => self::get_summary(),
            'hardening' => self::get_hardening(),
        ];

        return array_merge($data, self::get_scan(), [
            'active_scan' => self::get_active_scan(),
            'stuck_scans' => self::get_stuck_scans(),
        ]);
    }

    public static function uninstall() {
        delete_site_option(self::STUCK_OPTION);
        delete_site_option(self::WATCH_OPTION);
        delete_site_option('support_wp_defender_timer_fix');
    }

    /**
     * The scan Defender is running right now, if any
     */
    private static function get_active_scan() {
        return self::call(function() {
            $scan = \WP_Defender\Model\Scan::get_active();
            if (!is_object($scan)) {
                return null;
            }

            return [
                'status' => (string) $scan->status,
                'percent' => isset($scan->percent) ? (float) $scan->percent : null,
                'started_at' => self::mysql_to_iso($scan->date_start ?? null),
            ];
        }, null);
    }

    private static function get_stuck_scans() {
        $stuck = get_site_option(self::STUCK_OPTION, []);
        return [
            'count' => isset($stuck['count']) ? (int) $stuck['count'] : 0,
            'last' => isset($stuck['last']) && is_array($stuck['last']) ? $stuck['last'] : null,
            'resumed' => isset($stuck['resumed']) ? (int) $stuck['resumed'] : 0,
            'last_resumed_at' => isset($stuck['last_resumed_at']) ? (string) $stuck['last_resumed_at'] : null,
        ];
    }

    /**
     * Looks after the active scan every 30 minutes: when it made no progress
     * for STALL_AFTER and no scan action is queued any more, it is resumed
     * from its checkpoint. After MAX_RESUMES resumes without progress, or
     * when it runs longer than STUCK_AFTER, it is cancelled so Defender's
     * scheduled scan can start again.
     */
    public static function watch_active_scan() {
        if (!self::is_active() || !class_exists('WP_Defender\\Model\\Scan')) {
            return;
        }

        self::call(function() {
            $scan = \WP_Defender\Model\Scan::get_active();
            if (!is_object($scan)) {
                delete_site_option(self::WATCH_OPTION);
                return;
            }

            $now = time();
            $progress = implode('|', [
                (string) $scan->status,
                (string) ($scan->task_checkpoint ?? ''),
                (string) ($scan->percent ?? ''),
            ]);

            $watch = get_site_option(self::WATCH_OPTION, []);
            if (!is_array($watch) || ($watch['scan_id'] ?? null) !== (int) $scan->id || ($watch['progress'] ?? null) !== $progress) {
                update_site_option(self::WATCH_OPTION, [
                    'scan_id' => (int) $scan->id,
                    'progress' => $progress,
                    'since' => $now,
                    'resumes' => 0,
                ]);
                $watch = null;
            }

            $started_at = self::mysql_to_iso($scan->date_start ?? null);
            $running_for = $started_at !== null ? $now - strtotime($started_at) : 0;
            $resumes = is_array($watch) ? (int) ($watch['resumes'] ?? 0) : 0;

            if ($running_for >= self::STUCK_AFTER || $resumes >= self::MAX_RESUMES) {
                if (is_array($watch) && $now - (int) $watch['since'] >= self::STALL_AFTER) {
                    self::cancel_scan($scan, $started_at);
                }
                return;
            }

            if (!is_array($watch) || $now - (int) $watch['since'] < self::STALL_AFTER || self::scan_action_queued()) {
                return;
            }

            self::resume_scan();
            $watch['since'] = $now;
            $watch['resumes'] = $resumes + 1;
            update_site_option(self::WATCH_OPTION, $watch);
        }, null);
    }

    private static function scan_action_queued() {
        return function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::SCAN_HOOK, null, self::SCAN_GROUP);
    }

    /**
     * Same action Defender queues to continue a scan, it carries on from
     * the task and checkpoint stored in the scan
     */
    private static function resume_scan() {
        if (!function_exists('as_enqueue_async_action')) {
            return;
        }

        as_enqueue_async_action(self::SCAN_HOOK, ['type' => 'scan'], self::SCAN_GROUP);

        $stuck = get_site_option(self::STUCK_OPTION, []);
        $stuck = is_array($stuck) ? $stuck : [];
        $stuck['resumed'] = (isset($stuck['resumed']) ? (int) $stuck['resumed'] : 0) + 1;
        $stuck['last_resumed_at'] = gmdate('c');
        update_site_option(self::STUCK_OPTION, $stuck);
    }

    private static function cancel_scan($scan, $started_at) {
        if (!class_exists('WP_Defender\\Component\\Scan')) {
            return;
        }

        // Same as the cancel button in Defender
        wd_di()->get(\WP_Defender\Component\Scan::class)->cancel_a_scan();
        if (method_exists(\WP_Defender\Model\Scan::class, 'clear_scan_type')) {
            \WP_Defender\Model\Scan::clear_scan_type();
        }
        delete_site_option(self::WATCH_OPTION);

        $stuck = get_site_option(self::STUCK_OPTION, []);
        $stuck = is_array($stuck) ? $stuck : [];
        $stuck['count'] = (isset($stuck['count']) ? (int) $stuck['count'] : 0) + 1;
        $stuck['last'] = [
            'cancelled_at' => gmdate('c'),
            'started_at' => $started_at,
            'status' => (string) $scan->status,
            'percent' => isset($scan->percent) ? (float) $scan->percent : null,
        ];
        update_site_option(self::STUCK_OPTION, $stuck);

        self::schedule_push();
    }

    /**
     * Same data the WPMU DEV Hub gets, without the labels and admin URLs
     */
    private static function get_summary() {
        return self::call(function() {
            $stats = (new \WP_Defender\Behavior\WPMUDEV())->build_stats_to_hub();
            $scan_data = isset($stats['scan_data']) && is_string($stats['scan_data']) ? json_decode($stats['scan_data'], true) : [];
            $scan_data = is_array($scan_data) ? $scan_data : [];

            unset($scan_data['labels']);
            foreach (array_keys($scan_data) as $key) {
                if (substr($key, -4) === '_url') {
                    unset($scan_data[$key]);
                }
            }
            // The panel stores the full hardening list and scan issues separately
            unset($scan_data['hardener_result']);
            if (isset($scan_data['scan_result']['scan_items'])) {
                unset($scan_data['scan_result']['scan_items']);
            }

            return [
                'last_scan_at' => !empty($stats['timestamp']) ? gmdate('c', (int) $stats['timestamp']) : null,
                'scan_issues' => isset($stats['warnings']) ? (int) $stats['warnings'] : 0,
                'hardening_issues' => isset($stats['cautions']) ? (int) $stats['cautions'] : 0,
                'scan_data' => $scan_data,
            ];
        }, null);
    }

    private static function get_hardening() {
        return self::call(function() {
            $component = wd_di()->get(\WP_Defender\Controller\Security_Tweaks::class);
            $tweaks = [];
            foreach (self::TWEAK_STATUSES as $status) {
                foreach ($component->init_tweaks($status) as $slug => $tweak) {
                    $tweaks[] = [
                        'slug' => (string) $slug,
                        'label' => is_object($tweak) && method_exists($tweak, 'get_label') ? wp_strip_all_tags((string) $tweak->get_label()) : (string) $slug,
                        'status' => $status,
                    ];
                }
            }

            return $tweaks;
        }, null);
    }

    private static function get_scan() {
        return self::call(function() {
            $scan = \WP_Defender\Model\Scan::get_last();
            if (!is_object($scan)) {
                return [
                    'scan' => null,
                    'scan_issues' => [],
                ];
            }

            $issues = [];
            foreach ($scan->get_issues() as $item) {
                // A single broken item must not drop the whole list
                $issue = self::call(function() use ($item) {
                    return self::normalize_issue($item);
                }, null);
                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }

            return [
                'scan' => [
                    'status' => (string) $scan->status,
                    'started_at' => self::mysql_to_iso($scan->date_start ?? null),
                    'finished_at' => self::mysql_to_iso($scan->date_end ?? null),
                    // Lets the panel tell core, plugin, theme and upload files apart
                    'abspath' => wp_normalize_path(ABSPATH),
                    'content_dir' => wp_normalize_path(WP_CONTENT_DIR),
                    'plugin_dir' => wp_normalize_path(WP_PLUGIN_DIR),
                    'theme_root' => wp_normalize_path(get_theme_root()),
                    'upload_dir' => wp_normalize_path(wp_upload_dir(null, false)['basedir']),
                ],
                'scan_issues' => $issues,
            ];
        }, [
            'scan' => null,
            'scan_issues' => null,
        ]);
    }

    private static function normalize_issue($item) {
        $issue = $item->to_array();
        $raw = is_array($item->raw_data) ? $item->raw_data : [];
        $details = [];
        if (isset($issue['details']) && is_array($issue['details'])) {
            foreach ($issue['details'] as $detail) {
                if (!is_array($detail)) {
                    continue;
                }
                $details[] = [
                    'title' => isset($detail['title']) ? wp_strip_all_tags((string) $detail['title']) : null,
                    'score' => isset($detail['score']) ? (string) $detail['score'] : null,
                    'items' => isset($detail['items']) && is_array($detail['items'])
                        ? array_values(array_map(function($item) { return wp_strip_all_tags((string) $item); }, $detail['items']))
                        : [],
                ];
            }
        }

        return [
            'id' => (int) $item->id,
            'type' => (string) $item->type,
            'status' => (string) $item->status,
            'name' => isset($issue['file_name']) ? wp_strip_all_tags((string) $issue['file_name']) : null,
            'file' => isset($issue['full_path']) ? wp_normalize_path((string) $issue['full_path']) : null,
            'description' => isset($issue['short_desc']) ? wp_strip_all_tags((string) $issue['short_desc']) : null,
            'details' => $details,
            // Defender's own sub type, e.g. "unversion"/"modified" for files, "plugin"/"theme" for vulnerabilities
            'raw_type' => isset($raw['type']) && is_string($raw['type']) ? $raw['type'] : null,
            'raw_slug' => isset($raw['slug']) && is_string($raw['slug']) ? $raw['slug'] : null,
            'raw_version' => isset($raw['version']) && is_scalar($raw['version']) ? (string) $raw['version'] : null,
        ];
    }

    public static function on_defender_notify($slug) {
        if ($slug === 'malware-notification') {
            self::schedule_push();
        }
    }

    public static function on_plugin_toggled($plugin) {
        if (is_string($plugin) && basename($plugin) === 'wp-defender.php') {
            self::schedule_push();
        }
    }

    public static function schedule_push() {
        if (!wp_next_scheduled(self::PUSH_HOOK)) {
            wp_schedule_single_event(time() + self::PUSH_DELAY, self::PUSH_HOOK);
        }
    }

    /**
     * Sends the Defender section to the panel (same content as /site/defender)
     */
    public static function push() {
        // Several hints check the Defender settings
        SUPPORT_WP_REST::queue_inventory_section('hints');

        $connection = SUPPORT_WP_AUTH::get_connection();
        $app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
        $website_id = isset($connection['website_id']) ? $connection['website_id'] : '';

        if (empty($app_url) || empty($website_id)) {
            return false;
        }

        $defender = SUPPORT_WP_REST::get_site_section('defender');
        if ($defender === null) {
            return false;
        }

        try {
            $token = SUPPORT_WP_AUTH::app_jwt(['defender:write']);
        } catch (Exception $e) {
            return false;
        }

        $endpoint = $app_url . '/api/wp/sites/' . rawurlencode($website_id) . '/defender';
        $response = wp_remote_post($endpoint, [
            'timeout' => 5,
            'blocking' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode([
                'occurred_at' => gmdate('c'),
                'defender' => $defender,
            ]),
        ]);

        return !is_wp_error($response);
    }

    private static function call($callback, $fallback) {
        try {
            return $callback();
        } catch (Throwable $e) {
            error_log('support-wp: defender data failed: ' . $e->getMessage());
            return $fallback;
        }
    }

    private static function mysql_to_iso($value) {
        if (!is_string($value) || $value === '' || strpos($value, '0000') === 0) {
            return null;
        }
        $time = strtotime($value . ' UTC');
        return $time ? gmdate('c', $time) : null;
    }

    private static function get_plugin_version() {
        if (!defined('WP_PLUGIN_DIR') || !file_exists(WP_PLUGIN_DIR . '/wp-defender/wp-defender.php')) {
            return null;
        }
        $data = get_file_data(WP_PLUGIN_DIR . '/wp-defender/wp-defender.php', ['version' => 'Version']);
        return !empty($data['version']) ? (string) $data['version'] : null;
    }
}
