<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Hints are evaluated once and used twice: rendered as notices on the
 * "Notes & Hints" tab and sent to the Supra Panel as inventory section
 * "hints" (see SUPPORT_WP_REST::get_site_hints()).
 *
 * Every hint callback returns
 * - null when the hint does not apply to this website (e.g. plugin inactive),
 * - [] when it applies and everything is fine,
 * - a list of findings (see finding()) when something needs attention.
 */
class SUPPORT_WP_HINTS
{
	// 'single' (single site), 'network' (multisite network admin) or 'site' (a site of a multisite)
	private string $context = 'single';

	private string $tools_url = '';
	private string $plugins_url = '';
	private string $users_url = '';
	private string $admin_url = '';
	private string $options_general_url = '';

	private array $suppressed = [];

	private bool $plugins_loaded = false;
	private array $all_plugins = [];
	private array $active_plugins = [];
	private array $inactive_plugins = [];
	private array $installed_slugs = []; // [slug => [file => name]]
	private array $active_slugs = []; // [slug => true], active on this site or network wide

	private ?array $disabled_plugin_updates = null;
	private ?array $disabled_theme_updates = null;
	private ?array $major_plugins = null;

	public function __construct(bool $register_hooks = true)
	{
		if(!$register_hooks)
		{
			return;
		}

		// add tab (add to existing tab notes)
		add_action('support_wp_settings_tab_notes', [$this, 'support_wp_settings_tab_hints'], 3);

		// add multisite tab
		add_action('support_wp_multisite_settings_tab_notes', [$this, 'support_wp_settings_tab_hints'], 3);
	}

