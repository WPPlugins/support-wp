<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Server address for the domain check of the Supra Panel (site/audit, scope
 * audit:read): finds the hoster also behind a CDN. Read only.
 *
 * The lists of page builders and the revenue query are used by the "System
 * Info" tab (modules/info). The maintenance audit itself is made before a site
 * is taken over, from the export in wpsupra/audit-export.php.
 */
class SUPPORT_WP_AUDIT {

    // Page builder plugins: name => plugin file
    const PAGE_BUILDER_PLUGINS = [
        'Beaver Builder' => 'beaver-builder-lite-version/fl-builder.php',
        'Breakdance' => 'breakdance/breakdance.php',
        'Brizy' => 'brizy/brizy.php',
        'Elementor' => 'elementor/elementor.php',
        'Oxygen' => 'oxygen/oxygen.php',
        'SeedProd' => 'coming-soon/coming-soon.php',
        'Thrive Architect' => 'thrive-visual-editor/thrive-visual-editor.php',
        'WPBakery' => 'js_composer/js_composer.php',
    ];

    // Page builder themes: name => theme folder (also as parent of a child theme)
    const PAGE_BUILDER_THEMES = [
        'Avada' => 'avada',
        'Bricks' => 'bricks',
        'Divi' => 'divi',
    ];

    /**
     * Net revenue of the completed orders between two dates (site time), from
     * WooCommerce's analytics table; null without WooCommerce or the table.
     */
    public static function revenue($start, $end) {
        global $wpdb;
        if (!class_exists('WooCommerce')) {
            return null;
        }
        $table = $wpdb->prefix . 'wc_order_stats';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return null;
        }
        $sql = "SELECT COALESCE(SUM(net_total), 0) FROM {$table} WHERE status = 'wc-completed' AND date_created BETWEEN %s AND %s";
        return (float) $wpdb->get_var($wpdb->prepare($sql, $start, $end));
    }

    public static function get() {
        return [
            'server' => self::server(),
        ];
    }

    // Address and name of the web server, so the panel finds the hoster also behind a CDN
    private static function server() {
        $ip = isset($_SERVER['SERVER_ADDR']) ? (string) $_SERVER['SERVER_ADDR'] : '';
        $hostname = function_exists('gethostname') ? (string) gethostname() : '';
        return [
            'ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
            'hostname' => $hostname !== '' ? $hostname : null,
        ];
    }
}
