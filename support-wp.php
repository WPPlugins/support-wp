<?php
/*
	Plugin Name: Maintenance & Support Utilities
	Plugin URI: https://wpsupra.com
	Description: This is a lightweight helper plugin offering smart tweaks, useful tools, and quick insights to simplify WordPress maintenance and support.
	Version: 158
	Requires PHP: 8.0
	Author: WP Supra ❤️ loves WordPress
	Author URI: https://wpsupra.com
	License: GPLv3
	License URI: https://www.gnu.org/licenses/gpl-3.0.html
	Network: true
	Text Domain: support-wp
	Domain Path: /languages
*/

if(!defined('ABSPATH')) { exit; }

define('SUPPORT_WP_VERSION', '158');
define('SUPPORT_WP_URL', plugins_url('', __FILE__));
define('SUPPORT_WP_DIR', dirname(__FILE__));
define('SUPPORT_WP_DEBUG', false);

// Define WP_NETWORK_ADMIN for the network admin context
if(!defined('WP_NETWORK_ADMIN')
	&& function_exists('wp_doing_ajax') && wp_doing_ajax()
	&& isset($_REQUEST['action'], $_REQUEST['context'])
	&& is_string($_REQUEST['action']) && strpos($_REQUEST['action'], 'support_wp_') === 0
	&& $_REQUEST['context'] === 'multisite')
{
	define('WP_NETWORK_ADMIN', true);
}

// Load general classes and functions
require_once SUPPORT_WP_DIR.'/general/helper.php';
require_once SUPPORT_WP_DIR.'/general/init.php';
require_once SUPPORT_WP_DIR.'/general/setup.php';
require_once SUPPORT_WP_DIR.'/general/early-loader.php';

// Load modules classes and functions
require_once SUPPORT_WP_DIR.'/modules/ajax/ajax.php';
require_once SUPPORT_WP_DIR.'/modules/cache/cache.php';
require_once SUPPORT_WP_DIR.'/modules/cache/object-cache-manager.php';
require_once SUPPORT_WP_DIR.'/modules/cloudflare/cloudflare.php';
require_once SUPPORT_WP_DIR.'/modules/connect/connect.php';
require_once SUPPORT_WP_DIR.'/modules/cronjob/cronjob.php';
require_once SUPPORT_WP_DIR.'/modules/dashboard/dashboard.php';
require_once SUPPORT_WP_DIR.'/modules/emailit/emailit.php';
require_once SUPPORT_WP_DIR.'/modules/errors/errors.php';
require_once SUPPORT_WP_DIR.'/modules/database/database.php';
require_once SUPPORT_WP_DIR.'/modules/database-meta/database-meta.php';
require_once SUPPORT_WP_DIR.'/modules/database-option/database-option.php';
require_once SUPPORT_WP_DIR.'/modules/database-query/database-query.php';
require_once SUPPORT_WP_DIR.'/modules/hints/hints.php';
require_once SUPPORT_WP_DIR.'/modules/http/http.php';
require_once SUPPORT_WP_DIR.'/modules/info/info.php';
require_once SUPPORT_WP_DIR.'/modules/log/log.php';
require_once SUPPORT_WP_DIR.'/modules/mail/mail.php';
require_once SUPPORT_WP_DIR.'/modules/maintenance-mode/maintenance-mode.php';
require_once SUPPORT_WP_DIR.'/modules/matomo/matomo.php';
require_once SUPPORT_WP_DIR.'/modules/media/media.php';
require_once SUPPORT_WP_DIR.'/modules/notes/notes.php';
require_once SUPPORT_WP_DIR.'/modules/notice-hider/notice-hider.php';
require_once SUPPORT_WP_DIR.'/modules/pulsetic/pulsetic.php';
require_once SUPPORT_WP_DIR.'/modules/restapi/restapi.php';
require_once SUPPORT_WP_DIR.'/modules/staging/staging.php';
require_once SUPPORT_WP_DIR.'/modules/storage/storage.php';
require_once SUPPORT_WP_DIR.'/modules/tabs/tabs.php';
require_once SUPPORT_WP_DIR.'/modules/temp-login/temp-login.php';
require_once SUPPORT_WP_DIR.'/modules/textchanges/textchanges.php';
require_once SUPPORT_WP_DIR.'/modules/tweaks/tweaks.php';
require_once SUPPORT_WP_DIR.'/modules/updates/updates.php';

