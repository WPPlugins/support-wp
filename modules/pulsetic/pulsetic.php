<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_PULSETIC
{
	public function __construct()
	{
		// add options & settings
		add_filter('support_wp_options', [$this, 'support_wp_options']);
		add_filter('support_wp_deprecated_options', [$this, 'support_wp_deprecated_options']);

		// add meta tag
		add_action('wp_head', [$this, 'pulsetic_to_head']);
		
		// register dashboard widgets
		// a tab of Statistics (SUPPORT_WP_DASHBOARD::render_widgets())
		add_filter('support_wp_dashboard_sections', function($sections) { $sections['pulsetic'] = ['label' => esc_html__('Availability', 'support-wp'), 'callback' => [$this, 'add_dashboard_widgets'], 'order' => 2]; return $sections; });
		
		// register ajax actions for dashboard widgets
		add_action('wp_ajax_support_wp_dashboard_widget_pulsetic_uptime', [$this, 'wp_ajax_support_wp_dashboard_widget_pulsetic_uptime']);
		add_action('wp_ajax_support_wp_dashboard_widget_pulsetic_snapshots', [$this, 'wp_ajax_support_wp_dashboard_widget_pulsetic_snapshots']);
		add_action('wp_ajax_support_wp_dashboard_widget_pulsetic_events', [$this, 'wp_ajax_support_wp_dashboard_widget_pulsetic_events']);
	}
	
	function support_wp_options($options)
	{
		$options['support_wp_pulsetic_id'] = '';
		$options['support_wp_pulsetic_url'] = '';

		return $options;
	}

	// Pulsetic is connected in WP Supra only: the app creates or links the monitor and sends its id.
	// The plugin keeps no token; earlier versions stored one.
	function support_wp_deprecated_options($options)
	{
		$options[] = 'support_wp_pulsetic_token';
		$options[] = 'support_wp_pulsetic_last_action_at';

		return $options;
	}
	
	// Widget data from WP Supra (SUPPORT_WP_MONITORING::get_app_stats), in the shape of the former
	// Pulsetic API answers so the widgets render as before. Errors are shown as a notice.
	private static function app_data($widget)
	{
		global $supportWpHelper;

		$stats = SUPPORT_WP_MONITORING::get_app_stats('pulsetic');
		if(is_wp_error($stats))
		{
			$supportWpHelper->handle_wp_remote_error($stats);
			return null;
		}

		if($widget === 'uptime')
		{
			return (array) ($stats['uptime'] ?? []);
		}

		if($widget === 'snapshots')
		{
			return [
				'data' => array_map(function($row) {
					return [
						'hour' => $row['hour'],
						'node' => ['location' => $row['location'], 'title' => $row['title']],
						'average_time_total' => $row['averageTimeTotal'],
					];
				}, (array) ($stats['snapshots'] ?? [])),
			];
		}

		return array_map(function($row) {
			return ['created_at' => $row['createdAt'], 'type' => $row['type']];
		}, (array) ($stats['events'] ?? []));
	}

	function pulsetic_to_head()
	{
		$support_wp_pulsetic_id = get_option('support_wp_pulsetic_id');
		
		$is_pulsetic_enabled = $this->is_pulsetic_enabled($support_wp_pulsetic_id);
		if($is_pulsetic_enabled === true)
		{
			echo '<meta name="pulsetic" value="up">';
		}
	}
	
	function add_dashboard_widgets()
	{
		$support_wp_pulsetic_id = get_option('support_wp_pulsetic_id');
		$is_pulsetic_enabled = $this->is_pulsetic_enabled($support_wp_pulsetic_id);
		if(current_user_can('manage_options') && $is_pulsetic_enabled === true)
		{
			echo '<h2>'.esc_html__('Pulsetic', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-1">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_pulsetic_uptime();
				echo '</div>';
			echo '</div>';

			// full width each: the chart needs the room, the event list is long
			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-1">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_pulsetic_snapshots();
				echo '</div>';
			echo '</div>';

			echo '<div class="support-wp-settings-widget-wrapper support-wp-settings-widget-wrapper-1">';
				echo '<div class="support-wp-settings-widget">';
					$this->support_wp_dashboard_widget_pulsetic_events();
				echo '</div>';
			echo '</div>';

			//wp_add_dashboard_widget('support_wp_dashboard_widget_pulsetic_snapshots', esc_html__('Pulsetic / Uptime Statistics', 'support-wp'), [$this, 'support_wp_dashboard_widget_pulsetic_snapshots']);
			//wp_add_dashboard_widget('support_wp_dashboard_widget_pulsetic_events', esc_html__('Pulsetic / Uptime Events', 'support-wp'), [$this, 'support_wp_dashboard_widget_pulsetic_events']);
		}
	}
	
	function support_wp_dashboard_widget_pulsetic_uptime()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-monitoring-uptime" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_pulsetic_uptime", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_pulsetic_uptime')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}

	function wp_ajax_support_wp_dashboard_widget_pulsetic_uptime()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_pulsetic_uptime();
				$data = ob_get_contents();
			ob_end_clean();

			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-monitoring-uptime',
				'data' => $data
			]));
		}
	}

	// Availability over the last days as in the Pulsetic dashboard (one small answer from WP Supra
	// with all periods; the downtime comes in seconds)
	static function prepare_support_wp_dashboard_widget_pulsetic_uptime()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_pulsetic_uptime'))
		{
			$periods = self::app_data('uptime');

			echo '<p class="support-wp-widget-title">'.esc_html__('Pulsetic / Availability', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.esc_html__('Share of time the website was reachable', 'support-wp').'</p>';
			if(is_array($periods) && count($periods) > 0)
			{
				$label = function($days) {
					/* translators: %d: number of days */
					return (int) $days === 1 ? __('Last 24 hours', 'support-wp') : sprintf(__('Last %d days', 'support-wp'), (int) $days);
				};

				// The badges leave out the last 24 hours: four fit in one row
				echo '<div class="support-wp-chart">';
					foreach($periods as $period)
					{
						if((int) ($period['days'] ?? 0) <= 1) { continue; }
						echo '<div class="support-wp-chart-widget">
							<div class="support-wp-chart-widget-badge"><span>'.esc_html(self::format_uptime($period['uptime'] ?? null, 1)).'<span class="support-wp-chart-widget-unit">%</span></span></div>
							<p class="support-wp-chart-widget-description">'.esc_html($label($period['days'])).'</p>
						</div>';
					}
				echo '</div>';

				echo '<table class="support-wp-table" style="margin-top:20px;">';
					echo '<tr>';
						echo '<th>'.esc_html__('Period', 'support-wp').'</th>';
						echo '<th style="text-align:right;">'.esc_html__('Availability', 'support-wp').'</th>';
						echo '<th style="text-align:right;">'.esc_html__('Outages', 'support-wp').'</th>';
						echo '<th style="text-align:right;">'.esc_html__('Downtime', 'support-wp').'</th>';
						echo '<th style="text-align:right;">'.esc_html__('Longest outage', 'support-wp').'</th>';
					echo '</tr>';
					foreach($periods as $period)
					{
						$incidents = (int) ($period['incidents'] ?? 0);
						echo '<tr>';
							echo '<td>'.esc_html($label($period['days'] ?? 0)).'</td>';
							echo '<td style="text-align:right;">'.esc_html(self::format_uptime($period['uptime'] ?? null)).' %</td>';
							echo '<td style="text-align:right;">'.($incidents > 0 ? '<span class="support-wp-tag support-wp-tag-red">'.esc_html(number_format_i18n($incidents)).'</span>' : '<span class="support-wp-tag support-wp-tag-green">0</span>').'</td>';
							echo '<td style="text-align:right;">'.esc_html($incidents > 0 ? self::format_duration((int) ($period['downtimeSeconds'] ?? 0)) : '–').'</td>';
							echo '<td style="text-align:right;">'.esc_html(isset($period['longestIncidentSeconds']) && $incidents > 0 ? self::format_duration((int) $period['longestIncidentSeconds']) : '–').'</td>';
						echo '</tr>';
					}
				echo '</table>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this monitoring.', 'support-wp').'</p>';
			}
		}
	}

	// Up to three decimals like the Pulsetic dashboard, so short outages still show (99.988); the
	// badges have room for two
	private static function format_uptime($uptime, $decimals = 3)
	{
		if(!is_numeric($uptime)) { return '–'; }
		$formatted = number_format_i18n(max(0, min(1, (float) $uptime)) * 100, $decimals);
		// Without trailing zeros: 100 instead of 100.000
		$decimal = isset($GLOBALS['wp_locale']) ? $GLOBALS['wp_locale']->number_format['decimal_point'] : '.';
		return strpos($formatted, $decimal) === false ? $formatted : rtrim(rtrim($formatted, '0'), $decimal);
	}

	private static function format_duration($seconds)
	{
		$hours = intdiv($seconds, 3600);
		$minutes = intdiv($seconds % 3600, 60);
		if($hours > 0) { return $hours.' h '.$minutes.' min'; }
		return $minutes > 0 ? $minutes.' min' : $seconds.' s';
	}

	function support_wp_dashboard_widget_pulsetic_snapshots()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-monitoring-snapshots" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_pulsetic_snapshots", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_pulsetic_snapshots')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_pulsetic_snapshots()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_pulsetic_snapshots();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-monitoring-snapshots',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_pulsetic_snapshots()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_pulsetic_snapshots'))
		{
			$responseData = self::app_data('snapshots');

			echo '<p class="support-wp-widget-title">'.esc_html__('Pulsetic / Uptime Statistics', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.esc_html__('Uptime statistics for the last 7 days', 'support-wp').'</p>';
			if(isset($responseData) && is_array($responseData) && count($responseData) > 0)
			{
				$city_map = [
					'stockholm' => [
						'name' => esc_html__('Stockholm', 'support-wp'),
						'color' => '#64EEB1'
					],
					'new_york' => [
						'name' => esc_html__('New York', 'support-wp'),
						'color' => '#B0F68B'
					],
					'nuremberg' => [
						'name' => esc_html__('Nuremberg', 'support-wp'),
						'color' => '#F9F871'
					],
					'singapore' => [
						'name' => esc_html__('Singapur', 'support-wp'),
						'color' => '#8D6EBD'
					],
					'bangalore' => [
						'name' => esc_html__('Bangalore', 'support-wp'),
						'color' => '#9F5099'
					],
					'toronto' => [
						'name' => esc_html__('Toronto', 'support-wp'),
						'color' => '#A4316E'
					],
					'helsinki' => [
						'name' => esc_html__('Helsinki', 'support-wp'),
						'color' => '#DC97CD'
					],
					'london' => [
						'name' => esc_html__('London', 'support-wp'),
						'color' => '#934C00'
					],
					'sao-paulo' => [
						'name' => esc_html__('Sao Paulo', 'support-wp'),
						'color' => '#364954'
					],
					'los-angeles' => [
						'name' => esc_html__('Los Angeles', 'support-wp'),
						'color' => '#005746'
					],
					'johannesburg' => [
						'name' => esc_html__('Johannesburg', 'support-wp'),
						'color' => '#D9A36D'
					],
					'ashburn' => [
						'name' => esc_html__('Ashburn', 'support-wp'),
						'color' => '#00AC94'
					],
				];

				$snapshots_prepared = [];
				$labels_prepared = [];

				foreach($responseData['data'] as $snapshot)
				{
					$m = date_i18n('d.m.Y H:i', strtotime($snapshot['hour']));
					$labels_prepared[$m] = $m;

					$snapshot_node_location = $snapshot['node']['location'];
					if(isset($snapshots_prepared[$snapshot_node_location]))
					{
						$snapshots_prepared[$snapshot_node_location]['data'][] = $snapshot['average_time_total'];
					}
					else
					{
						$snapshots_prepared[$snapshot_node_location] = [
							'label' => isset($city_map[$snapshot_node_location]['name']) ? $city_map[$snapshot_node_location]['name'] : $snapshot['node']['title'],
							'data' => [$snapshot['average_time_total']],
							'pointBackgroundColor' => '#3c434a',
							'borderColor' => isset($city_map[$snapshot_node_location]['color']) ? $city_map[$snapshot_node_location]['color'] : '#3858e9',
							'backgroundColor' => 'transparent',
							'lineTension' => 0
						];
					}
				}

				// Overload: Change order from last to first
				$labels_prepared = array_reverse($labels_prepared);
				foreach($snapshots_prepared as $key => $value)
				{
					$snapshots_prepared[$key]['data'] = array_reverse($value['data']);
				}
				echo '<canvas id="support-wp-pulsetic-uptime" width="1200" height="400" data-chart=\'' . esc_attr(wp_json_encode([
						"type" => "line",
						"data" => [
							"labels" => array_keys($labels_prepared),
							"datasets" => array_values($snapshots_prepared)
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
				echo '<p>'.esc_html__('No data is available for this monitoring.', 'support-wp').'</p>';
			}
		}
	}
	
	function support_wp_dashboard_widget_pulsetic_events()
	{
		echo '<div class="support-wp-dashboard-widget">';
			echo '<div class="inner">';
				echo '<div id="support-wp-dashboard-widget-monitoring-events" data-support-wp-ajax-load data-support-wp-attributes=\'{ "action": "support_wp_dashboard_widget_pulsetic_events", "_support_wp_nonce": "'.esc_attr(wp_create_nonce('support_wp_dashboard_widget_pulsetic_events')).'" }\'">';
					echo '<div class="support-wp-spinner-inline"></div>';
				echo '</div>';
			echo '</div>';
		echo '</div>';
	}
	
	function wp_ajax_support_wp_dashboard_widget_pulsetic_events()
	{
		if(current_user_can('manage_options'))
		{
			ob_start();
				$this->prepare_support_wp_dashboard_widget_pulsetic_events();
				$data = ob_get_contents();
			ob_end_clean();
			
			wp_die(wp_json_encode([
				'item' => '#support-wp-dashboard-widget-monitoring-events',
				'data' => $data
			]));
		}
	}
	
	static function prepare_support_wp_dashboard_widget_pulsetic_events()
	{
		if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_dashboard_widget_pulsetic_events'))
		{
			$responseData = self::app_data('events');
			
			echo '<p class="support-wp-widget-title">'.esc_html__('Pulsetic / Uptime events', 'support-wp').'</p>';
			echo '<p class="support-wp-widget-description">'.esc_html__('Events of the last 14 days', 'support-wp').'</p>';
			if(isset($responseData) && is_array($responseData) && count($responseData) > 0)
			{
				$event_map = [
					'MonitorOnline' => [
						'status' => 'green',
						'text' => __('Online', 'support-wp')
					],
					'MonitorOffline' => [
						'status' => 'red',
						'text' => __('Offline', 'support-wp')
					],
				];

				echo '<table class="support-wp-table">';
					echo '<tr>';
						echo '<th>'.esc_html__('Date', 'support-wp').'</th>';
						echo '<th style="width:30%; text-align:right;">'.esc_html__('Event', 'support-wp').'</th>';
					echo '</tr>';
					foreach($responseData as $event)
					{
						echo '<tr>';
							echo '<td>'.esc_html(date_i18n('d.m.Y - H:i', strtotime($event['created_at']))).'</td>';
							echo '<td style="text-align:right;">'.(isset($event_map[$event['type']]) ? '<span class="support-wp-tag support-wp-tag-'.esc_attr($event_map[$event['type']]['status']).'">'.esc_html($event_map[$event['type']]['text']).'</span>' : esc_attr($event['type'])).'</td>';
						echo '</tr>';
					}
				echo '</table>';
			}
			else
			{
				echo '<p>'.esc_html__('No data is available for this monitoring.', 'support-wp').'</p>';
			}
		}
	}
	
	static function is_pulsetic_enabled($support_wp_pulsetic_id)
	{
		if(is_numeric($support_wp_pulsetic_id))
		{
			return true;
		}
		
		return false;
	}
	
}
