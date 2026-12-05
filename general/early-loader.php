<?php

if(!defined('ABSPATH')) { exit; }

/**
 * One mu-plugin loader (wp-content/mu-plugins/000-support-wp.php) for all
 * parts of the plugin that must run before the regular plugins are loaded:
 * the PHP fatal error capture (modules/errors) and the option priming
 * (modules/database-option).
 *
 * Which parts it loads is written into the loader file itself, so the
 * loader needs no database query to decide. Modules announce their part
 * with the filter 'support_wp_early_features' and call sync() whenever
 * their setting changes; the file is rewritten only when its content
 * changes and removed when no part is wanted.
 */
final class SUPPORT_WP_EARLY_LOADER
{
	public const FILE = '000-support-wp.php';
	private const MARKER = 'support-wp early loader';

	// the former loader of the error capture, replaced by this one
	private const LEGACY_FILE = '000-support-wp-errors.php';
	private const LEGACY_MARKER = 'support-wp errors loader';

	public static function register_hooks()
	{
		// after the modules created their tables and options (priority 10)
		add_action('support_wp_activate', [self::class, 'sync'], 20);
		add_action('support_wp_deactivate', [self::class, 'remove']);
		add_action('support_wp_uninstall', [self::class, 'remove']);
	}

	// Parts the modules want to have loaded early, e.g. ['errors', 'options']
	public static function wanted_features()
	{
		$features = (array) apply_filters('support_wp_early_features', []);
		$features = array_values(array_unique(array_filter(array_map('strval', $features), function($feature) {
			return (bool) preg_match('/^[a-z0-9_-]+$/', $feature);
		})));
		sort($features);

		return $features;
	}

	// The loader of this request ran and included $feature
	public static function is_active($feature)
	{
		if(!defined('SUPPORT_WP_EARLY_LOADER') || !defined('SUPPORT_WP_EARLY_FEATURES'))
		{
			return false;
		}

		return in_array($feature, explode(',', (string) SUPPORT_WP_EARLY_FEATURES), true) && is_file(self::path());
	}

	/**
	 * Writes or removes the loader according to wanted_features().
	 * Returns '' when the loader is in place (or not needed), otherwise why
	 * it is missing: 'hosting', 'not_writable' or 'foreign_file'.
	 */
	public static function sync()
	{
		$features = self::wanted_features();

		if(empty($features))
		{
			self::remove();
			return '';
		}

		$result = self::install($features);

		// the new loader replaces the old one of the error capture
		if($result === '')
		{
			self::remove_file(self::legacy_path(), self::LEGACY_MARKER);
		}

		return $result;
	}

	public static function remove()
	{
		self::remove_file(self::path(), self::MARKER);
		self::remove_file(self::legacy_path(), self::LEGACY_MARKER);
	}

	public static function path()
	{
		return self::dir().'/'.self::FILE;
	}

	private static function legacy_path()
	{
		return self::dir().'/'.self::LEGACY_FILE;
	}

	private static function dir()
	{
		return rtrim(self::normalize_path(WPMU_PLUGIN_DIR), '/');
	}

	private static function normalize_path($path)
	{
		$path = str_replace('\\', '/', (string) $path);

		return (string) preg_replace('|(?<=.)/+|', '/', $path);
	}

	private static function install(array $features)
	{
		// managed hosting: mu-plugins belong to the host
		if(SUPPORT_WP_HELPER::get_hosting_provider() !== null)
		{
			return 'hosting';
		}

		$dir = self::dir();
		if(!is_dir($dir) && !wp_mkdir_p($dir))
		{
			return 'not_writable';
		}

		$path = self::path();
		$content = self::content($features);

		// never overwrite a file that is not ours
		if(is_file($path))
		{
			$existing = (string) @file_get_contents($path);
			if(!str_contains($existing, self::MARKER))
			{
				return 'foreign_file';
			}

			if($existing === $content)
			{
				return '';
			}
		}

		if(!is_writable($dir) || @file_put_contents($path, $content, LOCK_EX) === false)
		{
			return 'not_writable';
		}

		return '';
	}

	private static function remove_file($path, $marker)
	{
		if(is_file($path) && str_contains((string) @file_get_contents($path), $marker))
		{
			wp_delete_file($path);
		}
	}

	private static function content(array $features)
	{
		$plugin = plugin_basename(SUPPORT_WP_DIR.'/support-wp.php');
		$early = dirname($plugin).'/general/early.php';

		return "<?php\n"
			."/**\n"
			." * Plugin Name: Maintenance & Support Utilities - Early loader\n"
			." * Description: Loads the parts of Maintenance & Support Utilities that must run before all other plugins (PHP fatal error capture, option priming). Managed by the plugin Maintenance & Support Utilities (".self::MARKER."), removed when it is deactivated.\n"
			." */\n"
			."\n"
			."if(!defined('ABSPATH')) { exit; }\n"
			."\n"
			."(function() {\n"
			."\t\$plugin = ".var_export($plugin, true).";\n"
			."\t\$early = WP_PLUGIN_DIR.'/'.".var_export($early, true).";\n"
			."\n"
			."\t// does nothing once the plugin is deactivated or deleted\n"
			."\tif(!is_file(\$early)) { return; }\n"
			."\n"
			."\t\$active = in_array(\$plugin, (array) get_option('active_plugins', []), true);\n"
			."\tif(!\$active && is_multisite())\n"
			."\t{\n"
			."\t\t\$active = array_key_exists(\$plugin, (array) get_site_option('active_sitewide_plugins', []));\n"
			."\t}\n"
			."\n"
			."\tif(\$active)\n"
			."\t{\n"
			."\t\tdefine('SUPPORT_WP_EARLY_LOADER', true);\n"
			."\t\tdefine('SUPPORT_WP_EARLY_FEATURES', ".var_export(implode(',', $features), true).");\n"
			."\t\trequire_once \$early;\n"
			."\t}\n"
			."})();\n";
	}
}

SUPPORT_WP_EARLY_LOADER::register_hooks();
