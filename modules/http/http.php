<?php

if(!defined('ABSPATH')) { exit; }

/**
 * API Analytics.
 *
 * While enabled, every outgoing HTTP request made through the WordPress
 * HTTP API (wp_remote_get/post/request/..., regardless of the underlying
 * cURL or streams transport) is timed and aggregated per host + path.
 * Works like the other Analytics modules: enabling it wipes the previous
 * data set, disabling it stores the end timestamp.
 */
class SUPPORT_WP_HTTP
{
	private $url = '';
	private $request_starts = [];

	private const DURATION_MS_WARN = 1000;
	private const DURATION_MS_HIGH = 3000;

	public function __construct()
	{
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		if(is_multisite())
		{
			// API Analytics is single-site only (matches the other Analytics modules).
		}
		else
		{
			// add options & settings
			add_action('admin_init', [$this, 'admin_init_register_settings']);
			add_filter('support_wp_options', [$this, 'support_wp_options']);

			// add tab
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 13);
			add_action('support_wp_settings_tab_database_http', [$this, 'support_wp_settings_tab_database_http'], 1);
			add_filter('support_wp_settings_tab_groups', function($groups) { $groups['database_http'] = 'support_wp_settings_database_http'; return $groups; });

			// add action
			add_action('admin_init', [$this, 'support_wp_query_analytics_http_clear']);
			add_action('support_wp_action', [$this, 'support_wp_query_analytics_http_clear_notice']);
		}

		// set the start and end dates when the toggle changes
		add_action('update_option_support_wp_query_analytics_http', [$this, 'handle_update_support_wp_query_analytics_http'], 10, 2);