require_once SUPPORT_WP_DIR.'/wpsupra/admin-loopback.php';
require_once SUPPORT_WP_DIR.'/wpsupra/admin-notices.php';
require_once SUPPORT_WP_DIR.'/wpsupra/audit.php';
require_once SUPPORT_WP_DIR.'/wpsupra/audit-export.php';
require_once SUPPORT_WP_DIR.'/wpsupra/auth.php';
require_once SUPPORT_WP_DIR.'/wpsupra/blueprint.php';
require_once SUPPORT_WP_DIR.'/wpsupra/defender.php';
require_once SUPPORT_WP_DIR.'/wpsupra/jwt.php';
require_once SUPPORT_WP_DIR.'/wpsupra/monitoring.php';
require_once SUPPORT_WP_DIR.'/wpsupra/novamira.php';
require_once SUPPORT_WP_DIR.'/wpsupra/packages.php';
require_once SUPPORT_WP_DIR.'/wpsupra/plugins.php';
require_once SUPPORT_WP_DIR.'/wpsupra/rest.php';
require_once SUPPORT_WP_DIR.'/wpsupra/safe-updates.php';
require_once SUPPORT_WP_DIR.'/wpsupra/safe-updates-backup.php';
require_once SUPPORT_WP_DIR.'/wpsupra/site-maintenance.php';
require_once SUPPORT_WP_DIR.'/wpsupra/site-mode.php';
require_once SUPPORT_WP_DIR.'/wpsupra/updraftplus.php';

// On plugin activation
// Must call static methods to avoid problems with plugin activation
register_activation_hook(__FILE__, 'support_wp_activation');
function support_wp_activation($network_wide)
{
	SUPPORT_WP_SETUP::activate($network_wide);
}

// On plugin deactivation
// Must call static methods to avoid problems with plugin activation
register_deactivation_hook(__FILE__, 'support_wp_deactivation');
function support_wp_deactivation($network_wide)
{
	SUPPORT_WP_SETUP::deactivate($network_wide);
}

// On plugin remove
// Must call static methods to avoid problems with plugin activation
register_uninstall_hook(__FILE__, 'support_wp_uninstall');
function support_wp_uninstall()
{
	SUPPORT_WP_SETUP::uninstall();
}

// On plugin update
add_action('upgrader_process_complete', 'my_upgrade_function', 10, 2);
function my_upgrade_function($upgrader_object, $options)
{
    $current_plugin_path_name = plugin_basename(__FILE__);
    if($options['action'] === 'update' && $options['type'] === 'plugin')
	{
		if(isset($options['plugins']) && is_array($options['plugins']) && count($options['plugins']) > 0)
		{
			foreach($options['plugins'] as $each_plugin)
			{
				if($each_plugin === $current_plugin_path_name)
				{
					// register a transient and fire later
					// because at this point we have only registered the activation actions of the previous version of this plugin and not those of the new version just installed
					set_transient('support_wp_plugin_updated', $current_plugin_path_name);
				}
			}
		}
	}
}

add_action('activated_plugin', 'support_wp_software_inventory_plugin_activated', 20, 2);
function support_wp_software_inventory_plugin_activated($plugin, $network_wide = false)
{
	if(class_exists('SUPPORT_WP_REST'))
	{
		SUPPORT_WP_REST::push_software_inventory_event(
			'activated',
			'plugin',
			SUPPORT_WP_REST::get_plugin_inventory_item($plugin)
		);
	}
}

add_action('deactivated_plugin', 'support_wp_software_inventory_plugin_deactivated', 20, 2);
function support_wp_software_inventory_plugin_deactivated($plugin, $network_wide = false)
{
	if(class_exists('SUPPORT_WP_REST'))
	{
		SUPPORT_WP_REST::push_software_inventory_event(
			'deactivated',
			'plugin',
			SUPPORT_WP_REST::get_plugin_inventory_item($plugin)
		);
	}
}

