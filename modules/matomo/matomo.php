<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_MATOMO
{
	// Own Matomo access, see own_access()
	const NETWORK_HOST = 'support_wp_matomo_network_host';
	const NETWORK_TOKEN = 'support_wp_matomo_network_token';
	const SITE_TOKEN = 'support_wp_matomo_token_encrypted';
	const OWN_FLAG = 'support_wp_matomo_own';
	const CHECK_TRANSIENT = 'support_wp_matomo_id_check_';
	const DATA_TRANSIENT = 'support_wp_matomo_data_';

	public function __construct()
	{
		// scripts, add tracking code
		add_action('wp_enqueue_scripts', [$this, 'wp_enqueue_scripts']);
		
		// add options & settings
		add_filter('support_wp_options', [$this, 'support_wp_options']);
		add_filter('support_wp_deprecated_options', [$this, 'support_wp_deprecated_options']);

		// own Matomo access of the network (host + token), see own_access()
		if(is_multisite())
		{
			add_filter('support_wp_multisite_options', [$this, 'support_wp_multisite_options']);
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_multisite_tabs'], 2);
			add_action('support_wp_multisite_settings_tab_matomo', [$this, 'support_wp_multisite_settings_tab_matomo'], 1);
		}

		// own Matomo settings run as an ajax modal (network: host + token, site: id, single site: all three)
		add_action('wp_ajax_support_wp_matomo_settings', [$this, 'wp_ajax_support_wp_matomo_settings']);
		add_action('support_wp_tweaks_statistics', [$this, 'tweaks_statistics_matomo']);

		// register dashboard widgets
		// a tab of Statistics (SUPPORT_WP_DASHBOARD::render_widgets())
		add_filter('support_wp_dashboard_sections', function($sections) { $sections['matomo'] = ['label' => esc_html__('Visitors', 'support-wp'), 'callback' => [$this, 'add_dashboard_widgets'], 'order' => 1]; return $sections; });
		
		// register ajax actions for dashboard widgets
		add_action('wp_ajax_support_wp_dashboard_widget_matomo_visitors_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_matomo_visitors_by_month']);
		add_action('wp_ajax_support_wp_dashboard_widget_matomo_visitors_by_year', [$this, 'wp_ajax_support_wp_dashboard_widget_matomo_visitors_by_year']);
		add_action('wp_ajax_support_wp_dashboard_widget_matomo_pages_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_matomo_pages_by_month']);
		add_action('wp_ajax_support_wp_dashboard_widget_matomo_websites_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_matomo_websites_by_month']);
		add_action('wp_ajax_support_wp_dashboard_widget_matomo_summary_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_matomo_summary_by_month']);
	}

	function wp_enqueue_scripts()
	{
		if(current_user_can('manage_options')) { return; }

		// no statistics of dev and staging websites, even if an id is still set
		if(SUPPORT_WP_SITE_MODE::is_quiet()) { return; }

		$support_wp_matomo_host = get_option('support_wp_matomo_host');
		$support_wp_matomo_id = get_option('support_wp_matomo_id');
		
		$is_matomo_enabled = $this->is_matomo_enabled($support_wp_matomo_host, $support_wp_matomo_id);
		if($is_matomo_enabled === true)
		{
			$support_wp_matomo_host_trimmed = rtrim($support_wp_matomo_host, '/');
			
			wp_enqueue_script('support-wp-matomo', esc_url(SUPPORT_WP_URL).'/assets/js/matomo-helper.js', [], SUPPORT_WP_VERSION, ['strategy' => 'async']);
			wp_add_inline_script('support-wp-matomo', 'const supportWpMatomo = '.wp_json_encode([
				'hostTrimmed' => $support_wp_matomo_host_trimmed,
				'matomoId' => $support_wp_matomo_id,
			]), 'before');
		}
	}
	
	function support_wp_options($options)
	{
		$options['support_wp_matomo_host'] = '';
		$options['support_wp_matomo_url'] = '';
		$options['support_wp_matomo_id'] = '';
		$options[self::SITE_TOKEN] = '';

		return $options;
	}

	function support_wp_multisite_options($site_options)
	{
		$site_options[self::NETWORK_HOST] = '';
		$site_options[self::NETWORK_TOKEN] = '';

		return $site_options;
	}

	// Matomo of a website is normally connected in WP Supra: the app creates or links the site and
	// sends its id. Without WP Supra an own token is used (see own_access()); it is stored encrypted
	// under a new name, the plain token of earlier versions stays deprecated.
	function support_wp_deprecated_options($options)
	{
		$options[] = 'support_wp_matomo_token';
		$options[] = 'support_wp_matomo_last_action_at';

		return $options;
	}
	
	// Matomo of a website connected to WP Supra is managed there (on multisite only the main site
	// holds the connection, SUPPORT_WP_AUTH::on_main_site()), unless own values were set in Tweaks:
	// these override WP Supra (single site: an own token, multisite main site: the OWN_FLAG option)
	static function is_managed_by_app()
	{
		if(!SUPPORT_WP_AUTH::site_is_connected() || (is_multisite() && !is_main_site()))
		{
			return false;
		}

		return is_multisite() ? get_option(self::OWN_FLAG) !== 'yes' : !is_array(get_option(self::SITE_TOKEN));
	}

	// Host and token as stored: of the network on multisite, of the website itself on a single site
	private static function stored_access()
	{
		$host = is_multisite() ? get_site_option(self::NETWORK_HOST, '') : get_option('support_wp_matomo_host', '');
		$token = self::decrypt_token(is_multisite() ? get_site_option(self::NETWORK_TOKEN, '') : get_option(self::SITE_TOKEN, ''));

		if(!filter_var((string) $host, FILTER_VALIDATE_URL) || $token === '') { return null; }

		return ['host' => (string) $host, 'token' => $token];
	}

	// Own Matomo access for websites not managed by WP Supra, null when not set or managed by WP Supra
	static function own_access()
	{
		return self::is_managed_by_app() ? null : self::stored_access();
	}

	// The Matomo row in Tweaks, also on a website managed by WP Supra (own values override it):
	// on a single site always (host, token and id are set there), on multisite once the network
	// has its host and token (id only)
	static function own_settings_available()
	{
		return !is_multisite() || self::stored_access() !== null;
	}

	private static function decrypt_token($stored)
	{
		if(!is_array($stored)) { return ''; }

		try
		{
			return (string) SUPPORT_WP_AUTH::decrypt_value($stored);
		}
		catch(Exception $e)
		{
			return '';
		}
	}

	// Matomo API request; the token goes in the body, never in the URL
	private static function api($access, $method, $params = [])
	{
		$response = wp_remote_post($access['host'], [
			'timeout' => 15,
			'headers' => ['Accept' => 'application/json'],
			'body' => array_merge([
				'module' => 'API',
				'method' => $method,
				'format' => 'JSON',
				'lang' => 'de',
			], $params, [
				'token_auth' => $access['token'],
			]),
		]);

		if(is_wp_error($response))
		{
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		$data = json_decode(wp_remote_retrieve_body($response), true);
		if($code !== 200 || json_last_error() !== JSON_ERROR_NONE)
		{
			return new WP_Error('matomo_request', sprintf(__('Invalid response code: %s', 'support-wp'), $code));
		}
		if(is_array($data) && isset($data['result']) && $data['result'] === 'error')
		{
			return new WP_Error('matomo_error', isset($data['message']) ? (string) $data['message'] : __('An unknown error has occurred.', 'support-wp'));
		}

		return $data;
	}

	// A Matomo id only counts when one of its URLs in Matomo is the URL of this website: with the
	// token any id of the Matomo instance could be read otherwise. Host and path are compared
	// (SUPPORT_WP_AUTH::comparable_url()). Answers are kept for an hour, errors are not.
	static function id_matches_site($access, $id)
	{
		if(!ctype_digit((string) $id) || (int) $id <= 0)
		{
			return false;
		}

		// the stored home of this website (SUPPORT_WP_AUTH::site_home() is the main site on multisite)
		$home = SUPPORT_WP_AUTH::comparable_url(get_option('home'));
		$key = self::CHECK_TRANSIENT.md5($access['host'].'|'.$id.'|'.$home);
		$cached = get_transient($key);
		if($cached === 'yes' || $cached === 'no')
		{
			return $cached === 'yes';
		}

		$urls = self::api($access, 'SitesManager.getSiteUrlsFromId', ['idSite' => (int) $id]);
		if(is_wp_error($urls))
		{
			return $urls;
		}

		$matches = false;
		foreach((array) $urls as $url)
		{
			if(is_string($url) && $home !== '' && SUPPORT_WP_AUTH::comparable_url($url) === $home)
			{
				$matches = true;
				break;
			}
		}

		set_transient($key, $matches ? 'yes' : 'no', HOUR_IN_SECONDS);

		return $matches;
	}

	// Widget data straight from Matomo (as before WP Supra managed Matomo), only for an id of this website
	private static function own_data($access, $widget, $sub)
	{
		$id = (string) get_option('support_wp_matomo_id');
		$check = self::id_matches_site($access, $id);
		if(is_wp_error($check))
		{
			return $check;
		}
		if($check !== true)
		{
			return new WP_Error('matomo_id', sprintf(__('The Matomo ID %s does not belong to this website.', 'support-wp'), $id));
		}

		$date = new DateTime();
		if($sub > 0) { $date->modify('-'.(int) $sub.($widget === 'visitors_by_year' ? ' year' : ' month')); }

		$requests = [
			'visitors_by_month' => ['VisitsSummary.getVisits', ['period' => 'day', 'date' => $date->format('Y-m-01').','.$date->format('Y-m-t')]],
			'visitors_by_year' => ['VisitsSummary.getVisits', ['period' => 'month', 'date' => $date->format('Y-01-01').','.$date->format('Y-12-31')]],
			'pages' => ['Actions.getPageUrls', ['period' => 'month', 'date' => $date->format('Y-m-01'), 'filter_limit' => '20']],
			'websites' => ['Referrers.getWebsites', ['period' => 'month', 'date' => $date->format('Y-m-01'), 'filter_limit' => '20']],
			'summary' => ['VisitsSummary.get', ['period' => 'month', 'date' => $date->format('Y-m-01')]],
		];
		if(!isset($requests[$widget]))
		{
			return null;
		}

		$key = self::DATA_TRANSIENT.md5($access['host'].'|'.$id.'|'.$widget.'|'.(int) $sub);
		$cached = get_transient($key);
		if(is_array($cached))
		{
			return $cached;
		}

		$data = self::api($access, $requests[$widget][0], array_merge(['idSite' => (int) $id], $requests[$widget][1]));
		if(!is_wp_error($data) && is_array($data))
		{
			set_transient($key, $data, 15 * MINUTE_IN_SECONDS);
		}

		return $data;
	}

	// Widget data from Matomo itself (own access) or from WP Supra (SUPPORT_WP_MONITORING::get_app_stats),
	// in the shape of the Matomo API answers so the widgets render alike. Errors are shown as a notice.
	private static function app_data($widget, $sub)
	{
		global $supportWpHelper;

		$access = self::own_access();
		if($access !== null)
		{
			$data = self::own_data($access, $widget, $sub);
			if(is_wp_error($data))
			{
				$supportWpHelper->handle_wp_remote_error($data);
				return null;
			}
			return $data;
		}

		$stats =SUPPORT_WP_MONITORING::get_app_stats('matomo', $widget === 'visitors_by_year' ? 0 : $sub, $widget === 'visitors_by_year' ? $sub : 0);
		if(is_wp_error($stats))
		{
			$supportWpHelper->handle_wp_remote_error($stats);
			return null;
		}

		$series = function($rows)
		{
			$result = [];
			foreach((array) $rows as $row)
			{
				$result[$row['date']] = $row['visits'];
			}
			return $result;
		};

		switch($widget)
		{
			case 'visitors_by_month':
				return $series($stats['visitsByDay'] ?? []);
			case 'visitors_by_year':
				return $series($stats['visitsByMonth'] ?? []);
			case 'pages':
				return array_map(function($row) {
					return ['label' => $row['label'], 'nb_visits' => $row['visits'], 'avg_time_on_page' => $row['avgTimeOnPage'], 'bounce_rate' => $row['bounceRate']];
				}, (array) ($stats['pages'] ?? []));
			case 'websites':
				return array_map(function($row) {
					return ['label' => $row['label'], 'nb_visits' => $row['visits'], 'bounce_count' => $row['bounced']];
				}, (array) ($stats['referrers'] ?? []));
			case 'summary':
				$summary = (array) ($stats['summary'] ?? []);
				return [
					'nb_uniq_visitors' => $summary['visitors'] ?? null,
					'nb_actions' => $summary['actions'] ?? null,
					'avg_time_on_site' => $summary['avgTimeOnSite'] ?? null,
					'bounce_rate' => $summary['bounceRate'] ?? null,
				];
		}

		return null;
	}

	function add_dashboard_widgets()
	{
		if(!current_user_can('manage_options')) { return; }

		if(self::own_access() !== null)
		{
			$show_widgets = $this->own_status();
		}
		else
		{
			$show_widgets = $this->is_matomo_enabled(get_option('support_wp_matomo_host'), get_option('support_wp_matomo_id'));
			if($show_widgets === true) { echo '<h2>'.esc_html__('Matomo', 'support-wp').'</h2>'; }
		}

		if($show_widgets === true)
		{
			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-3">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_matomo_summary_by_month();
				echo '</div>';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_matomo_visitors_by_month();
				echo '</div>';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_matomo_visitors_by_year();
				echo '</div>';
			echo '</div>';

			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-2">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_matomo_pages_by_month();
				echo '</div>';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_matomo_websites_by_month();
				echo '</div>';
			echo '</div>';

			//wp_add_dashboard_widget('support_wp_dashboard_widget_matomo_visitors_by_month', esc_html__('Matomo / Besucher nach Tag und Monat', 'support-wp'), [$this, 'support_wp_dashboard_widget_matomo_visitors_by_month']);
			//wp_add_dashboard_widget('support_wp_dashboard_widget_matomo_visitors_by_year', esc_html__('Matomo / Besucher nach Monat und Jahr', 'support-wp'), [$this, 'support_wp_dashboard_widget_matomo_visitors_by_year']);
			//wp_add_dashboard_widget('support_wp_dashboard_widget_matomo_pages_by_month', esc_html__('Matomo / Beliebte Seiten nach Monat', 'support-wp'), [$this, 'support_wp_dashboard_widget_matomo_pages_by_month']);
			//wp_add_dashboard_widget('support_wp_dashboard_widget_matomo_websites_by_month', esc_html__('Matomo / Eingehende Links von Websites nach Monat', 'support-wp'), [$this, 'support_wp_dashboard_widget_matomo_websites_by_month']);
			//wp_add_dashboard_widget('support_wp_dashboard_widget_matomo_summary_by_month', esc_html__('Matomo / Zusammenfassung nach Monat', 'support-wp'), [$this, 'support_wp_dashboard_widget_matomo_summary_by_month']);
		}
	}
	
	private function settings_row($label, $value_html, $for = '')
	{
		echo '<div class="support-wp-settings-item">';
			echo '<div class="support-wp-settings-item-label">';
				echo $for !== ''
					? '<label class="support-wp-label" for="'.esc_attr($for).'">'.esc_html($label).'</label>'
					: '<span class="support-wp-label">'.esc_html($label).'</span>';
			echo '</div>';
			echo '<div class="support-wp-settings-item-input">';
				echo $value_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped by the callers
			echo '</div>';
			echo '<div class="support-wp-settings-item-extra"></div>';
		echo '</div>';
	}

	// Statistics of a website not managed by WP Supra: the Matomo heading and, when the widgets
	// cannot be shown, why. Nothing while no own access is set. true when the id belongs to this website.
	private function own_status()
	{
		global $supportWpHelper;

		$access = self::own_access();
		if($access === null) { return false; }

		echo '<h2>'.esc_html__('Matomo', 'support-wp').'</h2>';

		$id = (string) get_option('support_wp_matomo_id');
		if($id === '')
		{
			echo '<div class="support-wp-notice support-wp-notice-info">'.esc_html__('Enter the Matomo ID of this website under Maintenance > Tweaks.', 'support-wp').'</div>';
			return false;
		}

		$check = self::id_matches_site($access, $id);
		if(is_wp_error($check))
		{
			$supportWpHelper->handle_wp_remote_error($check);
			return false;
		}
		if($check !== true)
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('The Matomo ID %1$s does not belong to %2$s in Matomo. No statistics are shown.', 'support-wp'), '<code>'.esc_html($id).'</code>', '<code>'.esc_html(untrailingslashit((string) get_option('home'))).'</code>').'</div>';
			return false;
		}

		return true;
	}

	// Row in Tweaks > Statistics for a website not managed by WP Supra: the Matomo ID (multisite,
	// host and token come from the network) or the own Matomo instance (single site), with the modal button
	function tweaks_statistics_matomo()
	{
		global $supportWpHelper;

		if(!self::own_settings_available()) { return; }

		$id = (string) get_option('support_wp_matomo_id');
		$host = (string) get_option('support_wp_matomo_host');
		$not_set = esc_html__('Not set', 'support-wp');

		echo '<div class="support-wp-settings-item">';
			echo '<div class="support-wp-settings-item-label">';
				echo '<span class="support-wp-label">'.(is_multisite() ? esc_html__('Matomo ID', 'support-wp') : esc_html__('Own Matomo instance', 'support-wp')).'</span>';
			echo '</div>';
			echo '<div class="support-wp-settings-item-input">';
				echo '<p>';
					if(!is_multisite())
					{
						echo esc_html__('Host', 'support-wp').': '.($host !== '' ? '<code>'.esc_html($host).'</code>' : $not_set).'<br>';
					}
					echo esc_html__('Matomo ID', 'support-wp').': '.($id !== '' ? '<code>'.esc_html($id).'</code>' : $not_set);
				echo '</p>';
				$supportWpHelper->modal_trigger_button(esc_html__('Edit Matomo settings', 'support-wp'), 'support_wp_matomo_settings', 'support_wp_matomo_settings');
			echo '</div>';
			echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.(is_multisite()
				? esc_html__('Matomo host and access token are set in the network settings. The statistics are only shown when the URL of the Matomo ID in Matomo matches this website.', 'support-wp')
				: esc_html__('Without WP Supra, the statistics are read from Matomo with your own access token. They are only shown when the URL of the Matomo ID in Matomo matches this website.', 'support-wp')
			).'</span></div>';
		echo '</div>';
	}

	function support_wp_multisite_tabs($tabs)
	{
		$tabs['matomo'] = esc_html__('Matomo', 'support-wp');

		return $tabs;
	}

	function support_wp_multisite_settings_tab_matomo()
	{
		global $supportWpHelper;

		$host = (string) get_site_option(self::NETWORK_HOST, '');
		$token_set = self::decrypt_token(get_site_option(self::NETWORK_TOKEN, '')) !== '';
		$not_set = '<span class="support-wp-description">'.esc_html__('Not set', 'support-wp').'</span>';

		echo '<div class="support-wp-settings">';
			echo '<h2>'.esc_html__('Matomo', 'support-wp').'</h2>';
			echo '<p class="support-wp-description">'.esc_html__('Matomo host and access token for the websites of this network that are not managed by WP Supra. Each website then enters its Matomo ID under Maintenance > Tweaks; its statistics are only shown when the URL of the ID in Matomo matches the website.', 'support-wp').'</p>';

			$this->settings_row(__('Host', 'support-wp'), $host !== '' ? '<code>'.esc_html($host).'</code>' : $not_set);
			$this->settings_row(__('Token', 'support-wp'), $token_set ? esc_html__('Stored (encrypted)', 'support-wp') : $not_set);

			echo '<p>';
				$supportWpHelper->modal_trigger_button(esc_html__('Edit Matomo settings', 'support-wp'), 'support_wp_matomo_settings', 'support_wp_matomo_settings');
			echo '</p>';
		echo '</div>';
	}

	// Network: host + token. Website on multisite: id. Single site: host, token and id.
	// An id is only stored when it belongs to the website (id_matches_site()).
	function wp_ajax_support_wp_matomo_settings()
	{
		global $supportWpHelper;

		$network = is_multisite() && is_network_admin();
		$supportWpHelper->modal_guard('support_wp_matomo_settings', $network);

		$edit_access = $network || !is_multisite();
		$edit_id = !$network;
		$anchor = $network ? '#support-wp-tab-matomo' : '#support-wp-tab-tweaks';

		if($edit_id && !self::own_settings_available())
		{
			$supportWpHelper->modal_die('<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The Matomo settings are not available for this website.', 'support-wp').'</div>');
		}

		$stored_host = (string) ($network ? get_site_option(self::NETWORK_HOST, '') : get_option('support_wp_matomo_host', ''));
		$stored_token = self::decrypt_token($network ? get_site_option(self::NETWORK_TOKEN, '') : get_option(self::SITE_TOKEN, ''));
		$host = $stored_host;
		$id = (string) get_option('support_wp_matomo_id');

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$errors = [];
			$token = '';

			if($edit_access)
			{
				$host = esc_url_raw(trim(sanitize_text_field(wp_unslash($_POST['support_wp_matomo_host'] ?? ''))));
				$token = trim(sanitize_text_field(wp_unslash($_POST['support_wp_matomo_token'] ?? '')));
				if($host !== '' && !filter_var($host, FILTER_VALIDATE_URL))
				{
					$errors[] = __('Please enter a valid Matomo host (URL).', 'support-wp');
				}
			}

			if($edit_id)
			{
				$id = trim(sanitize_text_field(wp_unslash($_POST['support_wp_matomo_id'] ?? '')));
				if($id !== '' && !ctype_digit($id))
				{
					$errors[] = __('The Matomo ID must be a number.', 'support-wp');
				}
			}

			// the entered token, else the stored one; without host there is no access
			$access = $edit_access
				? ['host' => $host, 'token' => $token !== '' ? $token : $stored_token]
				: self::stored_access();
			if($edit_access && $host === '')
			{
				$access = null;
			}

			if(empty($errors) && $edit_id && $id !== '')
			{
				if(empty($access) || $access['token'] === '')
				{
					$errors[] = __('Host and access token are needed to check the Matomo ID.', 'support-wp');
				}
				else
				{
					$check = self::id_matches_site($access, $id);
					if(is_wp_error($check))
					{
						$errors[] = sprintf(__('Matomo could not be asked: %s', 'support-wp'), $check->get_error_message());
					}
					elseif($check !== true)
					{
						$errors[] = sprintf(__('The Matomo ID %1$s does not belong to %2$s in Matomo.', 'support-wp'), $id, untrailingslashit((string) get_option('home')));
					}
				}
			}

			$encrypted = null;
			if(empty($errors) && $edit_access && $host !== '' && $token !== '')
			{
				try
				{
					if(!SUPPORT_WP_AUTH::ensure_encryption_key())
					{
						throw new Exception('JWT encryption key missing');
					}
					$encrypted = SUPPORT_WP_AUTH::encrypt_value($token);
				}
				catch(Exception $e)
				{
					$errors[] = sprintf(__('The access token could not be stored encrypted, %s is missing in wp-config.php.', 'support-wp'), 'WPSUPRA_JWT_ENCRYPTION_KEY');
				}
			}

			if(empty($errors))
			{
				if($edit_access)
				{
					// removing the host removes the access
					$token_value = $host === '' ? '' : ($encrypted !== null ? $encrypted : null);
					if($network)
					{
						update_site_option(self::NETWORK_HOST, $host);
						if($token_value !== null) { update_site_option(self::NETWORK_TOKEN, $token_value); }
					}
					else
					{
						update_option('support_wp_matomo_host', $host);
						if($token_value !== null) { update_option(self::SITE_TOKEN, $token_value, false); }
					}
				}

				if($edit_id)
				{
					update_option('support_wp_matomo_id', $id);

					// the id was checked against this URL (hint_matomo_url() compares it)
					if($id !== '')
					{
						update_option('support_wp_matomo_url', untrailingslashit((string) get_option('home')));
					}

					// the tracking code (wp_enqueue_scripts()) reads the host of the website
					if(is_multisite() && $id !== '')
					{
						update_option('support_wp_matomo_host', (string) get_site_option(self::NETWORK_HOST, ''));
					}

					// own values of the main site override WP Supra (is_managed_by_app()), without an id it manages it again
					if(is_multisite() && is_main_site())
					{
						$id !== '' ? update_option(self::OWN_FLAG, 'yes', false) : delete_option(self::OWN_FLAG);
					}
				}

				echo '<h2>'.esc_html__('Matomo settings', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The Matomo settings have been saved.', 'support-wp').'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), $anchor);
			}

			foreach($errors as $error)
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>';
			}
		}

		echo '<h2>'.esc_html__('Matomo settings', 'support-wp').'</h2>';
		$supportWpHelper->modal_form_open('support_wp_matomo_settings', 'support_wp_matomo_settings');

			if($edit_access)
			{
				$this->settings_row(__('Host', 'support-wp'), '<input type="url" id="support_wp_matomo_host" name="support_wp_matomo_host" value="'.esc_attr($host).'" placeholder="https://matomo.example.com/">', 'support_wp_matomo_host');
				$this->settings_row(__('Token', 'support-wp'), '<input type="password" id="support_wp_matomo_token" name="support_wp_matomo_token" value="" autocomplete="off"'.($stored_token !== '' ? ' placeholder="'.esc_attr__('Stored, leave empty to keep it', 'support-wp').'"' : '').'>', 'support_wp_matomo_token');
			}
			if($edit_id)
			{
				$this->settings_row(__('Matomo ID', 'support-wp'), '<input type="text" inputmode="numeric" id="support_wp_matomo_id" name="support_wp_matomo_id" value="'.esc_attr($id).'">', 'support_wp_matomo_id');
			}

		$supportWpHelper->modal_form_buttons(esc_html__('Save', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function support_wp_dashboard_widget_matomo_visitors_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-visitors-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_visitors_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_visitors_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_matomo_visitors_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_matomo_visitors_by_month();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-visitors-by-month-result',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_matomo_visitors_by_month()
	{		
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_matomo_visitors_by_month'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_matomo_visitors_by_month']) ? sanitize_text_field($_REQUEST['support_wp_dashboard_widget_matomo_visitors_by_month']) : 0;
			
			$date = new DateTime();
			if($sub > 0) { $date->modify('-'.$sub.' month'); }
			
			$responseData = self::app_data('visitors_by_month', $sub);
			
			echo '<p class="support-wp-widget-title">'.esc_html__('Matomo / Visitors by day and month', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.esc_attr(date_i18n('F Y', strtotime($date->format('Y-m-d')))).'</p>';
			if(isset($responseData) && is_array($responseData) && count($responseData) > 0)
			{
				$visits_prepared = [];
				foreach($responseData as $key => $value)
				{
					$m = date_i18n('j. M', strtotime($key));
					$visits_prepared[$m] = $value;
				}

				echo '<canvas id="support-wp-matomo-visitory-by-month" width="800" height="400" data-chart=\'' . esc_attr(wp_json_encode([
						"type" => "line",
						"data" => [
							"labels" => array_keys($visits_prepared),
							"datasets" => [
								[
									"label" => __('Visitors', 'support-wp'),
									"data" => array_values($visits_prepared),
									"pointBackgroundColor" => "#3c434a",
									"borderColor" => "#3858e9",
									"backgroundColor" => "transparent",
									"tension" => 0
								]
							]
						],
						"options" => [
							"plugins" => [
								"legend" => [
									"labels" => [
										"color" => "#3c434a",
										"font" => [
											"size" => 12
										]
									]
								]
							],
							"scales" => [
								"x" => [
									"grid" => [
										"color" => "#F6F7F7"
									],
									"ticks" => [
										"color" => "#3c434a",
										"font" => [
											"size" => 10
										]
									]
								],
								"y" => [
									"grid" => [
										"color" => "#F6F7F7"
									],
									"ticks" => [
										"color" => "#3c434a",
										"font" => [
											"size" => 10
										]
									]
								]
							]
						]
					])) . '\'>
				</canvas>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this month.', 'support-wp').'</p>';
			}
			
			echo '<div class="support-wp-action-wrapper">';
				echo '<a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_visitors_by_month", "support_wp_dashboard_widget_matomo_visitors_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_visitors_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_visitors_by_month", "support_wp_dashboard_widget_matomo_visitors_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_visitors_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}

	function support_wp_dashboard_widget_matomo_visitors_by_year()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-visitors-by-year-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_visitors_by_year", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_visitors_by_year')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_matomo_visitors_by_year()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_matomo_visitors_by_year();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-visitors-by-year-result',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_matomo_visitors_by_year()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_matomo_visitors_by_year'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_matomo_visitors_by_year']) ? sanitize_text_field($_REQUEST['support_wp_dashboard_widget_matomo_visitors_by_year']) : 0;

			$date = new DateTime();
			if($sub > 0) { $date->modify('-'.$sub.' year'); }
			
			$responseData = self::app_data('visitors_by_year', $sub);
			
			echo '<p class="support-wp-widget-title">'.esc_html__('Matomo / Visitors by month and year', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.esc_attr(date_i18n('Y', strtotime($date->format('Y-m-d')))).'</p>';
			if(isset($responseData) && is_array($responseData) && count($responseData) > 0)
			{
				$visits_prepared = [];
				foreach($responseData as $key => $value)
				{
					$m = date_i18n('M', strtotime($key));
					$visits_prepared[$m] = $value;
				}

				echo '<canvas id="support-wp-matomo-visitory-by-year" width="800" height="400" data-chart=\'' . esc_attr(wp_json_encode([
						"type" => "line",
						"data" => [
							"labels" => array_keys($visits_prepared),
							"datasets" => [
								[
									"label" => __('Visitors', 'support-wp'),
									"data" => array_values($visits_prepared),
									"pointBackgroundColor" => "#3c434a",
									"borderColor" => "#3858e9",
									"backgroundColor" => "transparent",
									"tension" => 0
								]
							]
						],
						"options" => [
							"plugins" => [
								"legend" => [
									"labels" => [
										"color" => "#3c434a",
										"font" => [
											"size" => 12
										]
									]
								]
							],
							"scales" => [
								"x" => [
									"grid" => [
										"color" => "#F6F7F7"
									],
									"ticks" => [
										"color" => "#3c434a",
										"font" => [
											"size" => 10
										]
									]
								],
								"y" => [
									"grid" => [
										"color" => "#F6F7F7"
									],
									"ticks" => [
										"color" => "#3c434a",
										"font" => [
											"size" => 10
										]
									]
								]
							]
						]
					])) . '\'>
				</canvas>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this year.', 'support-wp').'</p>';
			}
			
			echo '<div class="support-wp-action-wrapper">';
				echo '<a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_visitors_by_year", "support_wp_dashboard_widget_matomo_visitors_by_year": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_visitors_by_year')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_visitors_by_year", "support_wp_dashboard_widget_matomo_visitors_by_year": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_visitors_by_year')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}
	
	function support_wp_dashboard_widget_matomo_pages_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-pages-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_pages_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_pages_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_matomo_pages_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_matomo_pages_by_month();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-pages-by-month-result',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_matomo_pages_by_month()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_matomo_pages_by_month'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_matomo_pages_by_month']) ? sanitize_text_field($_REQUEST['support_wp_dashboard_widget_matomo_pages_by_month']) : 0;

			$date = new DateTime();
			if($sub > 0) { $date->modify('-'.$sub.' month'); }
			
			$responseData = self::app_data('pages', $sub);

			echo '<p class="support-wp-widget-title">'.esc_html__('Matomo / Popular pages by month', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.sprintf(esc_html__('20 most popular pages with the most visitors in %s', 'support-wp'), esc_attr(date_i18n('F Y', strtotime($date->format('Y-m-d'))))).'</p>';			
			if(isset($responseData) && is_array($responseData) && count($responseData) > 0)
			{
				echo '<table class="support-wp-table striped">';
					echo '<tr>';
						echo '<th>'.esc_html__('Page', 'support-wp').'</th>';
						echo '<th style="width:18%; text-align:right;">'.esc_html__('Visitors', 'support-wp').'</th>';
						echo '<th style="width:18%; text-align:right;">'.esc_html__('Ø Time on page', 'support-wp').'</th>';
						echo '<th style="width:18%; text-align:right;">'.esc_html__('Bounce rate', 'support-wp').'</th>';
					echo '</tr>';
					foreach($responseData as $value)
					{
						echo '<tr>';
							echo '<td>'.esc_html($value['label']).'</td>';
							echo '<td style="text-align:right;">'.esc_html($value['nb_visits']).'</td>';
							echo '<td style="text-align:right;">'.esc_html($value['avg_time_on_page']).' <small>sec.</small></td>';
							echo '<td style="text-align:right;">'.esc_html($value['bounce_rate']).'</td>';
						echo '</tr>';
					}
				echo '</table>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this month.', 'support-wp').'</p>';
			}

			echo '<div class="support-wp-action-wrapper">';
				echo '<a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_pages_by_month", "support_wp_dashboard_widget_matomo_pages_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_pages_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_pages_by_month", "support_wp_dashboard_widget_matomo_pages_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_pages_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}
	
	function support_wp_dashboard_widget_matomo_websites_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-websites-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_websites_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_websites_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_matomo_websites_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_matomo_websites_by_month();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-websites-by-month-result',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_matomo_websites_by_month()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_matomo_websites_by_month'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_matomo_websites_by_month']) ? sanitize_text_field($_REQUEST['support_wp_dashboard_widget_matomo_websites_by_month']) : 0;

			$date = new DateTime();
			if($sub > 0) { $date->modify('-'.$sub.' month'); }
			
			$responseData = self::app_data('websites', $sub);

			echo '<p class="support-wp-widget-title">'.esc_html__('Matomo / Inbound links from websites by month', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.sprintf(esc_html__('20 Best Referring Websites in %s', 'support-wp'), esc_attr(date_i18n('F Y', strtotime($date->format('Y-m-d'))))).'</p>';
			if(isset($responseData) && is_array($responseData) && count($responseData) > 0)
			{
				echo '<table class="support-wp-table striped">';
					echo '<tr>';
						echo '<th>'.esc_html__('Website', 'support-wp').'</th>';
						echo '<th style="width:18%; text-align:right;">'.esc_html__('Visitors', 'support-wp').'</th>';
						echo '<th style="width:18%; text-align:right;">'.esc_html__('Bounced', 'support-wp').'</th>';
					echo '</tr>';
					foreach($responseData as $value)
					{
						echo '<tr>';
							echo '<td>'.esc_html($value['label']).'</td>';
							echo '<td style="text-align:right;">'.esc_html($value['nb_visits']).'</td>';
							echo '<td style="text-align:right;">'.esc_html($value['bounce_count']).'</td>';
						echo '</tr>';
					}
				echo '</table>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this month.', 'support-wp').'</p>';
			}

			echo '<div class="support-wp-action-wrapper">';
				echo '<a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_websites_by_month", "support_wp_dashboard_widget_matomo_websites_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_websites_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_websites_by_month", "support_wp_dashboard_widget_matomo_websites_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_websites_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}
	
	function support_wp_dashboard_widget_matomo_summary_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-summary-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_summary_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_summary_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_matomo_summary_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_matomo_summary_by_month();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-summary-by-month-result',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_matomo_summary_by_month()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_matomo_summary_by_month'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_matomo_summary_by_month']) ? sanitize_text_field($_REQUEST['support_wp_dashboard_widget_matomo_summary_by_month']) : 0;

			$date = new DateTime();
			if($sub > 0) { $date->modify('-'.$sub.' month'); }
			
			$responseData = self::app_data('summary', $sub);

			echo '<p class="support-wp-widget-title">'.esc_html__('Matomo / Summary by month','support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.sprintf(esc_html__('Summary for the %s', 'support-wp'), esc_attr(date_i18n('F Y', strtotime($date->format('Y-m-d'))))).'</p>';
			if(isset($responseData))
			{
				echo '<div class="support-wp-chart">';
					if(isset($responseData['nb_uniq_visitors']))
					{
						echo '<div class="support-wp-chart-widget">
							<div class="support-wp-chart-widget-badge"><span>'.esc_html($responseData['nb_uniq_visitors']).'</span></div>
							<p class="support-wp-chart-widget-description">'.esc_html__('Visitors', 'support-wp').'</p>
						</div>';
					}
					if(isset($responseData['nb_actions']))
					{
						echo '<div class="support-wp-chart-widget">
							<div class="support-wp-chart-widget-badge"><span>'.esc_html($responseData['nb_actions']).'</span></div>
							<p class="support-wp-chart-widget-description">'.esc_html__('Actions', 'support-wp').'</p>
						</div>';
					}
					if(isset($responseData['avg_time_on_site']))
					{
						echo '<div class="support-wp-chart-widget">
							<div class="support-wp-chart-widget-badge"><span>'.esc_html($responseData['avg_time_on_site']).'<span class="small">'.esc_html__('sec.', 'support-wp').'</span></span></div>
							<p class="support-wp-chart-widget-description">'.esc_html__('Ø Time on page', 'support-wp').'</p>
						</div>';
					}
					if(isset($responseData['bounce_rate']))
					{
						echo '<div class="support-wp-chart-widget">
							<div class="support-wp-chart-widget-badge"><span>'.esc_html($responseData['bounce_rate']).'</span></div>
							<p class="support-wp-chart-widget-description">'.esc_html__('Bounce rate', 'support-wp').'</p>
						</div>';
					}
				echo '</div>';

				echo '<div class="support-wp-action-wrapper">';
					echo '<a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_summary_by_month", "support_wp_dashboard_widget_matomo_summary_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_summary_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
					if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_matomo_summary_by_month", "support_wp_dashboard_widget_matomo_summary_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_matomo_summary_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
				echo '</div>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this month.', 'support-wp').'</p>';
			}
		}
	}
	
	static function is_matomo_enabled($support_wp_matomo_host, $support_wp_matomo_id)
	{
		if(filter_var($support_wp_matomo_host, FILTER_VALIDATE_URL) && is_numeric($support_wp_matomo_id))
		{
			return true;
		}
		
		return false;
	}
	
}
