<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Maintenance audit export: everything WP Supra needs to judge whether a site
 * can be taken into maintenance and which plans fit (WordPress maintenance,
 * WooCommerce add-on, Unlimited Edits, hosting), plus the inside view for a
 * small audit (security, performance, storage). What can be seen from outside
 * (load time, SEO, privacy, HTTPS and security headers) comes from the
 * Website Check of the panel and is not collected here.
 *
 * Read only. Downloaded as JSON from the "System Info" tab, returned by
 * site/audit?full=1 and, on sites without Support WP, run as is through
 * Novamira (execute-php): the file has no dependencies on the rest of the
 * plugin, sections of the plugin are only added when it is there.
 *
 * deep = true adds the slow checks (checksums of core and wordpress.org
 * plugins, wordpress.org status of plugins, folder sizes), limited by a time
 * budget; what was skipped is listed in meta.skipped.
 */
if(!class_exists('SUPPORT_WP_AUDIT_EXPORT')) {

class SUPPORT_WP_AUDIT_EXPORT {

    const SCHEMA = 1;

    // Seconds for the deep checks together
    const DEEP_BUDGET = 25;

    // Limits so a huge site cannot stall the request
    const MAX_FILES_PER_PACKAGE = 4000;
    const MAX_LISTED = 15;
    const MAX_SIZE_FILES = 300000;

    // Known plugins: slug (folder) => category
    const KNOWN_PLUGINS = [
        // page builders
        'elementor' => 'builder', 'elementor-pro' => 'builder', 'beaver-builder-lite-version' => 'builder', 'bb-plugin' => 'builder',
        'breakdance' => 'builder', 'brizy' => 'builder', 'brizy-pro' => 'builder', 'oxygen' => 'builder', 'js_composer' => 'builder',
        'thrive-visual-editor' => 'builder', 'coming-soon' => 'builder', 'fusion-builder' => 'builder', 'divi-builder' => 'builder',
        'kadence-blocks' => 'blocks', 'spectra' => 'blocks', 'ultimate-addons-for-gutenberg' => 'blocks', 'generateblocks' => 'blocks',
        'stackable-ultimate-gutenberg-blocks' => 'blocks', 'otter-blocks' => 'blocks', 'essential-addons-for-elementor-lite' => 'builder_addon',
        'jet-elements' => 'builder_addon', 'jet-engine' => 'builder_addon', 'premium-addons-for-elementor' => 'builder_addon',
        'happy-elementor-addons' => 'builder_addon', 'ultimate-elementor' => 'builder_addon', 'dynamic-content-for-elementor' => 'builder_addon',
        // seo
        'wordpress-seo' => 'seo', 'wordpress-seo-premium' => 'seo', 'seo-by-rank-math' => 'seo', 'seo-by-rank-math-pro' => 'seo',
        'wp-seopress' => 'seo', 'wp-seopress-pro' => 'seo', 'all-in-one-seo-pack' => 'seo', 'all-in-one-seo-pack-pro' => 'seo',
        'autodescription' => 'seo', 'slim-seo' => 'seo', 'redirection' => 'redirects', 'safe-redirect-manager' => 'redirects',
        // cache / performance
        'wp-rocket' => 'cache', 'w3-total-cache' => 'cache', 'wp-super-cache' => 'cache', 'litespeed-cache' => 'cache',
        'wp-fastest-cache' => 'cache', 'cache-enabler' => 'cache', 'comet-cache' => 'cache', 'hummingbird-performance' => 'cache',
        'wp-optimize' => 'cache', 'breeze' => 'cache', 'sg-cachepress' => 'cache', 'flying-press' => 'cache', 'nitropack' => 'cache',
        'perfmatters' => 'performance', 'autoptimize' => 'performance', 'asset-cleanup' => 'performance', 'redis-cache' => 'object_cache',
        'wp-redis' => 'object_cache', 'object-cache-pro' => 'object_cache', 'docket-cache' => 'object_cache',
        // images
        'wp-smushit' => 'images', 'wp-smush-pro' => 'images', 'imagify' => 'images', 'shortpixel-image-optimiser' => 'images',
        'ewww-image-optimizer' => 'images', 'optimole-wp' => 'images', 'webp-express' => 'images', 'converter-for-media' => 'images',
        'regenerate-thumbnails' => 'images',
        // security
        'wordfence' => 'security', 'better-wp-security' => 'security', 'ithemes-security-pro' => 'security', 'sucuri-scanner' => 'security',
        'all-in-one-wp-security-and-firewall' => 'security', 'wp-defender' => 'security', 'defender-security' => 'security',
        'wps-hide-login' => 'security', 'limit-login-attempts-reloaded' => 'security', 'two-factor' => 'security', 'wp-2fa' => 'security',
        'really-simple-ssl' => 'security', 'really-simple-ssl-pro' => 'security', 'malcare-security' => 'security', 'ninjafirewall' => 'security',
        'solid-security' => 'security',
        // backup
        'updraftplus' => 'backup', 'backwpup' => 'backup', 'duplicator' => 'backup', 'duplicator-pro' => 'backup', 'all-in-one-wp-migration' => 'backup',
        'backup-backup' => 'backup', 'wpvivid-backuprestore' => 'backup', 'blogvault-real-time-backup' => 'backup', 'jetpack-backup' => 'backup',
        'snapshot' => 'backup', 'migrate-guru' => 'backup',
        // forms
        'contact-form-7' => 'forms', 'wpforms-lite' => 'forms', 'wpforms' => 'forms', 'gravityforms' => 'forms', 'fluentform' => 'forms',
        'fluentformpro' => 'forms', 'formidable' => 'forms', 'ninja-forms' => 'forms', 'forminator' => 'forms', 'caldera-forms' => 'forms',
        'everest-forms' => 'forms', 'flamingo' => 'forms', 'contact-form-cfdb7' => 'forms',
        // multilingual
        'sitepress-multilingual-cms' => 'multilingual', 'wpml-string-translation' => 'multilingual', 'polylang' => 'multilingual',
        'polylang-pro' => 'multilingual', 'translatepress-multilingual' => 'multilingual', 'weglot' => 'multilingual', 'gtranslate' => 'multilingual',
        'woocommerce-multilingual' => 'multilingual',
        // privacy / cookies
        'complianz-gdpr' => 'cookies', 'complianz-gdpr-premium' => 'cookies', 'cookie-law-info' => 'cookies', 'borlabs-cookie' => 'cookies',
        'real-cookie-banner' => 'cookies', 'real-cookie-banner-pro' => 'cookies', 'cookie-notice' => 'cookies', 'gdpr-cookie-compliance' => 'cookies',
        'iubenda-cookie-law-solution' => 'cookies', 'uk-cookie-consent' => 'cookies', 'cookiebot' => 'cookies',
        // analytics / marketing
        'google-site-kit' => 'analytics', 'google-analytics-for-wordpress' => 'analytics', 'matomo' => 'analytics', 'wp-statistics' => 'analytics',
        'duracelltomi-google-tag-manager' => 'analytics', 'pixelyoursite' => 'analytics', 'mailchimp-for-wp' => 'newsletter', 'mailpoet' => 'newsletter',
        'newsletter' => 'newsletter', 'fluent-crm' => 'newsletter',
        // mail
        'wp-mail-smtp' => 'smtp', 'fluent-smtp' => 'smtp', 'post-smtp' => 'smtp', 'easy-wp-smtp' => 'smtp', 'wp-mail-logging' => 'smtp',
        // custom code
        'code-snippets' => 'custom_code', 'code-snippets-pro' => 'custom_code', 'insert-headers-and-footers' => 'custom_code',
        'header-footer-code-manager' => 'custom_code', 'custom-css-js' => 'custom_code', 'simple-custom-css' => 'custom_code',
        'woody-ad-snippets' => 'custom_code', 'wpcode-premium' => 'custom_code',
        // data modeling
        'advanced-custom-fields' => 'fields', 'advanced-custom-fields-pro' => 'fields', 'secure-custom-fields' => 'fields', 'pods' => 'fields',
        'meta-box' => 'fields', 'custom-post-type-ui' => 'fields', 'acf-extended' => 'fields', 'toolset-types' => 'fields',
        // shop
        'woocommerce' => 'shop', 'woocommerce-subscriptions' => 'shop', 'woocommerce-bookings' => 'shop', 'woocommerce-memberships' => 'shop',
        'woocommerce-payments' => 'payment', 'woocommerce-gateway-stripe' => 'payment', 'woocommerce-paypal-payments' => 'payment',
        'payrexx-payment-gateway' => 'payment', 'datatrans' => 'payment', 'saferpay' => 'payment', 'twint' => 'payment',
        'easy-digital-downloads' => 'shop', 'memberpress' => 'membership', 'paid-memberships-pro' => 'membership', 'learndash' => 'lms',
        'sfwd-lms' => 'lms', 'tutor' => 'lms', 'lifterlms' => 'lms', 'the-events-calendar' => 'events', 'events-manager' => 'events',
        // migration / staging / tools
        'wp-staging' => 'staging', 'wp-staging-pro' => 'staging', 'mainwp-child' => 'management', 'managewp-worker' => 'management',
        'worker' => 'management', 'wpvivid-staging' => 'staging', 'infinitewp-client' => 'management', 'jetpack' => 'jetpack',
        'classic-editor' => 'editor', 'classic-widgets' => 'editor', 'duplicate-post' => 'editor', 'svg-support' => 'media',
        'safe-svg' => 'media', 'enable-media-replace' => 'media', 'wp-file-manager' => 'risky', 'file-manager-advanced' => 'risky',
        'theme-editor' => 'risky', 'php-everywhere' => 'risky', 'insert-php-code-snippet' => 'risky', 'wp-db-manager' => 'risky',
        'adminer' => 'risky', 'wp-phpmyadmin-extension' => 'risky',
    ];

    const PAGE_BUILDERS = [
        // name => [plugin folders, theme folders, meta key/value or content pattern to count the pages built with it]
        'Elementor' => ['plugins' => ['elementor'], 'themes' => [], 'meta' => ['_elementor_edit_mode', 'builder']],
        'Divi' => ['plugins' => ['divi-builder'], 'themes' => ['divi', 'extra'], 'meta' => ['_et_pb_use_builder', 'on']],
        'Avada' => ['plugins' => ['fusion-builder'], 'themes' => ['avada'], 'meta' => ['fusion_builder_status', 'active']],
        'WPBakery' => ['plugins' => ['js_composer'], 'themes' => [], 'content' => '[vc_row'],
        'Beaver Builder' => ['plugins' => ['beaver-builder-lite-version', 'bb-plugin'], 'themes' => ['bb-theme'], 'meta' => ['_fl_builder_enabled', '1']],
        'Bricks' => ['plugins' => [], 'themes' => ['bricks'], 'meta' => ['_bricks_page_content_2', null]],
        'Oxygen' => ['plugins' => ['oxygen'], 'themes' => [], 'meta' => ['ct_builder_shortcodes', null]],
        'Breakdance' => ['plugins' => ['breakdance'], 'themes' => [], 'meta' => ['_breakdance_data', null]],
        'Brizy' => ['plugins' => ['brizy', 'brizy-pro'], 'themes' => [], 'meta' => ['brizy_post_uid', null]],
        'Thrive Architect' => ['plugins' => ['thrive-visual-editor'], 'themes' => [], 'meta' => ['tcb_editor_enabled', '1']],
        'SeedProd' => ['plugins' => ['coming-soon'], 'themes' => [], 'meta' => ['_seedprod_page', '1']],
    ];

    // Themes from vendors with their own updaters (not wordpress.org, but not custom either)
    const COMMERCIAL_THEMES = ['divi', 'extra', 'avada', 'bricks', 'enfold', 'the7', 'flatsome', 'betheme', 'salient', 'x', 'pro',
        'jupiter', 'jupiterx', 'uncode', 'bridge', 'impreza', 'porto', 'woodmart', 'kalium', 'oshine', 'total', 'bb-theme', 'thrive-theme',
        'generatepress', 'astra', 'kadence', 'oceanwp', 'blocksy', 'hello-elementor', 'neve', 'go'];

    private static $started = 0.0;
    private static $deep = false;
    private static $budget = self::DEEP_BUDGET;
    private static $skipped = [];
    private static $errors = [];

    /**
     * $args: deep (bool) for the slow checks, budget (seconds) for them
     * (keep it below the time limit of the request, e.g. 20 through Novamira).
     */
    public static function get($args = []) {
        self::$started = microtime(true);
        self::$deep = !empty($args['deep']);
        self::$budget = isset($args['budget']) ? max(1, (int) $args['budget']) : self::DEEP_BUDGET;
        self::$skipped = [];
        self::$errors = [];

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';

        $sections = [
            'environment' => 'environment',
            'core' => 'core',
            'theme' => 'theme',
            'plugins' => 'plugins',
            'custom_code' => 'custom_code',
            'page_builders' => 'page_builders',
            'languages' => 'languages',
            'content' => 'content',
            'activity' => 'activity',
            'users' => 'users',
            'woocommerce' => 'woocommerce',
            'security' => 'security',
            'performance' => 'performance',
            'storage' => 'storage',
            'support_wp' => 'support_wp',
        ];

        $data = ['meta' => self::meta()];
        foreach ($sections as $key => $method) {
            try {
                $data[$key] = call_user_func([self::class, $method]);
            } catch (Throwable $e) {
                $data[$key] = null;
                self::$errors[] = $key . ': ' . $e->getMessage();
            }
        }

        $data['meta']['deep'] = self::$deep;
        $data['meta']['duration_seconds'] = round(microtime(true) - self::$started, 2);
        $data['meta']['skipped'] = self::$skipped;
        $data['meta']['errors'] = self::$errors;

        return $data;
    }

    // ---------------------------------------------------------------------
    // Sections
    // ---------------------------------------------------------------------

    private static function meta() {
        return [
            'schema' => self::SCHEMA,
            'generator' => 'support-wp audit export',
            'support_wp_version' => defined('SUPPORT_WP_VERSION') ? SUPPORT_WP_VERSION : null,
            'generated_at' => gmdate('c'),
            'site_name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'tagline' => wp_specialchars_decode(get_bloginfo('description'), ENT_QUOTES),
            'home_url' => home_url('/'),
            'site_url' => site_url('/'),
            'admin_email_domain' => self::email_domain(get_option('admin_email')),
            'locale' => get_locale(),
            'timezone' => wp_timezone_string(),
            'multisite' => is_multisite(),
            'sites' => is_multisite() ? (int) get_blog_count() : 1,
        ];
    }

    private static function environment() {
        global $wpdb;

        $hosting = null;
        if (class_exists('SUPPORT_WP_HELPER') && method_exists('SUPPORT_WP_HELPER', 'get_hosting_provider')) {
            $hosting = SUPPORT_WP_HELPER::get_hosting_provider();
        }

        $ip = isset($_SERVER['SERVER_ADDR']) ? (string) $_SERVER['SERVER_ADDR'] : '';

        return [
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'php_extensions_missing' => array_values(array_filter(['curl', 'gd', 'imagick', 'intl', 'mbstring', 'zip', 'xml', 'sodium', 'exif'], function ($ext) {
                return !extension_loaded($ext);
            })),
            'memory_limit' => ini_get('memory_limit') ?: null,
            'wp_memory_limit' => defined('WP_MEMORY_LIMIT') ? WP_MEMORY_LIMIT : null,
            'wp_max_memory_limit' => defined('WP_MAX_MEMORY_LIMIT') ? WP_MAX_MEMORY_LIMIT : null,
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'upload_max_filesize' => ini_get('upload_max_filesize') ?: null,
            'opcache' => function_exists('opcache_get_status') && @opcache_get_status(false) ? true : false,
            'db_server' => method_exists($wpdb, 'db_server_info') ? $wpdb->db_server_info() : $wpdb->db_version(),
            'db_charset' => $wpdb->charset,
            'server_software' => isset($_SERVER['SERVER_SOFTWARE']) ? substr((string) $_SERVER['SERVER_SOFTWARE'], 0, 100) : null,
            'server_ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
            'hostname' => function_exists('gethostname') ? (string) gethostname() : null,
            'hosting_provider' => $hosting,
            'hosting_hints' => self::hosting_hints(),
            'environment_type' => function_exists('wp_get_environment_type') ? wp_get_environment_type() : null,
            'wp_debug' => defined('WP_DEBUG') && WP_DEBUG,
            'wp_debug_display' => defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY),
            'wp_debug_log' => defined('WP_DEBUG_LOG') && WP_DEBUG_LOG,
            'disable_wp_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'automatic_updater_disabled' => defined('AUTOMATIC_UPDATER_DISABLED') && AUTOMATIC_UPDATER_DISABLED,
            'wp_auto_update_core' => defined('WP_AUTO_UPDATE_CORE') ? WP_AUTO_UPDATE_CORE : null,
            'file_mods_disallowed' => defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS,
            'fs_method' => function_exists('get_filesystem_method') ? get_filesystem_method() : null,
            'object_cache' => wp_using_ext_object_cache(),
        ];
    }

    private static function core() {
        $updates = get_site_transient('update_core');
        $latest = null;
        if (is_object($updates) && !empty($updates->updates)) {
            foreach ($updates->updates as $update) {
                if (isset($update->response) && $update->response === 'upgrade') {
                    $latest = $update->current ?? null;
                    break;
                }
            }
        }

        $data = [
            'version' => get_bloginfo('version'),
            'update_available' => $latest,
            'checksums' => null,
        ];

        if (self::$deep) {
            $data['checksums'] = self::core_checksums();
        }

        return $data;
    }

    private static function theme() {
        $theme = wp_get_theme();
        $parent = $theme->parent();
        $themes = wp_get_themes();

        $info = self::theme_info($theme);
        $info['is_child_theme'] = (bool) $parent;
        $info['parent'] = $parent ? self::theme_info($parent) : null;
        $info['block_theme'] = method_exists($theme, 'is_block_theme') ? $theme->is_block_theme() : null;

        if ($parent) {
            $info['child_theme_files'] = self::child_theme_files($theme);
        }

        $info['installed'] = count($themes);
        $info['inactive'] = array_values(array_map(function ($t) {
            return $t->get_stylesheet() . ' ' . $t->get('Version');
        }, array_filter($themes, function ($t) use ($theme, $parent) {
            return $t->get_stylesheet() !== $theme->get_stylesheet() && (!$parent || $t->get_stylesheet() !== $parent->get_stylesheet());
        })));

        // Template overrides of WooCommerce in the theme
        $info['woocommerce_overrides'] = self::list_relative(get_stylesheet_directory() . '/woocommerce', 50);
        if ($parent) {
            $info['woocommerce_overrides_parent'] = self::list_relative(get_template_directory() . '/woocommerce', 50);
        }

        return $info;
    }

    private static function plugins() {
        $all = get_plugins();
        $active = self::active_plugin_files();
        $network = is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : [];
        $updates = get_site_transient('update_plugins');
        $auto = (array) get_site_option('auto_update_plugins', []);

        $list = [];
        foreach ($all as $file => $header) {
            $slug = self::plugin_slug($file);
            $source = self::plugin_source($file, $header, $updates);
            $update = is_object($updates) && isset($updates->response[$file]) ? $updates->response[$file] : null;

            $item = [
                'file' => $file,
                'slug' => $slug,
                'name' => $header['Name'],
                'version' => $header['Version'],
                'author' => wp_strip_all_tags((string) $header['Author']),
                'author_uri' => $header['AuthorURI'] ?: null,
                'plugin_uri' => $header['PluginURI'] ?: null,
                'update_uri' => $header['UpdateURI'] ?? null,
                'requires_php' => $header['RequiresPHP'] ?? null,
                'requires_wp' => $header['RequiresWP'] ?? null,
                'requires_plugins' => $header['RequiresPlugins'] ?? null,
                'active' => in_array($file, $active, true),
                'network_active' => in_array($file, $network, true),
                'auto_update' => in_array($file, $auto, true),
                'source' => $source,
                'category' => self::KNOWN_PLUGINS[$slug] ?? null,
                'update_available' => $update && isset($update->new_version) ? (string) $update->new_version : null,
                'update_package' => $update ? !empty($update->package) : null,
                'single_file' => strpos($file, '/') === false,
                'custom_hints' => self::custom_hints($slug, $header, $source),
                'modified_files' => null,
                'checksums' => null,
                'wporg' => null,
            ];

            // php files changed after the plugin was installed or updated (mtime heuristic)
            if ($item['active'] && strpos($file, '/') !== false) {
                $item['modified_files'] = self::mtime_outliers(WP_PLUGIN_DIR . '/' . dirname($file));
            }

            if (self::$deep && $source === 'wordpress.org') {
                if ($item['active']) {
                    $item['checksums'] = self::plugin_checksums($file, $slug, $header['Version']);
                }
                $item['wporg'] = self::wporg_plugin_info($slug);
            }

            $list[] = $item;
        }

        $mu = [];
        foreach (get_mu_plugins() as $file => $header) {
            $path = WPMU_PLUGIN_DIR . '/' . $file;
            $mu[] = [
                'file' => $file,
                'name' => $header['Name'] ?: $file,
                'author' => wp_strip_all_tags((string) ($header['Author'] ?? '')),
                'bytes' => @filesize($path) ?: null,
                'lines' => self::count_lines($path),
            ];
        }

        $dropins = [];
        foreach (get_dropins() as $file => $header) {
            $dropins[] = ['file' => $file, 'name' => $header['Name'] ?: $file];
        }

        $summary = [
            'installed' => count($list),
            'active' => count(array_filter($list, function ($p) { return $p['active'] || $p['network_active']; })),
            'inactive' => count(array_filter($list, function ($p) { return !$p['active'] && !$p['network_active']; })),
            'updates_available' => count(array_filter($list, function ($p) { return $p['update_available']; })),
            'by_source' => array_count_values(array_column($list, 'source')),
            'by_category' => [],
        ];
        foreach ($list as $p) {
            if ($p['category'] && ($p['active'] || $p['network_active'])) {
                $summary['by_category'][$p['category']][] = $p['name'];
            }
        }

        return [
            'summary' => $summary,
            'list' => $list,
            'mu_plugins' => $mu,
            'dropins' => $dropins,
        ];
    }

    // Code that lives outside of updatable plugins and themes
    private static function custom_code() {
        global $wpdb;

        $data = [
            'code_snippets' => null,
            'wpcode_snippets' => null,
            'custom_css_js_posts' => null,
            'header_footer_scripts' => null,
            'additional_css_bytes' => 0,
            'php_in_uploads' => null,
            'unknown_wp_content_folders' => [],
            'unknown_root_files' => [],
        ];

        // Code Snippets (table)
        $table = $wpdb->prefix . 'snippets';
        if (self::table_exists($table)) {
            $data['code_snippets'] = [
                'total' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"),
                'active' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE active = 1"),
            ];
        }

        // WPCode and Simple Custom CSS & JS (post types)
        foreach (['wpcode' => 'wpcode_snippets', 'custom-css-js' => 'custom_css_js_posts'] as $type => $key) {
            $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $type));
            if ($count) {
                $data[$key] = $count;
            }
        }

        $header = (string) get_option('ihaf_insert_header', '') . (string) get_option('ihaf_insert_footer', '');
        if ($header !== '') {
            $data['header_footer_scripts'] = strlen($header);
        }

        $css = wp_get_custom_css_post();
        if ($css) {
            $data['additional_css_bytes'] = strlen((string) $css->post_content);
        }

        // php files in uploads are never part of a normal setup
        $uploads = wp_get_upload_dir();
        if (!empty($uploads['basedir']) && is_dir($uploads['basedir'])) {
            $data['php_in_uploads'] = self::find_php($uploads['basedir'], 20);
        }

        // folders and files in wp-content that WordPress and common plugins do not create
        $known = ['plugins', 'themes', 'uploads', 'mu-plugins', 'languages', 'upgrade', 'upgrade-temp-backup', 'cache', 'index.php',
            'advanced-cache.php', 'object-cache.php', 'db.php', 'debug.log', 'wflogs', 'updraft', 'ai1wm-backups', 'backups-dup-lite',
            'backup-db', 'et-cache', 'litespeed', 'wp-rocket-config', 'novamira-sandbox', 'fonts', 'w3tc-config', 'maintenance.php',
            'sunrise.php', 'wp-defender-secrets.php', 'blog-deleted.php', 'blog-inactive.php', 'blog-suspended.php', 'install.php', 'php-error.php', 'fatal-error-handler.php'];
        foreach ((array) @scandir(WP_CONTENT_DIR) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '' || in_array($entry, $known, true) || $entry[0] === '.') {
                continue;
            }
            $data['unknown_wp_content_folders'][] = $entry;
        }

        // extra php files in the WordPress root
        $root_known = ['index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config.php', 'wp-config-sample.php',
            'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php',
            'wp-trackback.php', 'xmlrpc.php'];
        foreach ((array) @scandir(ABSPATH) as $entry) {
            if (substr($entry, -4) === '.php' && !in_array($entry, $root_known, true)) {
                $data['unknown_root_files'][] = $entry;
            }
        }

        return $data;
    }

    private static function page_builders() {
        global $wpdb;

        $active_slugs = array_map([self::class, 'plugin_slug'], self::active_plugin_files());
        $theme = wp_get_theme();
        $folders = array_unique([strtolower($theme->get_template()), strtolower($theme->get_stylesheet())]);

        $found = [];
        foreach (self::PAGE_BUILDERS as $name => $def) {
            $active = (bool) array_intersect($def['plugins'], $active_slugs) || (bool) array_intersect($def['themes'], $folders);
            $pages = 0;
            if (!empty($def['meta'])) {
                [$key, $value] = $def['meta'];
                $sql = "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                        WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type NOT IN ('revision', 'attachment')";
                $pages = $value === null
                    ? (int) $wpdb->get_var($wpdb->prepare($sql, $key))
                    : (int) $wpdb->get_var($wpdb->prepare($sql . ' AND pm.meta_value = %s', $key, $value));
            } elseif (!empty($def['content'])) {
                $pages = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision', 'attachment') AND post_content LIKE %s",
                    $wpdb->esc_like($def['content']) . '%'
                ));
            }
            if ($active || $pages) {
                $found[] = ['name' => $name, 'active' => $active, 'published_with_builder' => $pages];
            }
        }

        $gutenberg = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page') AND post_content LIKE '<!-- wp:%'");
        $classic = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page') AND post_content <> '' AND post_content NOT LIKE '%<!-- wp:%'");

        return [
            'builders' => $found,
            'gutenberg_posts_pages' => $gutenberg,
            'classic_posts_pages' => $classic,
            'classic_editor_plugin' => in_array('classic-editor', $active_slugs, true),
        ];
    }

    private static function languages() {
        $active = self::active_plugin_files();
        $plugins = [
            'wpml' => 'sitepress-multilingual-cms/sitepress.php',
            'polylang' => 'polylang/polylang.php',
            'polylang_pro' => 'polylang-pro/polylang.php',
            'translatepress' => 'translatepress-multilingual/index.php',
            'weglot' => 'weglot/weglot.php',
            'gtranslate' => 'gtranslate/gtranslate.php',
        ];
        $plugin = null;
        foreach ($plugins as $key => $file) {
            if (in_array($file, $active, true)) {
                $plugin = $key;
                break;
            }
        }

        $codes = [];
        try {
            if ($plugin === 'wpml') {
                $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
                $codes = is_array($languages) ? array_keys($languages) : [];
            } elseif (in_array($plugin, ['polylang', 'polylang_pro'], true) && function_exists('pll_languages_list')) {
                $codes = (array) pll_languages_list(['fields' => 'slug']);
            } elseif ($plugin === 'translatepress') {
                $settings = (array) get_option('trp_settings', []);
                $codes = (array) ($settings['translation-languages'] ?? []);
            } elseif ($plugin === 'weglot') {
                $settings = (array) get_option('weglot-translate', []);
                $codes = array_merge([(string) ($settings['original_language'] ?? '')], array_column((array) ($settings['destination_language'] ?? []), 'language_to'));
            }
        } catch (Throwable $e) {
            $codes = [];
        }
        $codes = array_values(array_filter(array_unique(array_map('strval', $codes))));
        if (!$codes) {
            $codes = [substr((string) get_locale(), 0, 2)];
        }

        return ['plugin' => $plugin, 'codes' => $codes, 'count' => count($codes)];
    }

    // Per public post type: published and all (without trash, auto drafts and revisions)
    private static function content() {
        global $wpdb;

        $types = [];
        foreach (get_post_types(['public' => true], 'objects') as $type => $object) {
            if ($type === 'attachment') {
                continue;
            }
            $counts = (array) wp_count_posts($type);
            unset($counts['trash'], $counts['auto-draft'], $counts['inherit']);
            $types[] = [
                'type' => $type,
                'label' => $object->labels->name,
                'builtin' => (bool) $object->_builtin,
                'published' => (int) ($counts['publish'] ?? 0),
                'total' => (int) array_sum(array_map('intval', $counts)),
            ];
        }

        $taxonomies = [];
        foreach (get_taxonomies(['public' => true], 'objects') as $tax => $object) {
            $count = (int) wp_count_terms(['taxonomy' => $tax, 'hide_empty' => false]);
            if ($count) {
                $taxonomies[] = ['taxonomy' => $tax, 'label' => $object->labels->name, 'terms' => $count];
            }
        }

        $media = $wpdb->get_results("SELECT post_mime_type AS mime, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'attachment' GROUP BY post_mime_type ORDER BY n DESC", ARRAY_A);
        $comments = wp_count_comments();

        return [
            'post_types' => $types,
            'custom_post_types' => count(array_filter($types, function ($t) { return !$t['builtin']; })),
            'taxonomies' => $taxonomies,
            'menus' => count((array) wp_get_nav_menus()),
            'media' => [
                'total' => (int) array_sum(array_column($media, 'n')),
                'by_mime' => array_map(function ($r) { return ['mime' => $r['mime'], 'count' => (int) $r['n']]; }, array_slice($media, 0, 12)),
            ],
            'comments' => [
                'approved' => (int) $comments->approved,
                'moderated' => (int) $comments->moderated,
                'spam' => (int) $comments->spam,
                'open_by_default' => get_option('default_comment_status') === 'open',
            ],
            'reusable_blocks' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'wp_block' AND post_status = 'publish'"),
        ];
    }

    /**
     * How much the content changes: basis for the Unlimited Edits estimate.
     * Products are counted separately, shop work is not content editing.
     */
    private static function activity() {
        global $wpdb;

        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        if (!$types) {
            return null;
        }
        $in = "'" . implode("','", array_map('esc_sql', $types)) . "'";
        $now = current_time('timestamp', true);
        $since = function ($days) use ($now) {
            return gmdate('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS);
        };

        $per_type = [];
        foreach ([30, 90, 365] as $days) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND post_modified_gmt >= %s GROUP BY post_type",
                $since($days)
            ), ARRAY_A);
            foreach ($rows as $row) {
                $per_type[$row['post_type']]['modified_' . $days . 'd'] = (int) $row['n'];
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND post_date_gmt >= %s GROUP BY post_type",
                $since($days)
            ), ARRAY_A);
            foreach ($rows as $row) {
                $per_type[$row['post_type']]['created_' . $days . 'd'] = (int) $row['n'];
            }
        }

        // Revisions per month: every saved edit of a post or page, the best measure of editing work
        $revisions = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE_FORMAT(r.post_date_gmt, '%%Y-%%m') AS month, COUNT(*) AS revisions, COUNT(DISTINCT r.post_parent) AS posts
             FROM {$wpdb->posts} r JOIN {$wpdb->posts} p ON p.ID = r.post_parent
             WHERE r.post_type = 'revision' AND r.post_date_gmt >= %s AND p.post_type <> 'product'
             GROUP BY month ORDER BY month",
            $since(365)
        ), ARRAY_A);

        // Published content per month (new posts, pages, ...) without products
        $created = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE_FORMAT(post_date_gmt, '%%Y-%%m') AS month, COUNT(*) AS n FROM {$wpdb->posts}
             WHERE post_status = 'publish' AND post_type IN ({$in}) AND post_type <> 'product' AND post_date_gmt >= %s
             GROUP BY month ORDER BY month",
            $since(365)
        ), ARRAY_A);

        $editors = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_author) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_date_gmt >= %s",
            $since(365)
        ));

        $last = $wpdb->get_row(
            "SELECT post_type, post_modified_gmt FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND post_type <> 'product' ORDER BY post_modified_gmt DESC LIMIT 1",
            ARRAY_A
        );
        $oldest = $wpdb->get_var("SELECT MIN(post_date_gmt) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page') AND post_date_gmt > '1971-01-01'");

        return [
            'per_type' => $per_type,
            'revisions_by_month' => array_map(function ($r) {
                return ['month' => $r['month'], 'revisions' => (int) $r['revisions'], 'posts' => (int) $r['posts']];
            }, $revisions),
            'revisions_365d' => (int) array_sum(array_column($revisions, 'revisions')),
            'edited_posts_365d' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT r.post_parent) FROM {$wpdb->posts} r JOIN {$wpdb->posts} p ON p.ID = r.post_parent
                 WHERE r.post_type = 'revision' AND r.post_date_gmt >= %s AND p.post_type <> 'product'",
                $since(365)
            )),
            'created_by_month' => array_map(function ($r) { return ['month' => $r['month'], 'count' => (int) $r['n']]; }, $created),
            'editors_365d' => $editors,
            'revisions_enabled' => !defined('WP_POST_REVISIONS') || WP_POST_REVISIONS !== false,
            'last_content_change' => $last,
            'site_online_since' => $oldest,
        ];
    }

    private static function users() {
        global $wpdb;

        $counts = count_users();
        $admins = get_users(['role' => 'administrator', 'fields' => ['user_login', 'user_registered']]);

        return [
            'total' => (int) $counts['total_users'],
            'by_role' => $counts['avail_roles'],
            'administrators' => count($admins),
            'admin_username_exists' => (bool) username_exists('admin'),
            'users_can_register' => (bool) get_option('users_can_register'),
            'default_role' => get_option('default_role'),
            'application_passwords' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '_application_passwords' AND meta_value <> 'a:0:{}'"),
        ];
    }

    private static function woocommerce() {
        global $wpdb;

        if (!class_exists('WooCommerce') || !function_exists('WC')) {
            return ['active' => false];
        }

        $products = (array) wp_count_posts('product');
        $variations = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status IN ('publish', 'private')");
        $types = [];
        foreach ((array) get_terms(['taxonomy' => 'product_type', 'hide_empty' => false]) as $term) {
            if (is_object($term)) {
                $types[$term->slug] = (int) $term->count;
            }
        }

        $orders = null;
        $stats = $wpdb->prefix . 'wc_order_stats';
        if (self::table_exists($stats)) {
            $orders = [];
            foreach ([30, 365] as $days) {
                $orders['last_' . $days . 'd'] = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$stats} WHERE status IN ('wc-completed', 'wc-processing') AND parent_id = 0 AND date_created >= %s",
                    gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
                ));
            }
        }

        $now = current_time('timestamp');
        $year = (int) date('Y', $now);
        $revenue = [];
        for ($i = 0; $i < 4; $i++) {
            $y = $year - $i;
            $end = $i === 0 ? date('Y-m-d H:i:s', $now) : "{$y}-12-31 23:59:59";
            $revenue[] = ['year' => $y, 'revenue' => self::revenue("{$y}-01-01 00:00:00", $end), 'partial' => $i === 0];
        }
        $last_month = strtotime('first day of last month', $now);

        $gateways = [];
        try {
            foreach (WC()->payment_gateways()->payment_gateways() as $id => $gateway) {
                if (isset($gateway->enabled) && $gateway->enabled === 'yes') {
                    $gateways[] = $id;
                }
            }
        } catch (Throwable $e) {
            $gateways = null;
        }

        $zones = null;
        if (class_exists('WC_Shipping_Zones')) {
            $zones = count(WC_Shipping_Zones::get_zones());
        }

        $extensions = [];
        foreach (get_plugins() as $file => $header) {
            if ($file === 'woocommerce/woocommerce.php' || !is_plugin_active($file)) {
                continue;
            }
            $hay = strtolower($file . ' ' . $header['Name'] . ' ' . ($header['RequiresPlugins'] ?? ''));
            if (strpos($hay, 'woocommerce') !== false || preg_match('#(^|/|-)wc-|for-wc|-wc(/|-)#', $hay)) {
                $extensions[] = $header['Name'];
            }
        }

        return [
            'active' => true,
            'version' => defined('WC_VERSION') ? WC_VERSION : null,
            'hpos' => get_option('woocommerce_custom_orders_table_enabled') === 'yes',
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : null,
            'products' => [
                'published' => (int) ($products['publish'] ?? 0),
                'total' => (int) (($products['publish'] ?? 0) + ($products['draft'] ?? 0) + ($products['private'] ?? 0) + ($products['pending'] ?? 0)),
                'variations' => $variations,
                'by_type' => $types,
                'categories' => (int) wp_count_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]),
            ],
            'orders' => $orders,
            'revenue' => [
                'last_month' => ['month' => date('Y-m', $last_month), 'revenue' => self::revenue(date('Y-m-01 00:00:00', $last_month), date('Y-m-t 23:59:59', $last_month))],
                'years' => $revenue,
            ],
            'payment_gateways' => $gateways,
            'shipping_zones' => $zones,
            'block_checkout' => function_exists('has_block') && wc_get_page_id('checkout') > 0 ? has_block('woocommerce/checkout', wc_get_page_id('checkout')) : null,
            'subscriptions' => class_exists('WC_Subscriptions'),
            'bookings' => class_exists('WC_Bookings'),
            'memberships' => function_exists('wc_memberships'),
            'extensions' => $extensions,
            'extensions_count' => count($extensions),
        ];
    }

    private static function security() {
        global $wpdb;

        $active_slugs = array_map([self::class, 'plugin_slug'], self::active_plugin_files());
        $security = array_values(array_filter($active_slugs, function ($s) { return (self::KNOWN_PLUGINS[$s] ?? null) === 'security'; }));
        $risky = array_values(array_filter(array_map([self::class, 'plugin_slug'], array_keys(get_plugins())), function ($s) { return (self::KNOWN_PLUGINS[$s] ?? null) === 'risky'; }));

        return [
            'security_plugins' => $security,
            'risky_plugins_installed' => $risky,
            'file_edit_disabled' => defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT,
            'xmlrpc_enabled' => (bool) apply_filters('xmlrpc_enabled', true),
            'default_table_prefix' => $wpdb->base_prefix === 'wp_',
            'debug_display' => defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY),
            'debug_log_public' => file_exists(WP_CONTENT_DIR . '/debug.log') ? (int) @filesize(WP_CONTENT_DIR . '/debug.log') : null,
            'wp_config_in_root' => file_exists(ABSPATH . 'wp-config.php'),
            'readme_html' => file_exists(ABSPATH . 'readme.html'),
            'two_factor_plugin' => (bool) array_intersect(['two-factor', 'wp-2fa', 'wordfence', 'wp-defender', 'defender-security', 'better-wp-security', 'solid-security'], $active_slugs),
        ];
    }

    private static function performance() {
        global $wpdb;

        $autoload_values = "('yes', 'on', 'auto-on', 'auto')";
        $autoload = $wpdb->get_row("SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM {$wpdb->options} WHERE autoload IN {$autoload_values}", ARRAY_A);
        $top = $wpdb->get_results("SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN {$autoload_values} ORDER BY bytes DESC LIMIT 10", ARRAY_A);

        $action_scheduler = null;
        $as = $wpdb->prefix . 'actionscheduler_actions';
        if (self::table_exists($as)) {
            $rows = $wpdb->get_results("SELECT status, COUNT(*) AS n FROM {$as} GROUP BY status", ARRAY_A);
            $action_scheduler = [];
            foreach ($rows as $row) {
                $action_scheduler[$row['status']] = (int) $row['n'];
            }
        }

        $cron = _get_cron_array();
        $cron_events = 0;
        $cron_overdue = 0;
        foreach ((array) $cron as $time => $hooks) {
            foreach ((array) $hooks as $events) {
                $cron_events += count((array) $events);
                if ($time < time() - HOUR_IN_SECONDS) {
                    $cron_overdue += count((array) $events);
                }
            }
        }

        $active_slugs = array_map([self::class, 'plugin_slug'], self::active_plugin_files());
        $by_cat = function ($cat) use ($active_slugs) {
            return array_values(array_filter($active_slugs, function ($s) use ($cat) { return (self::KNOWN_PLUGINS[$s] ?? null) === $cat; }));
        };

        $images = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'");
        $modern = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/webp', 'image/avif')");

        return [
            'page_cache_plugins' => $by_cat('cache'),
            'performance_plugins' => $by_cat('performance'),
            'image_plugins' => $by_cat('images'),
            'advanced_cache_dropin' => file_exists(WP_CONTENT_DIR . '/advanced-cache.php'),
            'object_cache' => wp_using_ext_object_cache(),
            'autoload' => [
                'count' => (int) $autoload['n'],
                'bytes' => (int) $autoload['bytes'],
                'largest' => array_map(function ($r) { return ['option' => $r['option_name'], 'bytes' => (int) $r['bytes']]; }, $top),
            ],
            'transients' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%'"),
            'revisions' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'"),
            'trash_and_auto_drafts' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status IN ('trash', 'auto-draft')"),
            'spam_comments' => (int) wp_count_comments()->spam,
            'cron_events' => $cron_events,
            'cron_overdue' => $cron_overdue,
            'action_scheduler' => $action_scheduler,
            'images' => $images,
            'images_webp_avif' => $modern,
            'active_plugins' => count($active_slugs),
        ];
    }

    private static function storage() {
        global $wpdb;

        $tables = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME AS name, ENGINE AS engine, COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS bytes, TABLE_ROWS AS row_count
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s ORDER BY bytes DESC",
            DB_NAME, $wpdb->esc_like($wpdb->base_prefix) . '%'
        ), ARRAY_A);

        $engines = array_count_values(array_filter(array_column($tables, 'engine')));

        $data = [
            'database_bytes' => (int) array_sum(array_column($tables, 'bytes')),
            'database_tables' => count($tables),
            'database_engines' => $engines,
            'largest_tables' => array_map(function ($t) {
                return ['table' => $t['name'], 'bytes' => (int) $t['bytes'], 'rows' => (int) $t['row_count']];
            }, array_slice($tables, 0, 10)),
            'folders' => null,
        ];

        if (self::$deep) {
            $uploads = wp_get_upload_dir();
            $folders = [
                'uploads' => $uploads['basedir'] ?? null,
                'plugins' => WP_PLUGIN_DIR,
                'themes' => get_theme_root(),
                'wp_content' => WP_CONTENT_DIR,
            ];
            $data['folders'] = [];
            foreach ($folders as $key => $path) {
                $data['folders'][$key] = $path ? self::dir_size($path, $key) : null;
            }
        }

        return $data;
    }

    // Sections of Support WP itself, when the plugin is there
    private static function support_wp() {
        if (!class_exists('SUPPORT_WP_REST') || !method_exists('SUPPORT_WP_REST', 'get_site_section')) {
            return null;
        }
        $data = [];
        foreach (['hosting', 'hints', 'woocommerce_templates', 'errors', 'options'] as $section) {
            $data[$section] = SUPPORT_WP_REST::get_site_section($section);
        }
        return $data;
    }

    // ---------------------------------------------------------------------
    // Deep checks
    // ---------------------------------------------------------------------

    private static function budget_left() {
        return (microtime(true) - self::$started) < self::$budget;
    }

    private static function core_checksums() {
        if (!function_exists('get_core_checksums')) {
            return null;
        }
        $version = get_bloginfo('version');
        $locale = get_locale();
        $checksums = get_core_checksums($version, $locale);
        if (!is_array($checksums)) {
            $checksums = get_core_checksums($version, 'en_US');
        }
        if (!is_array($checksums)) {
            self::$skipped[] = 'core checksums: not available';
            return null;
        }

        $modified = [];
        $missing = [];
        $checked = 0;
        foreach ($checksums as $file => $md5) {
            // wp-content ships with defaults that may change, as wp-config-sample does
            if (strpos($file, 'wp-content/') === 0 || $file === 'wp-config-sample.php' || $file === 'readme.html' || $file === 'license.txt') {
                continue;
            }
            if (!self::budget_left()) {
                self::$skipped[] = 'core checksums: time budget, ' . $checked . ' files checked';
                break;
            }
            $path = ABSPATH . $file;
            $checked++;
            if (!file_exists($path)) {
                $missing[] = $file;
            } elseif (md5_file($path) !== $md5) {
                $modified[] = $file;
            }
        }

        return [
            'checked' => $checked,
            'modified' => array_slice($modified, 0, self::MAX_LISTED),
            'modified_count' => count($modified),
            'missing_count' => count($missing),
        ];
    }

    private static function plugin_checksums($file, $slug, $version) {
        if (!self::budget_left()) {
            self::$skipped[] = 'checksums ' . $slug . ': time budget';
            return null;
        }

        $response = wp_remote_get('https://downloads.wordpress.org/plugin-checksums/' . rawurlencode($slug) . '/' . rawurlencode($version) . '.json', ['timeout' => 8]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return ['available' => false];
        }
        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($json['files']) || !is_array($json['files'])) {
            return ['available' => false];
        }

        $base = WP_PLUGIN_DIR . '/' . dirname($file) . '/';
        $modified = [];
        $missing = 0;
        foreach ($json['files'] as $rel => $sums) {
            $path = $base . $rel;
            if (!file_exists($path)) {
                $missing++;
                continue;
            }
            $expected = (array) ($sums['md5'] ?? []);
            if ($expected && !in_array(md5_file($path), $expected, true)) {
                $modified[] = $rel;
            }
        }

        // php files the release does not contain
        $added = [];
        foreach (self::walk($base, ['php'], self::MAX_FILES_PER_PACKAGE) as $path => $mtime) {
            $rel = ltrim(substr($path, strlen($base)), '/');
            if (!isset($json['files'][$rel])) {
                $added[] = $rel;
            }
        }

        return [
            'available' => true,
            'modified' => array_slice($modified, 0, self::MAX_LISTED),
            'modified_count' => count($modified),
            'added_php' => array_slice($added, 0, self::MAX_LISTED),
            'added_php_count' => count($added),
            'missing_count' => $missing,
        ];
    }

    // Last update and status on wordpress.org (closed plugins answer with an error)
    private static function wporg_plugin_info($slug) {
        if (!self::budget_left()) {
            self::$skipped[] = 'wordpress.org info ' . $slug . ': time budget';
            return null;
        }
        $url = add_query_arg([
            'action' => 'plugin_information',
            'request[slug]' => $slug,
            'request[fields][sections]' => 0,
            'request[fields][versions]' => 0,
            'request[fields][reviews]' => 0,
            'request[fields][banners]' => 0,
            'request[fields][icons]' => 0,
            'request[fields][screenshots]' => 0,
            'request[fields][tags]' => 0,
            'request[fields][contributors]' => 0,
        ], 'https://api.wordpress.org/plugins/info/1.2/');
        $response = wp_remote_get($url, ['timeout' => 6]);
        if (is_wp_error($response)) {
            return null;
        }
        $json = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($json)) {
            return null;
        }
        if (!empty($json['error'])) {
            return ['status' => 'closed_or_missing', 'error' => (string) $json['error']];
        }
        return [
            'status' => 'ok',
            'latest_version' => $json['version'] ?? null,
            'last_updated' => $json['last_updated'] ?? null,
            'tested' => $json['tested'] ?? null,
            'active_installs' => $json['active_installs'] ?? null,
            'rating' => $json['rating'] ?? null,
        ];
    }

    private static function dir_size($path, $label) {
        if (!is_dir($path)) {
            return null;
        }
        $bytes = 0;
        $files = 0;
        $complete = true;
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $file) {
                if (++$files > self::MAX_SIZE_FILES || ($files % 2000 === 0 && !self::budget_left())) {
                    $complete = false;
                    break;
                }
                if ($file->isFile()) {
                    $bytes += $file->getSize();
                }
            }
        } catch (Throwable $e) {
            $complete = false;
        }
        if (!$complete) {
            self::$skipped[] = 'folder size ' . $label . ': incomplete after ' . $files . ' files';
        }
        return ['bytes' => $bytes, 'files' => $files, 'complete' => $complete];
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    public static function active_plugin_files() {
        $active = (array) apply_filters('active_plugins', get_option('active_plugins', []));
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        return array_values(array_unique($active));
    }

    public static function plugin_slug($file) {
        return strpos($file, '/') !== false ? dirname($file) : basename($file, '.php');
    }

    /**
     * wordpress.org, vendor (an updater answered for it), or unknown
     * (nothing offers updates: custom, bundled or a nulled copy).
     */
    private static function plugin_source($file, $header, $updates) {
        $item = null;
        if (is_object($updates)) {
            $item = $updates->response[$file] ?? $updates->no_update[$file] ?? null;
        }
        if ($item) {
            $id = (string) ($item->id ?? '');
            $url = (string) ($item->url ?? '');
            if (strpos($id, 'w.org/') === 0 || strpos($url, 'wordpress.org/plugins') !== false) {
                return 'wordpress.org';
            }
            return 'vendor';
        }
        if (!empty($header['UpdateURI']) && strpos($header['UpdateURI'], 'w.org') === false) {
            return 'vendor';
        }
        return 'unknown';
    }

    // Reasons why a plugin looks custom made for this site
    private static function custom_hints($slug, $header, $source) {
        $hints = [];
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $host_word = preg_replace('/^www\./', '', $host);
        $host_word = strtok($host_word, '.');
        $hay = strtolower($slug . ' ' . $header['Name']);

        if ($source === 'unknown') {
            $hints[] = 'no_update_source';
        }
        if (preg_match('/\b(custom|individual|site[- ]?specific|functions|anpassung|eigene)\b/', $hay)) {
            $hints[] = 'name_suggests_custom';
        }
        if ($host_word && strlen($host_word) > 3 && strpos($hay, $host_word) !== false) {
            $hints[] = 'contains_domain';
        }
        if (empty($header['AuthorURI']) && empty($header['PluginURI'])) {
            $hints[] = 'no_author_uri';
        }
        if (preg_match('/null|crack|gpl[- ]?(vault|plugins?|club)|wpnull|babia/i', $header['Name'] . ' ' . $header['Description'] . ' ' . $header['Author'])) {
            $hints[] = 'possibly_nulled';
        }
        return $hints;
    }

    private static function theme_info($theme) {
        $updates = get_site_transient('update_themes');
        $stylesheet = $theme->get_stylesheet();
        $source = 'unknown';
        if (is_object($updates) && (isset($updates->response[$stylesheet]) || isset($updates->no_update[$stylesheet]))) {
            $item = (array) ($updates->response[$stylesheet] ?? $updates->no_update[$stylesheet]);
            $source = isset($item['url']) && strpos((string) $item['url'], 'wordpress.org/themes') !== false ? 'wordpress.org' : 'vendor';
        } elseif ($theme->get('UpdateURI') || in_array(strtolower($theme->get_template()), self::COMMERCIAL_THEMES, true)) {
            $source = 'vendor';
        }

        $update = is_object($updates) && isset($updates->response[$stylesheet]) ? (array) $updates->response[$stylesheet] : null;

        return [
            'slug' => $stylesheet,
            'name' => $theme->get('Name') ?: $stylesheet,
            'version' => $theme->get('Version') ?: null,
            'author' => wp_strip_all_tags((string) $theme->get('Author')) ?: null,
            'author_uri' => $theme->get('AuthorURI') ?: null,
            'theme_uri' => $theme->get('ThemeURI') ?: null,
            'source' => $source,
            'update_available' => $update['new_version'] ?? null,
            'modified_files' => self::mtime_outliers($theme->get_stylesheet_directory()),
        ];
    }

    private static function child_theme_files($theme) {
        $dir = $theme->get_stylesheet_directory();
        $files = [];
        $php_lines = 0;
        foreach (self::walk($dir, ['php', 'css', 'js', 'json', 'html', 'twig'], 500) as $path => $mtime) {
            $rel = ltrim(substr($path, strlen($dir)), '/');
            $lines = self::count_lines($path);
            if (substr($path, -4) === '.php') {
                $php_lines += (int) $lines;
            }
            $files[] = ['file' => $rel, 'bytes' => (int) @filesize($path), 'lines' => $lines, 'modified' => gmdate('Y-m-d', $mtime)];
        }
        usort($files, function ($a, $b) { return $b['lines'] <=> $a['lines']; });

        return [
            'count' => count($files),
            'php_lines' => $php_lines,
            'functions_php_lines' => self::count_lines($dir . '/functions.php'),
            'style_css_lines' => self::count_lines($dir . '/style.css'),
            'files' => array_slice($files, 0, 40),
        ];
    }

    /**
     * php files changed clearly after the rest of the package (more than two
     * days after the median): a hint at edits in place. Updates rewrite all
     * files, so the median is the time of the last install or update.
     */
    private static function mtime_outliers($dir) {
        if (!is_dir($dir)) {
            return null;
        }
        $files = self::walk($dir, ['php'], self::MAX_FILES_PER_PACKAGE);
        if (count($files) < 3) {
            return ['checked' => count($files), 'count' => 0, 'files' => []];
        }
        $times = array_values($files);
        sort($times);
        $median = $times[(int) floor(count($times) / 2)];
        $outliers = [];
        foreach ($files as $path => $mtime) {
            if ($mtime - $median > 2 * DAY_IN_SECONDS) {
                $outliers[ltrim(substr($path, strlen($dir)), '/')] = gmdate('Y-m-d', $mtime);
            }
        }
        arsort($outliers);
        return [
            'checked' => count($files),
            'package_date' => gmdate('Y-m-d', $median),
            'count' => count($outliers),
            'files' => array_slice($outliers, 0, self::MAX_LISTED, true),
        ];
    }

    // path => mtime of the files with these extensions
    private static function walk($dir, array $extensions, $limit) {
        $result = [];
        if (!is_dir($dir)) {
            return $result;
        }
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                    function ($current) {
                        // dependencies and build folders say nothing about edits
                        return !($current->isDir() && in_array($current->getFilename(), ['node_modules', '.git', 'vendor', 'cache', 'languages'], true));
                    }
                ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($it as $file) {
                if (count($result) >= $limit) {
                    break;
                }
                if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                    $result[wp_normalize_path($file->getPathname())] = $file->getMTime();
                }
            }
        } catch (Throwable $e) {
            // unreadable folders are skipped
        }
        return $result;
    }

    private static function find_php($dir, $limit) {
        $found = [];
        foreach (self::walk($dir, ['php', 'phtml', 'php5', 'php7', 'phar'], 100000) as $path => $mtime) {
            $rel = ltrim(substr($path, strlen(wp_normalize_path($dir))), '/');
            // index.php placeholders of plugins are harmless
            if (basename($rel) === 'index.php' && @filesize($path) < 100) {
                continue;
            }
            $found[] = $rel;
            if (count($found) >= $limit) {
                break;
            }
        }
        return ['count' => count($found), 'files' => $found];
    }

    private static function list_relative($dir, $limit) {
        if (!is_dir($dir)) {
            return [];
        }
        $dir = wp_normalize_path($dir);
        $list = [];
        foreach (self::walk($dir, ['php'], $limit) as $path => $mtime) {
            $list[] = ltrim(substr($path, strlen($dir)), '/');
        }
        sort($list);
        return $list;
    }

    private static function count_lines($path) {
        if (!is_file($path) || !is_readable($path) || filesize($path) > 2 * MB_IN_BYTES) {
            return null;
        }
        $content = @file_get_contents($path);
        return $content === false ? null : substr_count($content, "\n") + 1;
    }

    private static function table_exists($table) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    private static function revenue($start, $end) {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_order_stats';
        if (!self::table_exists($table)) {
            return null;
        }
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(net_total), 0) FROM {$table} WHERE status = 'wc-completed' AND date_created BETWEEN %s AND %s",
            $start, $end
        ));
    }

    private static function email_domain($email) {
        $at = strrpos((string) $email, '@');
        return $at === false ? null : substr((string) $email, $at + 1);
    }

    // Traces of the hoster in constants, mu-plugins and environment
    private static function hosting_hints() {
        $hints = [];
        $checks = [
            'Kinsta' => defined('KINSTAMU_VERSION'),
            'WP Engine' => defined('WPE_APIKEY') || class_exists('WpeCommon'),
            'Pressable' => defined('IS_PRESSABLE'),
            'SiteGround' => defined('SG_SECURITY_VERSION') || is_dir(WPMU_PLUGIN_DIR . '/sg-security'),
            'Cloudways' => isset($_SERVER['cw_allowed_ip']) || strpos((string) gethostname(), 'cloudways') !== false,
            'FlyWP' => defined('FLYWP_VERSION') || is_dir(WP_PLUGIN_DIR . '/flywp'),
            'Hostpoint' => strpos((string) gethostname(), 'hostpoint') !== false,
            'Infomaniak' => strpos((string) gethostname(), 'infomaniak') !== false,
            'cyon' => strpos((string) gethostname(), 'cyon') !== false,
            'Metanet / Hoststar' => strpos((string) gethostname(), 'metanet') !== false || strpos((string) gethostname(), 'hoststar') !== false,
            'GoDaddy' => defined('GD_SYSTEM_PLUGIN_DIR'),
            'Hostinger' => is_dir(WPMU_PLUGIN_DIR . '/hostinger-preview-domain') || is_dir(WP_PLUGIN_DIR . '/hostinger'),
            'IONOS' => is_dir(WP_PLUGIN_DIR . '/ionos-assistant'),
            'Raidboxes' => defined('RB_PLUGIN_VERSION') || is_dir(WPMU_PLUGIN_DIR . '/raidboxes'),
            'Pantheon' => isset($_ENV['PANTHEON_ENVIRONMENT']),
            'WordPress.com' => defined('WPCOMSH_VERSION') || defined('IS_ATOMIC'),
        ];
        foreach ($checks as $name => $hit) {
            if ($hit) {
                $hints[] = $name;
            }
        }
        return $hints;
    }

    // ---------------------------------------------------------------------
    // Download from the "System Info" tab
    // ---------------------------------------------------------------------

    public static function register() {
        add_action('admin_post_support_wp_audit_export', [self::class, 'download']);
    }

    public static function download_url($deep) {
        return wp_nonce_url(add_query_arg([
            'action' => 'support_wp_audit_export',
            'deep' => $deep ? 1 : 0,
        ], admin_url('admin-post.php')), 'support_wp_audit_export');
    }

    public static function download() {
        if (!current_user_can(is_multisite() ? 'manage_network_options' : 'manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'support-wp'), 403);
        }
        check_admin_referer('support_wp_audit_export');

        $deep = !empty($_GET['deep']);
        if ($deep && function_exists('set_time_limit')) {
            @set_time_limit(90);
        }

        $data = self::get(['deep' => $deep]);
        $host = preg_replace('/[^a-z0-9.-]/', '', strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));
        $name = 'audit-' . $host . '-' . gmdate('Y-m-d') . ($deep ? '-deep' : '') . '.json';

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        echo wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }
}

SUPPORT_WP_AUDIT_EXPORT::register();

}
