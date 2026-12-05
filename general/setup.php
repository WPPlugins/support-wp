<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_SETUP
{
	private static function options()
	{
		$options = [];
		return apply_filters('support_wp_options', $options);
	}
	
	private static function multisite_options()
	{
		$site_options = [];
		return apply_filters('support_wp_multisite_options', $site_options);
	}

	// Names of options no longer used (e.g. removed modules, tokens of former API connections),
	// deleted on activation and on every plugin update
	private static function deprecated_options()
	{
		// The rewrite repair webhook (removed in 155: permalinks are rewritten by the panel, maintenance flow step)
		$options = ['support_wp_monitoring_rewrite_repair_enabled', 'support_wp_monitoring_rewrite_repair_token', 'support_wp_monitoring_rewrite_repair_codes', 'support_wp_monitoring_rewrite_repair_last_status'];
		return apply_filters('support_wp_deprecated_options', $options);
	}

	private static function deprecated_multisite_options()
	{
		$site_options = [];
		return apply_filters('support_wp_deprecated_multisite_options', $site_options);
	}

	private static function delete_deprecated_options()
	{
		foreach(self::deprecated_options() as $option)
		{
			delete_option($option);
		}

		if(is_multisite())
		{
			$sites = get_sites();
			$blog_ids = wp_list_pluck($sites, 'blog_id');

			foreach($blog_ids as $blog_id)
			{
				switch_to_blog($blog_id);
				foreach(self::deprecated_options() as $option)
				{
					delete_option($option);
				}
				restore_current_blog();
			}
		}

		foreach(self::deprecated_multisite_options() as $site_option)
		{
			delete_site_option($site_option);
		}
	}

	public static function activate($network_wide)
	{
		// Load file system, if not yet loaded
		if(!function_exists('WP_Filesystem'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/file.php';
		}
		
		// Reinitialize to prevent a fatal error in multisite
		WP_Filesystem();
		
		// Read global after the file system has been reinitialized
		global $wp_filesystem;
		
		// The modules can be hooked here
		do_action('support_wp_activate', $network_wide);
		
		foreach(self::options() as $option => $value)
		{
			$existing = get_option($option);
			if($existing === false)
			{
				add_option($option, $value, '', false);
			}
			else
			{
				update_option($option, $existing, false);
			}
		}
		
		if(is_multisite() && $network_wide)
		{
			$sites = get_sites();
			$blog_ids = wp_list_pluck($sites, 'blog_id');
			
			foreach($blog_ids as $blog_id)
			{
				switch_to_blog($blog_id);
				foreach(self::options() as $option => $value)
				{
					$existing = get_option($option);
					if($existing === false)
					{
						add_option($option, $value, '', false);
					}
					else
					{
						update_option($option, $existing, false);
					}
				}
				restore_current_blog();
			}
		}
		
		foreach(self::multisite_options() as $site_option => $value)
		{
			if(!get_site_option($site_option))
			{
				add_site_option($site_option, $value);
			}
		}

		self::delete_deprecated_options();

		$source = rtrim(SUPPORT_WP_DIR, '/').'/assets/templates/maintenance.html';
		$destination = rtrim(WP_CONTENT_DIR, '/').'/maintenance.php';
		if(file_exists($source))
		{
			// Translation is done directly in the maintenance file using JavaScript.
			$replace = [
				'%%lang%%' => 'en',
				'%%title%%' => 'Scheduled maintenance',
				'%%heading1%%' => 'We are currently performing scheduled maintenance. Almost done...',
				'%%heading2%%' => 'We are currently improving the <b><span id="site-name"></span></b> website. We will be back in a few minutes with a new and stable version.',
				'%%wapuu%%' => esc_url(rtrim(SUPPORT_WP_URL, '/').'/assets/images/wapuu_maintenance.webp'),
				'%%wapuu_alt%%' => 'Wapuu',
				'%%minutes%%' => 'Minutes',
				'%%seconds%%' => 'Seconds',
				'%%copyright%%' => '© Copyright '.esc_html(date('Y')).' | Maintained by <a href="https://wpsupra.com/" target="_blank">WP Supra</a>',
			];
			
			// Read the source file
			$content = $wp_filesystem->get_contents($source);

			// Perform the replacements
			foreach($replace as $search => $replace)
			{
				$content = str_replace($search, $replace, $content);
			}

			// Write the modified content to the destination file
			$wp_filesystem->put_contents($destination, $content, FS_CHMOD_FILE);
		}
    }
	
	public static function deactivate($network_wide)
	{
		do_action('support_wp_deactivate', $network_wide);
		
		$destination = rtrim(WP_CONTENT_DIR, '/').'/maintenance.php';
		if(file_exists($destination))
		{
			wp_delete_file($destination);
		}
	}
	
	public static function uninstall()
	{
		do_action('support_wp_uninstall');
		
		foreach(self::options() as $option => $value)
		{
			delete_option($option);
		}
		
		if(is_multisite())
		{
			$sites = get_sites();
			$blog_ids = wp_list_pluck($sites, 'blog_id');
			
			foreach($blog_ids as $blog_id)
			{
				switch_to_blog($blog_id);
				foreach(self::options() as $option => $value)
				{
					delete_option($option);
				}
				restore_current_blog();
			}
		}
		
		foreach(self::multisite_options() as $site_option => $value)
		{
			delete_site_option($site_option);
		}

		// the version the update actions last ran for (support_wp_plugin_updated())
		delete_site_option('support_wp_setup_version');

		self::delete_deprecated_options();

		$destination = rtrim(WP_CONTENT_DIR, '/').'/maintenance.php';
		if(file_exists($destination))
		{
			wp_delete_file($destination);
		}
	}
}
