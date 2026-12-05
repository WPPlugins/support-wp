<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Cloudflare integration.
 *
 * Cloudflare is connected in WP Supra only: the app keeps this website's own read-only API
 * token and only sends the zone id and name here (SUPPORT_WP_MONITORING). The plugin keeps no
 * token; earlier versions stored one together with an hourly attack check, both are removed
 * here. The dashboard widgets read their figures from the app (SUPPORT_WP_MONITORING::get_app_stats),
 * which asks Cloudflare's GraphQL Analytics API, so cached and edge-blocked traffic is included.
 */
class SUPPORT_WP_CLOUDFLARE
{
	public function __construct()
	{
		// add options & settings
		add_filter('support_wp_options', [$this, 'support_wp_options']);
		add_filter('support_wp_deprecated_options', [$this, 'support_wp_deprecated_options']);
		add_filter('support_wp_deprecated_multisite_options', [$this, 'support_wp_deprecated_multisite_options']);

		add_action('admin_init', [$this, 'remove_legacy_attack_check']);

		// register dashboard widgets
		// a tab of Statistics (SUPPORT_WP_DASHBOARD::render_widgets())
		add_filter('support_wp_dashboard_sections', function($sections) { $sections['cloudflare'] = ['label' => esc_html__('Cloudflare', 'support-wp'), 'callback' => [$this, 'add_dashboard_widgets'], 'order' => 5]; return $sections; });

		// register ajax actions for dashboard widgets
		add_action('wp_ajax_support_wp_dashboard_widget_cloudflare_summary_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_cloudflare_summary_by_month']);
		add_action('wp_ajax_support_wp_dashboard_widget_cloudflare_requests_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_cloudflare_requests_by_month']);
		add_action('wp_ajax_support_wp_dashboard_widget_cloudflare_top_countries_by_month', [$this, 'wp_ajax_support_wp_dashboard_widget_cloudflare_top_countries_by_month']);
	}

	function support_wp_options($options)
	{
		$options['support_wp_cloudflare_id'] = '';
		$options['support_wp_cloudflare_name'] = '';

		return $options;
	}

	// Token, zone and attack check of earlier versions: the zone has to be connected again in WP Supra
	function support_wp_deprecated_options($options)
	{
		$options[] = 'support_wp_cloudflare_token';
		$options[] = 'support_wp_cloudflare_zone_id';
		$options[] = 'support_wp_cloudflare_zone_name';
		$options[] = 'support_wp_cloudflare_threshold';
		$options[] = 'support_wp_cloudflare_attack_state';
		$options[] = 'support_wp_admin_email_cloudflare_under_attack';
		$options[] = 'support_wp_cloudflare_last_action_at';

		return $options;
	}

	function support_wp_deprecated_multisite_options($site_options)
	{
		$site_options[] = 'support_wp_admin_email_cloudflare_under_attack';

		return $site_options;
	}

	// The hourly attack check of earlier versions
	function remove_legacy_attack_check()
	{
		if(wp_next_scheduled('support_wp_cloudflare_check_traffic'))
		{
			wp_clear_scheduled_hook('support_wp_cloudflare_check_traffic');
		}
	}

	/* ============================================================
	 * Dashboard widgets
	 * ============================================================ */

	function add_dashboard_widgets()
	{
		if(current_user_can('manage_options') && self::is_cloudflare_enabled(get_option('support_wp_cloudflare_id')) === true)
		{
			echo '<h2>'.esc_html__('Cloudflare', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-3">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_cloudflare_summary_by_month();
				echo '</div>';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_cloudflare_requests_by_month();
				echo '</div>';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_cloudflare_top_countries_by_month();
				echo '</div>';
			echo '</div>';
		}
	}

	function support_wp_dashboard_widget_cloudflare_summary_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-cloudflare-summary-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_summary_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_summary_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}

	function wp_ajax_support_wp_dashboard_widget_cloudflare_summary_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_cloudflare_summary_by_month();
				$data = ob_get_contents();
			ob_end_clean();

			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-cloudflare-summary-by-month-result',
				'data' => $data
			]));
		}
	}

	static function prepare_support_wp_dashboard_widget_cloudflare_summary_by_month()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_cloudflare_summary_by_month'))
		{
			global $supportWpHelper;

			$sub = isset($_REQUEST['support_wp_dashboard_widget_cloudflare_summary_by_month']) ? absint($_REQUEST['support_wp_dashboard_widget_cloudflare_summary_by_month']) : 0;

			$month_data = self::get_cloudflare_month_data($sub);

			echo '<p class="support-wp-widget-title">'.esc_html__('Cloudflare / Summary by month', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.sprintf(esc_html__('Summary for the %s', 'support-wp'), esc_html(date_i18n('F Y', strtotime($month_data['month'])))).'</p>';

			if($month_data['error'])
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($month_data['error']).'</div>';
			}
			else if(count($month_data['days']) > 0)
			{
				$totals = $month_data['summary'];

				echo '<div class="support-wp-chart">';
					echo '<div class="support-wp-chart-widget">
						<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->nsize((int) ($totals['requests'] ?? 0))).'</span></div>
						<p class="support-wp-chart-widget-description">'.esc_html__('Requests', 'support-wp').'</p>
					</div>';
					echo '<div class="support-wp-chart-widget">
						<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->nsize((int) ($totals['threats'] ?? 0))).'</span></div>
						<p class="support-wp-chart-widget-description">'.esc_html__('Threats blocked', 'support-wp').'</p>
					</div>';
					echo '<div class="support-wp-chart-widget">
						<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->nsize((int) ($totals['pageViews'] ?? 0))).'</span></div>
						<p class="support-wp-chart-widget-description">'.esc_html__('Page views', 'support-wp').'</p>
					</div>';
					echo '<div class="support-wp-chart-widget">
						<div class="support-wp-chart-widget-badge"><span>'.esc_html($supportWpHelper->bsize((int) ($totals['bytes'] ?? 0))).'</span></div>
						<p class="support-wp-chart-widget-description">'.esc_html__('Bandwidth', 'support-wp').'</p>
					</div>';
				echo '</div>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this month.', 'support-wp').'</p>';
			}

			echo '<div class="support-wp-action-wrapper">';
				echo '<a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_summary_by_month", "support_wp_dashboard_widget_cloudflare_summary_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_summary_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_summary_by_month", "support_wp_dashboard_widget_cloudflare_summary_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_summary_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}

	function support_wp_dashboard_widget_cloudflare_requests_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-cloudflare-requests-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_requests_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_requests_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}

	function wp_ajax_support_wp_dashboard_widget_cloudflare_requests_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_cloudflare_requests_by_month();
				$data = ob_get_contents();
			ob_end_clean();

			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-cloudflare-requests-by-month-result',
				'data' => $data
			]));
		}
	}

	static function prepare_support_wp_dashboard_widget_cloudflare_requests_by_month()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_cloudflare_requests_by_month'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_cloudflare_requests_by_month']) ? absint($_REQUEST['support_wp_dashboard_widget_cloudflare_requests_by_month']) : 0;

			$month_data = self::get_cloudflare_month_data($sub);

			echo '<p class="support-wp-widget-title">'.esc_html__('Cloudflare / Requests by day and month', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.esc_html(date_i18n('F Y', strtotime($month_data['month']))).'</p>';

			if($month_data['error'])
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($month_data['error']).'</div>';
			}
			else if(count($month_data['days']) > 0)
			{
				$requests_prepared = [];
				$threats_prepared = [];
				foreach($month_data['days'] as $day)
				{
					$label = isset($day['date']) ? date_i18n('j. M', strtotime($day['date'])) : '';
					$requests_prepared[$label] = isset($day['requests']) ? (int) $day['requests'] : 0;
					$threats_prepared[$label] = isset($day['threats']) ? (int) $day['threats'] : 0;
				}

				echo '<canvas id="support-wp-cloudflare-requests-by-month" width="800" height="400" data-chart=\'' . esc_attr(wp_json_encode([
						"type" => "line",
						"data" => [
							"labels" => array_keys($requests_prepared),
							"datasets" => [
								[
									"label" => __('Requests', 'support-wp'),
									"data" => array_values($requests_prepared),
									"pointBackgroundColor" => "#3c434a",
									"borderColor" => "#3858e9",
									"backgroundColor" => "transparent",
									"tension" => 0
								],
								[
									"label" => __('Threats blocked', 'support-wp'),
									"data" => array_values($threats_prepared),
									"pointBackgroundColor" => "#3c434a",
									"borderColor" => "#e1553f",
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
				echo '<a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_requests_by_month", "support_wp_dashboard_widget_cloudflare_requests_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_requests_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_requests_by_month", "support_wp_dashboard_widget_cloudflare_requests_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_requests_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}

	function support_wp_dashboard_widget_cloudflare_top_countries_by_month()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-cloudflare-top-countries-by-month-result" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_top_countries_by_month", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_top_countries_by_month')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}

	function wp_ajax_support_wp_dashboard_widget_cloudflare_top_countries_by_month()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_cloudflare_top_countries_by_month();
				$data = ob_get_contents();
			ob_end_clean();

			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-cloudflare-top-countries-by-month-result',
				'data' => $data
			]));
		}
	}

	static function prepare_support_wp_dashboard_widget_cloudflare_top_countries_by_month()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_cloudflare_top_countries_by_month'))
		{
			$sub = isset($_REQUEST['support_wp_dashboard_widget_cloudflare_top_countries_by_month']) ? absint($_REQUEST['support_wp_dashboard_widget_cloudflare_top_countries_by_month']) : 0;

			$month_data = self::get_cloudflare_month_data($sub);

			echo '<p class="support-wp-widget-title">'.esc_html__('Cloudflare / Top countries by month', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.sprintf(esc_html__('20 countries with the most requests in %s', 'support-wp'), esc_html(date_i18n('F Y', strtotime($month_data['month'])))).'</p>';

			if($month_data['error'])
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($month_data['error']).'</div>';
			}
			else if(count($month_data['countries']) > 0)
			{
				echo '<table class="support-wp-table striped">';
					echo '<tr>';
						echo '<th>'.esc_html__('Country', 'support-wp').'</th>';
						echo '<th style="width:30%; text-align:right;">'.esc_html__('Requests', 'support-wp').'</th>';
						echo '<th style="width:30%; text-align:right;">'.esc_html__('Threats blocked', 'support-wp').'</th>';
					echo '</tr>';
					foreach($month_data['countries'] as $row)
					{
						echo '<tr>';
							echo '<td>'.esc_html($row['country'] ?? '').'</td>';
							echo '<td style="text-align:right;">'.esc_html(number_format_i18n((int) ($row['requests'] ?? 0))).'</td>';
							echo '<td style="text-align:right;">'.esc_html(number_format_i18n((int) ($row['threats'] ?? 0))).'</td>';
						echo '</tr>';
					}
				echo '</table>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this month.', 'support-wp').'</p>';
			}

			echo '<div class="support-wp-action-wrapper">';
				echo '<a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_top_countries_by_month", "support_wp_dashboard_widget_cloudflare_top_countries_by_month": '.esc_attr($sub+1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_top_countries_by_month')).'" }\' class="button">'.esc_html__('Back', 'support-wp').'</a>';
				if($sub > 0) { echo ' <a href="#" data-support-wp-ajax data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_cloudflare_top_countries_by_month", "support_wp_dashboard_widget_cloudflare_top_countries_by_month": '.esc_attr($sub-1).', "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_cloudflare_top_countries_by_month')).'" }\' class="button">'.esc_html__('Next', 'support-wp').'</a>'; }
			echo '</div>';
		}
	}

	/**
	 * One month of figures from WP Supra (SUPPORT_WP_MONITORING::get_app_stats, cached there);
	 * all three widgets share it. The month is the one of the request, so the label is right
	 * even when the app answers with an error.
	 */
	static function get_cloudflare_month_data($sub)
	{
		$date = new DateTime('now', new DateTimeZone('UTC'));
		if($sub > 0) { $date->modify('first day of this month')->modify('-'.$sub.' month'); }
		$month = $date->format('Y-m-01');

		$stats = SUPPORT_WP_MONITORING::get_app_stats('cloudflare', $sub, 0);
		if(is_wp_error($stats))
		{
			return ['month' => $month, 'summary' => [], 'days' => [], 'countries' => [], 'error' => $stats->get_error_message()];
		}

		return [
			'month' => $month,
			'summary' => (array) ($stats['summary'] ?? []),
			'days' => (array) ($stats['requestsByDay'] ?? []),
			'countries' => (array) ($stats['countries'] ?? []),
			'error' => null,
		];
	}

	static function is_cloudflare_enabled($support_wp_cloudflare_id)
	{
		return is_string($support_wp_cloudflare_id) && preg_match('/^[a-f0-9]{32}$/i', $support_wp_cloudflare_id) === 1;
	}
}
