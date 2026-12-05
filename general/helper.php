<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_HELPER
{
	public string $success_message = 'no';

	// line(s) to add/remove manually after a failed wp-config.php write, see wp_config_error_notice()
	private array $wp_config_manual = [];
	
	public function __construct()
	{
		add_action('load-settings_page_support_wp', [$this, 'support_wp_redirect_after_save']);
	}

	function support_wp_redirect_after_save()
	{
		if(get_option('support_wp_redirect_after_save'))
		{
			delete_option('support_wp_redirect_after_save');

			// delay of x seconds, because some hosters like hoststar metanet otherwise have problems displaying the constant after the redirect
			sleep(3);

			$redirect = add_query_arg(['page' => 'support_wp'], admin_url('tools.php'));
        	wp_safe_redirect($redirect);
			exit;
		}
	}

	// cache
	public function wp_cache_get($key)
	{
		$key_unique = $key.'-'.get_current_blog_id();
		if(wp_using_ext_object_cache())
		{
			$cached_value = wp_cache_get($key_unique, 'support-wp');
			if($cached_value)
			{
				//echo '<span style="font-size:0.6rem">from object cache: '.esc_html($key_unique).'</span>';
				return $cached_value;
			}
		}
		
		return false;
	}
	
	public function wp_cache_set($key, $value, $ttl=300)
	{
		$key_unique = $key.'-'.get_current_blog_id();
		if(wp_using_ext_object_cache())
		{
			//echo '<span style="font-size:0.6rem">set object cache: '.esc_html($key_unique).'</span>';
			wp_cache_set($key_unique, $value, 'support-wp', $ttl);
		}
	}
	
	public function wp_cache_delete($key)
	{
		$key_unique = $key.'-'.get_current_blog_id();
		if(wp_using_ext_object_cache())
		{
			//echo '<span style="font-size:0.6rem">delete object cache: '.esc_html($key_unique).'</span>';
			wp_cache_delete($key_unique, 'support-wp');
		}
	}
	
	public function settings_tab_form_open($group, $tab)
	{
		$base = admin_url('tools.php?page=support_wp');

		echo '<form method="post" action="'.esc_url(admin_url('options.php')).'">';
			settings_fields($group);
			echo '<input type="hidden" name="_wp_http_referer" value="'.esc_url($base.'&tab='.$tab).'#support-wp-tab-'.esc_attr($tab).'">';
	}

	public function settings_tab_form_close($tab)
	{
		$cancel_url = admin_url('tools.php?page=support_wp&tab='.$tab).'#support-wp-tab-'.$tab;

		echo '<div class="support-wp-submit">';
			submit_button(__('Save Changes', 'support-wp'), 'primary', 'submit', false);
			echo '<a href="'.esc_url($cancel_url).'" class="button button-secondary support-wp-cancel-button">'.esc_html__('Cancel', 'support-wp').'</a>';
		echo '</div>';
		echo '</form>';
	}

	public function multisite_settings_tab_form_open($nonce_action, $tab)
	{
		echo '<form method="post" action="'.esc_url(network_admin_url('admin.php?page=support_wp_multisite')).'">';
			wp_nonce_field($nonce_action, '_support_wp_nonce');
			echo '<input type="hidden" name="page" value="support_wp_multisite">';
			echo '<input type="hidden" name="support_wp_saved_tab" value="'.esc_attr($tab).'">';
	}

	public function multisite_settings_tab_form_close($tab)
	{
		$cancel_url = network_admin_url('admin.php?page=support_wp_multisite').'#support-wp-tab-'.$tab;

		echo '<div class="support-wp-submit">';
			submit_button(__('Save Changes', 'support-wp'), 'primary', 'submit', false);
			echo '<a href="'.esc_url($cancel_url).'" class="button button-secondary support-wp-cancel-button">'.esc_html__('Cancel', 'support-wp').'</a>';
		echo '</div>';
		echo '</form>';
	}

	public function modal_die($html, $refresh = null)
	{
		wp_die(wp_json_encode([
			'data' => $html,
			'refresh' => ($refresh !== null && $refresh !== '') ? $refresh : null,
		]));
	}

	public function required_capability($network_impact = false)
	{
		if(is_multisite() && ($network_impact || is_network_admin() || (isset($_REQUEST['context']) && $_REQUEST['context'] === 'multisite')))
		{
			return 'manage_network_options';
		}

		return 'manage_options';
	}

	public function modal_guard($nonce_action, $network_impact = false)
	{
		if(!current_user_can($this->required_capability($network_impact))
			|| !isset($_REQUEST['_support_wp_nonce'])
			|| !wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), $nonce_action))
		{
			$this->modal_die('<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This action could not be completed. Please reload the page and try again.', 'support-wp').'</div>');
		}
	}

	public function modal_is_submit()
	{
		return isset($_REQUEST['step']) && $_REQUEST['step'] === 'submit';
	}

	public function modal_form_open($ajax_action, $nonce_action, $hidden = [])
	{
		echo '<form method="post" data-support-wp-modal-form>';
			echo '<input type="hidden" name="action" value="'.esc_attr($ajax_action).'">';
			echo '<input type="hidden" name="step" value="submit">';
			echo '<input type="hidden" name="_support_wp_nonce" value="'.esc_attr(wp_create_nonce($nonce_action)).'">';
			
			// keep the network-admin context across the submit step (see support-wp.php)
			if(is_network_admin())
			{
				echo '<input type="hidden" name="context" value="multisite">';
			}
			foreach($hidden as $name => $value)
			{
				if(is_array($value))
				{
					foreach($value as $item)
					{
						echo '<input type="hidden" name="'.esc_attr($name).'[]" value="'.esc_attr($item).'">';
					}
				}
				else
				{
					echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
				}
			}
	}

	public function modal_form_buttons($submit_label, $cancel_label = '')
	{
		echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
			echo '<button type="submit" class="button button-primary">'.esc_html($submit_label).'</button>';
			echo '<button type="button" class="button button-secondary" data-support-wp-modal-close>'.esc_html($cancel_label !== '' ? $cancel_label : __('Cancel', 'support-wp')).'</button>';
		echo '</div>';
		echo '</form>';
	}

	public function modal_finish($html, $refresh = null)
	{
		if(strpos((string) $html, 'data-support-wp-modal-form') !== false)
		{
			$this->modal_die($html);
		}

		$tab = '*';
		if(is_string($refresh) && strpos($refresh, '#support-wp-tab-') === 0)
		{
			$tab = substr($refresh, strlen('#support-wp-tab-'));
		}

		$this->stash_notice($html, $tab);

		wp_die(wp_json_encode([
			'data' => null,
			'refresh' => ($refresh !== null && $refresh !== '') ? $refresh : null,
		]));
	}

	// Shown once at the top of $tab ('*' = any tab) the next time it renders
	public function stash_notice($html, $tab = '*')
	{
		set_transient('support_wp_modal_notice_'.get_current_user_id(), [
			'tab' => $tab,
			'html' => (string) $html,
		], 2 * MINUTE_IN_SECONDS);
	}

	public function modal_take_pending_notice($tab = '')
	{
		$key = 'support_wp_modal_notice_'.get_current_user_id();
		$stash = get_transient($key);

		if(!is_array($stash) || !isset($stash['html']))
		{
			return '';
		}

		if($stash['tab'] !== '*' && $tab !== '' && $stash['tab'] !== $tab)
		{
			return '';
		}

		delete_transient($key);

		return (string) $stash['html'];
	}

	public function modal_trigger_button($label, $ajax_action, $nonce_action, $classes = 'button button-secondary', $extra = [], $wide = false)
	{
		$payload = array_merge([
			'action' => $ajax_action,
			'_support_wp_nonce' => wp_create_nonce($nonce_action),
		], $extra);

		// keep the network-admin context so the modal endpoint resolves the right tables/URLs
		if(is_network_admin())
		{
			$payload['context'] = 'multisite';
		}

		echo '<button type="button" class="'.esc_attr($classes).'"'.($wide ? ' data-support-wp-modal-wide="1"' : '').' data-support-wp-modal data-support-wp-attributes=\''.esc_attr(wp_json_encode($payload)).'\'>'.esc_html($label).'</button>';
	}

	public function modal_bulk_trigger_button($label, $ajax_action, $nonce_action, $bulk_source, $bulk_key, $classes = 'button button-secondary', $extra = [])
	{
		$payload = array_merge([
			'action' => $ajax_action,
			'_support_wp_nonce' => wp_create_nonce($nonce_action),
		], $extra);

		// keep the network-admin context so the modal endpoint resolves the right tables/URLs
		if(is_network_admin())
		{
			$payload['context'] = 'multisite';
		}

		echo '<button type="button" class="'.esc_attr($classes).'" disabled data-support-wp-modal data-support-wp-bulk-source="'.esc_attr($bulk_source).'" data-support-wp-bulk-key="'.esc_attr($bulk_key).'" data-support-wp-attributes=\''.esc_attr(wp_json_encode($payload)).'\'>'.esc_html($label).'</button>';
	}

	public function modal_bulk_request_values($key)
	{
		$values = isset($_REQUEST[$key]) && is_array($_REQUEST[$key]) ? wp_unslash($_REQUEST[$key]) : [];

		$values = array_map('sanitize_text_field', $values);
		$values = array_filter($values, function($value) { return $value !== ''; });

		return array_values(array_unique($values));
	}

	public function bsize($s)
	{
		foreach(['','K','M','G','T'] as $k)
		{
			if($s < 1024) { break; }
			$s/=1024;
		}

		return sprintf('%1$s%2$sB', round($s), $k);
	}

	public function nsize($s)
	{
		$s = (float) $s;

		foreach(['','K','M','B'] as $k)
		{
			if(abs($s) < 1000) { break; }
			$s/=1000;
		}

		return sprintf('%1$s%2$s', $k === '' ? number_format_i18n($s) : number_format_i18n($s, 1), $k);
	}

	function memory_limit_in_bytes($string, $red, $orange)
	{
		$bytes = intval(preg_replace_callback('/(\-?\d+)(.?)/', function ($m) {
			return $m[1] * pow(1024, strpos('BKMG', $m[2]));
		}, strtoupper($string)));
		
		if($bytes < ($red*1024*1024))
		{
			return [
				'bytes' => $bytes,
				'class' => 'support-wp-tag support-wp-tag-red'
			];
		}
		else if($bytes < ($orange*1024*1024))
		{
			return [
				'bytes' => $bytes,
				'class' => 'support-wp-tag support-wp-tag-orange'
			];
		}
		
		return [
			'bytes' => $bytes,
			'class' => 'support-wp-tag'
		];
	}
	
	public function interval($interval)
	{
		$matches = [
			'60' => esc_html__('every minute', 'support-wp'),
			'120' => esc_html__('every 2 minutes', 'support-wp'),
			'300' => esc_html__('every 5 minutes', 'support-wp'),
			'900' => esc_html__('every 15 minutes', 'support-wp'),
			'1800' => esc_html__('every 30 minutes', 'support-wp'),
			'3600' => esc_html__('every hour', 'support-wp'),
			'43200' => esc_html__('every 12 hours', 'support-wp'),
			'86400' => esc_html__('every day', 'support-wp'),
			'604800' => esc_html__('every week', 'support-wp'),
			'1209600' => esc_html__('every 14 days', 'support-wp'),
			'1296000' => esc_html__('every 15 days', 'support-wp'),
			'2592000' => esc_html__('every month', 'support-wp'),
		];
		
		if(isset($matches[$interval]))
		{
			return $matches[$interval];
		}
		
		return sprintf(esc_html__('every %s seconds', 'support-wp'),
			esc_html($interval)
		);
	}
	
	public function populate_callback($callback)
	{
		$action = [];

		if(is_array($callback['function']))
		{
			if(is_object($callback['function'][0]))
			{
				$class  = get_class($callback['function'][0]);
				$access = '->';
			}
			else
			{
				$class  = $callback['function'][0];
				$access = '::';
			}

			$action['name'] = $class.$access.$callback['function'][1].'()';
		}
		elseif(is_object($callback['function']))
		{
			if(is_a($callback['function'], 'Closure'))
			{
				$action['name'] = 'Closure';
			}
			else
			{
				$class = get_class($callback['function']);

				$action['name'] = $class.'->__invoke()';
			}
		}
		else
		{
			$action['name'] = $callback['function'].'()';
		}

		return $action;
	}
	
	public function put_into_wp_config($constant, $value)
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
		
		$status = 'error';
		
		$allowed_constants = [
			'WP_DEBUG','WP_DEBUG_DISPLAY','WP_DEBUG_LOG','WP_MEMORY_LIMIT','WP_MAX_MEMORY_LIMIT',
			'DISABLE_WP_CRON','SCRIPT_DEBUG','MEDIA_TRASH','SAVEQUERIES','WP_ALLOW_REPAIR',
			'FLUENTMAIL_ENCRYPT_SALT','FLUENTMAIL_ENCRYPT_KEY','SUPPORT_WP_MAINTENANCE_MODE',
			'WP_POST_REVISIONS','WPSUPRA_JWT_ENCRYPTION_KEY','WP_ENVIRONMENT_TYPE'];
		$allowed_boolean = ['true','false'];
		$allowed_strings = ['512M','1024M','2048M'];
		$allowed_functions = ['generate_key_salt'];
		// WP_ENVIRONMENT_TYPE only, set with the website mode (see SUPPORT_WP_SITE_MODE)
		$allowed_environment_types = ['production', 'staging', 'development'];
		$wpsupra_jwt_key_pattern = '/^[A-Za-z0-9!@#$%^&*()\\-_ \\[\\]{}<>~`+=,.;:\\/|?]{64}$/';

		// Normalisierung: echte Booleans in Strings wandeln, Trimmen
		$raw_value = $value;
		if($raw_value === true)
		{
			$raw_value = 'true';
		}
		elseif($raw_value === false)
		{
			$raw_value = 'false';
		}
		elseif(is_string($raw_value))
		{
			if($constant !== 'WPSUPRA_JWT_ENCRYPTION_KEY')
			{
				$raw_value = trim($raw_value);
			}
		}

		$is_allowed = (
			in_array($raw_value, $allowed_boolean, true)
			|| in_array($raw_value, $allowed_strings, true)
			|| in_array($raw_value, $allowed_functions, true)
			|| ($constant === 'WPSUPRA_JWT_ENCRYPTION_KEY' && is_string($raw_value) && preg_match($wpsupra_jwt_key_pattern, $raw_value))
			|| ($constant === 'WP_ENVIRONMENT_TYPE' && in_array($raw_value, $allowed_environment_types, true))
			|| ctype_digit((string)$raw_value)
		);
		if($constant === 'WP_ENVIRONMENT_TYPE' && !in_array($raw_value, $allowed_environment_types, true))
		{
			$is_allowed = false;
		}

		$this->wp_config_manual = [];

		// connection settings of the Support WP Object Cache: own rules per constant, written as PHP literal
		if(str_starts_with((string) $constant, 'SUPPORT_WP_CACHE_'))
		{
			$literal = self::cache_constant_literal($constant, $value);
			if($literal === null)
			{
				return 'error';
			}

			return $this->write_wp_config_line($constant, 'define( \''.$constant.'\', '.$literal.' ); // Added by PR24');
		}

		if(!in_array($constant, $allowed_constants, true) || !$is_allowed)
		{
			return $status;
		}

		// Replacement-Zeile je nach Typ
		$replacement_line = null;

		if(in_array($raw_value, $allowed_boolean, true))
		{
			$replacement_line = 'define( \''.$constant.'\', '.$raw_value.' ); // Added by PR24';
		}
		elseif(ctype_digit((string)$raw_value))
		{
			$replacement_line = 'define( \''.$constant.'\', '.(int)$raw_value.' ); // Added by PR24';
		}
		elseif($constant === 'WP_ENVIRONMENT_TYPE')
		{
			$replacement_line = 'define( \''.$constant.'\', \''.$raw_value.'\' ); // Added by PR24';
		}
		elseif(in_array($raw_value, $allowed_strings, true))
		{
			$replacement_line = 'define( \''.$constant.'\', \''.$raw_value.'\' ); // Added by PR24';
		}
		elseif($constant === 'WPSUPRA_JWT_ENCRYPTION_KEY' && is_string($raw_value) && preg_match($wpsupra_jwt_key_pattern, $raw_value))
		{
			$replacement_line = 'define( \''.$constant.'\', \''.addcslashes($raw_value, "\\'").'\' ); // Added by PR24';
		}
		elseif(in_array($raw_value, $allowed_functions, true))
		{
			if($raw_value === 'generate_key_salt')
			{
				$replacement_line = 'define( \''.$constant.'\', \''.wp_generate_password(64, true, true).'\' ); // Added by PR24';
			}
		}

		if($replacement_line === null)
		{
			return 'error';
		}

		return $this->write_wp_config_line($constant, $replacement_line);
	}

	/**
	 * PHP literal for a connection setting of the Support WP Object Cache, null when the value is not allowed.
	 * Strings are single line printable ASCII and written with var_export (quotes and backslashes escaped).
	 */
	public static function cache_constant_literal($constant, $value)
	{
		$value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

		switch($constant)
		{
			case 'SUPPORT_WP_CACHE_BACKEND':
				return in_array($value, ['redis', 'memcached'], true) ? var_export($value, true) : null;

			case 'SUPPORT_WP_CACHE_HOST':
				// host name, IPv4, [IPv6] or path of a unix socket
				return preg_match('/^(\/[A-Za-z0-9._\-\/]{1,250}|[A-Za-z0-9.\-]{1,253}|\[[0-9A-Fa-f:.]{2,45}\])$/', $value) ? var_export($value, true) : null;

			case 'SUPPORT_WP_CACHE_PORT':
				return ctype_digit($value) && (int) $value >= 1 && (int) $value <= 65535 ? (string) (int) $value : null;

			case 'SUPPORT_WP_CACHE_DATABASE':
				return ctype_digit($value) && (int) $value <= 1000 ? (string) (int) $value : null;

			case 'SUPPORT_WP_CACHE_TLS':
				return in_array($value, ['true', 'false'], true) ? $value : null;

			case 'SUPPORT_WP_CACHE_USERNAME':
				return preg_match('/^[\x21-\x7E]{1,128}$/', $value) ? var_export($value, true) : null;

			case 'SUPPORT_WP_CACHE_PASSWORD':
				return preg_match('/^[\x20-\x7E]{1,512}$/', $value) ? var_export($value, true) : null;

			case 'SUPPORT_WP_CACHE_KEY_PREFIX':
				return preg_match('/^[A-Za-z0-9_.:\-]{1,64}$/', $value) ? var_export($value, true) : null;
		}

		return null;
	}

	/** Replaces the define of $constant in wp-config.php with $replacement_line, or adds it after "<?php" */
	private function write_wp_config_line($constant, $replacement_line)
	{
		if(!function_exists('WP_Filesystem'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/file.php';
		}

		WP_Filesystem();
		global $wp_filesystem;

		$status = 'error';

		// Shown by wp_config_error_notice() if the file cannot be written
		$this->wp_config_manual = ['action' => 'add', 'constant' => $constant, 'lines' => [$replacement_line]];

		$wp_config_path = $this->get_wp_config_path();

		if($wp_config_path)
		{
			// Generisches Erkennungsmuster für vorhandene define-Zeilen – unabhängig vom aktuellen Wert
			$pattern_generic_find = '/define\s*\(\s*[\'"]'.preg_quote($constant, '/').'[\'"]\s*,/i';

			$lines = file($wp_config_path, FILE_IGNORE_NEW_LINES);
			if($lines === false)
			{
				return 'error';
			}

			$found_indices = [];
			$opening_php_index = false;

			foreach($lines as $i => $line)
			{
				if($opening_php_index === false && preg_match('/<\?php/', $line))
				{
					$opening_php_index = $i;
				}

				if(preg_match($pattern_generic_find, $line))
				{
					$found_indices[] = $i;
				}
			}

			if(!empty($found_indices))
			{
				// Replace first line found
				$lines[$found_indices[0]] = $replacement_line;

				// If there are multiple occurrences: remove the rest (consistency!)
				if(count($found_indices) > 1)
				{
					for($k = count($found_indices) - 1; $k >= 1; $k--)
					{
						unset($lines[$found_indices[$k]]);
					}
				}
				$status = 'success';
			}
			else
			{
				if($opening_php_index !== false)
				{
					array_splice($lines, $opening_php_index + 1, 0, $replacement_line);
					$status = 'success';
				}
				else
				{
					$status = 'error';
				}
			}

			if($status === 'success' && (!$wp_filesystem || !$wp_filesystem->put_contents($wp_config_path, implode("\n", $lines), FS_CHMOD_FILE)))
			{
				$status = 'error';
			}
		}

		if($status === 'success')
		{
			$this->wp_config_manual = [];
		}

		return $status;
	}

	public function remove_from_wp_config($constant)
	{
		if(!function_exists('WP_Filesystem'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/file.php';
		}

		WP_Filesystem();
		global $wp_filesystem;

		$pattern = '/define\s*\(\s*[\'"]'.preg_quote($constant, '/').'[\'"]\s*,/i';

		// Shown by wp_config_error_notice() if the file cannot be written: the
		// lines actually found, if the file is at least readable
		$this->wp_config_manual = ['action' => 'remove', 'constant' => $constant, 'lines' => []];

		$wp_config_path = $this->get_wp_config_path(false);
		$lines = $wp_config_path ? file($wp_config_path, FILE_IGNORE_NEW_LINES) : false;

		if($lines === false)
		{
			return 'error';
		}

		$changed = false;

		foreach($lines as $i => $line)
		{
			if(preg_match($pattern, $line))
			{
				$this->wp_config_manual['lines'][] = trim($line);
				unset($lines[$i]);
				$changed = true;
			}
		}

		if(!$changed)
		{
			$this->wp_config_manual = [];
			return 'not_found';
		}

		if(!is_writable($wp_config_path) || !$wp_filesystem || !$wp_filesystem->put_contents($wp_config_path, implode("\n", $lines), FS_CHMOD_FILE))
		{
			return 'error';
		}

		$this->wp_config_manual = [];
		return 'success';
	}

	// The line(s) to add/remove manually after the last failed wp-config.php write, [] after a success
	public function get_wp_config_manual(): array
	{
		return $this->wp_config_manual;
	}

	// Whether wp-config.php itself defines $constant (it may also come from the hosting)
	public function wp_config_defines($constant)
	{
		$wp_config_path = $this->get_wp_config_path(false);
		$content = $wp_config_path ? file_get_contents($wp_config_path) : false;

		return is_string($content) && preg_match('/define\s*\(\s*[\'"]'.preg_quote($constant, '/').'[\'"]\s*,/i', $content) === 1;
	}

	private function get_wp_config_path($writable = true)
	{
		$wp_config_paths = [
			ABSPATH.'wp-config.php',
			dirname(ABSPATH).'/wp-config.php',
		];

		foreach($wp_config_paths as $p)
		{
			if(file_exists($p) && is_readable($p) && (!$writable || is_writable($p)))
			{
				return $p;
			}
		}

		return null;
	}

	/**
	 * Error notice after put_into_wp_config()/remove_from_wp_config() failed,
	 * with the line the user has to add or remove in wp-config.php manually.
	 */
	public function wp_config_error_notice($message = '')
	{
		if($message === '')
		{
			$message = __('The wp-config.php file could not be updated.', 'support-wp');
		}

		$html = '<div class="support-wp-notice support-wp-notice-error">'.esc_html($message);

		$manual = $this->wp_config_manual;
		if(!empty($manual['constant']))
		{
			if($manual['action'] === 'add')
			{
				$hint = sprintf(esc_html__('Add the following line to wp-config.php, or replace the existing definition of %s:', 'support-wp'), '<code>'.esc_html($manual['constant']).'</code>');
			}
			else
			{
				$hint = sprintf(esc_html__('Remove the definition of %s from wp-config.php:', 'support-wp'), '<code>'.esc_html($manual['constant']).'</code>');
			}

			$html .= '<br><span class="support-wp-description">'.$hint.'</span>';

			foreach($manual['lines'] as $line)
			{
				$html .= '<code style="display:block;margin-top:6px;white-space:pre-wrap;word-break:break-all;user-select:all;">'.esc_html($line).'</code>';
			}
		}

		$html .= '</div>';

		return $html;
	}
	
	// Managed hosting by Automattic: 'pressable', 'wpcom' (WordPress.com) or null when the site runs elsewhere
	public static function get_hosting_provider()
	{
		if(class_exists('Pressable_Mu_Plugin') || defined('PRESSABLE_MU_DEV_LOADED'))
		{
			return 'pressable';
		}

		if(defined('WPCOMSH_VERSION') || (defined('WPMU_PLUGIN_DIR') && file_exists(WPMU_PLUGIN_DIR.'/wpcomsh-loader.php')))
		{
			return 'wpcom';
		}

		return null;
	}

	// FlyWP writes these constants into wp-config.php, also where its helper plugin is not installed.
	// Not part of get_hosting_provider(): that one means managed hosting that owns the mu-plugins.
	public static function is_flywp()
	{
		return defined('FLYWP_API_KEY') || defined('FLYWP_LOGIN_PUBLIC_KEY');
	}

	public static function percent($num, $denom = null, $points = 1)
	{
		if($denom)
		{
			$num = $num / $denom;
		}
		return number_format(100.0 * $num, $points);
	}
	
	public static function seconds_readable($seconds)
	{
		$units = [
			'year' => [
				'singular' => __('Year', 'support-wp'),
				'plural' => __('Years', 'support-wp')
			],
			'month' => [
				'singular' => __('Month', 'support-wp'),
				'plural' => __('Months', 'support-wp')
			],
			'day' => [
				'singular' => __('Day', 'support-wp'),
				'plural' => __('Days', 'support-wp')
			],
			'hour' => [
				'singular' => __('Hour', 'support-wp'),
				'plural' => __('Hours', 'support-wp')
			],
			'minute' => [
				'singular' => __('Minute', 'support-wp'),
				'plural' => __('Minutes', 'support-wp')
			],
			'second' => [
				'singular' => __('Second', 'support-wp'),
				'plural' => __('Seconds', 'support-wp')
			],
		];

		$divisors = [
			'year' => 365*24*3600,
			'month' => 30*24*3600,
			'day' => 24*3600,
			'hour' => 3600,
			'minute' => 60,
			'second' => 1,
		];

		$humanReadable = [];

		foreach($divisors as $name => $divisor)
		{
			$quotient = intval($seconds / $divisor);
			if($quotient)
			{
				$unit = $quotient > 1 ? $units[$name]['plural'] : $units[$name]['singular'];
				$humanReadable[] = $quotient.' '.$unit;
				$seconds -= $quotient * $divisor;
			}
		}

		return implode(', ', $humanReadable);
	}
	
	public function handle_wp_remote_error($response)
	{
		if(is_wp_error($response))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('An error has occurred: %s', 'support-wp'), esc_html($response->get_error_message())).'</div>';	
		}
		else if(wp_remote_retrieve_response_code($response) !== 200)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('Invalid response code: %s', 'support-wp'), esc_html(wp_remote_retrieve_response_code($response))).'</div>';	
		}
		else
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('An unknown error has occurred.', 'support-wp').'</div>';	
		}
	}

	public static function remove_disallowed_tags($text, $disallowed_tags = ['script', 'iframe', 'embed', 'object', 'applet', 'frame', 'frameset', 'base', 'meta', 'link'])
	{
		$text = (string) $text;

		$gap = '[\x00-\x20]*'; // browsers ignore whitespace/control chars inside a URL scheme
		$protocol_patterns = [];
		foreach(['javascript', 'vbscript'] as $scheme)
		{
			$protocol_patterns[] = '/'.implode($gap, str_split($scheme)).$gap.':/i';
		}
		$protocol_patterns[] = '/d'.$gap.'a'.$gap.'t'.$gap.'a'.$gap.':'.$gap.'text\/html/i';

		// repeat until nothing changes: removing one fragment must not
		// reassemble another one, e.g. <scr<script></script>ipt>
		for($i = 0; $i < 10; $i++)
		{
			$before = $text;

			foreach($disallowed_tags as $tag)
			{
				$tag = preg_quote($tag, '/');

				// the element incl. its content, then any remaining opening or
				// closing tag, also unclosed ones like "<script src=x" at the end
				$text = preg_replace('/<'.$tag.'\b.*?>.*?<\/'.$tag.'\s*>/is', '', $text);
				$text = preg_replace('/<\s*\/?\s*'.$tag.'\b[^>]*>?/i', '', $text);
			}

			// event handlers (onerror=, onload=, ...): renamed to a harmless
			// data attribute instead of removed, as the end of an attribute
			// value cannot be determined reliably without a real HTML parser
			$text = preg_replace('/([\s\/"\'`])(on[a-z0-9_-]+\s*=)/i', '$1data-blocked-$2', (string) $text);

			// javascript: etc. URLs - checked on an entity decoded copy, since
			// browsers decode entities in attribute values (&#106;avascript:,
			// also numeric entities without the trailing semicolon). Only if
			// such a URL is found the decoded text is kept; the next loop
			// iteration then filters any tag the decoding produced.
			$decoded = preg_replace_callback('/&#(x[0-9a-f]+|[0-9]+);?/i', function($m) {
				$code = ($m[1][0] === 'x' || $m[1][0] === 'X') ? hexdec(substr($m[1], 1)) : (int) $m[1];
				return ($code > 0 && $code <= 0x10FFFF) ? html_entity_decode('&#'.$code.';', ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
			}, (string) $text);
			$decoded = html_entity_decode((string) $decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');

			foreach($protocol_patterns as $pattern)
			{
				if(preg_match($pattern, $decoded))
				{
					$text = preg_replace($pattern, 'blocked:', $decoded);
					$decoded = (string) $text;
				}
			}

			// a failed preg_* call (e.g. backtrack limit) returns null: fail closed
			if(!is_string($text)) { return ''; }

			if($text === $before) { return $text; }
		}

		// still changing after 10 passes: deliberately crafted input, fail closed
		return '';
	}

	// Which plugin, mu-plugin or theme a file belongs to, by its path:
	// ['type' => 'plugin'|'mu-plugin'|'theme'|'core'|'other', 'slug', 'name', 'version'].
	// Used to name the source of an error or of a hooked callback.
	public static function get_source_for_file($file)
	{
		$file = wp_normalize_path((string) $file);
		$source = ['type' => 'other', 'slug' => '', 'name' => $file !== '' ? basename($file) : '', 'version' => ''];

		if($file === '')
		{
			return $source;
		}

		$dirs = [
			WP_PLUGIN_DIR => 'plugin',
			WPMU_PLUGIN_DIR => 'mu-plugin',
			get_theme_root() => 'theme',
		];

		foreach($dirs as $dir => $type)
		{
			$dir = trailingslashit(wp_normalize_path($dir));
			if(!str_starts_with($file, $dir))
			{
				continue;
			}

			$relative = substr($file, strlen($dir));
			$slug = (string) strtok($relative, '/');
			$source = ['type' => $type, 'slug' => $slug, 'name' => $slug, 'version' => ''];

			if($type === 'plugin')
			{
				require_once ABSPATH.'wp-admin/includes/plugin.php';

				foreach(get_plugins() as $plugin_file => $data)
				{
					// single-file plugins sit directly in the plugins directory
					if(strtok($plugin_file, '/') === $slug)
					{
						$source['name'] = !empty($data['Name']) ? $data['Name'] : $slug;
						$source['version'] = (string) ($data['Version'] ?? '');
						break;
					}
				}
			}
			elseif($type === 'theme')
			{
				$theme = wp_get_theme($slug);
				if($theme->exists())
				{
					$source['name'] = (string) $theme->get('Name');
					$source['version'] = (string) $theme->get('Version');
				}
			}

			return $source;
		}

		foreach([ABSPATH.WPINC, ABSPATH.'wp-admin'] as $dir)
		{
			if(str_starts_with($file, trailingslashit(wp_normalize_path($dir))))
			{
				return ['type' => 'core', 'slug' => 'wordpress', 'name' => 'WordPress', 'version' => (string) get_bloginfo('version')];
			}
		}

		return $source;
	}
}