<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_TWEAKS
{
	private string $url = '';

	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		// additional tab to only show generate key button for fluent smtp in multisite network and not in single settings
		if(is_multisite())
		{
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 9);
			add_action('support_wp_multisite_settings_tab_tweaks', [$this, 'support_wp_settings_tab_tweaks_multisite'], 1);
		}
		
		// add options & settings
		add_action('admin_init', [$this, 'admin_init_register_settings']);
		add_filter('support_wp_options', [$this, 'support_wp_options']);

		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 13);
		add_action('support_wp_settings_tab_tweaks', [$this, 'support_wp_settings_tab_tweaks'], 1);
		add_filter('support_wp_settings_tab_groups', function($groups) {
			$groups['tweaks'] = 'support_wp_settings_tweaks';
			return $groups;
		});

		// Actions – all rendered as ajax modals (see SUPPORT_WP_HELPER::modal_*)
		add_action('wp_ajax_support_wp_tweaks_fluent_smtp_key', [$this, 'wp_ajax_support_wp_tweaks_fluent_smtp_key']);

		// automatically create the FluentSMTP encryption keys as soon as the plugin gets activated
		add_action('activated_plugin', [$this, 'maybe_autogenerate_fluentsmtp_keys']);

		// add styles to admin head
		add_action('admin_print_styles', [$this, 'admin_print_styles_white_separator']);
		add_action('admin_print_styles', [$this, 'admin_print_styles_hide_formidable_inbox_count']);
		
		// add styles to frontend head
		add_action('wp_head', [$this, 'custom_admin_bar_color']);

		// always: keep the Novamira MCP status out of the admin bar
		add_action('wp_before_admin_bar_render', [$this, 'admin_bar_remove_novamira_mcp_status']);

		// hide the Jetpack Scan threat notice (admin bar) and threat count (menu) for everyone
		$support_wp_hide_jetpack_threat_notice = get_option('support_wp_hide_jetpack_threat_notice');
		if($support_wp_hide_jetpack_threat_notice === 'yes')
		{
			// official Jetpack filter for hosts that handle threats themselves
			add_filter('jetpack_protect_threat_notifications_enabled', '__return_false');

			// fallback for Jetpack versions without the filter
			add_action('wp_before_admin_bar_render', [$this, 'admin_bar_remove_jetpack_scan_notice']);
			add_action('wp_enqueue_scripts', [$this, 'dequeue_jetpack_scan_notice_script'], 100);
			add_action('admin_enqueue_scripts', [$this, 'dequeue_jetpack_scan_notice_script'], 100);
		}

		// change login url
		add_filter('login_headerurl', [$this, 'login_headerurl_change']);
		
		// change login logo
		add_action('login_head', [$this, 'login_head_logo_change']);
		
		// improve relevance of the admin post list table search (posts, pages, products, ...)
		$support_wp_admin_search_relevance = get_option('support_wp_admin_search_relevance');
		if($support_wp_admin_search_relevance === 'yes')
		{
			add_filter('posts_clauses', [$this, 'improve_admin_search_relevance'], 10, 2);
		}

		// disable author pages
		$support_wp_disable_author_pages = get_option('support_wp_disable_author_pages');
		if($support_wp_disable_author_pages === 'yes')
		{
			add_action('template_redirect', [$this, 'disable_author_pages']);

			// remove author archives from the WordPress core sitemap (wp-sitemap.xml)
			add_filter('wp_sitemaps_add_provider', [$this, 'filter_wp_sitemaps_remove_users_provider'], 10, 2);
		}

		// disable 404 guessing (redirect of unknown URLs to a post with a similar slug)
		$support_wp_disable_404_guessing = get_option('support_wp_disable_404_guessing');
		if($support_wp_disable_404_guessing === 'yes')
		{
			add_filter('do_redirect_guess_404_permalink', '__return_false');
		}

		// disable comments
		$support_wp_admin_disable_comments = get_option('support_wp_admin_disable_comments');
		if($support_wp_admin_disable_comments === 'yes')
		{
			add_action('widgets_init', [$this, 'disable_recent_comments_widget']);
			add_action('enqueue_block_editor_assets', [$this, 'filter_gutenberg_blocks']);
			add_filter('wp_headers', [$this, 'filter_wp_headers_remove_pingback']);
			add_action('template_redirect', [$this, 'filter_query_comment_feed'], 9);
			add_action('template_redirect', [$this, 'filter_admin_bar_remove_comment_links']);
			add_filter('rest_endpoints', [$this, 'filter_rest_endpoints_remove_comments']);
			add_filter('xmlrpc_methods', [$this, 'disable_xmlrc_comments']);
			add_filter('rest_pre_insert_comment', [$this, 'disable_rest_api_comments'], 10, 2);

			add_action('admin_menu', [$this, 'filter_admin_menu_remove_comments'], 9999);
			add_action('admin_print_styles-index.php', [$this, 'admin_css_hide_html_leftover']);
			add_action('admin_print_styles-profile.php', [$this, 'admin_css_hide_html_leftover']);
			add_action('wp_dashboard_setup', [$this, 'filter_dashboard_remove_recent_comments_box']);
			add_filter('pre_option_default_pingback_flag', '__return_zero');

			// actually close comments and pings: without this, wp-comments-post.php and
			// XML-RPC pingback.ping keep accepting them on posts that have them open
			add_filter('comments_open', '__return_false', 20);
			add_filter('pings_open', '__return_false', 20);
			add_filter('xmlrpc_methods', [$this, 'disable_xmlrpc_pingbacks']);

			add_action('template_redirect', [$this, 'check_comment_template']);
			add_filter('feed_links_show_comments_feed', '__return_false');
		}
		
		// fix formidable uploads / smush pro conflict
		add_action('wp_smush_before_smush_attempt', [$this, 'support_wp_smush_formidable_fix_permissions']);

		// flush permalinks after plugin updates for WPML
		add_filter('mod_rewrite_rules', [$this, 'support_wp_wpml_fix_rewritebase']);

		// disable the mailpoet message
		add_action('admin_notices', [$this, 'hide_mailpoet_cron_notice'], 1);
	}
	
	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_tweaks', 'support_wp_adminbar_show_stats');
		register_setting('support_wp_settings_tweaks', 'support_wp_admin_login_logo');
		register_setting('support_wp_settings_tweaks', 'support_wp_admin_login_homepage');
		register_setting('support_wp_settings_tweaks', 'support_wp_admin_white_separator');
		register_setting('support_wp_settings_tweaks', 'support_wp_admin_color_adminbar_frontend');
		register_setting('support_wp_settings_tweaks', 'support_wp_admin_search_relevance');
		register_setting('support_wp_settings_tweaks', 'support_wp_disable_author_pages');
		register_setting('support_wp_settings_tweaks', 'support_wp_disable_404_guessing');
		register_setting('support_wp_settings_tweaks', 'support_wp_admin_disable_comments');
		register_setting('support_wp_settings_tweaks', 'support_wp_smush_formidable_fix_permissions');
		register_setting('support_wp_settings_tweaks', 'support_wp_wpml_fix_rewritebase');
		register_setting('support_wp_settings_tweaks', 'support_wp_hide_mailpoet_cron_error');
		register_setting('support_wp_settings_tweaks', 'support_wp_hide_formidable_inbox_count');
		register_setting('support_wp_settings_tweaks', 'support_wp_fluentsmtp_autogenerate_keys');
		register_setting('support_wp_settings_tweaks', 'support_wp_hide_jetpack_threat_notice');
	}
	
	function support_wp_options($options)
	{
		$options['support_wp_adminbar_show_stats'] = 'yes';
		$options['support_wp_admin_login_logo'] = 'yes';
		$options['support_wp_admin_login_homepage'] = 'yes';
		$options['support_wp_admin_white_separator'] = 'yes';
		$options['support_wp_admin_color_adminbar_frontend'] = 'yes';
		$options['support_wp_admin_search_relevance'] = 'yes';
		$options['support_wp_disable_author_pages'] = 'yes';
		$options['support_wp_disable_404_guessing'] = 'yes';
		$options['support_wp_admin_disable_comments'] = 'no';
		$options['support_wp_smush_formidable_fix_permissions'] = 'yes';
		$options['support_wp_wpml_fix_rewritebase'] = 'yes';
		$options['support_wp_hide_mailpoet_cron_error'] = 'yes';
		$options['support_wp_hide_formidable_inbox_count'] = 'yes';
		$options['support_wp_fluentsmtp_autogenerate_keys'] = 'yes';
		$options['support_wp_hide_jetpack_threat_notice'] = 'yes';

		return $options;
	}
	
	function support_wp_tabs($tabs)
	{
		$tabs['tweaks'] = esc_html__('Tweaks', 'support-wp');

		return $tabs;
	}
	
	function support_wp_settings_tab_tweaks_multisite()
	{
		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Tweaks', 'support-wp').'</h2>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Third-party plugins', 'support-wp').'</h3>';
			
				self::support_wp_fluentsmtp_generate_key_salt();

			echo '</div>';

		echo '</div>';
	}

	function support_wp_settings_tab_tweaks()
	{
		$support_wp_adminbar_show_stats = get_option('support_wp_adminbar_show_stats');
		$support_wp_admin_login_logo = get_option('support_wp_admin_login_logo');
		$support_wp_admin_login_homepage = get_option('support_wp_admin_login_homepage');
		$support_wp_admin_white_separator = get_option('support_wp_admin_white_separator');
		$support_wp_admin_color_adminbar_frontend = get_option('support_wp_admin_color_adminbar_frontend');
		$support_wp_admin_search_relevance = get_option('support_wp_admin_search_relevance');
		$support_wp_disable_author_pages = get_option('support_wp_disable_author_pages');
		$support_wp_disable_404_guessing = get_option('support_wp_disable_404_guessing');
		$support_wp_admin_disable_comments = get_option('support_wp_admin_disable_comments');
		$support_wp_smush_formidable_fix_permissions = get_option('support_wp_smush_formidable_fix_permissions');
		$support_wp_wpml_fix_rewritebase = get_option('support_wp_wpml_fix_rewritebase');
		$support_wp_hide_mailpoet_cron_error = get_option('support_wp_hide_mailpoet_cron_error');
		$support_wp_hide_formidable_inbox_count = get_option('support_wp_hide_formidable_inbox_count');
		$support_wp_fluentsmtp_autogenerate_keys = get_option('support_wp_fluentsmtp_autogenerate_keys');
		$support_wp_hide_jetpack_threat_notice = get_option('support_wp_hide_jetpack_threat_notice');

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Tweaks', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Statistics', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_adminbar_show_stats">'.esc_html__('Display loading time statistics in the admin bar?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_adminbar_show_stats" name="support_wp_adminbar_show_stats" value="yes" '.checked('yes', $support_wp_adminbar_show_stats, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enables a simple summary of statistics on load time, number of database queries, and memory used. For detailed information on these metrics, we recommend using the "Query Monitor" plugin.', 'support-wp').'</span></div>';
				echo '</div>';

				// further statistics settings of the modules (e.g. own Matomo instance)
				do_action('support_wp_tweaks_statistics');

			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Login', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_login_logo">'.esc_html__('Replace the logo on the login page?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_login_logo" name="support_wp_admin_login_logo" value="yes" '.checked('yes', $support_wp_admin_login_logo, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('The logo will be replaced by a WP Supra logo.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_login_homepage">'.esc_html__('Link the logo on the login page to the homepage of this website?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_login_homepage" name="support_wp_admin_login_homepage" value="yes" '.checked('yes', $support_wp_admin_login_homepage, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Normally, the logo links to wordpress.org on the log in screen. This setting changes that behavior and links to the homepage of this website instead.', 'support-wp').'</span></div>';
				echo '</div>';
				
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Dashboard', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_white_separator">'.esc_html__('Use white dividing line in navigation?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_white_separator" name="support_wp_admin_white_separator" value="yes" '.checked('yes', $support_wp_admin_white_separator, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('To make navigation in the WordPress dashboard clearer, you can activate a white dividing line to separate the individual sections from each other. By default, WordPress uses a transparent dividing line. Activating the white dividing line makes navigation clearer and more transparent.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_color_adminbar_frontend">'.esc_html__('Apply WordPress color scheme to the toolbar in the frontend as well?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_color_adminbar_frontend" name="support_wp_admin_color_adminbar_frontend" value="yes" '.checked('yes', $support_wp_admin_color_adminbar_frontend, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('The color of the color scheme is not displayed in the frontend toolbar. Especially in staging environments, it is useful to change the color scheme so that the user can easily recognize the environment. By activating this option, the color is also applied to the toolbar in the frontend.', 'support-wp').'</span></div>';
				echo '</div>';
			
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Search', 'support-wp').'</h3>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_search_relevance">'.esc_html__('Improve relevance of the admin search results?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_search_relevance" name="support_wp_admin_search_relevance" value="yes" '.checked('yes', $support_wp_admin_search_relevance, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('By default, WordPress sorts search results in the admin list tables (posts, pages, products, and any other post type) by date instead of relevance, so an exact title match can end up buried far down the list. Enabling this option reorders the results: an exact title match is shown first, followed by titles starting with or containing the search term, and finally entries that only match in the content.', 'support-wp').'</span></div>';
				echo '</div>';

			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Privacy', 'support-wp').'</h3>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_disable_author_pages">'.esc_html__('Disable author pages', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_disable_author_pages" name="support_wp_disable_author_pages" value="yes" '.checked('yes', $support_wp_disable_author_pages, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Author archive pages (e.g. /author/username/ or /?author=1) can be used to enumerate the usernames of your website. Enabling this option makes any request for an author page return a normal 404 instead of showing the archive, and removes author archives from the WordPress core sitemap.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_disable_404_guessing">'.esc_html__('Disable 404 guessing', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_disable_404_guessing" name="support_wp_disable_404_guessing" value="yes" '.checked('yes', $support_wp_disable_404_guessing, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('When a URL does not exist, WordPress tries to guess what was meant and redirects to a post or page with a similar slug (e.g. /contac to /contact-form/). This often leads to wrong redirects and can reveal pages that are not linked anywhere. Enabling this option returns a normal 404 instead.', 'support-wp').'</span></div>';
				echo '</div>';

			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Comments', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_admin_disable_comments">'.esc_html__('Completely disable WordPress comments', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_admin_disable_comments" name="support_wp_admin_disable_comments" value="yes" '.checked('yes', $support_wp_admin_disable_comments, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('This will disable comments on all pages and posts on your website. Use this setting if you do not want to display comments anywhere.', 'support-wp').'</span></div>';
				echo '</div>';
				
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Third-party plugins', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_smush_formidable_fix_permissions">'.esc_html__('Correction of permissions for Formidable Uploads in combination with Smush Pro', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_smush_formidable_fix_permissions" name="support_wp_smush_formidable_fix_permissions" value="yes" '.checked('yes', $support_wp_smush_formidable_fix_permissions, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Formidable uploads are uploaded to a protected folder, which prevents the automatic Smush process and results in failed uploads. Enabling this option will resolve the issue.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_hide_mailpoet_cron_error">'.esc_html__('Hide error message from MailPoet about disabled cron jobs', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_hide_mailpoet_cron_error" name="support_wp_hide_mailpoet_cron_error" value="yes" '.checked('yes', $support_wp_hide_mailpoet_cron_error, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('MailPoet incorrectly displays an error message when the constant %s is set. It does not recognize that the cron job is automatically executed in the background by an external service. Enabling this option suppresses this error message.', 'support-wp'), '<code>DISABLE_WP_CRON</code>').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_hide_formidable_inbox_count">'.esc_html__('Hide Formidable News Indicator', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_hide_formidable_inbox_count" name="support_wp_hide_formidable_inbox_count" value="yes" '.checked('yes', $support_wp_hide_formidable_inbox_count, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Formidable displays few useful notifications on the plugin dashboard, and an annoying message indicator constantly draws attention to them. Enabling this option disables the message indicator.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_hide_jetpack_threat_notice">'.esc_html__('Hide Jetpack threat notice', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_hide_jetpack_threat_notice" name="support_wp_hide_jetpack_threat_notice" value="yes" '.checked('yes', $support_wp_hide_jetpack_threat_notice, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Jetpack Scan shows a red "Threat found" notice in the admin bar and a threat count in the menu to all administrators as soon as it detects a vulnerable plugin. Enabling this option hides both for all users. Jetpack scans and the alert emails to the account Jetpack is connected with are not affected.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_wpml_fix_rewritebase">'.esc_html__('WPML fix rewritebase', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_wpml_fix_rewritebase" name="support_wp_wpml_fix_rewritebase" value="yes" '.checked('yes', $support_wp_wpml_fix_rewritebase, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('WPML has a known issue where, when using a subdirectory for the main language, permalinks must be saved manually after each plugin update, otherwise 404 errors will occur. This optimization fixes the issue by providing the correction mentioned here: %1$s', 'support-wp'), '<code>https://wpml.org/faq/why-is-htaccess-getting-overwritten-with-the-language-folder-on-my-wpml-website/</code>').'</span></div>';
				echo '</div>';

				if(!is_multisite())
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_fluentsmtp_autogenerate_keys">'.esc_html__('Automatically create FluentSMTP encryption keys upon activation', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<input type="checkbox" id="support_wp_fluentsmtp_autogenerate_keys" name="support_wp_fluentsmtp_autogenerate_keys" value="yes" '.checked('yes', $support_wp_fluentsmtp_autogenerate_keys, false).'>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('As soon as FluentSMTP is activated on this website, the constants %1$s and %2$s are generated and added to %3$s automatically, provided they are not already defined.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_KEY</code>', '<code>FLUENTMAIL_ENCRYPT_SALT</code>', '<code>wp-config.php</code>').'</span></div>';
					echo '</div>';

					self::support_wp_fluentsmtp_generate_key_salt();
				}

			echo '</div>';
			
		echo '</div>';
	}

	/* ============================================================
	 * Tweaks actions – rendered as ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	function wp_ajax_support_wp_tweaks_fluent_smtp_key()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_tweaks_fluent_smtp_key', true);

		$constant = isset($_REQUEST['constant']) ? sanitize_text_field(wp_unslash($_REQUEST['constant'])) : '';
		$value = isset($_REQUEST['value']) ? sanitize_text_field(wp_unslash($_REQUEST['value'])) : '';

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$status = $supportWpHelper->put_into_wp_config($constant, $value);

			// delay of x seconds, because some hosters like hoststar metanet otherwise have problems displaying the constant
			sleep(3);

			echo '<h2>'.esc_html($constant).'</h2>';
			if($status === 'success')
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The wp-config.php file has been updated.', 'support-wp').'</div>';
			}
			else
			{
				echo $supportWpHelper->wp_config_error_notice();
			}
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-tweaks');
		}

		echo '<h2>'.esc_html__('Are you sure?', 'support-wp').'</h2>';
		echo '<p>'.sprintf(esc_html__('This will overwrite the current %1$s in the %2$s.', 'support-wp'), '<code>'.esc_html($constant).'</code>', '<code>wp-config.php</code>').'</p>';
		$supportWpHelper->modal_form_open('support_wp_tweaks_fluent_smtp_key', 'support_wp_tweaks_fluent_smtp_key', [
			'constant' => $constant,
			'value' => $value,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Yes, confirm', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function maybe_autogenerate_fluentsmtp_keys($plugin)
	{
		if($plugin !== 'fluent-smtp/fluent-smtp.php')
		{
			return;
		}

		$support_wp_fluentsmtp_autogenerate_keys = get_option('support_wp_fluentsmtp_autogenerate_keys');
		if($support_wp_fluentsmtp_autogenerate_keys !== 'yes')
		{
			return;
		}

		global $supportWpHelper;
		if(!isset($supportWpHelper) || !method_exists($supportWpHelper, 'put_into_wp_config'))
		{
			return;
		}

		// Never overwrite an existing key: put_into_wp_config() replaces the define() line
		// unconditionally, and rotating the key would invalidate stored SMTP credentials.
		if(!defined('FLUENTMAIL_ENCRYPT_KEY'))
		{
			$supportWpHelper->put_into_wp_config('FLUENTMAIL_ENCRYPT_KEY', 'generate_key_salt');
		}

		if(!defined('FLUENTMAIL_ENCRYPT_SALT'))
		{
			$supportWpHelper->put_into_wp_config('FLUENTMAIL_ENCRYPT_SALT', 'generate_key_salt');
		}
	}

	function admin_notice_fluentsmtp_missing_keys()
	{
		if(!current_user_can('manage_options'))
		{
			return;
		}

		$screen = get_current_screen();
		if(!$screen || $screen->id !== 'dashboard')
		{
			return;
		}

		$fluentsmtp_active = is_plugin_active('fluent-smtp/fluent-smtp.php') || is_plugin_active_for_network('fluent-smtp/fluent-smtp.php');
		if(!$fluentsmtp_active)
		{
			return;
		}

		if(defined('FLUENTMAIL_ENCRYPT_KEY') && defined('FLUENTMAIL_ENCRYPT_SALT'))
		{
			return;
		}

		echo '<div class="support-wp-notice support-wp-notice-warning">';
			echo '<strong>'.esc_html__('FluentSMTP encryption keys are missing', 'support-wp').'</strong><br>';
			echo '<span class="support-wp-description">'.sprintf(esc_html__('To avoid conflicts with WP Defender\'s "Update old security keys" recommendation, the constants %1$s and %2$s must be defined in %3$s.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_KEY</code>', '<code>FLUENTMAIL_ENCRYPT_SALT</code>', '<code>wp-config.php</code>').'</span><br>';
			echo '<span class="support-wp-description"><a href="'.esc_url($this->url.'#support-wp-tab-tweaks').'">'.esc_html__('Resolve in WP Supra settings', 'support-wp').'</a></span>';
		echo '</div>';
	}

	function support_wp_fluentsmtp_generate_key_salt()
    {
		global $supportWpHelper;

        echo '<div class="support-wp-settings-item">';
            echo '<div class="support-wp-settings-item-label">';
                echo '<label class="support-wp-label" for="support_wp_fluentsmtp_generate_key_salt">'.esc_html__('Creating keys to avoid conflicts between Fluent SMTP and WP Defender', 'support-wp').'</label>';
            echo '</div>';
            echo '<div class="support-wp-settings-item-input">';
                echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
                    $supportWpHelper->modal_trigger_button(sprintf(esc_html__('Key %s', 'support-wp'), defined('FLUENTMAIL_ENCRYPT_KEY') ? esc_html__('overwrite', 'support-wp') : esc_html__('create', 'support-wp')), 'support_wp_tweaks_fluent_smtp_key', 'support_wp_tweaks_fluent_smtp_key', 'button button-secondary', ['constant' => 'FLUENTMAIL_ENCRYPT_KEY', 'value' => 'generate_key_salt']);
                    $supportWpHelper->modal_trigger_button(sprintf(esc_html__('Salt %s', 'support-wp'), defined('FLUENTMAIL_ENCRYPT_SALT') ? esc_html__('overwrite', 'support-wp') : esc_html__('create', 'support-wp')), 'support_wp_tweaks_fluent_smtp_key', 'support_wp_tweaks_fluent_smtp_key', 'button button-secondary', ['constant' => 'FLUENTMAIL_ENCRYPT_SALT', 'value' => 'generate_key_salt']);
                echo '</div>';
            echo '</div>';
			echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(esc_html__('To avoid conflicts with WP Defender\'s "Update old security keys" recommendation, the constants %1$s and %2$s must be defined. Caution: Existing keys will be overwritten if the buttons are pressed repeatedly, which will invalidate stored passwords in Fluent SMTP.', 'support-wp'), '<code>FLUENTMAIL_ENCRYPT_KEY</code>', '<code>FLUENTMAIL_ENCRYPT_SALT</code>').'</span></div>';
        echo '</div>';
    }

	function admin_print_styles_white_separator()
	{
		$support_wp_admin_white_separator = get_option('support_wp_admin_white_separator');
		if($support_wp_admin_white_separator === 'yes')
		{
			echo '<style type="text/css">';
				echo '#adminmenu > li.wp-menu-separator { background:rgba(255,255,255,0.25) !important; height:1px !important; margin:10px !important; }';
				echo '#adminmenu > li.wp-menu-separator.separator-croco { height:1px !important; }';
				echo '#adminmenu > li.wp-menu-separator.separator-croco::before { display:none !important; }';
			echo '</style>';
		}
	}

	function admin_print_styles_hide_formidable_inbox_count()
	{
		$support_wp_hide_formidable_inbox_count = get_option('support_wp_hide_formidable_inbox_count');
		if($support_wp_hide_formidable_inbox_count === 'yes')
		{
			echo '<style type="text/css">';
				echo '#adminmenu > li.toplevel_page_formidable .frm_inbox_count { display:none !important; }';
			echo '</style>';
		}
	}

	// Runs right before rendering, so the node is gone no matter at which
	// admin_bar_menu priority Novamira adds it (#wp-admin-bar-novamira-mcp-status)
	function admin_bar_remove_novamira_mcp_status()
	{
		global $wp_admin_bar;

		if(is_object($wp_admin_bar))
		{
			$wp_admin_bar->remove_node('novamira-mcp-status');
		}
	}

	// #wp-admin-bar-jetpack-scan-notice, added by jetpack/modules/scan/class-admin-bar-notice.php
	function admin_bar_remove_jetpack_scan_notice()
	{
		global $wp_admin_bar;

		if(is_object($wp_admin_bar))
		{
			$wp_admin_bar->remove_node('jetpack-scan-notice');
		}
	}

	// the script only fetches the threat count to fill the (now removed) admin bar node
	function dequeue_jetpack_scan_notice_script()
	{
		wp_dequeue_script('jetpack-scan-show-notice');
	}

	function custom_admin_bar_color()
	{
		// Überprüfen, ob der Benutzer eingeloggt ist und die Adminbar angezeigt wird
		if(is_user_logged_in() && is_admin_bar_showing())
		{
			$support_wp_admin_color_adminbar_frontend = get_option('support_wp_admin_color_adminbar_frontend');
			if($support_wp_admin_color_adminbar_frontend === 'yes')
			{
				$user_id = get_current_user_id();
				$color_scheme = get_user_option('admin_color', $user_id);
		
				// Wenn die Option gesetzt ist, eine Klasse hinzufügen
				if($color_scheme === 'sunrise') { echo '<style>#wpadminbar { background-color:#CF4944; }</style>'; }
				else if($color_scheme === 'ocean') { echo '<style>#wpadminbar { background-color:#738E96; }</style>'; }
				else if($color_scheme === 'midnight') { echo '<style>#wpadminbar { background-color:#363B3F; }</style>'; }
				else if($color_scheme === 'ectoplasm') { echo '<style>#wpadminbar { background-color:#523F6D; }</style>'; }
				else if($color_scheme === 'coffee') { echo '<style>#wpadminbar { background-color:#59524C; }</style>'; }
				else if($color_scheme === 'blue') { echo '<style>#wpadminbar { background-color:#52ACCC; }</style>'; }
				else if($color_scheme === 'modern') { echo '<style>#wpadminbar { background-color:#1E1E1E; }</style>'; }
				else if($color_scheme === 'light') { echo '<style>
					#wpadminbar { background-color:#E5E5E5; }
					#wpadminbar .ab-icon, #wpadminbar .ab-icon:before, #wpadminbar .ab-item:after, #wpadminbar .ab-item:before { color:#999999; }
					#wpadminbar .ab-item,#wpadminbar a.ab-item, #wpadminbar>#wp-toolbar span.ab-label, #wpadminbar>#wp-toolbar span.noticon { color:#333333; }
				</style>'; }
			}
		}
	}

	function login_headerurl_change($url)
	{
		$support_wp_admin_login_homepage = get_option('support_wp_admin_login_homepage');
		if($support_wp_admin_login_homepage === 'yes')
		{
			$url = home_url();
		}
		
		return $url;
	}

	function login_head_logo_change()
	{
		$support_wp_admin_login_logo = get_option('support_wp_admin_login_logo');
		if($support_wp_admin_login_logo === 'yes')
		{
			$logo_url = SUPPORT_WP_URL.'/assets/images/login_logo.webp';
			echo '<style type="text/css">';
				echo '#login h1 a, .login h1 a { background-image:url(\''.esc_url($logo_url).'\'); display:flex; width:100px; height:100px; background-size:100px 100px; background-repeat:no-repeat; }';
			echo '</style>';
		}
	}
	
	public function disable_author_pages()
	{
		if(is_author())
		{
			// let WordPress treat the author archive as if it did not exist, instead of redirecting to it
			global $wp_query;
			$wp_query->set_404();
			status_header(404);
			nocache_headers();
		}
	}

	public function filter_wp_sitemaps_remove_users_provider($provider, $name)
	{
		if($name === 'users')
		{
			return false;
		}

		return $provider;
	}

	public function improve_admin_search_relevance($clauses, $query)
	{
		global $wpdb, $pagenow;

		// only touch the main query of the admin list tables (posts, pages, products, ...)
		if(!is_admin() || $pagenow !== 'edit.php' || !$query->is_main_query())
		{
			return $clauses;
		}

		$search_term = trim((string) $query->get('s'));
		if($search_term === '')
		{
			return $clauses;
		}

		$like_prefix = $wpdb->esc_like($search_term).'%';
		$like_anywhere = '%'.$wpdb->esc_like($search_term).'%';

		// rank an exact title match first, then a title starting with the term, then a title containing it anywhere,
		// then a match only found in the content, everything else (e.g. excerpt) keeps the lowest priority
		$relevance = $wpdb->prepare(
			"(CASE
				WHEN {$wpdb->posts}.post_title = %s THEN 1
				WHEN {$wpdb->posts}.post_title LIKE %s THEN 2
				WHEN {$wpdb->posts}.post_title LIKE %s THEN 3
				WHEN {$wpdb->posts}.post_content LIKE %s THEN 4
				ELSE 5
			END)",
			$search_term,
			$like_prefix,
			$like_anywhere,
			$like_anywhere
		);

		$clauses['orderby'] = $relevance.' ASC'.(!empty($clauses['orderby']) ? ', '.$clauses['orderby'] : '');

		return $clauses;
	}

	public function disable_recent_comments_widget()
	{
		unregister_widget('WP_Widget_Recent_Comments');
		add_filter('show_recent_comments_widget_style', '__return_false');	
	}
	
	public function filter_gutenberg_blocks()
	{
		wp_enqueue_script('support-wp-disable-comments', SUPPORT_WP_URL.'/assets/js/disable-comments.js', [], SUPPORT_WP_VERSION, true);
	}
	
	public function filter_wp_headers_remove_pingback($headers)
	{
		unset($headers['X-Pingback']);
		return $headers;
	}
	
	public function filter_query_comment_feed()
	{
		if(is_comment_feed())
		{
			wp_die(esc_html__('Comments are closed.', 'support-wp'), '', ['response' => 403]);
		}
	}
	
	public function filter_admin_bar_remove_comment_links()
	{
		if(is_admin_bar_showing())
		{
			remove_action('admin_bar_menu', 'wp_admin_bar_comments_menu', 60);
			if(is_multisite())
			{
				add_action('admin_bar_menu', [$this, 'remove_network_comment_links'], 500);
			}
		}
	}
	
	public function remove_network_comment_links($wp_admin_bar)
	{
		$network_active_plugins = (array) get_site_option('active_sitewide_plugins', []);
		$network_active = isset($network_active_plugins[plugin_basename(SUPPORT_WP_DIR.'/support-wp.php')]);

		if($network_active && is_user_logged_in())
		{
			foreach((array) $wp_admin_bar->user->blogs as $blog)
			{
				$wp_admin_bar->remove_menu('blog-'.$blog->userblog_id.'-c');
			}
		}
		else
		{
			// We have no way to know whether the plugin is active on other sites, so only remove this one.
			$wp_admin_bar->remove_menu('blog-'.get_current_blog_id().'-c');
		}
	}
	
	public function filter_rest_endpoints_remove_comments($endpoints)
	{
		if(isset($endpoints['comments']))
		{
			unset($endpoints['comments']);
		}
		
		if(isset($endpoints['/wp/v2/comments']))
		{
			unset($endpoints['/wp/v2/comments']);
		}
		
		if(isset($endpoints['/wp/v2/comments/(?P<id>[\d]+)']))
		{
			unset($endpoints['/wp/v2/comments/(?P<id>[\d]+)']);
		}
		
		return $endpoints;
	}
	
	public function disable_xmlrc_comments($methods)
	{
		unset($methods['wp.newComment']);

		return $methods;
	}

	public function disable_xmlrpc_pingbacks($methods)
	{
		unset($methods['pingback.ping']);
		unset($methods['pingback.extensions.getPingbacks']);

		return $methods;
	}

	public function disable_rest_api_comments($prepared_comment, $request)
	{
		// returning nothing here would let core insert an empty comment
		return new WP_Error('rest_comment_closed', esc_html__('Comments are closed.', 'support-wp'), ['status' => 403]);
	}
	
	public function filter_admin_menu_remove_comments()
	{
		global $pagenow;

		if($pagenow == 'comment.php' || $pagenow == 'edit-comments.php')
		{
			wp_die(esc_html__('Comments are closed.', 'support-wp'), '', ['response' => 403]);
		}
		remove_menu_page('edit-comments.php');

		if(!defined('DISABLE_COMMENTS_ALLOW_DISCUSSION_SETTINGS') || DISABLE_COMMENTS_ALLOW_DISCUSSION_SETTINGS !== true)
		{
			if($pagenow == 'options-discussion.php')
			{
				wp_die(esc_html__('Comments are closed.', 'support-wp'), '', ['response' => 403]);
			}
			remove_submenu_page('tools.php', 'options-discussion.php');
		}
	}

	public function filter_dashboard_remove_recent_comments_box()
	{
		remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');
	}

	public function admin_css_hide_html_leftover()
	{
		echo '<style type="text/css">';
			echo '#dashboard_right_now .comment-count,';
			echo '#dashboard_right_now .comment-mod-count,';
			echo '#latest-comments,';
			echo '#welcome-panel .welcome-comments,';
			echo '.user-comment-shortcuts-wrap { display: none !important; }';
		echo '</style>';
	}
	
	public function check_comment_template()
	{
		if(is_singular())
		{
			if(!defined('DISABLE_COMMENTS_REMOVE_COMMENTS_TEMPLATE') || DISABLE_COMMENTS_REMOVE_COMMENTS_TEMPLATE == true)
			{
				// Return empty comments template
				add_filter('comments_template', [$this, 'dummy_comments_template'], 20);
			}
			
			// Remove comment-reply script for themes that include it indiscriminately.
			wp_deregister_script('comment-reply');
			
			// feed_links_extra inserts a comments RSS link.
			remove_action('wp_head', 'feed_links_extra', 3);
		}
	}

	public function dummy_comments_template()
	{
		return SUPPORT_WP_DIR.'/assets/templates/comments.php';
	}
	
	function support_wp_smush_formidable_fix_permissions($attachment_id)
	{
		if(is_plugin_active('formidable/formidable.php') || is_plugin_active_for_network('formidable/formidable.php'))
		{
			$support_wp_smush_formidable_fix_permissions = get_option('support_wp_smush_formidable_fix_permissions');
			if($support_wp_smush_formidable_fix_permissions === 'yes')
			{
				$media_item = \Smush\Core\Media\Media_Item_Cache::get_instance()->get($attachment_id);
				$main_file_path = $media_item->get_main_size()->get_file_path();
				if(strpos($main_file_path, 'formidable'))
				{
					$media_item->get_errors()->add('permission_denied', 'Permission denied');
				}
			}
		}
	}

	function support_wp_wpml_fix_rewritebase($rules)
	{
		if(class_exists('SitePress'))
		{
			$home_root = parse_url(home_url());
			if(isset($home_root['path']))
			{
				$home_root = trailingslashit($home_root['path']);
			}
			else
			{
				$home_root = '/';
			}
		
			$wpml_root = parse_url(get_option('home'));
			if(isset($wpml_root['path']))
			{
				$wpml_root = trailingslashit($wpml_root['path']);
			}
			else 
			{
				$wpml_root = '/';
			}
		
			$rules = str_replace("RewriteBase $home_root", "RewriteBase $wpml_root", $rules);
			$rules = str_replace("RewriteRule.$home_root", "RewriteRule.$wpml_root", $rules);
		}
	
		return $rules;
	}

	function hide_mailpoet_cron_notice()
	{
		if(is_plugin_active('mailpoet/mailpoet.php') || is_plugin_active_for_network('mailpoet/mailpoet.php'))
		{
			$translated_notice = __('WordPress built-in cron is disabled with the DISABLE_WP_CRON constant on your website, this prevents MailPoet sending from working. Please enable WordPress built-in cron or choose a different cron method in MailPoet Settings.', 'mailpoet');

			$support_wp_hide_mailpoet_cron_error = get_option('support_wp_hide_mailpoet_cron_error');
			if($support_wp_hide_mailpoet_cron_error === 'yes')
			{
				global $wp_filter;
				if(isset($wp_filter['admin_notices']))
				{
					foreach($wp_filter['admin_notices']->callbacks as $priority => $hooks)
					{
						foreach($hooks as $hook => $details)
						{
							if(is_string($details['function']) && strpos($details['function'], $translated_notice) !== false)
							{
								remove_action('admin_notices', $details['function'], $priority);
							}
						}
					}
				}
			}
		}
	}

}