add_action('deleted_plugin', 'support_wp_software_inventory_plugin_deleted', 20, 2);
function support_wp_software_inventory_plugin_deleted($plugin_file, $deleted)
{
	if($deleted && class_exists('SUPPORT_WP_REST'))
	{
		SUPPORT_WP_REST::push_software_inventory_event(
			'uninstalled',
			'plugin',
			SUPPORT_WP_REST::get_plugin_inventory_item($plugin_file)
		);
	}
}

add_action('deleted_theme', 'support_wp_software_inventory_theme_deleted', 20, 2);
function support_wp_software_inventory_theme_deleted($stylesheet, $deleted)
{
	if($deleted && class_exists('SUPPORT_WP_REST'))
	{
		SUPPORT_WP_REST::push_software_inventory_event(
			'uninstalled',
			'theme',
			SUPPORT_WP_REST::get_theme_inventory_item($stylesheet)
		);
	}
}

add_action('switch_theme', 'support_wp_software_inventory_theme_switched', 20, 3);
function support_wp_software_inventory_theme_switched($new_name, $new_theme, $old_theme)
{
	if(class_exists('SUPPORT_WP_REST'))
	{
		if($old_theme instanceof WP_Theme)
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'deactivated',
				'theme',
				SUPPORT_WP_REST::get_theme_inventory_item($old_theme->get_stylesheet())
			);
		}

		if($new_theme instanceof WP_Theme)
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'activated',
				'theme',
				SUPPORT_WP_REST::get_theme_inventory_item($new_theme->get_stylesheet())
			);
		}
	}
}

add_action('upgrader_process_complete', 'support_wp_software_inventory_upgrader_completed', 20, 2);
function support_wp_software_inventory_upgrader_completed($upgrader_object, $options)
{
	if(!class_exists('SUPPORT_WP_REST') || empty($options['action']))
	{
		return;
	}

	// New plugins and themes (also an upload that replaced an installed one)
	if($options['action'] === 'install')
	{
		if(($options['type'] ?? '') === 'plugin' && $upgrader_object instanceof Plugin_Upgrader)
		{
			$plugin = $upgrader_object->plugin_info();
			if($plugin)
			{
				SUPPORT_WP_REST::push_software_inventory_event(
					'installed',
					'plugin',
					SUPPORT_WP_REST::get_plugin_inventory_item($plugin)
				);
			}
		}

		if(($options['type'] ?? '') === 'theme' && $upgrader_object instanceof Theme_Upgrader)
		{
			$theme = $upgrader_object->theme_info();
			if($theme instanceof WP_Theme)
			{
				SUPPORT_WP_REST::push_software_inventory_event(
					'installed',
					'theme',
					SUPPORT_WP_REST::get_theme_inventory_item($theme->get_stylesheet())
				);
			}
		}

		return;
	}

	if($options['action'] !== 'update')
	{
		return;
	}

	if(($options['type'] ?? '') === 'plugin' && !empty($options['plugins']) && is_array($options['plugins']))
	{
		foreach($options['plugins'] as $plugin)
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'updated',
				'plugin',
				SUPPORT_WP_REST::get_plugin_inventory_item($plugin)
			);
		}
	}

	if(($options['type'] ?? '') === 'theme' && !empty($options['themes']) && is_array($options['themes']))
	{
		foreach($options['themes'] as $theme)
		{
			SUPPORT_WP_REST::push_software_inventory_event(
				'updated',
				'theme',
				SUPPORT_WP_REST::get_theme_inventory_item($theme)
			);
		}
	}

	if(($options['type'] ?? '') === 'core')
	{
		SUPPORT_WP_REST::push_software_inventory_event(
			'updated',
			'core',
			SUPPORT_WP_REST::get_core_inventory_item()
		);
	}
}