		$support_wp_query_analytics_http = get_option('support_wp_query_analytics_http');
		if($support_wp_query_analytics_http === 'yes')
		{
			// hint to topbar
			add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_menu']);

			// log every outgoing HTTP API request
			add_filter('pre_http_request', [$this, 'mark_http_request_start'], 10, 3);
			add_action('http_api_debug', [$this, 'log_http_request'], 10, 5);
		}

		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}

	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_database_http', 'support_wp_query_analytics_http');
	}

	function support_wp_options($options)
	{
		$options['support_wp_query_analytics_http'] = 'no';
		$options['support_wp_query_analytics_http_start'] = '';
		$options['support_wp_query_analytics_http_end'] = '';

		return $options;
	}

	function support_wp_tabs($tabs)
	{
		$tabs['database_http'] = esc_html__('External API Analytics', 'support-wp');

		return $tabs;
	}

	/* ============================================================
	 * Logging
	 * ============================================================ */

	// 'pre_http_request' fires before every WP HTTP API request (cURL or streams
	// transport alike) and must return $preempt unchanged - it is only used
	// here to timestamp the start of the request.
	public function mark_http_request_start($preempt, $parsed_args, $url)
	{
		$this->request_starts[] = microtime(true);

		return $preempt;
	}

	public function log_http_request($response, $context, $class, $parsed_args, $url)
	{
		$start = array_pop($this->request_starts);
		if($start === null) { $start = microtime(true); }

		$duration_ms = (int) round((microtime(true) - $start) * 1000);

		$parsed_url = wp_parse_url((string) $url);
		$host = (!empty($parsed_url['host'])) ? $parsed_url['host'] : '(unknown)';
		$path = (!empty($parsed_url['path'])) ? $parsed_url['path'] : '/';

		$host = substr($host, 0, 191);
		$path = substr($path, 0, 191);

		$is_error = is_wp_error($response);
		$status_code = $is_error ? 0 : (int) wp_remote_retrieve_response_code($response);

		global $wpdb;

		$table = $wpdb->prefix.'support_wp_info_http_requests';
		$now = current_time('mysql');

		// atomic upsert – keeps concurrent/nested HTTP requests from racing
		$wpdb->query($wpdb->prepare(
			"INSERT INTO $table (host, path, usage_count, total_duration_ms, max_duration_ms, error_count, last_status_code, first_seen, last_seen)
			 VALUES (%s, %s, 1, %d, %d, %d, %d, %s, %s)
			 ON DUPLICATE KEY UPDATE
			   usage_count = usage_count + 1,
			   total_duration_ms = total_duration_ms + VALUES(total_duration_ms),
			   max_duration_ms = GREATEST(max_duration_ms, VALUES(max_duration_ms)),
			   error_count = error_count + VALUES(error_count),
			   last_status_code = VALUES(last_status_code),
			   last_seen = VALUES(last_seen)",
			$host,
			$path,
			$duration_ms,
			$duration_ms,
			$is_error ? 1 : 0,
			$status_code,
			$now,
			$now
		));
	}

	/* ============================================================
	 * Tab
	 * ============================================================ */

	function support_wp_settings_tab_database_http()
	{
		global $wpdb;

		$support_wp_query_analytics_http = get_option('support_wp_query_analytics_http');

		$date_format = get_option('date_format');
		$time_format = get_option('time_format');

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('API Analytics', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';

				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Outbound Request Tracking', 'support-wp').'</h3>';

				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_query_analytics_http">'.esc_html__('Enable API Analytics?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_query_analytics_http" name="support_wp_query_analytics_http" value="yes" '.checked('yes', $support_wp_query_analytics_http, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Activate to record every outgoing HTTP request made through the WordPress HTTP API (wp_remote_get/post/request, used by core, plugins and themes alike) while enabled. Each request is timed and aggregated per host and path (number of calls, average and peak duration, failed requests, last status code). This helps identify slow or unreliable external services. Query strings are never stored. Enabling this clears all previously collected data so each analysis starts clean; disable it again once you have enough data.', 'support-wp').'</span></div>';
				echo '</div>';

				if($support_wp_query_analytics_http === 'yes')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('API Analytics is currently enabled. Every outgoing HTTP request writes to the database. Please disable this feature once you have enough data to analyze.', 'support-wp').'</div>';
				}

				$table = $wpdb->prefix.'support_wp_info_http_requests';
				$row_count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", [$table]));
				$request_count = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(usage_count), 0) FROM %i", [$table]));

				$start = get_option('support_wp_query_analytics_http_start');
				$end = get_option('support_wp_query_analytics_http_end');

				$analytics_message = '';
				if(!empty($start) && empty($end))
				{
					$analytics_message = '<p><strong>'.sprintf(esc_html__('Active since %s.', 'support-wp'), esc_html(date_i18n($date_format.' '.$time_format, strtotime($start)))).'</strong></p>';
				}
				if(!empty($start) && !empty($end))
				{
					$analytics_message = '<p><strong>'.sprintf(esc_html__('The period from %s to %s was captured.', 'support-wp'), esc_html(date_i18n($date_format.' '.$time_format, strtotime($start))), esc_html(date_i18n('Y-m-d H:i', strtotime($end)))).'</strong></p>';
					$analytics_message .= '<p>'.esc_html__('When you restart, all previously collected data will be deleted.', 'support-wp').'</p>';
				}

				echo '<div class="support-wp-notice support-wp-notice-info">';
					if($analytics_message) { echo $analytics_message; }
					echo '<p>'.sprintf(esc_html__('%1$s endpoints from %2$s requests recorded', 'support-wp'), esc_html(number_format_i18n($row_count)), esc_html(number_format_i18n($request_count))).'</p>';
					echo '<p><a href="'.esc_url(wp_nonce_url(admin_url().'tools.php?page=support_wp&action=support_wp_query_analytics_http_clear#_support-wp-tab-database_http', 'support_wp_query_analytics_http_clear', '_support_wp_nonce')).'" class="button button-secondary">'.esc_html__('Clear', 'support-wp').'</a></p>';
				echo '</div>';

				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('External API usage', 'support-wp').'</h3>';

				$this->render_table([
					'table' => $table,
					'hash' => '#support-wp-tab-database_http',
					'per_page' => 50,
					'columns' => [
						'host' => __('Host', 'support-wp'),
						'path' => __('Path', 'support-wp'),
						'usage_count' => __('Calls', 'support-wp'),
						'avg_duration_ms' => __('Avg. duration', 'support-wp'),
						'max_duration_ms' => __('Max. duration', 'support-wp'),
						'error_count' => __('Errors', 'support-wp'),
						'last_status_code' => __('Last status', 'support-wp'),
						'last_seen' => __('Last seen', 'support-wp'),
					],
					'default_orderby' => 'usage_count',
					'default_order' => 'DESC',
					'sortable' => [
						'host',
						'path',
						'usage_count',
						'avg_duration_ms',
						'max_duration_ms',
						'error_count',
						'last_status_code',
						'last_seen',
					],
					'render_cb' => function($row, $field) {
						switch($field)
						{
							case 'host':
							{
								return '<code>'.esc_html($row->host).'</code>';
							}
							case 'path':
							{
								return '<code>'.esc_html($row->path).'</code>';
							}
							case 'usage_count':
							{
								return esc_html(number_format_i18n((int) $row->usage_count));
							}
							case 'avg_duration_ms':
							{
								$avg = ($row->usage_count > 0) ? ($row->total_duration_ms / $row->usage_count) : 0;
								return $this->duration_tag($avg);
							}
							case 'max_duration_ms':
							{
								return $this->duration_tag((float) $row->max_duration_ms);
							}
							case 'error_count':
							{
								return $this->error_tag((int) $row->error_count);
							}
							case 'last_status_code':
							{
								return $this->status_tag((int) $row->last_status_code);
							}
							case 'last_seen':
							{
								return $this->classify_last_seen($row->last_seen);
							}
							default:
							{
								return esc_html($row->$field);
							}
						}
					},
					'param_prefix' => 'qa_http',
				]);

			echo '</div>';

		echo '</div>';
	}

	/* ============================================================
	 * Generic table renderer (pagination + sorting)
	 * ============================================================ */

	private function sort_link($column, $orderby, $order, $hash, $param_ord, $param_dir)
	{
		$next = ($orderby === $column && strtoupper($order) === 'ASC') ? 'DESC' : 'ASC';

		return add_query_arg([
			$param_ord => $column,
			$param_dir => $next,
		]).$hash;
	}

	private function load_table_data($table_name, $per_page, $param_page, $param_ord, $param_dir, $sortable, $default_orderby, $default_order)
	{
		global $wpdb;

		// the sortable "column" that is actually a computed expression
		$orderby_map = [
			'avg_duration_ms' => '(total_duration_ms / GREATEST(usage_count, 1))',
		];

		$current_page = isset($_GET[$param_page]) ? max(1, intval($_GET[$param_page])) : 1;
		$offset = ($current_page - 1) * $per_page;

		$orderby = $_GET[$param_ord] ?? $default_orderby;
		if(!in_array($orderby, $sortable, true)) { $orderby = $default_orderby; }

		$order = strtoupper($_GET[$param_dir] ?? $default_order);
		$order = ($order === 'ASC') ? 'ASC' : 'DESC';

		$total_rows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table_name));
		$total_pages = ($total_rows > 0) ? (int) ceil($total_rows / $per_page) : 1;

		if(isset($orderby_map[$orderby]))
		{
			$sql = $wpdb->prepare("SELECT * FROM %i ORDER BY {$orderby_map[$orderby]} $order LIMIT %d OFFSET %d", $table_name, $per_page, $offset);
		}
		else
		{
			$sql = $wpdb->prepare("SELECT * FROM %i ORDER BY %i $order LIMIT %d OFFSET %d", $table_name, $orderby, $per_page, $offset);
		}

		return [
			'rows' => $wpdb->get_results($sql),
			'current_page' => $current_page,
			'total_pages' => $total_pages,
			'orderby' => $orderby,
			'order' => $order,
			'offset' => $offset,
			'total_rows' => $total_rows,
		];
	}

	public function render_table($args)
	{
		$prefix = $args['param_prefix'] ?? '';

		$param_page = $prefix.'_page';
		$param_ord = $prefix.'_ord';
		$param_dir = $prefix.'_dir';

		$data = $this->load_table_data($args['table'], $args['per_page'], $param_page, $param_ord, $param_dir, $args['sortable'], $args['default_orderby'], $args['default_order']);

		echo '<table class="widefat striped rounded">';
			echo '<thead>';
				echo '<tr>';
					echo '<th style="width:50px"><strong>#</strong></th>';
					foreach($args['columns'] as $field => $label)
					{
						echo '<th>';
							if(!empty($args['sortable']) && in_array($field, $args['sortable'], true))
							{
								echo '<a href="'.esc_url($this->sort_link($field, $data['orderby'], $data['order'], $args['hash'], $param_ord, $param_dir)).'">';
									echo '<strong>'.esc_html($label).'</strong>';
								echo '</a>';
							}
							else
							{
								echo '<strong>'.esc_html($label).'</strong>';
							}
						echo '</th>';
					}
				echo '</tr>';
			echo '</thead>';
			echo '<tbody>';
				if(!empty($data['rows']))
				{
					$i = $data['offset'] + 1;
					foreach($data['rows'] as $row)
					{
						echo '<tr>';
							echo '<td>'.esc_html($i).'</td>';
							foreach($args['columns'] as $field => $label)
							{
								echo '<td>'.$args['render_cb']($row, $field).'</td>';
							}
						echo '</tr>';
						$i++;
					}
				}
				else
				{
					echo '<tr>';
						echo '<td colspan="'.(count($args['columns']) + 1).'">'.esc_html__('No data available.', 'support-wp').'</td>';
					echo '</tr>';
				}
			echo '</tbody>';
		echo '</table>';

		if($data['total_pages'] > 1)
		{
			echo '<div class="tablenav bottom">';
				echo '<div class="tablenav-pages">';
					echo '<span class="displaying-num">'.intval($data['total_rows']).' items</span>';
					echo '<span class="pagination-links">';

						if($data['current_page'] > 1)
						{
							echo '<a class="first-page button" href="'.esc_url(add_query_arg([$param_page => 1]).$args['hash']).'"><span aria-hidden="true">&laquo;</span></a>&nbsp;';
							echo '<a class="prev-page button" href="'.esc_url(add_query_arg([$param_page => $data['current_page'] - 1]).$args['hash']).'"><span aria-hidden="true">&lsaquo;</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span>&nbsp;';
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>&nbsp;';
						}

						echo '<span class="paging-input"><span class="tablenav-paging-text">'.$data['current_page'].' of <span class="total-pages">'.$data['total_pages'].'</span></span></span>&nbsp;';

						if($data['current_page'] < $data['total_pages'])
						{
							echo '<a class="next-page button" href="'.esc_url(add_query_arg([$param_page => $data['current_page'] + 1]).$args['hash']).'"><span aria-hidden="true">&rsaquo;</span></a>&nbsp;';
							echo '<a class="last-page button" href="'.esc_url(add_query_arg([$param_page => $data['total_pages']]).$args['hash']).'"><span aria-hidden="true">&raquo;</span></a>';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>&nbsp;';
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>';
						}

					echo '</span>';
				echo '</div>';
				echo '<br class="clear">';
			echo '</div>';
		}
	}

	/* ============================================================
	 * Formatting
	 * ============================================================ */

	private function format_duration_ms($ms)
	{
		if($ms >= 1000)
		{
			return round($ms / 1000, 2).' s';
		}

		return round($ms).' ms';
	}

	private function duration_tag($ms)
	{
		$formatted = esc_html($this->format_duration_ms($ms));

		if($ms >= self::DURATION_MS_HIGH)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.$formatted.'</span>';
		}

		if($ms >= self::DURATION_MS_WARN)
		{
			return '<span class="support-wp-tag support-wp-tag-orange">'.$formatted.'</span>';
		}

		return '<span class="support-wp-tag">'.$formatted.'</span>';
	}

	private function error_tag($count)
	{
		$formatted = esc_html(number_format_i18n($count));

		if($count > 0)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.$formatted.'</span>';
		}

		return '<span class="support-wp-tag">'.$formatted.'</span>';
	}

	private function status_tag($code)
	{
		if($code <= 0)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.esc_html__('Failed', 'support-wp').'</span>';
		}

		if($code >= 500)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.esc_html($code).'</span>';
		}

		if($code >= 400)
		{
			return '<span class="support-wp-tag support-wp-tag-orange">'.esc_html($code).'</span>';
		}

		return '<span class="support-wp-tag">'.esc_html($code).'</span>';
	}

	private function classify_last_seen($last_seen)
	{
		if(empty($last_seen))
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.esc_html__('Unknown', 'support-wp').'</span>';
		}

		try
		{
			$seen = new DateTime($last_seen);
		}
		catch(Exception $e)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.esc_html__('Invalid date', 'support-wp').'</span>';
		}

		$end = get_option('support_wp_query_analytics_http_end');
		$now = empty($end) ? new DateTime() : new DateTime($end);
		$diff_days = (int) $now->diff($seen)->days;

		if($diff_days > 3)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.esc_html($last_seen).'</span>';
		}

		if($diff_days > 1)
		{
			return '<span class="support-wp-tag support-wp-tag-orange">'.esc_html($last_seen).'</span>';
		}

		return '<span class="support-wp-tag">'.esc_html($last_seen).'</span>';
	}

	/* ============================================================
	 * Admin bar hint
	 * ============================================================ */

	function admin_bar_menu($nodes)
	{
		add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning) { return true; });

		$nodes[] = [
			'id' => 'support_wp_query_analytics_http',
			'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.__('API Analytics active', 'support-wp'),
			'href' => admin_url().'tools.php?page=support_wp#_support-wp-tab-database_http',
			'parent' => 'support_wp',
		];

		return $nodes;
	}

	/* ============================================================
	 * Clear / lifecycle
	 * ============================================================ */

	function support_wp_query_analytics_http_clear()
	{
		if(isset($_REQUEST['action']) && $_REQUEST['action'] === 'support_wp_query_analytics_http_clear')
		{
			if(current_user_can('manage_options') && isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_query_analytics_http_clear'))
			{
				global $wpdb;

				$wpdb->query($wpdb->prepare("DELETE FROM %i", [
					$wpdb->prefix.'support_wp_info_http_requests'
				]));

				$location_url = admin_url().'tools.php?page=support_wp&action=support_wp_query_analytics_http_clear_notice&_support_wp_nonce='.wp_create_nonce('support_wp_query_analytics_http_clear_notice').'#_support-wp-tab-database_http';
				wp_redirect($location_url, 301);
				exit;
			}
		}
	}

	function support_wp_query_analytics_http_clear_notice()
	{
		if(isset($_REQUEST['action']) && $_REQUEST['action'] === 'support_wp_query_analytics_http_clear_notice')
		{
			if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_query_analytics_http_clear_notice'))
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('API analytics has been emptied.', 'support-wp').'</div>';
			}
		}
	}

	function handle_update_support_wp_query_analytics_http($old, $new)
	{
		global $wpdb;

		if((empty($old) || $old === 'no') && $new === 'yes')
		{
			update_option('support_wp_query_analytics_http_start', current_time('mysql'));
			update_option('support_wp_query_analytics_http_end', '');

			$wpdb->query($wpdb->prepare("DELETE FROM %i", [
				$wpdb->prefix.'support_wp_info_http_requests'
			]));
		}

		if($old === 'yes' && empty($new))
		{
			update_option('support_wp_query_analytics_http_end', current_time('mysql'));
		}
	}

	function support_wp_activate()
	{
		global $wpdb;

		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';

		$table = $wpdb->base_prefix.'support_wp_info_http_requests';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `$table` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`host` varchar(191) NOT NULL,
			`path` varchar(191) NOT NULL,
			`usage_count` int(11) DEFAULT 0 NOT NULL,
			`total_duration_ms` bigint(20) DEFAULT 0 NOT NULL,
			`max_duration_ms` int(11) DEFAULT 0 NOT NULL,
			`error_count` int(11) DEFAULT 0 NOT NULL,
			`last_status_code` smallint(6) DEFAULT 0 NOT NULL,
			`first_seen` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`last_seen` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`),
			UNIQUE KEY `host_path` (`host`(100), `path`(100))
		) $charset_collate;";

		dbDelta($sql);
	}

	function support_wp_deactivate()
	{

	}

	function support_wp_uninstall()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_info_http_requests'
		]));

		delete_option('support_wp_query_analytics_http');
		delete_option('support_wp_query_analytics_http_start');
		delete_option('support_wp_query_analytics_http_end');
	}
}
