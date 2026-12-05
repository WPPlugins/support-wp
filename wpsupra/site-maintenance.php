<?php

if (!defined('ABSPATH')) { exit; }

/**
 * Housekeeping the panel runs after updates (site/updates/finalize) or on
 * its own (site/cache/flush, site/rewrite/flush).
 *
 * Every task reports its own result; one failing cache plugin does not stop
 * the others.
 */
class SUPPORT_WP_SITE_MAINTENANCE {

    // At most this many sites get their database upgraded in one request
    const MAX_NETWORK_UPGRADES = 50;

    /**
     * Clears every cache this site uses that can be cleared from PHP: the
     * object cache, OPcache, the page caches of known cache plugins and
     * generated builder CSS. Edge caches (Cloudflare, hosting proxies) are
     * not touched unless a cache plugin purges them itself.
     */
    public static function flush_caches() {
        $results = [];

        $results[] = self::run_flush('object_cache', 'Object cache', function () {
            return function_exists('wp_cache_flush') && wp_cache_flush();
        });

        if (function_exists('opcache_reset') && ini_get('opcache.enable')) {
            $results[] = self::run_flush('opcache', 'OPcache', function () {
                return opcache_reset();
            });
        }

        foreach (self::cache_plugin_flushers() as $key => $flusher) {
            if (!$flusher['active']()) {
                continue;
            }

            $results[] = self::run_flush($key, $flusher['name'], $flusher['flush']);
        }

        return $results;
    }

    /**
     * Known page caches and builders: whether each is in use and how to
     * clear it. Only public functions, actions and methods are used.
     */
    private static function cache_plugin_flushers() {
        return [
            'wp_rocket' => [
                'name'   => 'WP Rocket',
                'active' => fn() => function_exists('rocket_clean_domain'),
                'flush'  => function () {
                    rocket_clean_domain();
                    if (function_exists('rocket_clean_minify')) {
                        rocket_clean_minify();
                    }
                    return true;
                },
            ],
            'litespeed' => [
                'name'   => 'LiteSpeed Cache',
                'active' => fn() => defined('LSCWP_V') || class_exists('LiteSpeed\Core'),
                'flush'  => function () {
                    do_action('litespeed_purge_all');
                    return true;
                },
            ],
            'w3tc' => [
                'name'   => 'W3 Total Cache',
                'active' => fn() => function_exists('w3tc_flush_all'),
                'flush'  => function () {
                    w3tc_flush_all();
                    return true;
                },
            ],
            'wp_super_cache' => [
                'name'   => 'WP Super Cache',
                'active' => fn() => function_exists('wp_cache_clear_cache'),
                'flush'  => function () {
                    wp_cache_clear_cache();
                    return true;
                },
            ],
            'sg_optimizer' => [
                'name'   => 'SiteGround Optimizer',
                'active' => fn() => function_exists('sg_cachepress_purge_cache'),
                'flush'  => function () {
                    sg_cachepress_purge_cache();
                    return true;
                },
            ],
            'breeze' => [
                'name'   => 'Breeze',
                'active' => fn() => defined('BREEZE_VERSION'),
                'flush'  => function () {
                    do_action('breeze_clear_all_cache');
                    return true;
                },
            ],
            'autoptimize' => [
                'name'   => 'Autoptimize',
                'active' => fn() => class_exists('autoptimizeCache') && method_exists('autoptimizeCache', 'clearall'),
                'flush'  => function () {
                    autoptimizeCache::clearall();
                    return true;
                },
            ],
            'wp_fastest_cache' => [
                'name'   => 'WP Fastest Cache',
                'active' => fn() => class_exists('WpFastestCache'),
                'flush'  => function () {
                    do_action('wpfc_clear_all_cache', true);
                    return true;
                },
            ],
            'cache_enabler' => [
                'name'   => 'Cache Enabler',
                'active' => fn() => class_exists('Cache_Enabler') && method_exists('Cache_Enabler', 'clear_complete_cache'),
                'flush'  => function () {
                    Cache_Enabler::clear_complete_cache();
                    return true;
                },
            ],
            'nginx_helper' => [
                'name'   => 'Nginx Helper',
                'active' => fn() => defined('NGINX_HELPER_BASEURL') || class_exists('Nginx_Helper'),
                'flush'  => function () {
                    do_action('rt_nginx_helper_purge_all');
                    return true;
                },
            ],
            'hummingbird' => [
                'name'   => 'Hummingbird',
                'active' => fn() => class_exists('Hummingbird\WP_Hummingbird') || defined('WPHB_VERSION'),
                'flush'  => function () {
                    do_action('wphb_clear_page_cache');
                    return true;
                },
            ],
            'flying_press' => [
                'name'   => 'FlyingPress',
                'active' => fn() => class_exists('FlyingPress\Purge') && method_exists('FlyingPress\Purge', 'purge_everything'),
                'flush'  => function () {
                    \FlyingPress\Purge::purge_everything();
                    return true;
                },
            ],
            'wp_optimize' => [
                'name'   => 'WP-Optimize',
                'active' => fn() => function_exists('WP_Optimize') && class_exists('WPO_Page_Cache'),
                'flush'  => function () {
                    return (bool) WP_Optimize()->get_page_cache()->purge();
                },
            ],
            'wp_engine' => [
                'name'   => 'WP Engine',
                'active' => fn() => class_exists('WpeCommon'),
                'flush'  => function () {
                    if (method_exists('WpeCommon', 'purge_memcached')) {
                        WpeCommon::purge_memcached();
                    }
                    if (method_exists('WpeCommon', 'purge_varnish_cache')) {
                        WpeCommon::purge_varnish_cache();
                    }
                    return true;
                },
            ],
            'elementor' => [
                'name'   => 'Elementor CSS',
                'active' => fn() => class_exists('Elementor\Plugin') && isset(\Elementor\Plugin::$instance->files_manager),
                'flush'  => function () {
                    \Elementor\Plugin::$instance->files_manager->clear_cache();
                    return true;
                },
            ],
        ];
    }