	function support_wp_settings_tab_hints()
	{
		$context = !is_multisite() ? 'single' : (is_network_admin() ? 'network' : 'site');

		echo '<div class="support-wp-settings">';
			echo '<h2>'.esc_html__('Hints', 'support-wp').'</h2>';

			// suppressed hints are not shown, so there is no need to evaluate them
			$results = $this->evaluate($context, true);

			foreach($results as $result)
			{
				if($result['status'] === 'error')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">';
						echo '<strong>'.sprintf(esc_html__('The hint %s could not be evaluated.', 'support-wp'), esc_html($result['id'])).'</strong><br>';
						echo '<span class="support-wp-description">'.esc_html($result['error']).'</span>';
					echo '</div>';
					continue;
				}

				if($result['status'] !== 'open')
				{
					continue;
				}

				foreach($result['findings'] as $finding)
				{
					$this->render_finding($result['id'], $finding);
				}
			}
		echo '</div>';
	}

	/**
	 * All hints, keyed by their id. The id is also the value stored in the
	 * suppress column of the notes tables.
	 *
	 * site_scope: visible, hidden (single site)
	 * multisite_scope: network, site, both
	 * category: stable key for the Supra Panel, not translated
	 */
	public static function get_registry(): array
	{
		return [

			// Hosting
			'hosting_wpcom_pressable' => [
				'label' => __('Hosting > WordPress.com / Pressable', 'support-wp'),
				'category' => 'hosting',
				'site_scope' => 'visible',
				'multisite_scope' => 'both',
				'callback' => 'hint_hosting_wpcom_pressable',
			],

			// Security
			'home_url_not_https' => [
				'label' => __('WordPress address > without https', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_home_url_not_https',
			],

			'hidden_users_detected' => [
				'label' => __('Hidden Users > detected', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				// wp_users is shared by the whole network, checked once
				'multisite_scope' => 'network',
				'callback' => 'hint_hidden_users',
			],

			// Email
			'admin_email_pr24' => [
				'label' => __('Admin E-Mail > @pr24', 'support-wp'),
				'category' => 'email',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_admin_email_pr24',
			],

			'admin_email_berginformatik' => [
				'label' => __('Admin E-Mail > @berginformatik.ch', 'support-wp'),
				'category' => 'email',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_admin_email_berginformatik',
			],

			'admin_email_address_missing' => [
				'label' => __('Admin E-Mail > recipient missing', 'support-wp'),
				'category' => 'email',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_admin_email_address_missing',
			],

			// Fluent SMTP (other SMTP plugins: see UNWANTED_PLUGINS, their hint recommends FluentSMTP)
			'fluent_smtp_encryption_keys' => [
				'label' => __('FluentSMTP > encryption keys', 'support-wp'),
				'category' => 'email',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_fluent_smtp_encrypt',
			],

			'fluent_smtp_fallback_connection' => [
				'label' => __('FluentSMTP > fallback connection', 'support-wp'),
				'category' => 'email',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_fluent_smtp_fallback_connection',
			],

			// Images
			'smush_pro_recommendation' => [
				'label' => __('Smush Pro > recommendation', 'support-wp'),
				'category' => 'images',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_smush_pro',
			],

			'happyfiles_recommendation' => [
				'label' => __('HappyFiles > recommendation', 'support-wp'),
				'category' => 'images',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_happyfiles',
			],

			// Monitoring URLs
			'matomo_url_mismatch' => [
				'label' => __('Matomo > URL mismatch', 'support-wp'),
				'category' => 'monitoring',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_matomo_url',
			],

			'pulsetic_url_mismatch' => [
				'label' => __('Pulsetic > URL mismatch', 'support-wp'),
				'category' => 'monitoring',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_pulsetic_url',
			],

			'wpsupra_cron_wp_config' => [
				'label' => __('WP Supra Cron > DISABLE_WP_CRON', 'support-wp'),
				'category' => 'monitoring',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_wpsupra_cron_wp_config',
			],

			// WooCommerce
			'woocommerce_tracking_enabled' => [
				'label' => __('WooCommerce > tracking enabled', 'support-wp'),
				'category' => 'privacy',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_woocommerce_tracking',
			],

			'woocommerce_hpos_disabled' => [
				'label' => __('WooCommerce > HPOS not enabled', 'support-wp'),
				'category' => 'performance',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_woocommerce_hpos',
			],

			// Memory
			'wp_memory_limit_recommendation' => [
				'label' => __('WP_MEMORY_LIMIT > recommendation', 'support-wp'),
				'category' => 'server',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_memory_limit',
			],

			'wp_max_memory_limit_recommendation' => [
				'label' => __('WP_MAX_MEMORY_LIMIT > recommendation', 'support-wp'),
				'category' => 'server',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_max_memory_limit',
			],

			// Debug
			'wp_debug_enabled' => [
				'label' => __('WP_DEBUG > debug mode enabled', 'support-wp'),
				'category' => 'server',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_debug',
			],

			// Website mode (see SUPPORT_WP_SITE_MODE)
			'search_engines_blocked_live' => [
				'label' => __('Search Engines > blocked on a production website', 'support-wp'),
				'category' => 'seo',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_search_engines_blocked_live',
			],

			'search_engines_visible_quiet' => [
				'label' => __('Search Engines > visible on a development or staging website', 'support-wp'),
				'category' => 'seo',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_search_engines_visible_quiet',
			],

			'environment_type_live' => [
				'label' => __('WP_ENVIRONMENT_TYPE > not production on a production website', 'support-wp'),
				'category' => 'server',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_environment_type_live',
			],

			// Temporary Plugins
			'wp_adminer_active' => [
				'label' => __('WP Adminer > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_adminer',
			],

			'go_live_update_urls_active' => [
				'label' => __('Go Live Update Urls > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_go_live_update_urls',
			],

			'query_monitor_active' => [
				'label' => __('Query Monitor > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_query_monitor',
			],

			'wp_crontrol_active' => [
				'label' => __('WP Crontrol > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_crontrol',
			],

			'php_version_active' => [
				'label' => __('PHP Version > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_php_version',
			],

			// Unwanted Plugins (detected by slug, installed is enough, active or not)
			'wp_phpmyadmin_installed' => [
				'label' => __('WP phpMyAdmin > plugin installed', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_phpmyadmin',
			],

			'simple_history_installed' => [
				'label' => __('Simple History > plugin installed', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_simple_history',
			],

			'pressable_automated_migration_installed' => [
				'label' => __('Pressable Automated Migration > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_pressable_automated_migration',
			],

			'better_search_replace_installed' => [
				'label' => __('Better Search Replace > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_better_search_replace',
			],

			'under_construction_installed' => [
				'label' => __('Under Construction > plugin installed', 'support-wp'),
				'category' => 'temporary_plugins',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_under_construction',
			],

			// Migration
			'all_in_one_wp_migration_recommendation' => [
				'label' => __('All in one WP Migration > recommendation', 'support-wp'),
				'category' => 'backup',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_all_in_one_wp_migration',
			],

			'duplicator_active' => [
				'label' => __('Duplicator (Pro) > plugin installed', 'support-wp'),
				'category' => 'backup',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_duplicator',
			],

			// Backup
			'updraft_plus_recommendation' => [
				'label' => __('Updraft Plus > recommendation', 'support-wp'),
				'category' => 'backup',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_updraft_plus',
			],

			// key kept from the former VaultPress hint, so existing suppressions stay valid
			'vaultpress_recommendation' => [
				'label' => __('Jetpack > recommendation', 'support-wp'),
				'category' => 'backup',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_jetpack',
			],

			// Security
			'wp_defender_recommendation' => [
				'label' => __('WP Defender > recommendation', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender',
			],

			'wp_defender_antibot_global_firewall' => [
				'label' => __('WP Defender > Global Firewall', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_antibot_global_firewall',
			],

			'wp_defender_audit_log' => [
				'label' => __('WP Defender > Audit Log', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_audit_log',
			],

			'wp_defender_strong_passwords' => [
				'label' => __('WP Defender > Strong Passwords', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_strong_passwords',
			],

			'wp_defender_login_lockout_settings' => [
				'label' => __('WP Defender > Login Lockout Settings', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_login_lockout_settings',
			],

			'wp_defender_notfound_lockout_settings' => [
				'label' => __('WP Defender > Not Found Lockout Settings', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_notfound_lockout_settings',
			],

			'wp_defender_lockout_report' => [
				'label' => __('WP Defender > Firewall Report', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_lockout_report',
			],

			'wp_defender_lockout_notification' => [
				'label' => __('WP Defender > Firewall Alert', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_lockout_notification',
			],

			'wp_defender_xmlrpc' => [
				'label' => __('WP Defender > XML-RPC', 'support-wp'),
				'category' => 'security',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_defender_xmlrpc',
			],

			// Performance
			'wp_hummingbird_recommendation' => [
				'label' => __('WP Hummingbird > recommendation', 'support-wp'),
				'category' => 'performance',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_hummingbird',
			],

			'wp_rocket_recommendation' => [
				'label' => __('WP Rocket > recommendation', 'support-wp'),
				'category' => 'performance',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wp_rocket',
			],

			'jetpack_boost_recommendation' => [
				'label' => __('Jetpack Boost > recommendation', 'support-wp'),
				'category' => 'performance',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_jetpack_boost',
			],

			// SEO (other SEO plugins: see UNWANTED_PLUGINS)
			'smartcrawl_pro_recommendation' => [
				'label' => __('SmartCrawl Pro > recommendation', 'support-wp'),
				'category' => 'seo',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_smartcrawl_pro',
			],

			// Formidable
			'formidable_recommendation' => [
				'label' => __('Formidable > recommendation', 'support-wp'),
				'category' => 'forms',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_formidable',
			],

			// WPMU DEV
			'wpmudev_dashboard_autoupdate' => [
				'label' => __('WPMU DEV Dashboard > automatic updates', 'support-wp'),
				'category' => 'wpmudev',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wpmudev_dashboard_autoupdate',
			],

			'wpmudev_dashboard_sso' => [
				'label' => __('WPMU DEV Dashboard > SSO', 'support-wp'),
				'category' => 'wpmudev',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_wpmudev_dashboard_sso',
			],

			'wp_rocket_tracking_enabled' => [
				'label' => __('WP Rocket > tracking enabled', 'support-wp'),
				'category' => 'privacy',
				'site_scope' => 'visible',
				'multisite_scope' => 'site',
				'callback' => 'hint_wp_rocket_tracking',
			],

			// disabled updates
			'disabled_plugin_updates_reminder' => [
				'label' => __('Disabled Plugin Updates > reminder', 'support-wp'),
				'category' => 'updates',
				'site_scope' => 'visible',
				'multisite_scope' => 'both',
				'callback' => 'hint_disabled_plugin_updates',
			],

			'disabled_theme_updates_reminder' => [
				'label' => __('Disabled Theme Updates > reminder', 'support-wp'),
				'category' => 'updates',
				'site_scope' => 'visible',
				'multisite_scope' => 'both',
				'callback' => 'hint_disabled_theme_updates',
			],

			'major_plugins_reminder' => [
				'label' => __('Major Plugins > reminder', 'support-wp'),
				'category' => 'updates',
				'site_scope' => 'visible',
				'multisite_scope' => 'both',
				'callback' => 'hint_major_plugins',
			],

			// Users
			'administrator_users_reminder' => [
				'label' => __('Administrator Users > reminder', 'support-wp'),
				'category' => 'users',
				'site_scope' => 'visible',
				'multisite_scope' => 'both',
				'callback' => 'hint_administrator_users',
			],

			// Cleanup
			'inactive_plugins_reminder' => [
				'label' => __('Inactive Plugins > reminder', 'support-wp'),
				'category' => 'cleanup',
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_inactive_plugins',
			],

			'leftover_plugin_folders' => [
				'label' => __('Leftover Plugin Folders > detected', 'support-wp'),
				'category' => 'cleanup',
				'site_scope' => 'visible',
				// wp-content is shared by the whole network, checked once
				'multisite_scope' => 'network',
				'callback' => 'hint_leftover_plugin_folders',
			],
		] + self::unwanted_plugin_registry();
	}

	/**
	 * Plugins that are not wanted on our websites, one hint each, so every
	 * plugin can be suppressed on its own. Reported as soon as they are
	 * installed: the goal is deleted, an inactive plugin is still code on the
	 * server. Groups: remote (management by third parties), cache, images and
	 * security, each replaced by what we use (see unwanted_plugin_reason()).
	 */
	const UNWANTED_PLUGINS = [
		// Remote management
		'remote_mainwp_child' => ['group' => 'remote', 'name' => 'MainWP Child', 'slugs' => ['mainwp-child']],
		'remote_mainwp_child_reports' => ['group' => 'remote', 'name' => 'MainWP Child Reports', 'slugs' => ['mainwp-child-reports']],
		'remote_infinitewp' => ['group' => 'remote', 'name' => 'InfiniteWP Client', 'slugs' => ['iwp-client']],
		'remote_wp_remote' => ['group' => 'remote', 'name' => 'WP Remote', 'slugs' => ['wpremote']],
		'remote_managewp' => ['group' => 'remote', 'name' => 'ManageWP Worker', 'slugs' => ['worker']],
		'remote_elementor_manage' => ['group' => 'remote', 'name' => 'Elementor Manage', 'slugs' => ['manage']],
		// formerly iThemes Sync / Solid Central
		'remote_kadence_central' => ['group' => 'remote', 'name' => 'Kadence Central', 'slugs' => ['ithemes-sync']],
		'remote_wp_umbrella' => ['group' => 'remote', 'name' => 'WP Umbrella', 'slugs' => ['wp-health']],
		'remote_modular_ds' => ['group' => 'remote', 'name' => 'Modular DS', 'slugs' => ['modular-connector']],
		// closed on wordpress.org
		'remote_cms_commander' => ['group' => 'remote', 'name' => 'CMS Commander', 'slugs' => ['cms-commander-client']],
		'remote_blogvault' => ['group' => 'remote', 'name' => 'BlogVault', 'slugs' => ['blogvault-real-time-backup']],
		'remote_instawp_connect' => ['group' => 'remote', 'name' => 'InstaWP Connect', 'slugs' => ['instawp-connect']],
		'remote_watchful' => ['group' => 'remote', 'name' => 'Watchful', 'slugs' => ['watchful', 'watchfulli']],
		'remote_flywp' => ['group' => 'remote', 'name' => 'FlyWP', 'slugs' => ['flywp', 'flywp-helper']],

		// Caching and speed (WP Rocket, Hummingbird and Jetpack Boost: see their recommendation hints)
		'cache_wp_fastest_cache' => ['group' => 'cache', 'name' => 'WP Fastest Cache', 'slugs' => ['wp-fastest-cache', 'wp-fastest-cache-premium']],
		'cache_w3_total_cache' => ['group' => 'cache', 'name' => 'W3 Total Cache', 'slugs' => ['w3-total-cache']],
		'cache_wp_super_cache' => ['group' => 'cache', 'name' => 'WP Super Cache', 'slugs' => ['wp-super-cache']],
		'cache_cache_enabler' => ['group' => 'cache', 'name' => 'Cache Enabler', 'slugs' => ['cache-enabler']],
		'cache_speedycache' => ['group' => 'cache', 'name' => 'SpeedyCache', 'slugs' => ['speedycache', 'speedycache-pro']],
		'cache_super_page_cache' => ['group' => 'cache', 'name' => 'Super Page Cache', 'slugs' => ['wp-cloudflare-page-cache']],
		'cache_nitropack' => ['group' => 'cache', 'name' => 'NitroPack', 'slugs' => ['nitropack']],
		'cache_flyingpress' => ['group' => 'cache', 'name' => 'FlyingPress', 'slugs' => ['flying-press']],
		'cache_wp_optimize' => ['group' => 'cache', 'name' => 'WP-Optimize', 'slugs' => ['wp-optimize', 'wp-optimize-premium']],
		'cache_comet_cache' => ['group' => 'cache', 'name' => 'Comet Cache', 'slugs' => ['comet-cache', 'comet-cache-pro']],
		'cache_swift_performance' => ['group' => 'cache', 'name' => 'Swift Performance', 'slugs' => ['swift-performance-lite', 'swift-performance']],
		'cache_hyper_cache' => ['group' => 'cache', 'name' => 'Hyper Cache', 'slugs' => ['hyper-cache']],
		'cache_autoptimize' => ['group' => 'cache', 'name' => 'Autoptimize', 'slugs' => ['autoptimize']],
		// plugins of hosting providers, reported without checking the hosting (it cannot be detected reliably)
		'cache_litespeed_cache' => ['group' => 'cache', 'name' => 'LiteSpeed Cache', 'slugs' => ['litespeed-cache']],
		'cache_siteground_optimizer' => ['group' => 'cache', 'name' => 'SiteGround Optimizer', 'slugs' => ['sg-cachepress']],
		'cache_breeze' => ['group' => 'cache', 'name' => 'Breeze', 'slugs' => ['breeze']],
		'cache_aruba_hispeed_cache' => ['group' => 'cache', 'name' => 'Aruba HiSpeed Cache', 'slugs' => ['aruba-hispeed-cache']],

		// Image optimization
		'images_shortpixel' => ['group' => 'images', 'name' => 'ShortPixel', 'slugs' => ['shortpixel-image-optimiser']],
		'images_shortpixel_adaptive' => ['group' => 'images', 'name' => 'ShortPixel Adaptive Images', 'slugs' => ['shortpixel-adaptive-images']],
		'images_imagify' => ['group' => 'images', 'name' => 'Imagify', 'slugs' => ['imagify']],
		'images_ewww' => ['group' => 'images', 'name' => 'EWWW Image Optimizer', 'slugs' => ['ewww-image-optimizer', 'ewww-image-optimizer-cloud']],
		'images_optimole' => ['group' => 'images', 'name' => 'Optimole', 'slugs' => ['optimole-wp']],
		'images_tinypng' => ['group' => 'images', 'name' => 'TinyPNG', 'slugs' => ['tiny-compress-images']],
		'images_resmushit' => ['group' => 'images', 'name' => 'reSmush.it', 'slugs' => ['resmushit-image-optimizer']],
		'images_converter_for_media' => ['group' => 'images', 'name' => 'Converter for Media', 'slugs' => ['webp-converter-for-media', 'webp-converter-for-media-pro']],
		'images_webp_express' => ['group' => 'images', 'name' => 'WebP Express', 'slugs' => ['webp-express']],
		'images_kraken' => ['group' => 'images', 'name' => 'Kraken', 'slugs' => ['kraken-image-optimizer']],
		'images_robin' => ['group' => 'images', 'name' => 'Robin Image Optimizer', 'slugs' => ['robin-image-optimizer']],
		'images_wp_compress' => ['group' => 'images', 'name' => 'WP Compress', 'slugs' => ['wp-compress-image-optimizer']],
		'images_elementor_image_optimizer' => ['group' => 'images', 'name' => 'Image Optimizer by Elementor', 'slugs' => ['image-optimization']],

		// Security (key of Jetpack Protect kept from its former hint, so existing suppressions stay valid)
		'jetpack_protect_active' => ['group' => 'security', 'name' => 'Jetpack Protect', 'slugs' => ['jetpack-protect']],
		'security_wordfence' => ['group' => 'security', 'name' => 'Wordfence', 'slugs' => ['wordfence']],
		'security_wordfence_login_security' => ['group' => 'security', 'name' => 'Wordfence Login Security', 'slugs' => ['wordfence-login-security']],
		'security_solid_security' => ['group' => 'security', 'name' => 'Solid Security', 'slugs' => ['better-wp-security', 'ithemes-security-pro', 'solid-security-pro']],
		'security_all_in_one_wp_security' => ['group' => 'security', 'name' => 'All In One WP Security', 'slugs' => ['all-in-one-wp-security-and-firewall']],
		'security_sucuri' => ['group' => 'security', 'name' => 'Sucuri Security', 'slugs' => ['sucuri-scanner']],
		'security_malcare' => ['group' => 'security', 'name' => 'MalCare', 'slugs' => ['malcare-security']],
		'security_shield' => ['group' => 'security', 'name' => 'Shield Security', 'slugs' => ['wp-simple-firewall']],
		'security_bulletproof' => ['group' => 'security', 'name' => 'BulletProof Security', 'slugs' => ['bulletproof-security']],
		'security_ninjafirewall' => ['group' => 'security', 'name' => 'NinjaFirewall', 'slugs' => ['ninjafirewall']],
		'security_wp_cerber' => ['group' => 'security', 'name' => 'WP Cerber', 'slugs' => ['wp-cerber']],
		'security_gotmls' => ['group' => 'security', 'name' => 'Anti-Malware (GOTMLS)', 'slugs' => ['gotmls']],
		'security_limit_login_attempts' => ['group' => 'security', 'name' => 'Limit Login Attempts Reloaded', 'slugs' => ['limit-login-attempts-reloaded']],
		'security_loginizer' => ['group' => 'security', 'name' => 'Loginizer', 'slugs' => ['loginizer']],
		'security_wps_hide_login' => ['group' => 'security', 'name' => 'WPS Hide Login', 'slugs' => ['wps-hide-login']],
		'security_really_simple_security' => ['group' => 'security', 'name' => 'Really Simple Security', 'slugs' => ['really-simple-ssl', 'really-simple-ssl-pro', 'really-simple-ssl-pro-multisite']],

		// File managers (premium slugs are not on wordpress.org)
		'filemanager_wp_file_manager' => ['group' => 'filemanager', 'name' => 'WP File Manager', 'slugs' => ['wp-file-manager', 'wp-file-manager-pro']], // wp-file-manager-pro: premium
		'filemanager_fileorganizer' => ['group' => 'filemanager', 'name' => 'FileOrganizer', 'slugs' => ['fileorganizer', 'fileorganizer-pro']], // fileorganizer-pro: premium
		'filemanager_advanced_file_manager' => ['group' => 'filemanager', 'name' => 'Advanced File Manager', 'slugs' => ['file-manager-advanced']],
		'filemanager_filester' => ['group' => 'filemanager', 'name' => 'Filester', 'slugs' => ['filester']],
		'filemanager_file_manager' => ['group' => 'filemanager', 'name' => 'File Manager', 'slugs' => ['file-manager']],

		// Sending emails (no hint without any SMTP plugin; an active one gets "FluentSMTP would be recommended")
		'smtp_wp_mail_smtp' => ['group' => 'smtp', 'name' => 'WP Mail SMTP', 'slugs' => ['wp-mail-smtp', 'wp-mail-smtp-pro']], // wp-mail-smtp-pro: premium
		'smtp_easy_wp_smtp' => ['group' => 'smtp', 'name' => 'Easy WP SMTP', 'slugs' => ['easy-wp-smtp', 'easy-wp-smtp-pro']], // easy-wp-smtp-pro: premium
		'smtp_gosmtp' => ['group' => 'smtp', 'name' => 'GoSMTP', 'slugs' => ['gosmtp', 'gosmtp-pro']], // gosmtp-pro: premium
		'smtp_post_smtp' => ['group' => 'smtp', 'name' => 'Post SMTP', 'slugs' => ['post-smtp']],
		'smtp_suremails' => ['group' => 'smtp', 'name' => 'SureMail', 'slugs' => ['suremails']],
		'smtp_site_mailer' => ['group' => 'smtp', 'name' => 'Site Mailer', 'slugs' => ['site-mailer']],
		'smtp_solid_mail' => ['group' => 'smtp', 'name' => 'Solid Mail', 'slugs' => ['wp-smtp']],
		'smtp_smtp2go' => ['group' => 'smtp', 'name' => 'SMTP2GO', 'slugs' => ['smtp2go']],

		// SEO (SmartCrawl Pro: see its recommendation hint; keys of the former SEO hints kept, so existing suppressions stay valid)
		'all_in_one_seo_recommendation' => ['group' => 'seo', 'name' => 'All in One SEO', 'slugs' => ['all-in-one-seo-pack', 'all-in-one-seo-pack-pro']], // all-in-one-seo-pack-pro: premium
		'rank_math_recommendation' => ['group' => 'seo', 'name' => 'Rank Math', 'slugs' => ['seo-by-rank-math', 'seo-by-rank-math-pro']], // seo-by-rank-math-pro: premium
		'yoast_seo_recommendation' => ['group' => 'seo', 'name' => 'Yoast SEO', 'slugs' => ['wordpress-seo', 'wordpress-seo-premium']], // wordpress-seo-premium: premium
		'seo_seopress' => ['group' => 'seo', 'name' => 'SEOPress', 'slugs' => ['wp-seopress', 'wp-seopress-pro']], // wp-seopress-pro: premium
		'seo_the_seo_framework' => ['group' => 'seo', 'name' => 'The SEO Framework', 'slugs' => ['autodescription']],
		'seo_siteseo' => ['group' => 'seo', 'name' => 'SiteSEO', 'slugs' => ['siteseo', 'siteseo-pro']], // siteseo-pro: premium
		'seo_slim_seo' => ['group' => 'seo', 'name' => 'Slim SEO', 'slugs' => ['slim-seo']],
		'seo_squirrly' => ['group' => 'seo', 'name' => 'Squirrly SEO', 'slugs' => ['squirrly-seo']],

		// Hostinger installs these with a random suffix on the slug (e.g. hostinger-preview-domain-NFFw9POuyNmnjQMZ),
		// so they are detected by the start of the slug
		'hostinger_preview_domain' => ['group' => 'hostinger_preview', 'name' => 'Hostinger Preview Domain', 'slugs' => [], 'prefixes' => ['hostinger-preview-domain-']],
		'hostinger_smart_auto_updates' => ['group' => 'hostinger_updates', 'name' => 'Hostinger Smart Auto Updates', 'slugs' => [], 'prefixes' => ['hostinger-auto-updates-plugin-']],
	];

	private static function unwanted_plugin_registry(): array
	{
		$categories = [
			'remote' => 'security',
			'cache' => 'performance',
			'images' => 'images',
			'security' => 'security',
			'filemanager' => 'security',
			'smtp' => 'email',
			'seo' => 'seo',
			'hostinger_preview' => 'hosting',
			'hostinger_updates' => 'updates',
		];

		$registry = [];
		foreach(self::UNWANTED_PLUGINS as $id => $plugin)
		{
			$registry[$id] = [
				'label' => sprintf(__('%s > plugin installed', 'support-wp'), $plugin['name']),
				'category' => $categories[$plugin['group']],
				'site_scope' => 'visible',
				'multisite_scope' => 'network',
				'callback' => 'hint_unwanted_plugin',
				'args' => [$id],
				// the remote management tools were a single hint before, whose suppression still applies to all of them
				'aliases' => $plugin['group'] === 'remote' ? ['remote_management_installed'] : [],
			];
		}

		return $registry;
	}

	// [id => label] of all hints sorted by label, for the Suppress select of a note
	public static function get_labels(): array
	{
		$labels = array_map(function($hint) { return $hint['label']; }, self::get_registry());
		natcasesort($labels);

		return $labels;
	}

	/**
	 * Data for the Supra Panel: every hint of this website with its status and
	 * the notes that suppress hints, both marked with their scope (network or
	 * site). On a multisite, the network hints are only sent by the main site,
	 * every other site only sends its own.
	 */
	public static function get_inventory(): array
	{
		if(!is_multisite())
		{
			$contexts = ['single'];
		}
		else
		{
			$contexts = is_main_site() ? ['network', 'site'] : ['site'];
		}

		$instance = new self(false);
		$hints = [];
		$suppressions = [];

		foreach($contexts as $context)
		{
			$scope = $context === 'network' ? 'network' : 'site';

			foreach($instance->evaluate($context) as $result)
			{
				$hints[] = [
					'id' => $result['id'],
					'scope' => $scope,
					'label' => $result['label'],
					'category' => $result['category'],
					'status' => $result['status'],
					'severity' => self::highest_severity($result['findings']),
					// only for suppressed hints: would the hint be shown without the suppression?
					'would_trigger' => $result['status'] === 'suppressed' ? count($result['findings']) > 0 : null,
					'findings' => array_map([self::class, 'finding_to_api'], $result['findings']),
				];
			}

			foreach(self::get_suppression_notes($context) as $note)
			{
				$suppressions[] = [
					'id' => (string) $note->suppress,
					'scope' => $scope,
					'note_id' => (int) $note->id,
					'note' => (string) $note->note,
					'type' => SUPPORT_WP_REST::normalize_note_status($note->status ?? 'default'),
					'date' => !empty($note->time_created) ? get_gmt_from_date($note->time_created, 'c') : null,
				];
			}
		}

		return [
			'hints' => $hints,
			'suppressions' => $suppressions,
		];
	}

	/**
	 * Evaluates every hint of $context. Status per hint: open, resolved,
	 * not_applicable, suppressed or error. Suppressed hints are evaluated as
	 * well (findings tell whether they would still be shown), unless
	 * $skip_suppressed is set.
	 */
	private function evaluate(string $context, bool $skip_suppressed = false): array
	{
		$this->setup($context);

		$results = [];

		foreach(self::get_registry() as $id => $hint)
		{
			if(!self::hint_in_context($hint, $context))
			{
				continue;
			}

			$suppressed = count(array_intersect(array_merge([$id], $hint['aliases'] ?? []), $this->suppressed)) > 0;

			$result = [
				'id' => $id,
				'label' => $hint['label'],
				'category' => $hint['category'],
				'status' => $suppressed ? 'suppressed' : 'resolved',
				'findings' => [],
				'error' => '',
			];

			if($suppressed && $skip_suppressed)
			{
				$results[] = $result;
				continue;
			}

			try
			{
				if(!method_exists($this, $hint['callback']))
				{
					throw new Exception(sprintf('The callback function %s does not exist.', $hint['callback']));
				}

				$findings = $this->{$hint['callback']}(...($hint['args'] ?? []));
			}
			catch(Throwable $e)
			{
				error_log('support-wp: hint '.$id.' failed: '.$e->getMessage());
				$result['status'] = 'error';
				$result['error'] = $e->getMessage();
				$results[] = $result;
				continue;
			}

			if($findings === null)
			{
				$result['status'] = $suppressed ? 'suppressed' : 'not_applicable';
			}
			else
			{
				$result['findings'] = $findings;

				if(!$suppressed)
				{
					$result['status'] = count($findings) > 0 ? 'open' : 'resolved';
				}
			}

			$results[] = $result;
		}

		return $results;
	}

	private function setup(string $context)
	{
		$this->context = $context;

		if($context === 'network')
		{
			$this->tools_url = network_admin_url('admin.php?page=support_wp_multisite');
			$this->plugins_url = network_admin_url('plugins.php');
			$this->users_url = network_admin_url('users.php');
			$this->admin_url = network_admin_url('admin.php');
			$this->options_general_url = network_admin_url('settings.php');
		}
		else
		{
			$this->tools_url = admin_url('tools.php?page=support_wp');
			$this->plugins_url = admin_url('plugins.php');
			$this->users_url = admin_url('users.php');
			$this->admin_url = admin_url('admin.php');
			$this->options_general_url = admin_url('options-general.php');
		}

		if(!$this->plugins_loaded)
		{
			if(!function_exists('get_plugins'))
			{
				require_once ABSPATH.'wp-admin/includes/plugin.php';
			}

			$this->plugins_loaded = true;
			$this->all_plugins = get_plugins();
			$this->active_plugins = (array) apply_filters('active_plugins', get_option('active_plugins'));
			$this->inactive_plugins = array_diff(array_keys($this->all_plugins), $this->active_plugins);

			// slug indexes, so every check below is a single isset()
			foreach($this->all_plugins as $file => $data)
			{
				$this->installed_slugs[self::plugin_slug($file)][$file] = (string) ($data['Name'] ?? $file);
			}

			$network_active = is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : [];
			foreach(array_merge($this->active_plugins, $network_active) as $file)
			{
				$this->active_slugs[self::plugin_slug((string) $file)] = true;
			}
		}

		$this->suppressed = array_values(array_unique(array_map(function($note) { return (string) $note->suppress; }, self::get_suppression_notes($context))));
	}

	private static function hint_in_context(array $hint, string $context): bool
	{
		// Single Site
		if($context === 'single')
		{
			return ($hint['site_scope'] ?? 'visible') === 'visible';
		}

		// Multisite
		$multisite_scope = $hint['multisite_scope'] ?? 'site';

		// Multisite -> Network Admin
		if($context === 'network')
		{
			return in_array($multisite_scope, ['network', 'both'], true);
		}

		// Multisite -> Site Admin
		return in_array($multisite_scope, ['site', 'both'], true);
	}

	// Notes (not deleted) that suppress a hint, from the notes table of $context
	private static function get_suppression_notes(string $context): array
	{
		global $wpdb;

		$table_name = $context === 'network' ? $wpdb->base_prefix.'support_wp_multisite_notes' : $wpdb->prefix.'support_wp_notes';

		$notes = $wpdb->get_results($wpdb->prepare("
			SELECT id, note, status, suppress, time_created
			FROM %i
			WHERE is_deleted = 'no'
			AND suppress IS NOT NULL
			AND suppress NOT IN ('', 'none')
			ORDER BY time_created DESC
		", [
			$table_name
		]), OBJECT);

		return is_array($notes) ? $notes : [];
	}

	/**
	 * Plugins are only ever detected by their slug (the plugin folder, as in the
	 * wordpress.org repository), never by their name or main file: names change
	 * and any plugin can claim one. A single file plugin (e.g. hello.php) has
	 * its file name as slug.
	 */
	private static function plugin_slug(string $file): string
	{
		$folder = dirname($file);

		return $folder === '.' ? basename($file, '.php') : $folder;
	}

	// active on this site or network wide
	private function plugin_active(string $slug): bool
	{
		return isset($this->active_slugs[$slug]);
	}

	// installed means present in wp-content/plugins, active or not
	private function plugin_installed(string $slug): bool
	{
		return isset($this->installed_slugs[$slug]);
	}

	// [file => name] of the installed plugins with one of these slugs
	private function find_installed_plugins(array $slugs): array
	{
		$found = [];
		foreach($slugs as $slug)
		{
			$found += $this->installed_slugs[$slug] ?? [];
		}

		return $found;
	}

	// [file => name] of the installed plugins whose slug starts with one of these prefixes
	private function find_installed_plugins_by_prefix(array $prefixes): array
	{
		$found = [];
		foreach($this->installed_slugs as $slug => $plugins)
		{
			foreach($prefixes as $prefix)
			{
				if(str_starts_with((string) $slug, $prefix))
				{
					$found += $plugins;
					break;
				}
			}
		}

		return $found;
	}

	/**
	 * A finding of a hint. title and description are HTML (escaped, may
	 * contain <code>), items and code are plain text.
	 */
	private function finding(string $severity, string $title, string $description = '', array $args = []): array
	{
		return array_merge([
			'severity' => $severity, // error, warning, info
			'title' => $title,
			'description' => $description,
			'code' => '',
			'items' => [], // [['text' => '', 'url' => '']]
			'resolve_url' => '',
			'resolve_label' => '',
		], $args);
	}

	private function render_finding(string $id, array $finding)
	{
		echo '<div class="support-wp-notice support-wp-notice-'.esc_attr($finding['severity']).' support-wp-notice-with-actions">';
			echo '<div class="support-wp-notice-body">';
				echo '<strong>'.$finding['title'].'</strong><br>';

				if($finding['description'] !== '' || $finding['code'] !== '')
				{
					echo '<span class="support-wp-description">'.$finding['description'].($finding['code'] !== '' ? '<code>'.esc_html($finding['code']).'</code>' : '').'</span>';
				}

				if(!empty($finding['items']))
				{
					echo '<ul style="margin:0 0 0 1rem; opacity:0.80; list-style-type:circle;">';
						foreach($finding['items'] as $item)
						{
							if(!empty($item['url']))
							{
								echo '<li>';
									echo esc_html($item['text']);
									echo '<br><span class="support-wp-description support-wp-description-link"><a href="'.esc_url($item['url']).'">'.esc_html__('Resolve', 'support-wp').'</a></span>';
								echo '</li>';
							}
							else
							{
								echo '<li style="margin:0">'.esc_html($item['text']).'</li>';
							}
						}
					echo '</ul>';
				}
			echo '</div>';
			echo '<div class="support-wp-notice-row-buttons">';
				if($finding['resolve_url'] !== '')
				{
					$resolve_label = $finding['resolve_label'] !== '' ? $finding['resolve_label'] : __('Resolve', 'support-wp');
					echo '<a href="'.esc_url($finding['resolve_url']).'" class="button button-secondary">'.esc_html($resolve_label).'</a>';
				}
				$this->render_hide_hint_link($id);
			echo '</div>';
		echo '</div>';
	}

	private static function finding_to_api(array $finding): array
	{
		return [
			'severity' => $finding['severity'],
			'title' => self::html_to_text($finding['title']),
			'description' => self::html_to_text($finding['description']),
			'code' => $finding['code'] !== '' ? $finding['code'] : null,
			'items' => array_map(function($item) {
				return [
					'text' => (string) $item['text'],
					'url' => !empty($item['url']) ? $item['url'] : null,
				];
			}, $finding['items']),
			'resolve_url' => $finding['resolve_url'] !== '' ? $finding['resolve_url'] : null,
		];
	}

	private static function html_to_text(string $html): string
	{
		return trim(html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8'));
	}

	private static function highest_severity(array $findings): ?string
	{
		$order = ['info' => 1, 'warning' => 2, 'error' => 3];
		$highest = null;

		foreach($findings as $finding)
		{
			if($highest === null || ($order[$finding['severity']] ?? 0) > ($order[$highest] ?? 0))
			{
				$highest = $finding['severity'];
			}
		}

		return $highest;
	}

	// Prints a "Hide" button next to a hint's "Resolve" button (both sit in
	// the .support-wp-notice-row-buttons wrapper the caller opened, right-
	// aligned like the Edit/Delete buttons on the Notes & Hints list). Opens
	// the same "Add note" modal as SUPPORT_WP_NOTES, with the Suppress select
	// pre-set to $suppress so the hint can be muted in one go.
	private function render_hide_hint_link($suppress)
	{
		global $supportWpHelper;

		$supportWpHelper->modal_trigger_button(esc_html__('Hide', 'support-wp'), 'support_wp_note_add_update', 'support_wp_note_add_update', 'button button-secondary', ['support_wp_note_suppress' => $suppress]);
	}

	private function is_pressable(): bool
	{
		return SUPPORT_WP_HELPER::get_hosting_provider() === 'pressable';
	}

	private function is_wpcom(): bool
	{
		return SUPPORT_WP_HELPER::get_hosting_provider() === 'wpcom';
	}

	private function is_wpcom_or_pressable(): bool
	{
		return $this->is_wpcom() || $this->is_pressable();
	}

	// Display name for texts: 'Pressable', 'WordPress.com' or null when the site runs elsewhere.
	private function get_wpcom_pressable_hoster()
	{
		$names = ['pressable' => 'Pressable', 'wpcom' => 'WordPress.com'];

		return $names[SUPPORT_WP_HELPER::get_hosting_provider()] ?? null;
	}

	// Plugins that are replaced on WordPress.com / Pressable, where other standards apply:
	// Jetpack instead of UpdraftPlus, Jetpack Boost instead of WP Rocket (Pressable only), no Smush.
	private function wpcom_pressable_replaced_plugin_findings(array $slugs, string $name, string $replacement): array
	{
		$installed = array_filter($slugs, [$this, 'plugin_installed']);
		if(count($installed) === 0)
		{
			return [];
		}

		$hoster = $this->get_wpcom_pressable_hoster();

		if($replacement === '')
		{
			$description = sprintf(esc_html__('The plugin %1$s is not used on %2$s and should be deactivated and deleted.', 'support-wp'), $name, $hoster);
		}
		else
		{
			$description = sprintf(esc_html__('On %1$s, %2$s is used instead, which is why the plugin %3$s is not needed and should be deactivated and deleted.', 'support-wp'), $hoster, $replacement, $name);
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is installed.', 'support-wp'), $name),
				$description,
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	// Detects whether the site runs on WordPress.com or Pressable hosting.
	function hint_hosting_wpcom_pressable()
	{
		if(!$this->is_wpcom_or_pressable())
		{
			return null;
		}

		$hoster = $this->get_wpcom_pressable_hoster();

		$procedures = $this->is_pressable()
			? esc_html__('Backups are made with Jetpack instead of UpdraftPlus, Jetpack Boost is used instead of WP Rocket and Smush Pro is not used.', 'support-wp')
			: esc_html__('Backups are made with Jetpack instead of UpdraftPlus, WP Rocket and Smush Pro are not used.', 'support-wp');

		return [
			$this->finding('info',
				sprintf(esc_html__('This website appears to be hosted on %s.', 'support-wp'), $hoster),
				sprintf(esc_html__('Please note that websites hosted on %s have some different maintenance procedures.', 'support-wp'), $hoster).' '.$procedures
			),
		];
	}

	// Raw options instead of home_url() / site_url(): SSL plugins filter them to https while the
	// stored addresses still start with http://
	function hint_home_url_not_https()
	{
		$items = [];
		foreach(['siteurl' => __('WordPress Address (URL)'), 'home' => __('Site Address (URL)')] as $option => $label)
		{
			$url = (string) get_option($option);
			if(str_starts_with($url, 'http://'))
			{
				$items[] = ['text' => $label.': '.$url];
			}
		}

		if(empty($items))
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('The address of this website is stored without https.', 'support-wp'),
				esc_html__('Please change the addresses to https under Settings > General. Matomo, Pulsetic and the WP Supra panel compare against these addresses.', 'support-wp'),
				['items' => $items, 'resolve_url' => admin_url('options-general.php')]
			),
		];
	}

	function hint_admin_email_pr24()
	{
		$admin_email = (string) get_option('admin_email');
		if(strpos($admin_email, '@pr24.ch') === false)
		{
			return [];
		}

		return [
			$this->finding('error',
				sprintf(esc_html__('The administrator email address should not end with @pr24.ch. Currently entered: %s', 'support-wp'), esc_html($admin_email)),
				esc_html__('Our email address is currently registered. We recommend selecting specific emails instead by using the "Maintenance & Support Utilities" plugin.', 'support-wp'),
				['resolve_url' => $this->tools_url.'#support-wp-tab-mail']
			),
		];
	}

	function hint_admin_email_berginformatik()
	{
		$admin_email = (string) get_option('admin_email');
		if(strpos($admin_email, '@berginformatik.ch') === false)
		{
			return [];
		}

		return [
			$this->finding('error',
				sprintf(esc_html__('The administrator email address should not end with @berginformatik.ch. Currently entered: %s', 'support-wp'), esc_html($admin_email)),
				esc_html__('Our email address is currently registered. We recommend selecting specific emails instead by using the "Maintenance & Support Utilities" plugin.', 'support-wp'),
				['resolve_url' => $this->tools_url.'#support-wp-tab-mail']
			),
		];
	}

	function hint_admin_email_address_missing()
	{
		$support_wp_admin_email_address = get_site_option('support_wp_admin_email_address');
		if(trim((string) $support_wp_admin_email_address) !== '')
		{
			return [];
		}

		return [
			$this->finding('error',
				esc_html__('No email recipient is set in the "Maintenance & Support Utilities" plugin.', 'support-wp'),
				esc_html__('Without an email recipient, none of the email forwards below can work, which means relevant notifications (e.g. recovery mode, automatic updates, deactivated plugins) can no longer be selectively "cherry-picked" and forwarded to a specific address.', 'support-wp'),
				['resolve_url' => $this->tools_url.'#support-wp-tab-mail']
			),
		];
	}

	function hint_fluent_smtp_encrypt()
	{
		if(!$this->plugin_active('fluent-smtp'))
		{
			return null;
		}

		$description = sprintf(esc_html__('To avoid conflicts with WP Defender "Update old security keys" recommendation, the constants %1$s and %2$s must be defined.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_SALT</code>', '<code>FLUENTMAIL_ENCRYPT_KEY</code>');
		$args = ['resolve_url' => $this->tools_url.'#support-wp-tab-tweaks'];

		if(!defined('FLUENTMAIL_ENCRYPT_KEY') && !defined('FLUENTMAIL_ENCRYPT_SALT'))
		{
			return [$this->finding('error', sprintf(esc_html__('The constants %1$s and %2$s are not defined.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_SALT</code>', '<code>FLUENTMAIL_ENCRYPT_KEY</code>'), $description, $args)];
		}

		if(!defined('FLUENTMAIL_ENCRYPT_KEY'))
		{
			return [$this->finding('error', sprintf(esc_html__('The constant %s is not defined.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_KEY</code>'), $description, $args)];
		}

		if(!defined('FLUENTMAIL_ENCRYPT_SALT'))
		{
			return [$this->finding('error', sprintf(esc_html__('The constant %s is not defined.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_SALT</code>'), $description, $args)];
		}

		return [];
	}

	// Without a fallback connection, every email is lost as soon as the default connection fails
	// (e.g. expired token, rotated encryption keys, provider outage). A fallback with a sender of the
	// website takes over its emails for good (see fluent_smtp_fallback_sender_findings()).
	function hint_fluent_smtp_fallback_connection()
	{
		// only shops depend on emails getting through (orders, invoices)
		if(!$this->plugin_active('fluent-smtp') || !$this->plugin_active('woocommerce'))
		{
			return null;
		}

		$settings = get_option('fluentmail-settings');
		$connections = (is_array($settings) && isset($settings['connections']) && is_array($settings['connections'])) ? $settings['connections'] : [];

		// no connection configured at all is a different problem, FluentSMTP itself points it out
		if(count($connections) === 0)
		{
			return null;
		}

		$fallback_connection = $settings['misc']['fallback_connection'] ?? '';
		$default_connection = $settings['misc']['default_connection'] ?? '';

		// a fallback is only valid if it still exists and differs from the default connection
		if($fallback_connection !== '' && isset($connections[$fallback_connection]) && $fallback_connection !== $default_connection)
		{
			return $this->fluent_smtp_fallback_sender_findings($settings, $fallback_connection);
		}

		if(count($connections) === 1)
		{
			$description = esc_html__('If the only connection fails (e.g. expired token, changed encryption keys, provider outage), no emails can be sent. Add a second connection and select it as the fallback connection.', 'support-wp');
		}
		else
		{
			$description = esc_html__('If the default connection fails (e.g. expired token, changed encryption keys, provider outage), no emails can be sent. Select another connection as the fallback connection.', 'support-wp');
		}

		return [
			$this->finding('warning',
				esc_html__('FluentSMTP has no fallback connection.', 'support-wp'),
				$description,
				['resolve_url' => $this->options_general_url.'?page=fluent-mail#/connections']
			),
		];
	}

	/**
	 * FluentSMTP sends an email through the connection whose sender is its
	 * From address, only all other emails go through the default connection.
	 * A fallback connection with the sender of the shop (or of WordPress)
	 * therefore sends all those emails itself, the default one is never used.
	 */
	private function fluent_smtp_fallback_sender_findings(array $settings, string $fallback_connection): array
	{
		$mappings = array_change_key_case(is_array($settings['mappings'] ?? null) ? $settings['mappings'] : [], CASE_LOWER);
		$fallback_sender = strtolower((string) ($settings['connections'][$fallback_connection]['provider_settings']['sender_email'] ?? ''));

		// the From address WordPress uses when a plugin sets none (see wp_mail())
		$host = (string) wp_parse_url(network_home_url(), PHP_URL_HOST);
		$senders = [
			'WooCommerce' => (string) get_option('woocommerce_email_from_address'),
			__('WordPress admin email', 'support-wp') => (string) get_option('admin_email'),
			__('WordPress default sender', 'support-wp') => 'wordpress@'.(str_starts_with($host, 'www.') ? substr($host, 4) : $host),
		];
		if(is_multisite())
		{
			$senders[__('Network admin email', 'support-wp')] = (string) get_site_option('admin_email');
		}

		$items = [];
		foreach($senders as $source => $email)
		{
			$email = strtolower(trim($email));
			if($email !== '' && (($mappings[$email] ?? null) === $fallback_connection || $email === $fallback_sender))
			{
				$items[$email] = ['text' => $email.' ('.$source.')', 'url' => ''];
			}
		}

		if(count($items) === 0)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('The FluentSMTP fallback connection sends emails of the website itself.', 'support-wp'),
				esc_html__('FluentSMTP sends an email through the connection whose sender is its From address. These addresses belong to the fallback connection, so their emails always go through it and never through the default connection. Give the fallback connection a sender address the website does not send from.', 'support-wp'),
				['items' => array_values($items), 'resolve_url' => $this->options_general_url.'?page=fluent-mail#/connections']
			),
		];
	}

	function hint_smush_pro()
	{
		if($this->is_wpcom_or_pressable())
		{
			return $this->wpcom_pressable_replaced_plugin_findings(['wp-smush-pro', 'wp-smushit'], 'Smush Pro', '');
		}

		$smartimageresize_active = $this->plugin_active('wp-smart-image-resize-pro');
		$smush_active = $this->plugin_active('wp-smush-pro');

		if($smartimageresize_active)
		{
			if(!$smush_active)
			{
				return [];
			}

			return [
				$this->finding('error',
					sprintf(esc_html__('Smush Pro conflict.', 'support-wp'), 'Smush Pro'),
					esc_html__('Smush Pro cannot be used in combination with Smart Image Resize Pro. Smush Pro must be uninstalled.', 'support-wp'),
					['resolve_url' => $this->plugins_url]
				),
			];
		}

		if($smush_active)
		{
			return [];
		}

		// another image plugin is active, its hint recommends Smush Pro
		if($this->group_alternative_active('images'))
		{
			return null;
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'Smush Pro'),
				esc_html__('Thanks to Smush Pro, images are automatically compressed and optimized, which improves website loading times and increases SEO rankings.', 'support-wp'),
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	// Media folder plugins other than HappyFiles
	function hint_happyfiles()
	{
		// slugs marked premium are not on wordpress.org
		$slugs = [
			'filebird', // FileBird Lite
			'filebird-pro', // FileBird Pro (premium)
			'folders', // Folders (Premio)
			'real-media-library-lite', // Real Media Library Lite
			'real-media-library', // Real Media Library Pro (premium)
			'wp-media-folder', // WP Media Folder (premium)
			'media-library-plus', // Media Library Folders
			'enhanced-media-library', // Enhanced Media Library
			'catfolders', // CatFolders
		];

		$plugins = $this->find_installed_plugins($slugs);
		if(count($plugins) === 0)
		{
			return null;
		}

		$findings = [];
		foreach($plugins as $name)
		{
			$findings[] = $this->finding('warning',
				sprintf(esc_html__('The plugin %s is installed.', 'support-wp'), esc_html($name)),
				sprintf(esc_html__('HappyFiles is recommended for organising the media library in folders. We recommend replacing %s with HappyFiles (the folders can be imported in HappyFiles).', 'support-wp'), esc_html($name)),
				['resolve_url' => $this->plugins_url]
			);
		}

		return $findings;
	}

	function hint_matomo_url()
	{
		$matomo = untrailingslashit((string) get_option('support_wp_matomo_url', ''));
		if(empty($matomo))
		{
			return null;
		}

		// Raw option instead of home_url(): WPML & co. filter home_url() with the language directory (e.g. /de)
		if($matomo === untrailingslashit((string) get_option('home')))
		{
			return [];
		}

		return [
			$this->monitoring_url_mismatch_finding(sprintf(esc_html__('The stored Matomo URL (%s) differs from the URL of this website.', 'support-wp'), esc_url($matomo)), $matomo),
		];
	}

	function hint_pulsetic_url()
	{
		$pulsetic = untrailingslashit((string) get_option('support_wp_pulsetic_url', ''));
		if(empty($pulsetic))
		{
			return null;
		}

		// Raw option instead of home_url(): WPML & co. filter home_url() with the language directory (e.g. /de)
		if($pulsetic === untrailingslashit((string) get_option('home')))
		{
			return [];
		}

		return [
			$this->monitoring_url_mismatch_finding(sprintf(esc_html__('The saved Pulsetic URL (%s) differs from the URL of this website.', 'support-wp'), esc_url($pulsetic)), $pulsetic),
		];
	}

	// Only http vs. https differs: the monitoring URL is right, the WordPress address is not
	private function monitoring_url_mismatch_finding(string $title, string $url): array
	{
		$home = untrailingslashit((string) get_option('home'));
		if(str_starts_with($home, 'http://') && $url === 'https://'.substr($home, 7))
		{
			return $this->finding('warning', $title,
				sprintf(esc_html__('The address of this website (%s) is stored without https. Please change it to https under Settings > General.', 'support-wp'), esc_html($home)),
				['resolve_url' => admin_url('options-general.php')]
			);
		}

		return $this->finding('warning', $title,
			esc_html__('Please enter the homepage URL of the website as the URL, for example: https://example.com', 'support-wp'),
			['resolve_url' => admin_url('index.php?page=support_wp_dashboard')]
		);
	}

	// The WP Supra panel switches DISABLE_WP_CRON in wp-config.php along with its cron
	// (SUPPORT_WP_CRONJOB::set_wpsupra_cron()); shown when that write failed. Not on multisite,
	// where the constant is not set.
	function hint_wpsupra_cron_wp_config()
	{
		if(is_multisite())
		{
			return null;
		}

		$state = SUPPORT_WP_CRONJOB::get_wpsupra_cron();
		$constant_set = SUPPORT_WP_CRONJOB::is_disable_wp_cron_set();

		if($state['enabled'])
		{
			if($constant_set)
			{
				return [];
			}

			return [
				$this->finding('warning',
					sprintf(esc_html__('WP Supra runs the cron job, but %s is not set.', 'support-wp'), '<code>DISABLE_WP_CRON</code>'),
					sprintf(esc_html__('The wp-config.php file could not be updated, so WordPress still triggers the cron job on page views as well. Add the following line to wp-config.php, or replace the existing definition of %s:', 'support-wp'), '<code>DISABLE_WP_CRON</code>').' ',
					['code' => SUPPORT_WP_CRONJOB::DISABLE_WP_CRON_LINE, 'resolve_url' => $this->tools_url.'#support-wp-tab-cronjob']
				),
			];
		}

		if($state['remove_failed'])
		{
			if(!$constant_set)
			{
				return [];
			}

			return [
				$this->finding('error',
					sprintf(esc_html__('%s is still set, although WP Supra no longer runs the cron job.', 'support-wp'), '<code>DISABLE_WP_CRON</code>'),
					sprintf(esc_html__('The wp-config.php file could not be updated, so scheduled tasks no longer run. Remove the definition of %s from wp-config.php:', 'support-wp'), '<code>DISABLE_WP_CRON</code>').' ',
					['code' => SUPPORT_WP_CRONJOB::DISABLE_WP_CRON_LINE, 'resolve_url' => $this->tools_url.'#support-wp-tab-cronjob']
				),
			];
		}

		return null;
	}

	function hint_woocommerce_tracking()
	{
		if(!$this->plugin_active('woocommerce'))
		{
			return null;
		}

		if(get_option('woocommerce_allow_tracking') !== 'yes')
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WooCommerce tracking is enabled.', 'support-wp'),
				sprintf(esc_html__('Tracking for the plugin %s should be disabled to protect user privacy and ensure that no personal data is collected without consent.', 'support-wp'), 'WooCommerce'),
				['resolve_url' => $this->admin_url.'?page=wc-settings&tab=advanced&section=woocommerce_com']
			),
		];
	}

	// High-Performance Order Storage: orders in their own tables instead of wp_posts / wp_postmeta,
	// which keeps wp_postmeta small and makes order queries much faster
	function hint_woocommerce_hpos()
	{
		if(!$this->plugin_active('woocommerce'))
		{
			return null;
		}

		if(get_option('woocommerce_custom_orders_table_enabled') === 'yes')
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WooCommerce High-Performance Order Storage (HPOS) is not enabled.', 'support-wp'),
				esc_html__('With HPOS, WooCommerce stores orders in their own tables instead of the posts and postmeta tables. This makes orders and the admin faster and keeps the postmeta table small. It is enabled under WooCommerce > Settings > Advanced > Features; WooCommerce first migrates the existing orders and lists the active plugins that are not compatible with it.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wc-settings&tab=advanced&section=features']
			),
		];
	}

	function hint_wp_memory_limit()
	{
		// the hoster manages the memory limits, wp-config.php cannot change them
		if($this->is_wpcom_or_pressable() || !defined('WP_MEMORY_LIMIT'))
		{
			return null;
		}

		$current_memory_limit = wp_convert_hr_to_bytes(WP_MEMORY_LIMIT) / 1024 / 1024;
		$required_memory_limit = $this->plugin_active('woocommerce') ? 1024 : 512;

		if($current_memory_limit >= $required_memory_limit)
		{
			return [];
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The WP_MEMORY_LIMIT should be at least %1$dM. Currently entered: %2$s', 'support-wp'), $required_memory_limit, esc_html(WP_MEMORY_LIMIT)),
				esc_html__('Please increase the memory limit by adding the following line to wp-config.php:', 'support-wp'),
				[
					'code' => "define('WP_MEMORY_LIMIT', '".$required_memory_limit."M'); // Added by PR24",
					'resolve_url' => $this->tools_url.'#support-wp-tab-system_info',
				]
			),
		];
	}

	// A live website hidden from search engines: the classic go-live mistake
	function hint_search_engines_blocked_live()
	{
		if(SUPPORT_WP_SITE_MODE::is_quiet())
		{
			return null;
		}

		if((string) get_option('blog_public') !== '0')
		{
			return [];
		}

		return [
			$this->finding('error',
				esc_html__('Search engines are discouraged from indexing this production website.', 'support-wp'),
				esc_html__('The option "Discourage search engines from indexing this site" is active although the website is in the mode "Production". Search engines will not list the website.', 'support-wp'),
				['resolve_url' => admin_url('options-reading.php')]
			),
		];
	}

	function hint_search_engines_visible_quiet()
	{
		if(!SUPPORT_WP_SITE_MODE::is_quiet())
		{
			return null;
		}

		if((string) get_option('blog_public') === '0')
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('Search engines may index this development or staging website.', 'support-wp'),
				esc_html__('The website is not in the mode "Production", but search engines are not discouraged from indexing it. Its pages could show up in search results next to the production website.', 'support-wp'),
				['resolve_url' => admin_url('options-reading.php')]
			),
		];
	}

	function hint_environment_type_live()
	{
		if(SUPPORT_WP_SITE_MODE::is_quiet() || !function_exists('wp_get_environment_type'))
		{
			return null;
		}

		$environment = wp_get_environment_type();
		if($environment === 'production')
		{
			return [];
		}

		return [
			$this->finding('error',
				sprintf(esc_html__('The production website reports the environment "%s".', 'support-wp'), esc_html($environment)),
				sprintf(esc_html__('WP_ENVIRONMENT_TYPE should be "production" on a production website: some plugins (e.g. Jetpack) behave differently on %s websites.', 'support-wp'), esc_html($environment)),
				['code' => "define( 'WP_ENVIRONMENT_TYPE', 'production' );"]
			),
		];
	}

	function hint_wp_debug()
	{
		$wp_config_path = rtrim(ABSPATH, '/').'/wp-config.php';
		$debug_log_path = SUPPORT_WP_LOG::debug_log_path();

		// same conditions as the notice on the log tab (see SUPPORT_WP_LOG::support_wp_settings_tab_log())
		if(SUPPORT_WP_LOG::is_debug_display_enabled())
		{
			return [
				$this->finding('error',
					esc_html__('Debug mode is enabled and error messages are displayed to visitors.', 'support-wp'),
					sprintf(esc_html__('Debug mode is enabled. Any error messages will be displayed to visitors on the website. Debug mode can be disabled in the configuration file under %s.', 'support-wp'),
						'<code>'.esc_html($wp_config_path).'</code>'
					),
					['resolve_url' => $this->tools_url.'#support-wp-tab-log']
				),
			];
		}

		if(SUPPORT_WP_LOG::is_debug_log_enabled())
		{
			return [
				$this->finding('warning',
					esc_html__('Debug mode is enabled and error messages are logged.', 'support-wp'),
					sprintf(esc_html__('Debug mode is partially activated. All error messages are logged in the log file at %1$s. Debug mode can be deactivated in the configuration file at %2$s.', 'support-wp'),
						'<code>'.esc_html($debug_log_path).'</code>',
						'<code>'.esc_html($wp_config_path).'</code>'
					),
					['resolve_url' => $this->tools_url.'#support-wp-tab-log']
				),
			];
		}

		return [];
	}

	function hint_wp_max_memory_limit()
	{
		// the hoster manages the memory limits, wp-config.php cannot change them
		if($this->is_wpcom_or_pressable() || !defined('WP_MAX_MEMORY_LIMIT'))
		{
			return null;
		}

		$current_max_memory_limit = wp_convert_hr_to_bytes(WP_MAX_MEMORY_LIMIT) / 1024 / 1024;
		$required_max_memory_limit = $this->plugin_active('woocommerce') ? 2048 : 1024;

		if($current_max_memory_limit >= $required_max_memory_limit)
		{
			return [];
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The WP_MAX_MEMORY_LIMIT should be at least %1$dM. Currently entered: %2$s', 'support-wp'), $required_max_memory_limit, esc_html(WP_MAX_MEMORY_LIMIT)),
				esc_html__('Please increase the max memory limit by adding the following line to wp-config.php:', 'support-wp'),
				[
					'code' => "define('WP_MAX_MEMORY_LIMIT', '".$required_max_memory_limit."M'); // Added by PR24",
					'resolve_url' => $this->tools_url.'#support-wp-tab-system_info',
				]
			),
		];
	}

	// Plugins that are only needed temporarily, e.g. during a migration or debugging
	private function temporary_plugin_findings(bool $installed, string $name): array
	{
		if(!$installed)
		{
			return [];
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is installed.', 'support-wp'), $name),
				sprintf(esc_html__('The plugin %s should be deactivated and deleted after completion of the work for performance and/or security reasons.', 'support-wp'), $name),
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	function hint_wp_adminer()
	{
		return $this->temporary_plugin_findings($this->plugin_installed('pexlechris-adminer'), 'WP Adminer');
	}

	function hint_go_live_update_urls()
	{
		return $this->temporary_plugin_findings($this->plugin_installed('go-live-update-urls'), 'Go Live Update Urls');
	}

	function hint_query_monitor()
	{
		return $this->temporary_plugin_findings($this->plugin_installed('query-monitor'), 'Query Monitor');
	}

	function hint_wp_crontrol()
	{
		return $this->temporary_plugin_findings($this->plugin_installed('wp-crontrol'), 'WP Crontrol');
	}

	function hint_php_version()
	{
		return $this->temporary_plugin_findings($this->plugin_installed('php-version'), 'PHP Version');
	}

	// Plugins that are not wanted on our websites, one finding per installed plugin
	private function unwanted_plugin_findings(array $plugins, string $reason, string $severity = 'warning'): array
	{
		$findings = [];
		foreach($plugins as $file => $name)
		{
			$findings[] = $this->finding($severity,
				sprintf(esc_html__('The plugin %s is installed.', 'support-wp'), esc_html($name)),
				$reason.' '.sprintf(esc_html__('The plugin %s is not wanted and should be deactivated and deleted.', 'support-wp'), esc_html($name)),
				['resolve_url' => $this->plugins_url]
			);
		}

		return $findings;
	}

	function hint_wp_phpmyadmin()
	{
		return $this->unwanted_plugin_findings(
			$this->find_installed_plugins(['wp-phpmyadmin-extension']),
			esc_html__('It gives direct access to the database through the browser and is a popular target for attacks.', 'support-wp'),
			'error'
		);
	}

	// A plugin of UNWANTED_PLUGINS; remote management tools and file managers are errors: whoever
	// controls them can change the website (or its files) without us noticing
	function hint_unwanted_plugin(string $id)
	{
		$plugin = self::UNWANTED_PLUGINS[$id];

		// on FlyWP hosting its plugin belongs to the hosting
		if($id === 'remote_flywp' && SUPPORT_WP_HELPER::is_flywp())
		{
			return null;
		}

		$installed = $this->find_installed_plugins($plugin['slugs']) + $this->find_installed_plugins_by_prefix($plugin['prefixes'] ?? []);

		return $this->unwanted_group_findings(
			$installed,
			$plugin['group'],
			in_array($plugin['group'], ['remote', 'filemanager'], true) ? 'error' : 'warning'
		);
	}

	/**
	 * Unwanted plugins of a group that has a recommended plugin (see
	 * recommended_plugin()). As long as the recommended plugin is not
	 * active, an active plugin of the group stands in for it: its hint says
	 * so (and can be suppressed when it is used on purpose) and the
	 * recommendation hint stays quiet, so there is one finding instead of two.
	 */
	private function unwanted_group_findings(array $plugins, string $group, string $severity = 'warning'): array
	{
		$recommended = $this->recommended_plugin($group);
		$stands_in = $recommended !== null && !$this->any_plugin_active($recommended['slugs']);

		$findings = [];
		foreach($plugins as $file => $name)
		{
			if($stands_in && $this->plugin_active(self::plugin_slug((string) $file)))
			{
				$findings[] = $this->finding('warning',
					sprintf(esc_html__('The plugin %1$s is active, %2$s would be recommended.', 'support-wp'), esc_html($name), esc_html($recommended['name'])),
					sprintf(esc_html__('%1$s is recommended instead of %2$s. If %2$s is used on this website on purpose, this hint can be suppressed.', 'support-wp'), esc_html($recommended['name']), esc_html($name)),
					['resolve_url' => $this->plugins_url]
				);
				continue;
			}

			$findings = array_merge($findings, $this->unwanted_plugin_findings([$file => $name], $this->unwanted_plugin_reason($group), $severity));
		}

		return $findings;
	}

	private function any_plugin_active(array $slugs): bool
	{
		foreach($slugs as $slug)
		{
			if($this->plugin_active($slug))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The plugin we use for a group ['name' => ..., 'slugs' => [...]], or
	 * null when nothing is recommended for it on this website (e.g. the
	 * hosting does it).
	 */
	private function recommended_plugin(string $group): ?array
	{
		switch($group)
		{
			case 'cache':
				if($this->is_wpcom())
				{
					return null;
				}
				if(is_multisite())
				{
					return ['name' => 'Hummingbird Pro', 'slugs' => ['wp-hummingbird']];
				}
				if($this->is_pressable())
				{
					return ['name' => 'Jetpack Boost', 'slugs' => ['jetpack-boost']];
				}
				return ['name' => 'WP Rocket', 'slugs' => ['wp-rocket']];

			case 'images':
				// Smart Image Resize Pro replaces Smush Pro (see hint_smush_pro())
				if($this->is_wpcom_or_pressable() || $this->plugin_active('wp-smart-image-resize-pro'))
				{
					return null;
				}
				return ['name' => 'Smush Pro', 'slugs' => ['wp-smush-pro']];

			case 'seo':
				return ['name' => 'SmartCrawl Pro', 'slugs' => ['wpmu-dev-seo']]; // premium

			case 'smtp':
				return ['name' => 'FluentSMTP', 'slugs' => ['fluent-smtp']];
		}

		return null;
	}

	/**
	 * Whether another plugin of the group is active, which then stands in for
	 * the recommended one (see unwanted_group_findings()). For caching, WP
	 * Rocket, Hummingbird and Jetpack Boost count as well where they are not
	 * the recommended plugin.
	 */
	private function group_alternative_active(string $group): bool
	{
		$recommended = $this->recommended_plugin($group);
		if($recommended === null)
		{
			return false;
		}

		$slugs = $group === 'cache' ? ['wp-rocket', 'wp-hummingbird', 'jetpack-boost'] : [];
		foreach(self::UNWANTED_PLUGINS as $plugin)
		{
			if($plugin['group'] === $group)
			{
				$slugs = array_merge($slugs, $plugin['slugs']);
			}
		}

		return $this->any_plugin_active(array_diff($slugs, $recommended['slugs']));
	}

	// Why a plugin of this group is not wanted: what we use instead
	private function unwanted_plugin_reason(string $group): string
	{
		switch($group)
		{
			case 'remote':
				return esc_html__('It allows the website to be managed remotely by a third-party service (log in, install plugins, change settings). The website is managed with the WPMU DEV Hub and WP Supra only.', 'support-wp');

			case 'cache':
				if($this->is_wpcom())
				{
					return esc_html__('On WordPress.com, caching is done by the hosting. A caching plugin can conflict with it.', 'support-wp');
				}
				$cache_plugin = $this->is_pressable() && !is_multisite() ? 'Jetpack Boost' : (is_multisite() ? 'Hummingbird Pro' : 'WP Rocket');
				return sprintf(esc_html__('%s is used for caching and speed optimization. A second plugin for it can conflict with it.', 'support-wp'), $cache_plugin);

			case 'images':
				if($this->is_wpcom_or_pressable())
				{
					return sprintf(esc_html__('On %s, images are optimized by the hosting.', 'support-wp'), $this->get_wpcom_pressable_hoster());
				}
				return esc_html__('Smush Pro is used for image optimization.', 'support-wp');

			case 'filemanager':
				return esc_html__('It gives direct access to the files of the website through the browser and is a popular target for attacks.', 'support-wp');

			case 'smtp':
				return sprintf(esc_html__('%s is used to send emails. A second plugin for it can conflict with it.', 'support-wp'), 'FluentSMTP');

			case 'seo':
				return esc_html__('SmartCrawl Pro is used for search engine optimization.', 'support-wp');

			case 'hostinger_preview':
				return esc_html__('It makes the website reachable under a temporary preview domain of Hostinger, which is only needed before the website goes live.', 'support-wp');

			case 'hostinger_updates':
				return esc_html__('It lets Hostinger update plugins, themes and WordPress automatically. Updates are done in a controlled way with WP Supra.', 'support-wp');

			default:
				return esc_html__('WP Defender Pro protects the website (firewall, malware scan, login protection). A second security plugin can conflict with it.', 'support-wp');
		}
	}

	function hint_simple_history()
	{
		return $this->unwanted_plugin_findings(
			$this->find_installed_plugins(['simple-history']),
			esc_html__('Changes on the website are recorded by the WP Defender Audit Log.', 'support-wp')
		);
	}

	function hint_pressable_automated_migration()
	{
		return $this->unwanted_plugin_findings(
			$this->find_installed_plugins(['pressable-automated-migration']),
			esc_html__('It is only needed during a migration to Pressable.', 'support-wp')
		);
	}

	function hint_better_search_replace()
	{
		return $this->unwanted_plugin_findings(
			// better-search-replace-pro: premium version, not on wordpress.org
			$this->find_installed_plugins(['better-search-replace', 'better-search-replace-pro']),
			esc_html__('It changes the database directly and is only needed temporarily.', 'support-wp')
		);
	}

	function hint_under_construction()
	{
		return $this->unwanted_plugin_findings(
			$this->find_installed_plugins(['under-construction-page', 'underconstruction']),
			esc_html__('It is only needed while the website is being built.', 'support-wp')
		);
	}

	// Plugins that are replaced by the recommended backup plugin (UpdraftPlus, Jetpack on WordPress.com / Pressable)
	private function updraft_replaced_plugin_findings(bool $installed, string $name): array
	{
		if(!$installed)
		{
			return [];
		}

		$backup_plugin = $this->is_wpcom_or_pressable() ? 'Jetpack' : 'UpdraftPlus';

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is installed.', 'support-wp'), $name),
				sprintf(esc_html__('%1$s is recommended, which is why the plugin %2$s is not needed and should be deactivated and deleted.', 'support-wp'), $backup_plugin, $name),
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	function hint_all_in_one_wp_migration()
	{
		return $this->updraft_replaced_plugin_findings($this->plugin_installed('all-in-one-wp-migration'), 'All in One WP Migration');
	}

	function hint_duplicator()
	{
		return $this->updraft_replaced_plugin_findings($this->plugin_installed('duplicator') || $this->plugin_installed('duplicator-pro'), 'Duplicator Pro');
	}

	// Multisite (UpdraftPlus Premium): all settings are stored network-wide in the site option "updraftplus_options"
	private function updraft_option(string $name)
	{
		if(!is_multisite())
		{
			return get_option($name);
		}

		$options = get_site_option('updraftplus_options');

		return is_array($options) && isset($options[$name]) ? $options[$name] : false;
	}

	function hint_updraft_plus()
	{
		// replaced by Jetpack, see hint_jetpack()
		if($this->is_wpcom_or_pressable())
		{
			return null;
		}

		$updraftplus_active = $this->plugin_active('updraftplus');
		$plugins_args = ['resolve_url' => $this->plugins_url];
		$settings_args = ['resolve_url' => $this->options_general_url.'?page=updraftplus&tab=settings'];

		if(!$updraftplus_active)
		{
			return [
				$this->finding('warning',
					sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'UpdraftPlus'),
					esc_html__('UpdraftPlus is indispensable because it enables complete website backups and creates these backups automatically. In addition to the local copy, the data is transferred to external data storage via FTP or SFTP. This protects the website from data loss due to server failures, malware attacks, or accidental deletions.', 'support-wp'),
					$plugins_args
				),
			];
		}

		$findings = [];

		$updraft_services = $this->updraft_option('updraft_service');
		if(isset($updraft_services) && is_array($updraft_services) && count($updraft_services) > 0)
		{
			foreach($updraft_services as $updraft_service)
			{
				if(!in_array($updraft_service, ['ftp', 'sftp']))
				{
					continue;
				}

				$updraft_service_options = $this->updraft_option('updraft_'.$updraft_service);
				if(!isset($updraft_service_options['settings']) || !is_array($updraft_service_options['settings']))
				{
					continue;
				}

				foreach($updraft_service_options['settings'] as $setting)
				{
					if(isset($setting['instance_enabled']) && $setting['instance_enabled'] == 1)
					{
						$domain = parse_url(get_site_url(), PHP_URL_HOST);
						if(isset($setting['path']) && strpos(str_replace('www.', '', $setting['path']), str_replace('www.', '', $domain)) === false)
						{
							$findings[] = $this->finding('error',
								sprintf(esc_html__('Please check the directory path in remote storage of type %1$s. Currently entered: %2$s', 'support-wp'), strtoupper($updraft_service), esc_html($setting['path'])),
								esc_html__('It is important that a correct directory path is entered to ensure order on the server.', 'support-wp'),
								$settings_args
							);
						}
					}
				}
			}
		}
		else
		{
			$findings[] = $this->finding('warning',
				esc_html__('UpdraftPlus does not have external storage enabled.', 'support-wp'),
				esc_html__('It is important to write UpdraftPlus backups to external storage to prevent data loss in the event of server failure or corruption.', 'support-wp'),
				$settings_args
			);
		}

		$ftp_supported = extension_loaded('ftp');
		$sftp_supported = extension_loaded('openssl') && extension_loaded('mbstring');

		if(!$ftp_supported && !$sftp_supported)
		{
			$findings[] = $this->finding('error',
				esc_html__('The server does not meet the requirements for UpdraftPlus remote storage.', 'support-wp'),
				esc_html__('Neither FTP (requires the PHP "ftp" extension) nor SFTP (requires the PHP "openssl" and "mbstring" extensions) can be used to transfer backups to external storage. Please contact the hosting provider and ask for these PHP extensions to be enabled.', 'support-wp')
			);
		}

		return $findings;
	}

	// WordPress.com / Pressable only: backups are made with Jetpack (VaultPress Backup is part of it) instead of UpdraftPlus
	function hint_jetpack()
	{
		if(!$this->is_wpcom_or_pressable())
		{
			return null;
		}

		$findings = [];

		if(!$this->plugin_active('jetpack'))
		{
			$findings[] = $this->finding('warning',
				sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'Jetpack'),
				esc_html__('Jetpack includes VaultPress Backup, which creates automatic real-time backups of the whole website and stores them outside the server. This protects the website from data loss due to server failures, malware attacks, or accidental deletions.', 'support-wp'),
				['resolve_url' => $this->plugins_url]
			);
		}

		// standalone backup plugins, VaultPress Backup is already part of Jetpack
		foreach(['jetpack-backup' => 'Jetpack VaultPress Backup', 'vaultpress' => 'VaultPress'] as $slug => $name)
		{
			if($this->plugin_active($slug))
			{
				$findings[] = $this->finding('warning',
					sprintf(esc_html__('The plugin %s is enabled.', 'support-wp'), $name),
					sprintf(esc_html__('VaultPress Backup is already part of Jetpack, which is why the plugin %s is not needed and should be deactivated and deleted.', 'support-wp'), $name),
					['resolve_url' => $this->plugins_url]
				);
			}
		}

		return array_merge($findings, $this->wpcom_pressable_replaced_plugin_findings(['updraftplus'], 'UpdraftPlus', 'Jetpack'));
	}

	private function defender_active(): bool
	{
		return $this->plugin_active('wp-defender');
	}

	// WP Defender stores its settings as JSON string (or array in older versions)
	private function defender_settings(string $option): array
	{
		$raw = get_site_option($option);
		$settings = is_string($raw) ? json_decode($raw, true) : (array) $raw;

		return is_array($settings) ? $settings : [];
	}

	function hint_wp_defender()
	{
		if(!$this->defender_active())
		{
			return [
				$this->finding('warning',
					sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'WP Defender'),
					esc_html__('Defender Pro keeps WordPress safe with malware scans, firewall, and vulnerability fixes. Essential protection against hacks and downtime.', 'support-wp'),
					['resolve_url' => $this->plugins_url]
				),
			];
		}

		$findings = [];

		$wd_scan_settings = $this->defender_settings('wd_scan_settings');
		if(count(array_filter(['integrity_check', 'check_core', 'check_plugins', 'check_abandoned_plugin', 'check_known_vuln', 'scan_malware'], function($key) use ($wd_scan_settings) { return isset($wd_scan_settings[$key]) && $wd_scan_settings[$key] !== TRUE; })) > 0)
		{
			$findings[] = $this->finding('warning',
				esc_html__('WP Defender scan types are not fully enabled.', 'support-wp'),
				esc_html__('All scan types (File change detection, Outdated & removed plugins, Known vulnerabilities and Suspicious code) should be enabled in the WP Defender malware scan settings.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-setting']
			);
		}

		if(isset($wd_scan_settings['scheduled_scanning']) && $wd_scan_settings['scheduled_scanning'] !== TRUE)
		{
			$findings[] = $this->finding('warning',
				esc_html__('WP Defender Malware notifications are disabled.', 'support-wp'),
				esc_html__('WP Defender offers a useful feature by regularly checking the website for malware. In addition, automatic emails are sent if problems are detected. This feature is currently not enabled, but is recommended.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-setting&view=tools']
			);

			return $findings;
		}

		$report_disabled = $this->finding('warning',
			esc_html__('WP Defender malware notifications are disabled.', 'support-wp'),
			esc_html__('The recipients of malware reports must be carefully checked for validity.', 'support-wp'),
			['resolve_url' => $this->admin_url.'?page=wdf-setting&view=alerts-and-reports']
		);

		$wd_malware_scanning_report = $this->defender_settings('wd_malware_scanning_report');
		if(!isset($wd_malware_scanning_report['status']) || $wd_malware_scanning_report['status'] === 'disabled')
		{
			$findings[] = $report_disabled;
			return $findings;
		}

		$subscribed_emails = [];
		foreach(['in_house_recipients', 'out_house_recipients'] as $recipients_key)
		{
			if(isset($wd_malware_scanning_report[$recipients_key]) && is_array($wd_malware_scanning_report[$recipients_key]))
			{
				foreach($wd_malware_scanning_report[$recipients_key] as $recipient)
				{
					if(($recipient['status'] ?? '') === 'subscribed')
					{
						$subscribed_emails[] = $recipient['email'];
					}
				}
			}
		}

		if(count($subscribed_emails) === 0)
		{
			$findings[] = $report_disabled;
		}

		return $findings;
	}

	function hint_wp_defender_antibot_global_firewall()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$antibot_settings = $this->defender_settings('wd_antibot_global_firewall_settings');
		if(isset($antibot_settings['enabled']) && $antibot_settings['enabled'] === true)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Global AntiBot module is disabled.', 'support-wp'),
				esc_html__('The Global AntiBot module is part of Defender Pro and is recommended to be enabled.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-ip-lockout&view=global-firewall']
			),
		];
	}

	function hint_wp_defender_audit_log()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$audit_log_settings = $this->defender_settings('wd_audit_settings');
		if(isset($audit_log_settings['enabled']) && $audit_log_settings['enabled'] === true)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Audit Log is disabled.', 'support-wp'),
				esc_html__('The Audit Log module is part of Defender Pro and is recommended to be enabled.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-logging']
			),
		];
	}

	function hint_wp_defender_strong_passwords()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$settings = $this->defender_settings('wd_strong_password_settings');
		if(isset($settings['enabled']) && $settings['enabled'] === true)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Strong Passwords is disabled.', 'support-wp'),
				esc_html__('"Strong Passwords" should be enabled in Defender Pro. "Strong Passwords" requires users to set a strong password when registering or changing their password.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-advanced-tools&view=password-rules']
			),
		];
	}

	function hint_wp_defender_login_lockout_settings()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$settings = $this->defender_settings('wd_login_lockout_settings');
		if(isset($settings['enabled']) && $settings['enabled'] === true)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Login Lockout Settings is disabled.', 'support-wp'),
				esc_html__('"Login Lockout" should be enabled in Defender Pro. "Login Lockout" helps protect your site from brute force attacks.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-ip-lockout&view=local-firewall']
			),
		];
	}

	function hint_wp_defender_notfound_lockout_settings()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$settings = $this->defender_settings('wd_notfound_lockout_settings');
		if(isset($settings['enabled']) && $settings['enabled'] === true)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Not Found Lockout Settings is disabled.', 'support-wp'),
				esc_html__('"Not Found Lockout" should be enabled in Defender Pro. "Not Found Lockout" helps protect your site from brute force attacks.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-ip-lockout&view=local-firewall']
			),
		];
	}

	function hint_wp_defender_lockout_report()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$lockout_report = $this->defender_settings('wd_lockout_report');
		if(!isset($lockout_report['status']) || $lockout_report['status'] === 'disabled')
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Firewall report is enabled.', 'support-wp'),
				esc_html__('The "Firewall report" in Defender Pro should be disabled. It regularly sends lockout reports by email that are not needed.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-setting&view=alerts-and-reports']
			),
		];
	}

	function hint_wp_defender_lockout_notification()
	{
		if(!$this->defender_active())
		{
			return null;
		}

		$lockout_notification = $this->defender_settings('wd_lockout_notification');
		if(!isset($lockout_notification['status']) || $lockout_notification['status'] === 'disabled')
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('WP Defender Firewall alert is enabled.', 'support-wp'),
				esc_html__('The "Firewall" alert in Defender Pro should be disabled. It sends an email for every lockout, which is not needed.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-setting&view=alerts-and-reports']
			),
		];
	}

	// Jetpack, Automattic for Agencies, WooPayments etc. share the Jetpack connection, which needs XML-RPC
	function hint_wp_defender_xmlrpc()
	{
		if(!$this->defender_active() || !class_exists('Automattic\Jetpack\Connection\Manager'))
		{
			return null;
		}

		// Defender's "Disable XML-RPC" tweak blocks XML-RPC as long as this option is ON
		if(get_site_option('disable-xml-rpc') !== 'ON')
		{
			return [];
		}

		return [
			$this->finding('error',
				esc_html__('WP Defender has disabled XML-RPC.', 'support-wp'),
				esc_html__('An active plugin uses the Jetpack connection to WordPress.com (e.g. Jetpack, Automattic for Agencies or WooPayments). This connection requires XML-RPC. The recommendation "Disable XML-RPC" should be reverted in WP Defender under Recommendations.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wdf-hardener']
			),
		];
	}

	function hint_wp_hummingbird()
	{
		// recommended for multisites only, single sites use WP Rocket (Jetpack Boost, the hosting)
		if(!is_multisite())
		{
			return $this->unwanted_group_findings($this->find_installed_plugins(['wp-hummingbird']), 'cache');
		}

		if($this->plugin_active('wp-hummingbird'))
		{
			return [];
		}

		// another cache plugin is active, its hint recommends Hummingbird Pro
		if($this->group_alternative_active('cache'))
		{
			return null;
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'Hummingbird Pro'),
				esc_html__('Hummingbird Pro is indispensable because it optimizes loading times and improves performance. It is the preferred choice for multisites in particular, as it enables centralized management of performance settings.', 'support-wp'),
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	function hint_wp_rocket()
	{
		// recommended for single sites only, multisites use Hummingbird
		if(is_multisite())
		{
			return $this->unwanted_group_findings($this->find_installed_plugins(['wp-rocket']), 'cache');
		}

		// not used on WordPress.com (the hosting does the caching)
		if($this->is_wpcom())
		{
			return $this->wpcom_pressable_replaced_plugin_findings(['wp-rocket'], 'WP Rocket', '');
		}

		// replaced by Jetpack Boost, see hint_jetpack_boost()
		if($this->is_pressable())
		{
			return null;
		}

		if($this->plugin_active('wp-rocket'))
		{
			return [];
		}

		// another cache plugin is active, its hint recommends WP Rocket
		if($this->group_alternative_active('cache'))
		{
			return null;
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'WP Rocket'),
				esc_html__('WP Rocket significantly improves website loading times through caching and file optimization. The plugin creates static HTML versions of pages and stores frequently used files in the browser cache. This reduces server load and speeds up loading times, resulting in a better user experience and higher SEO rankings.', 'support-wp'),
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	// Pressable only: Jetpack Boost instead of WP Rocket (single sites, like WP Rocket). Elsewhere
	// WP Rocket or Hummingbird does it, except on WordPress.com (Jetpack's own platform)
	function hint_jetpack_boost()
	{
		if(is_multisite() || !$this->is_pressable())
		{
			return $this->is_wpcom() ? null : $this->unwanted_group_findings($this->find_installed_plugins(['jetpack-boost']), 'cache');
		}

		$findings = [];

		// unless another cache plugin is active, its hint recommends Jetpack Boost
		if(!$this->plugin_active('jetpack-boost') && !$this->group_alternative_active('cache'))
		{
			$findings[] = $this->finding('warning',
				sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'Jetpack Boost'),
				esc_html__('Jetpack Boost improves website loading times by optimizing CSS, JavaScript and images, and works together with the caching of the hosting. This results in a better user experience and higher SEO rankings.', 'support-wp'),
				['resolve_url' => $this->plugins_url]
			);
		}

		return array_merge($findings, $this->wpcom_pressable_replaced_plugin_findings(['wp-rocket'], 'WP Rocket', 'Jetpack Boost'));
	}

	// Other SEO plugins are reported by UNWANTED_PLUGINS (group seo)
	function hint_smartcrawl_pro()
	{
		if($this->plugin_active('wpmu-dev-seo'))
		{
			return [];
		}

		// another SEO plugin is active, its hint recommends SmartCrawl Pro
		if($this->group_alternative_active('seo'))
		{
			return null;
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('The plugin %s is not enabled, but is recommended.', 'support-wp'), 'SmartCrawl Pro'),
				esc_html__('SmartCrawl Pro optimizes the website for search engines: titles and descriptions, sitemap, structured data and social media previews.', 'support-wp'),
				['resolve_url' => $this->plugins_url]
			),
		];
	}

	function hint_formidable()
	{
		if(!$this->plugin_active('formidable') && !$this->plugin_active('formidable-pro'))
		{
			return null;
		}

		$findings = [];
		$args = ['resolve_url' => $this->admin_url.'?page=formidable-settings'];
		$frm_options = get_option('frm_options');

		// Formidable Tracking enabled
		if(isset($frm_options->tracking) && $frm_options->tracking !== 0)
		{
			$findings[] = $this->finding('warning',
				esc_html__('Formidable tracking is enabled.', 'support-wp'),
				sprintf(esc_html__('Tracking for the plugin %s should be disabled to protect user privacy and ensure that no personal data is collected without consent.', 'support-wp'), 'Formidable'),
				$args
			);
		}

		// Formidable Summary Emails
		if(isset($frm_options->summary_emails) && $frm_options->summary_emails !== 0)
		{
			$findings[] = $this->finding('warning',
				esc_html__('Formidable summary emails are enabled.', 'support-wp'),
				sprintf(esc_html__('The plugin %1$s sends monthly and yearly summary emails. This option should be disabled to reduce the number of emails and improve clarity in your inbox. Emails are sent to: %2$s', 'support-wp'), 'Formidable', esc_html((string) ($frm_options->summary_emails_recipients ?? ''))),
				$args
			);
		}

		// Formidable Default Email Address @berginformatik.ch
		$default_email = isset($frm_options->default_email) ? (string) $frm_options->default_email : '';
		if(strpos($default_email, '@berginformatik.ch') !== false)
		{
			$findings[] = $this->finding('warning',
				sprintf(esc_html__('The "Default Email Address" for Formidable should not end with @berginformatik.ch. Currently entered: %s', 'support-wp'), esc_html($default_email)),
				esc_html__('Our email address is currently registered. We recommend using the customers email address instead.', 'support-wp'),
				$args
			);
		}

		// Formidable Default From Address @pr24.ch
		$from_email = isset($frm_options->from_email) ? (string) $frm_options->from_email : '';
		if(strpos($from_email, '@pr24.ch') !== false)
		{
			$findings[] = $this->finding('warning',
				sprintf(esc_html__('The "Default From Address" in Formidable should not end with @pr24.ch. Currently entered: %s', 'support-wp'), esc_html($from_email)),
				esc_html__('Our email address is currently registered. We recommend using the customers email address instead.', 'support-wp'),
				$args
			);
		}

		return $findings;
	}

	function hint_wpmudev_dashboard_autoupdate()
	{
		if(!$this->plugin_active('wpmudev-updates'))
		{
			return null;
		}

		$wdp_un_flags = get_option('wdp_un_flags');
		if(!isset($wdp_un_flags['autoupdate_dashboard']) || (int) $wdp_un_flags['autoupdate_dashboard'] !== 1)
		{
			return [];
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('%s auto update is enabled.', 'support-wp'), 'WPMU DEV Dashboard'),
				sprintf(esc_html__('Automatic updates for the plugin %s should be disabled, as an error during the update can result in the website being removed from the WPMU DEV Hub. If the website is no longer in the WPMU DEV Hub, there is a risk that regular updates to the website will be forgotten.', 'support-wp'), 'WPMU DEV Dashboard'),
				['resolve_url' => $this->admin_url.'?page=wpmudev-settings#general']
			),
		];
	}

	function hint_wpmudev_dashboard_sso()
	{
		if(!$this->plugin_active('wpmudev-updates'))
		{
			return null;
		}

		$wdp_un_sso = get_option('wdp_un_sso');
		if(!isset($wdp_un_sso['enabled']) || (int) $wdp_un_sso['enabled'] === 1)
		{
			return [];
		}

		return [
			$this->finding('warning',
				sprintf(esc_html__('%s SSO is not enabled.', 'support-wp'), 'WPMU DEV Dashboard'),
				esc_html__('Single sign-on (SSO) is useful for logging into the website directly from the WPMU DEV Hub. To do this, the SSO option must be enabled in the plugin.', 'support-wp'),
				['resolve_url' => $this->admin_url.'?page=wpmudev-settings#general']
			),
		];
	}

	function hint_wp_rocket_tracking()
	{
		if(!$this->plugin_active('wp-rocket'))
		{
			return null;
		}

		// Newer versions store the opt-in of the dashboard toggle in rocket_mixpanel_optin
		if(class_exists('WPMedia\\Mixpanel\\Optin'))
		{
			if(!get_option('rocket_mixpanel_optin', false))
			{
				return [];
			}
		}
		else
		{
			$wp_rocket_settings = get_option('wp_rocket_settings');
			if(!isset($wp_rocket_settings['analytics_enabled']) || (int) $wp_rocket_settings['analytics_enabled'] !== 1)
			{
				return [];
			}
		}

		return [
			$this->finding('warning',
				esc_html__('WP Rocket tracking is enabled.', 'support-wp'),
				sprintf(esc_html__('Tracking for the plugin %s should be disabled to protect user privacy and ensure that no personal data is collected without consent.', 'support-wp'), 'WP Rocket'),
				['resolve_url' => $this->options_general_url.'?page=wprocket#dashboard']
			),
		];
	}

	// slugs of a network wide support-wp table (cached, network and site context use the same table)
	private function get_slugs(?array &$cache, string $table): array
	{
		global $wpdb;

		if($cache === null)
		{
			$rows = $wpdb->get_results($wpdb->prepare("SELECT slug FROM %i ORDER BY time_created DESC", [
				$wpdb->base_prefix.$table
			]), OBJECT);

			$cache = is_array($rows) ? array_map(function($row) { return (string) $row->slug; }, $rows) : [];
		}

		return $cache;
	}

	private function slug_items(array $slugs): array
	{
		return array_map(function($slug) { return ['text' => $slug]; }, $slugs);
	}

	function hint_disabled_plugin_updates()
	{
		$slugs = $this->get_slugs($this->disabled_plugin_updates, 'support_wp_auto_updates_plugins');
		if(count($slugs) === 0)
		{
			return [];
		}

		return [
			$this->finding('info',
				esc_html__('Just a reminder: updates for these plugins are disabled.', 'support-wp'),
				'',
				[
					'items' => $this->slug_items($slugs),
					'resolve_url' => $this->tools_url.'#_support-wp-tab-updates',
					'resolve_label' => __('Manage disabled plugin updates', 'support-wp'),
				]
			),
		];
	}

	function hint_disabled_theme_updates()
	{
		$slugs = $this->get_slugs($this->disabled_theme_updates, 'support_wp_auto_updates_themes');
		if(count($slugs) === 0)
		{
			return [];
		}

		return [
			$this->finding('info',
				esc_html__('Just a reminder: updates for these themes are disabled.', 'support-wp'),
				'',
				[
					'items' => $this->slug_items($slugs),
					'resolve_url' => $this->tools_url.'#_support-wp-tab-updates',
					'resolve_label' => __('Manage disabled theme updates', 'support-wp'),
				]
			),
		];
	}

	function hint_major_plugins()
	{
		$slugs = $this->get_slugs($this->major_plugins, 'support_wp_major_plugins');
		if(count($slugs) === 0)
		{
			return [];
		}

		return [
			$this->finding('info',
				esc_html__('Pay special attention to these major plugins when updating.', 'support-wp'),
				'',
				[
					'items' => $this->slug_items($slugs),
					'resolve_url' => $this->tools_url.'#_support-wp-tab-updates',
					'resolve_label' => __('Manage major plugins', 'support-wp'),
				]
			),
		];
	}

	// A permanent reminder, it is always open (unless suppressed).
	function hint_administrator_users()
	{
		if($this->context === 'network')
		{
			$admins = [];

			foreach(get_super_admins() as $login)
			{
				$user = get_user_by('login', $login);

				if($user)
				{
					$admins[] = $user;
				}
			}
		}
		else
		{
			$admins = get_users([
				'role' => 'administrator'
			]);
		}

		$args = [
			'items' => array_map(function($admin) { return ['text' => $admin->user_login.' ('.$admin->user_email.')']; }, $admins),
		];

		if(!empty($admins))
		{
			$args['resolve_url'] = $this->users_url;
			$args['resolve_label'] = __('Manage users', 'support-wp');
		}

		return [
			$this->finding('info', esc_html__('Regularly check whether administrators still need access.', 'support-wp'), '', $args),
		];
	}

	/**
	 * Detects users that exist in the wp_users table but are filtered out
	 * of every normal WP_User_Query result (e.g. the Users admin screen).
	 * This is a known technique used by malware that writes a user
	 * directly into the database and then hides it via a pre_user_query
	 * (or similar) filter, so the account stays invisible in wp-admin
	 * while still being able to log in.
	 */
	function hint_hidden_users()
	{
		global $wpdb;

		// Unfiltered, direct read of every user row that actually exists.
		$raw_user_ids = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i", [
			$wpdb->users
		])));

		// The same data as WordPress itself would return (e.g. on the Users screen),
		// which passes through pre_user_query and other user-query filters.
		// blog_id 0: all users of the network, like the network Users screen. Without
		// it a multisite only returns members of the current site, so every user of
		// another site would be reported as hidden (wp_users is shared network wide).
		$query = new WP_User_Query([
			'blog_id' => 0,
			'fields' => 'ID',
			'number' => -1,
			'count_total' => false,
		]);
		$visible_user_ids = array_map('intval', (array) $query->get_results());

		$hidden_user_ids = array_diff($raw_user_ids, $visible_user_ids);

		if(empty($hidden_user_ids))
		{
			return [];
		}

		$items = [];
		foreach($hidden_user_ids as $hidden_user_id)
		{
			$user = get_userdata($hidden_user_id);
			$items[] = ['text' => $user ? $user->user_login.' ('.$user->user_email.')' : 'ID '.$hidden_user_id];
		}

		return [
			$this->finding('error',
				esc_html__('Users exist in the database that do not appear in the WordPress user list.', 'support-wp'),
				esc_html__('This can be a sign that a user account was written directly into the database and deliberately hidden from the admin user list (a known malware technique), even though it may still be able to log in. Please investigate these accounts immediately.', 'support-wp'),
				['items' => $items]
			),
		];
	}

	function hint_inactive_plugins()
	{
		$args = [
			'resolve_url' => $this->plugins_url,
			'resolve_label' => __('Manage plugins', 'support-wp'),
		];

		if(!is_multisite())
		{
			if(empty($this->inactive_plugins))
			{
				return [];
			}

			$args['items'] = array_map(function($plugin) { return ['text' => $this->all_plugins[$plugin]['Name']]; }, array_values($this->inactive_plugins));

			return [
				$this->finding('info', esc_html__('Regularly check whether inactive plugins are still needed.', 'support-wp'), '', $args),
			];
		}

		$site_active = (array) get_blog_option(get_current_blog_id(), 'active_plugins', []);
		$network_active = array_keys((array) get_site_option('active_sitewide_plugins', []));
		$active_here = array_unique(array_merge($site_active, $network_active));
		$inactive_here = array_values(array_diff(array_keys($this->all_plugins), $active_here));

		if(empty($inactive_here))
		{
			return [];
		}

		$args['items'] = array_map(function($plugin) { return ['text' => $this->all_plugins[$plugin]['Name']]; }, $inactive_here);

		return [
			$this->finding('info', esc_html__('Regularly check whether inactive plugins are still needed.', 'support-wp'), '', $args),
		];
	}

	// Folders in wp-content that plugins leave behind when they are deleted.
	// Each folder is reported on its own as soon as none of its plugins is installed anymore.
	function hint_leftover_plugin_folders()
	{
		$folders = [
			'updraft' => ['name' => 'UpdraftPlus', 'slugs' => ['updraftplus']],
			'ai1wm-backups' => ['name' => 'All-in-One WP Migration', 'slugs' => ['all-in-one-wp-migration']],
			'backups-dup-lite' => ['name' => 'Duplicator Lite', 'slugs' => ['duplicator']],
			'backups-dup-pro' => ['name' => 'Duplicator Pro', 'slugs' => ['duplicator-pro']],
			'duplicator-backups' => ['name' => 'Duplicator', 'slugs' => ['duplicator', 'duplicator-pro']],
			'wpvividbackups' => ['name' => 'WPvivid', 'slugs' => ['wpvivid-backuprestore']],
			'smush-webp' => ['name' => 'Smush', 'slugs' => ['wp-smush-pro', 'wp-smushit']],
			'smush-avif' => ['name' => 'Smush', 'slugs' => ['wp-smush-pro', 'wp-smushit']],
		];

		$items = [];
		foreach($folders as $folder => $data)
		{
			if(!is_dir(WP_CONTENT_DIR.'/'.$folder) || count(array_filter($data['slugs'], [$this, 'plugin_installed'])) > 0)
			{
				continue;
			}

			$items[] = ['text' => 'wp-content/'.$folder.' ('.$data['name'].')'];
		}

		if(count($items) === 0)
		{
			return [];
		}

		return [
			$this->finding('warning',
				esc_html__('Folders of uninstalled plugins found.', 'support-wp'),
				esc_html__('The following folders were left behind by plugins that are no longer installed. They can take up a lot of disk space (e.g. old backups or converted images) and should be deleted via FTP/SFTP:', 'support-wp'),
				['items' => $items]
			),
		];
	}
}
