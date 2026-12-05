<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_MEDIA
{
	private string $url = '';

	public function __construct()
	{
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		// additional tab to only show wp trash in multisite network and not in single settings
		if(is_multisite())
		{
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 8);
			add_action('support_wp_multisite_settings_tab_media', [$this, 'support_wp_settings_tab_media_multisite'], 1);
		}

		// add options & settings (wp_attachment_pages_enabled is a per-site core
		// WP option, so this runs regardless of is_multisite() – it must also be
		// registered/saveable on an individual subsite's own settings page)
		add_action('admin_init', [$this, 'admin_init_register_settings']);
		add_filter('support_wp_options', [$this, 'support_wp_options']);

		// add tab
		add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 11);
		add_action('support_wp_settings_tab_media', [$this, 'support_wp_settings_tab_media'], 1);
		add_filter('support_wp_settings_tab_groups', function($groups) { $groups['media'] = 'support_wp_settings_media'; return $groups; });

		// MEDIA_TRASH toggle runs as an ajax modal (single + multisite)
		add_action('wp_ajax_support_wp_media_update_wp_config', [$this, 'wp_ajax_support_wp_media_update_wp_config']);
	}

	function admin_init_register_settings()
	{
		// wp_attachment_pages_enabled is WordPress core's own option (no UI in
		// core – toggled via code/wp-cli); disabling it redirects attachment
		// pages to the file itself instead of rendering a thin, mostly useless page
		register_setting('support_wp_settings_media', 'wp_attachment_pages_enabled', [
			'sanitize_callback' => function($value) { return ($value === '1') ? '1' : '0'; },
		]);
	}

	function support_wp_options($options)
	{
		$options['wp_attachment_pages_enabled'] = '1';

		return $options;
	}

	function support_wp_tabs($tabs)
	{
		$tabs['media'] = esc_html__('Media', 'support-wp');

		return $tabs;
	}
	
	function support_wp_settings_tab_media_multisite()
	{
		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Media', 'support-wp').'</h2>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Upload Information', 'support-wp').'</h3>';
				self::support_wp_upload_information();
			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Trash for media', 'support-wp').'</h3>';
				self::support_wp_media_trash();
			echo '</div>';
			
		echo '</div>';
	}

	function support_wp_settings_tab_media()
	{
		global $supportWpHelper;

		$wp_attachment_pages_enabled = (string) get_option('wp_attachment_pages_enabled', '1');

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Media', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Attachment pages', 'support-wp').'</h3>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="wp_attachment_pages_enabled">'.esc_html__('Enable attachment pages?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="hidden" name="wp_attachment_pages_enabled" value="0">';
						echo '<input type="checkbox" id="wp_attachment_pages_enabled" name="wp_attachment_pages_enabled" value="1" '.checked('1', $wp_attachment_pages_enabled, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('By default, WordPress creates a separate page for every media attachment (image, document, ...). These pages rarely contain useful content and can hurt SEO through thin, duplicate-looking content. Disabling this redirects attachment pages straight to the file itself instead of rendering a page for them. Note: since WordPress 6.4, freshly installed websites already have this disabled by default; websites upgraded from an older version keep it enabled unless changed here.', 'support-wp').'</span></div>';
				echo '</div>';

			echo '</div>';

			if(!is_multisite())
			{
				echo '<div class="support-wp-settings-section">';
					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Upload Information', 'support-wp').'</h3>';
					self::support_wp_upload_information();
				echo '</div>';

				echo '<div class="support-wp-settings-section">';
					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Trash for media', 'support-wp').'</h3>';
					self::support_wp_media_trash();
				echo '</div>';
			}

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WordPress thumbnail sizes', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Width', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Height', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Crop', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						$thumbnail_sizes = wp_get_registered_image_subsizes();
						if(isset($thumbnail_sizes) && is_array($thumbnail_sizes) && count($thumbnail_sizes) > 0)
						{
							foreach($thumbnail_sizes as $thumbnail_size_name => $thumbnail_size)
							{
								echo '<tr>';
									echo '<td>'.esc_html($thumbnail_size_name).'</td>';
									echo '<td>'.esc_html($thumbnail_size['width']).'</td>';
									echo '<td>'.esc_html($thumbnail_size['height']).'</td>';
									echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(isset($thumbnail_size['crop']) && $thumbnail_size['crop'] !== false ? 'yes-alt' : 'marker').'"></span> '.(isset($thumbnail_size['crop']) && $thumbnail_size['crop'] !== false ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
								echo '</tr>';		
							}
						}
					echo '</tbody>';
				echo '</table>';

			echo '</div>';
			
		echo '</div>';
	}

	function support_wp_media_trash()
	{
		global $supportWpHelper;

		echo '<table class="widefat striped rounded">';
			echo '<thead>';
				echo '<tr>';
					echo '<th style="width:350px"><strong>'.esc_html__('Constant', 'support-wp').'</strong></th>';
					echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
				echo '</tr>';
			echo '</thead>';
			echo '<tbody>';
				echo '<tr>';
					echo '<td>'.esc_html__('MEDIA_TRASH', 'support-wp').'</td>';
					echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(defined('MEDIA_TRASH') && MEDIA_TRASH === true ? 'yes-alt' : 'marker').'"></span> '.(defined('MEDIA_TRASH') && MEDIA_TRASH === true ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
					echo '<td>';
						echo sprintf(esc_html__('The constant %1$s is used to enable a recycle bin function for media files. If %2$s is enabled, media files such as images, videos, and documents are temporarily moved to the recycle bin instead of being deleted immediately.', 'support-wp'),
							'<code>'.esc_html__('MEDIA_TRASH', 'support-wp').'</code>',
							'<code>'.esc_html__('MEDIA_TRASH', 'support-wp').'</code>'
						);
					echo '</td>';
					echo '<td>';
						echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
							$media_trash_on = defined('MEDIA_TRASH') && MEDIA_TRASH === true;
							$supportWpHelper->modal_trigger_button(
								$media_trash_on ? esc_html__('Disable', 'support-wp') : esc_html__('Enable', 'support-wp'),
								'support_wp_media_update_wp_config', 'support_wp_media_update_wp_config',
								'button button-secondary',
								['constant' => 'MEDIA_TRASH', 'value' => $media_trash_on ? 'false' : 'true']
							);
						echo '</div>';
					echo '</td>';
				echo '</tr>';
			echo '</tbody>';
		echo '</table>';
	}

	function support_wp_upload_information()
	{
		$file_uploads = ini_get('file_uploads');
		$post_max_size = ini_get('post_max_size');
		$upload_max_size = ini_get('upload_max_filesize');
		$max_file_uploads = ini_get('max_file_uploads');

		// Inline-Konvertierung (ohne zusätzliche Funktion)
		$convert_to_bytes = function($value)
		{
			$value = trim($value);
			$last = strtolower(substr($value, -1));
			$num = (int)$value;

			switch($last)
			{
				case 'g': $num *= 1024;
				case 'm': $num *= 1024;
				case 'k': $num *= 1024;
			}
			return $num;
		};

		$effective_max = min($convert_to_bytes($post_max_size), $convert_to_bytes($upload_max_size));

		echo '<table class="widefat striped rounded">';
			echo '<thead>';
				echo '<tr>';
					echo '<th style="width:350px"><strong>'.esc_html__('Information', 'support-wp').'</strong></th>';
					echo '<th style="width:200px"><strong>'.esc_html__('Value', 'support-wp').'</strong></th>';
					echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
				echo '</tr>';
			echo '</thead>';
			echo '<tbody>';
				echo '<tr>';
					echo '<td>'.esc_html__('File Uploads', 'support-wp').'</td>';
					echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($file_uploads ? 'yes-alt' : 'marker').'"></span> '.($file_uploads ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
					echo '<td>'.esc_html__('Indicates whether PHP allows file uploads.', 'support-wp').'</td>';
					echo '<td></td>';
				echo '</tr>';
				echo '<tr>';
					echo '<td>'.esc_html__('Max POST Size', 'support-wp').'</td>';
					echo '<td>'.$post_max_size.'</td>';
					echo '<td>'.esc_html__('Maximum size of POST requests (php.ini: post_max_size).', 'support-wp').'</td>';
					echo '<td></td>';
				echo '</tr>';
				echo '<tr>';
					echo '<td>'.esc_html__('Max Upload Filesize', 'support-wp').'</td>';
					echo '<td>'.$upload_max_size.'</td>';
					echo '<td>'.esc_html__('Maximum size of an uploaded file (php.ini: upload_max_filesize).', 'support-wp').'</td>';
					echo '<td></td>';
				echo '</tr>';
				echo '<tr>';
					echo '<td>'.esc_html__('Effective Upload Limit', 'support-wp').'</td>';
					echo '<td>'.size_format($effective_max).'</td>';
					echo '<td>'.esc_html__('The real limit is the lower value of post_max_size and upload_max_filesize.', 'support-wp').'</td>';
					echo '<td></td>';
				echo '</tr>';
				echo '<tr>';
					echo '<td>'.esc_html__('Max Concurrent Uploads', 'support-wp').'</td>';
					echo '<td>'.$max_file_uploads.'</td>';
					echo '<td>'.esc_html__('Maximum number of files that can be uploaded in one request (php.ini: max_file_uploads).', 'support-wp').'</td>';
					echo '<td></td>';
				echo '</tr>';
			echo '</tbody>';
		echo '</table>';
	}

	function wp_ajax_support_wp_media_update_wp_config()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_media_update_wp_config', true);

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
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-media');
		}

		echo '<h2>'.esc_html($constant).'</h2>';
		echo '<p>'.sprintf(esc_html__('This sets the constant %1$s to %2$s in %3$s.', 'support-wp'), '<code>'.esc_html($constant).'</code>', '<code>'.esc_html($value).'</code>', '<code>wp-config.php</code>').'</p>';
		$supportWpHelper->modal_form_open('support_wp_media_update_wp_config', 'support_wp_media_update_wp_config', [
			'constant' => $constant,
			'value' => $value,
		]);
		$supportWpHelper->modal_form_buttons(($value === 'true') ? esc_html__('Enable', 'support-wp') : esc_html__('Disable', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}
}