// Users section (administrators only, see SUPPORT_WP_REST::get_site_users()): pushed when an
// administrator is added, removed or changed. Customers of a shop register all the time and are no
// part of it, so a change of a user who neither is nor was an administrator pushes nothing.
add_action('user_register', 'support_wp_inventory_user_changed', 20, 1);
add_action('profile_update', 'support_wp_inventory_user_changed', 20, 1);
add_action('delete_user', 'support_wp_inventory_user_changed', 20, 1);
add_action('remove_user_from_blog', 'support_wp_inventory_user_changed', 20, 1);
add_action('set_user_role', 'support_wp_inventory_user_role_changed', 20, 3);
add_action('add_user_role', 'support_wp_inventory_user_role_added', 20, 2);
add_action('remove_user_role', 'support_wp_inventory_user_role_added', 20, 2);
add_action('granted_super_admin', 'support_wp_inventory_user_changed', 20, 1);
add_action('revoked_super_admin', 'support_wp_inventory_user_changed', 20, 1);
function support_wp_inventory_user_changed($user_id, array $roles = [])
{
	if(!class_exists('SUPPORT_WP_REST'))
	{
		return;
	}

	$user = get_userdata((int) $user_id);
	$roles = array_merge($roles, $user ? (array) $user->roles : []);
	if(in_array('administrator', $roles, true) || is_super_admin((int) $user_id))
	{
		SUPPORT_WP_REST::queue_inventory_section('users');
		// e.g. the hint on hidden or too many administrators
		SUPPORT_WP_REST::queue_inventory_section('hints');
	}
}

function support_wp_inventory_user_role_changed($user_id, $role, $old_roles)
{
	support_wp_inventory_user_changed($user_id, array_merge([(string) $role], (array) $old_roles));
}

function support_wp_inventory_user_role_added($user_id, $role)
{
	support_wp_inventory_user_changed($user_id, [(string) $role]);
}

// Mail section (FluentSMTP) and the hints on sender addresses: pushed when one of these changes
foreach(['fluentmail-settings', 'woocommerce_email_from_address', 'admin_email'] as $support_wp_mail_option)
{
	add_action('add_option_'.$support_wp_mail_option, 'support_wp_inventory_mail_changed', 20, 0);
	add_action('update_option_'.$support_wp_mail_option, 'support_wp_inventory_mail_changed', 20, 0);
}
add_action('update_site_option_admin_email', 'support_wp_inventory_mail_changed', 20, 0);
function support_wp_inventory_mail_changed()
{
	if(class_exists('SUPPORT_WP_REST'))
	{
		SUPPORT_WP_REST::queue_inventory_section('mail');
		SUPPORT_WP_REST::queue_inventory_section('hints');
	}
}

// Other settings the hints check (search engine visibility)
add_action('update_option_blog_public', 'support_wp_inventory_hint_setting_changed', 20, 0);
function support_wp_inventory_hint_setting_changed()
{
	if(class_exists('SUPPORT_WP_REST'))
	{
		SUPPORT_WP_REST::queue_inventory_section('hints');
	}
}

// Offered updates: when WordPress finds a new version (or no longer offers one), the app gets the
// item. Only changed versions count, the checks themselves run every few hours. Queued (pushed after
// a short delay or after an update run), so a check that sets the transient several times sends
// each item once.
add_action('set_site_transient_update_plugins', 'support_wp_software_inventory_offered_plugins', 20, 1);
function support_wp_software_inventory_offered_plugins($value)
{
	$offered = [];
	foreach((array) ($value->response ?? []) as $file => $update)
	{
		$offered[$file] = is_object($update) ? ($update->new_version ?? '') : '';
	}
	support_wp_software_inventory_offered_changed('plugin', $offered);
}

add_action('set_site_transient_update_themes', 'support_wp_software_inventory_offered_themes', 20, 1);
function support_wp_software_inventory_offered_themes($value)
{
	$offered = [];
	foreach((array) ($value->response ?? []) as $slug => $update)
	{
		$offered[$slug] = is_array($update) ? ($update['new_version'] ?? '') : '';
	}
	support_wp_software_inventory_offered_changed('theme', $offered);
}

add_action('set_site_transient_update_core', 'support_wp_software_inventory_offered_core', 20, 1);
function support_wp_software_inventory_offered_core($value)
{
	$offered = [];
	foreach((array) ($value->updates ?? []) as $update)
	{
		if(is_object($update) && ($update->response ?? '') === 'upgrade')
		{
			$offered['wordpress-core'] = $update->current ?? '';
			break;
		}
	}
	support_wp_software_inventory_offered_changed('core', $offered);
}