    private static function run_flush($key, $name, callable $flush) {
        try {
            $ok = (bool) $flush();
            $message = $ok ? null : 'Not flushed';
        } catch (Throwable $e) {
            $ok = false;
            $message = $e->getMessage();
        }

        return [
            'key'     => $key,
            'name'    => $name,
            'status'  => $ok ? 'flushed' : 'failed',
            'message' => $message,
        ];
    }

    /**
     * Same as saving the permalink settings: the rewrite rules are rebuilt.
     * The .htaccess file is left as it is.
     */
    public static function flush_rewrite_rules() {
        try {
            flush_rewrite_rules(false);
        } catch (Throwable $e) {
            return ['status' => 'failed', 'message' => $e->getMessage()];
        }

        return ['status' => 'flushed', 'message' => null];
    }

    /**
     * Database upgrades updated code may need. Runs in its own request after
     * the updates, so the new code is loaded.
     */
    public static function run_database_upgrades() {
        $results = [self::upgrade_core_database()];

        if (class_exists('WC_Install')) {
            $results[] = self::upgrade_woocommerce_database();
        }

        return $results;
    }

    private static function upgrade_core_database() {
        global $wp_db_version;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sites = is_multisite()
            ? get_sites(['fields' => 'ids', 'number' => self::MAX_NETWORK_UPGRADES + 1, 'archived' => 0, 'deleted' => 0, 'spam' => 0])
            : [get_current_blog_id()];

        $upgraded = 0;
        $failed = [];

        try {
            foreach (array_slice($sites, 0, self::MAX_NETWORK_UPGRADES) as $site_id) {
                $switched = is_multisite() && (int) $site_id !== get_current_blog_id();
                if ($switched) {
                    switch_to_blog($site_id);
                }

                try {
                    if ((int) get_option('db_version') !== (int) $wp_db_version) {
                        wp_upgrade();
                        $upgraded++;
                    }
                } catch (Throwable $e) {
                    $failed[] = (int) $site_id;
                }

                if ($switched) {
                    restore_current_blog();
                }
            }

            if (is_multisite()) {
                update_site_option('wpmu_upgrade_site', $wp_db_version);
            }
        } catch (Throwable $e) {
            return ['key' => 'core', 'status' => 'failed', 'message' => $e->getMessage()];
        }

        $message = null;
        if (count($sites) > self::MAX_NETWORK_UPGRADES) {
            $message = 'Only the first ' . self::MAX_NETWORK_UPGRADES . ' sites were checked; run the network upgrade for the rest';
        }

        return [
            'key'     => 'core',
            'status'  => $failed ? 'failed' : ($upgraded > 0 ? 'upgraded' : 'up_to_date'),
            'message' => $failed ? 'Failed on sites ' . implode(', ', $failed) : $message,
        ];
    }

    /**
     * WooCommerce queues its database updates; the manual update (the same
     * as the "Update database" button) runs them through Action Scheduler.
     */
    private static function upgrade_woocommerce_database() {
        try {
            if (!method_exists('WC_Install', 'needs_db_update') || !WC_Install::needs_db_update()) {
                return ['key' => 'woocommerce', 'status' => 'up_to_date', 'message' => null];
            }

            if (method_exists('WC_Install', 'run_manual_database_update')) {
                WC_Install::run_manual_database_update();
            } else {
                WC_Install::update();
            }
        } catch (Throwable $e) {
            return ['key' => 'woocommerce', 'status' => 'failed', 'message' => $e->getMessage()];
        }

        return ['key' => 'woocommerce', 'status' => 'queued', 'message' => 'The update runs in the background (Action Scheduler)'];
    }
}