function support_wp_software_inventory_offered_changed($source, $offered)
{
	$known = get_site_option('support_wp_offered_updates', []);
	$before = is_array($known[$source] ?? null) ? $known[$source] : [];
	if($before === $offered)
	{
		return;
	}

	$known[$source] = $offered;
	update_site_option('support_wp_offered_updates', $known);

	if(!class_exists('SUPPORT_WP_REST'))
	{
		return;
	}

	foreach(array_unique(array_merge(array_keys($before), array_keys($offered))) as $slug)
	{
		if(($before[$slug] ?? null) !== ($offered[$slug] ?? null))
		{
			SUPPORT_WP_REST::queue_software_inventory_push($source, (string) $slug);
		}
	}
}

// Perform update actions like register new options, cronjobs and do the dbdelta
add_action('init', 'support_wp_plugin_updated');
function support_wp_plugin_updated()
{
	if(!function_exists('is_plugin_active_for_network'))
	{
        require_once ABSPATH.'wp-admin/includes/plugin.php';
    }
	
	// The update hook above only sees updates through the WordPress updater. A package
	// installed over the old one (WP Supra, "Replace current with uploaded", FTP) reports
	// itself as an install, so the new defaults (e.g. "Disable 404 guessing") were never
	// added: the version the update actions last ran for decides as well.
	$current_plugin_path_name = get_transient('support_wp_plugin_updated');
	$version_changed = get_site_option('support_wp_setup_version') !== SUPPORT_WP_VERSION;
	if($current_plugin_path_name || $version_changed)
	{
		// stored first, so parallel requests do not run the update actions as well
		update_site_option('support_wp_setup_version', SUPPORT_WP_VERSION);

		$plugin_path_name = $current_plugin_path_name ?: plugin_basename(__FILE__);
		$network_wide = is_multisite() && is_plugin_active_for_network($plugin_path_name);
		SUPPORT_WP_SETUP::activate($network_wide);

		delete_transient('support_wp_plugin_updated');
	}
}

// Helper
// As a global to populate arrays across modules and avoid multiple database queries
// must be explicitly declared as global to work with wp-cli
global $supportWpHelper;
$supportWpHelper = new SUPPORT_WP_HELPER;

// Initialize the plugin
new SUPPORT_WP_INIT;

// Connect Supra APP
new SUPPORT_WP_REST;
new SUPPORT_WP_DEFENDER;
new SUPPORT_WP_SAFE_UPDATES;
new SUPPORT_WP_ADMIN_LOOPBACK;
new SUPPORT_WP_PANEL_PACKAGES;
new SUPPORT_WP_ADMIN_NOTICES;
new SUPPORT_WP_SITE_MODE;

// Load Modules
new SUPPORT_WP_AJAX;
new SUPPORT_WP_CACHE;
new SUPPORT_WP_CLOUDFLARE;
new SUPPORT_WP_CONNECT;
new SUPPORT_WP_CRONJOB;
new SUPPORT_WP_DASHBOARD;
new SUPPORT_WP_EMAILIT;
new SUPPORT_WP_ERRORS;
new SUPPORT_WP_DATABASE;
new SUPPORT_WP_DATABASE_META;
new SUPPORT_WP_DATABASE_OPTION;
new SUPPORT_WP_DATABASE_QUERY;
new SUPPORT_WP_HINTS;
new SUPPORT_WP_HTTP;
new SUPPORT_WP_INFO;
new SUPPORT_WP_LOG;
new SUPPORT_WP_MAIL;
new SUPPORT_WP_MAINTENANCE_MODE;
new SUPPORT_WP_MATOMO;
new SUPPORT_WP_MEDIA;
new SUPPORT_WP_NOTES;
new SUPPORT_WP_NOTICE_HIDER;
new SUPPORT_WP_PULSETIC;
new SUPPORT_WP_RESTAPI;
new SUPPORT_WP_STAGING;
new SUPPORT_WP_STORAGE;
new SUPPORT_WP_TABS;
$GLOBALS['support_wp_temp_login'] = new SUPPORT_WP_TEMP_LOGIN;
new SUPPORT_WP_TEXTCHANGES;
new SUPPORT_WP_TWEAKS;
new SUPPORT_WP_UPDATES;