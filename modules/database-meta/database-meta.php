<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_DATABASE_META
{
	private $url = '';
	private $meta_usage_queue = [];
	
	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		if(is_multisite()) {}
		else
		{
			// add options & settings
			add_action('admin_init', [$this, 'admin_init_register_settings']);
			add_filter('support_wp_options', [$this, 'support_wp_options']);

			// add tab
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 12);
			add_action('support_wp_settings_tab_database_meta', [$this, 'support_wp_settings_tab_database_meta'], 1);
			add_filter('support_wp_settings_tab_groups', function($groups) { $groups['database_meta'] = 'support_wp_settings_database_meta'; return $groups; });

			// add action
			add_action('admin_init', [$this, 'support_wp_query_analytics_meta_clear']);
			add_action('support_wp_action', [$this, 'support_wp_query_analytics_meta_clear_notice']);
		}

		// Set the start and end dates
		add_action('update_option_support_wp_query_analytics_meta', [$this, 'handle_update_support_wp_query_analytics_meta'], 10, 2);

		$support_wp_query_analytics_meta = get_option('support_wp_query_analytics_meta');
		if($support_wp_query_analytics_meta === 'yes')
		{
			// hint to topbar
			add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_menu']);

			// log meta queries
			if(!defined('SAVEQUERIES')) { define('SAVEQUERIES', true); }
    		add_action('shutdown', [$this, 'collect_savequeries_for_meta']);
		}

		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}
	
	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_database_meta', 'support_wp_query_analytics_meta');
	}
	
	function support_wp_options($options)
	{
		$options['support_wp_query_analytics_meta'] = 'no';
		$options['support_wp_query_analytics_meta_start'] = '';
		$options['support_wp_query_analytics_meta_end'] = '';
		
		return $options;
	}
	
	function support_wp_tabs($tabs)
	{
		$tabs['database_meta'] = esc_html__('Meta Analytics', 'support-wp');
		
		return $tabs;
	}
	
	function support_wp_settings_tab_database_meta()
	{
		global $wpdb;
		
		$support_wp_query_analytics_meta = get_option('support_wp_query_analytics_meta');

		$date_format = get_option('date_format');
		$time_format = get_option('time_format');

		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Meta Analytics', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';

				// meta 
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Meta Tracking', 'support-wp').'</h3>';

				if(defined('SAVEQUERIES') && SAVEQUERIES === false)
                {
                    echo '<div class="support-wp-notice support-wp-notice-error">';
                        echo __('Warning: The PHP constant SAVEQUERIES is set to FALSE in wp-config.php. Query Analytics cannot collect any queries unless SAVEQUERIES is enabled.', 'support-wp');
                    echo '</div>';
                }
				
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_query_analytics_meta">'.esc_html__('Enable Meta Analytics?', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_query_analytics_meta" name="support_wp_query_analytics_meta" value="yes" '.checked('yes', $support_wp_query_analytics_meta, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Activate to track how often WordPress metadata are requested during page loads. This helps identify frequently queried data and reveals optimization potential. Please note that this function automatically clears all previously collected data when activated so that each analysis begins with a clean dataset. Since the function records large amounts of information very quickly, it should only be enabled during the actual analysis process and disabled again immediately afterwards.', 'support-wp').'</span></div>';
				echo '</div>';

				// meta warning
				if($support_wp_query_analytics_meta === 'yes')
				{
					echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Meta Analytics is currently enabled. All WordPress database queries are logged, which consumes a lot of resources. Please disable this feature once you have enought data to analyze the keys.', 'support-wp').'</div>';
				}

				// meta info notice
				$support_wp_info_database_meta_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(id) FROM %i", [$wpdb->prefix.'support_wp_info_database_meta']));
				
				$support_wp_query_analytics_meta_start = get_option('support_wp_query_analytics_meta_start');
				$support_wp_query_analytics_meta_end = get_option('support_wp_query_analytics_meta_end');

				$analytics_message_meta = '';
				if(!empty($support_wp_query_analytics_meta_start) && empty($support_wp_query_analytics_meta_end))
				{
    				$analytics_message_meta = '<p><strong>'.sprintf(esc_html__('Active since %s.', 'support-wp'), esc_html(date_i18n($date_format.' '.$time_format, strtotime($support_wp_query_analytics_meta_start)))).'</strong></p>';
				}
				if(!empty($support_wp_query_analytics_meta_start) && !empty($support_wp_query_analytics_meta_end))
				{
					$analytics_message_meta = '<p><strong>'.sprintf(esc_html__('The period from %s to %s was captured.', 'support-wp'),esc_html(date_i18n($date_format.' '.$time_format, strtotime($support_wp_query_analytics_meta_start))), esc_html(date_i18n('Y-m-d H:i', strtotime($support_wp_query_analytics_meta_end)))).'</strong></p>';
					$analytics_message_meta .= '<p>'.esc_html__('When you restart, all previously collected data will be deleted.', 'support-wp').'</p>';
				}

				echo '<div class="support-wp-notice support-wp-notice-info">';
					if($analytics_message_meta) { echo $analytics_message_meta; }
					echo '<p>'.sprintf(esc_html__('%s Metas registered', 'support-wp'), esc_attr($support_wp_info_database_meta_count)).'</p>';
					echo '<p><a href="'.esc_url(wp_nonce_url(admin_url().'tools.php?page=support_wp&action=support_wp_query_analytics_meta_clear#_support-wp-tab-database_meta', 'support_wp_query_analytics_meta_clear', '_support_wp_nonce')).'" class="button button-secondary">'.esc_html__('Clear', 'support-wp').'</a></p>';
				echo '</div>';

				// meta table
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Meta usage', 'support-wp').'</h3>';
				echo '<p>'.__('This list shows the captured meta_keys used and how frequently they appeared in actual SQL queries.', 'support-wp').'</p>';

				// Filter lesen
				$prefix = 'qa_a';
				$group = $_GET[$prefix.'_flt_view'] ?? '';

				// Dynamische Spalten definieren
				$columns = [
					'meta_key' => __('Meta Key', 'support-wp'),
					'meta_value' => __('Meta Value', 'support-wp'),
					'usage_count' => __('Usage Count', 'support-wp'),
					'query_structure' => __('Structure', 'support-wp'),
					'recommendation' => __('Recommendation', 'support-wp'),
					'first_seen' => __('First seen', 'support-wp'),
					'last_seen' => __('Last seen', 'support-wp')
				];

				// Aggregierte Ansicht → Columns ersetzen
				if($group === 'grouped')
				{
					$columns = [
						'meta_key' => __('Meta Key', 'support-wp'),
						'usage_count' => __('Total Usage', 'support-wp'),
						'structures' => __('Distinct Structures', 'support-wp'),
						'first_seen' => __('First Seen', 'support-wp'),
						'last_seen' => __('Last Seen', 'support-wp')
					];
				}

				$this->render_table([
					'table' => $wpdb->prefix.'support_wp_info_database_meta',
					'hash' => '#support-wp-tab-database_meta',
					'per_page'=> 10,
					'columns' => $columns,
					'default_orderby' => 'usage_count',
					'default_order' => 'DESC',
					'sortable' => [
						'meta_key',
						'meta_value',
						'usage_count',
						'first_seen',
						'last_seen'
					],
					'filters' => [
						'view' => [
        					'' => __('Detailed view', 'support-wp'),
        					'grouped' => __('Grouped by Meta Key', 'support-wp'),
    					]
					],
					'render_cb' => function($row, $field) {
						switch($field) {
							case 'last_seen': {
								return $this->classify_last_seen($row->last_seen);
							}
							case 'meta_value': {
								return $this->render_json_value($row->meta_value);
							}
							case 'recommendation': {
								$patterns = $this->classify_pattern($row->query_structure);
								$recommondations = $this->prepare_recommondations($row->meta_key, $patterns, $row->usage_count);
								return $this->render_recommendations($recommondations);
							}
							default: {
								return esc_html($row->$field);
							}
						}
					},
					'param_prefix' => $prefix,
				]);

			echo '</div>';

		echo '</div>';
	}

    private function sort_link($column, $orderby, $order, $hash, $param_ord, $param_dir)
	{
		$next = ($orderby === $column && $order === strtoupper('ASC')) ? 'DESC' : 'ASC';

		return add_query_arg([
			$param_ord => $column,
			$param_dir => $next
		]).$hash;
	}

	private function load_table_data($table_name, $allowed_columns, $per_page, $hash, $param_page, $param_ord, $param_dir, $param_filter_prefix, $filters = [], $sortable = [], $default_orderby = '', $default_order = 'DESC')
	{
		global $wpdb;

		// Pagination
		$current_page = isset($_GET[$param_page]) ? max(1, intval($_GET[$param_page])) : 1;
		$offset = ($current_page - 1) * $per_page;

		// Sortierung
		$orderby = $_GET[$param_ord] ?? $default_orderby;
		if(!in_array($orderby, $sortable, true)) { $orderby = $default_orderby; }

		$order = strtoupper($_GET[$param_dir] ?? $default_order);
		$order = ($order === 'ASC') ? 'ASC' : 'DESC';

		// Filter lesen
		$group = $_GET[$param_filter_prefix.'view'] ?? '';

		// Aggregierte Ansicht mit GROUP BY meta_key
		if($group === 'grouped')
		{
			$select_parts = [];
			foreach($allowed_columns as $col)
			{
				switch ($col) {
					case 'meta_key': {
						$select_parts[] = 'meta_key';
						break;
					}
					case 'usage_count': {
						$select_parts[] = 'SUM(usage_count) AS usage_count';
						break;
					}
					case 'structures': {
						$select_parts[] = 'COUNT(DISTINCT query_hash) AS structures';
						break;
					}
					case 'first_seen': {
						$select_parts[] = 'MIN(first_seen) AS first_seen';
						break;
					}
					case 'last_seen': {
						$select_parts[] = 'MAX(last_seen) AS last_seen';
						break;
					}
				}
			}

			$total_rows = $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT meta_key) FROM %i", $table_name));
			$sql = $wpdb->prepare("SELECT ".implode(',', $select_parts)." FROM %i GROUP BY meta_key ORDER BY %i $order LIMIT %d OFFSET %d", $table_name, $orderby, $per_page, $offset);
			return [
				'rows' => $wpdb->get_results($sql),
				'current_page'=> $current_page,
				'total_pages' => max(1, ceil($total_rows / $per_page)),
				'orderby' => $orderby,
				'order' => $order,
				'offset' => $offset,
				'total_rows' => $total_rows
			];
		}

		$total_rows = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table_name));
		$sql = $wpdb->prepare("SELECT * FROM %i ORDER BY %i $order LIMIT %d OFFSET %d", $table_name, $orderby, $per_page, $offset);
		return [
			'rows' => $wpdb->get_results($sql),
			'current_page'=> $current_page,
			'total_pages' => max(1, ceil($total_rows / $per_page)),
			'orderby' => $orderby,
			'order' => $order,
			'offset' => $offset,
			'total_rows' => $total_rows
		];
	}

	public function render_table($args)
	{
		$prefix = $args['param_prefix'] ?? '';

		$args['param_page'] = $prefix.'_page';
		$args['param_ord'] = $prefix.'_ord';
		$args['param_dir'] = $prefix.'_dir';
		$args['param_filter_prefix'] = $prefix.'_flt_';

		$data = $this->load_table_data($args['table'], array_keys($args['columns']), $args['per_page'], $args['hash'], $args['param_page'], $args['param_ord'], $args['param_dir'], $args['param_filter_prefix'], $args['filters'], $args['sortable'], $args['default_orderby'], $args['default_order']);

		if(!empty($args['filters']))
		{
			echo '<div class="support-wp-filters">';
				foreach ($args['filters'] as $filter_key => $options)
				{
					$param = $args['param_filter_prefix'].$filter_key;
					$current = $_GET[$param] ?? '';

					foreach($options as $value => $label)
					{
						$url = add_query_arg($param, $value).$args['hash'];
						$class = ($current === $value) ? 'button button-primary' : 'button';
						echo '<a href="'.esc_url($url).'" class="'.$class.'">'.esc_html($label).'</a>';
					}
				}
			echo '</div>';
		}

		echo '<table class="widefat striped rounded">';
			echo '<thead>';
				echo '<tr>';
					echo '<th style="width:50px"><strong>#</strong></th>';
					foreach ($args['columns'] as $field => $label)
					{
						echo '<th>';
							if(!empty($args['sortable']) && in_array($field, $args['sortable'], true))
							{
								echo '<a href="'.esc_url($this->sort_link($field, $data['orderby'], $data['order'], $args['hash'], $args['param_ord'], $args['param_dir'])).'">';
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

				echo '<div class="alignleft actions bulkactions"></div>';
				echo '<div class="alignleft actions"></div>';
				echo '<div class="tablenav-pages">';

					echo '<span class="displaying-num">'.intval($data['total_rows']).' items</span>';
					echo '<span class="pagination-links">';

						// First page
						if($data['current_page'] > 1)
						{
							echo '<a class="first-page button" href="'.esc_url(add_query_arg([$args['param_page'] => 1]).$args['hash']).'"><span class="screen-reader-text">First page</span><span aria-hidden="true">«</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>&nbsp;';
						}

						// Prev page
						if($data['current_page'] > 1)
						{
							$prev = $data['current_page'] - 1;
							echo '<a class="prev-page button" href="'.esc_url(add_query_arg([$args['param_page'] => $prev]).$args['hash']).'"><span class="screen-reader-text">Previous page</span><span aria-hidden="true">‹</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>&nbsp;';
						}

						// Current page display
						echo '<span class="screen-reader-text">Current Page&nbsp;</span>';
						echo '<span id="table-paging" class="paging-input">';
							echo '<span class="tablenav-paging-text">'.$data['current_page'].' of <span class="total-pages">'.$data['total_pages'].'</span></span>';
						echo '</span>&nbsp;';

						// Next page
						if($data['current_page'] < $data['total_pages'])
						{
							$next = $data['current_page'] + 1;
							echo '<a class="next-page button" href="'.esc_url(add_query_arg([$args['param_page'] => $next]).$args['hash']).'"><span class="screen-reader-text">Next page</span><span aria-hidden="true">›</span></a>&nbsp;';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>&nbsp;';
						}

						// Last page
						if($data['current_page'] < $data['total_pages'])
						{
							echo '<a class="last-page button" href="'.esc_url(add_query_arg([$args['param_page'] => $data['total_pages']]).$args['hash']).'"><span class="screen-reader-text">Last page</span><span aria-hidden="true">»</span></a>';
						}
						else
						{
							echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>';
						}

					echo '</span>';
				echo '</div>';

				echo '<br class="clear">';
			echo '</div>';
		}
	}

	public function collect_savequeries_for_meta()
	{
		global $wpdb;

		if(empty($wpdb->queries)) { return; }

		$table = $wpdb->prefix.'support_wp_info_database_meta';
		$postmeta = $wpdb->prefix.'postmeta';

		foreach($wpdb->queries as $entry)
		{

			// Format: [ SQL, time, callstack ]
			if(!is_array($entry) || count($entry) < 1) { continue; }

			$sql = $entry[0];

			if(!is_string($sql)) { continue; }

			// Nur Meta-Queries erfassen
			if(stripos($sql, $postmeta) === false) { continue; }

			// Extract Meta Keys, Values, Structure
			$meta_keys = $this->extract_meta_keys($sql);
			$meta_values = $this->extract_meta_values($sql);
			$structure = $this->extract_query_structure($sql);

			if(empty($meta_keys) && empty($meta_values)) { continue; }

			// Hash identifiziert die Query-Struktur
			$hash = md5($structure);

			foreach($meta_keys as $key)
			{
				$existing_id = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE meta_key = %s AND query_hash = %s LIMIT 1", $key, $hash));
				if($existing_id)
				{
					$wpdb->query($wpdb->prepare("UPDATE $table SET usage_count = usage_count + 1, last_seen = CURRENT_TIMESTAMP, query_structure = %s WHERE id = %d", $structure, $existing_id));
				}
				else
				{
					// Neu einfügen
					$wpdb->insert($table, [
						'meta_key' => $key,
						'meta_value' => json_encode($meta_values),
						'usage_count' => 1,
						'query_hash' => $hash,
						'query_structure'=> $structure,
						'first_seen' => current_time('mysql'),
						'last_seen' => current_time('mysql')
					], [
						'%s','%s','%d','%s','%s','%s','%s'
					]);
				}
			}
		}
	}

	private function extract_meta_keys($sql)
	{
		$keys = [];

		$patterns = [
			// meta_key = 'foo'
			'/meta_key\s*=\s*\'([^\'"]+)\'/i',

			// alias.meta_key = 'foo'
			'/\.\s*meta_key\s*=\s*\'([^\'"]+)\'/i',

			// meta_key LIKE 'foo%'
			'/meta_key\s+like\s+\'([^\'"]+)\'/i',

			// meta_key IN ('a','b','c')
			'/meta_key\s+in\s*\(\s*([^)]+)\)/i',
		];

		foreach($patterns as $pattern)
		{
			if(preg_match_all($pattern, $sql, $matches))
			{
				foreach($matches[1] as $item)
				{
					// Falls IN ('a','b','c')
					if(strpos($item, ',') !== false)
					{
						$arr = array_map(function($v) {
							return trim($v, " '\"");
						}, explode(',', $item));

						$keys = array_merge($keys, $arr);
					}
					else
					{
						$keys[] = trim($item);
					}
				}
			}
		}

		return array_unique(array_map('sanitize_text_field', $keys));
	}

	private function extract_meta_values($sql)
	{
		$values = [];

		$patterns = [
			'/meta_value\s*=\s*\'([^\'"]+)\'/i',
			'/meta_value\s+like\s+\'([^\'"]+)\'/i',
			'/meta_value\s*>\s*([0-9.]+)/i',
			'/meta_value\s*<\s*([0-9.]+)/i',
		];

		foreach($patterns as $pattern)
		{
			if(preg_match_all($pattern, $sql, $matches))
			{
				foreach($matches[1] as $v)
				{
					$values[] = sanitize_text_field($v);
				}
			}
		}

		return $values;
	}

	private function extract_query_structure($sql)
	{
		$where = '';
		$order = '';

		// WHERE … (endet vor ORDER BY, LIMIT oder Query-Ende)
		if(preg_match('/\bWHERE\b(.+?)(\bORDER\s+BY\b|\bLIMIT\b|$)/is', $sql, $m))
		{
			$where = trim($m[1]);
		}

		// ORDER BY … (endet vor LIMIT oder Query-Ende)
		if(preg_match('/\bORDER\s+BY\b(.+?)(\bLIMIT\b|$)/is', $sql, $m))
		{
			$order = trim($m[1]);
		}

		return "WHERE $where | ORDER $order";
	}

    public static function classify_pattern($structure)
    {
        $structure = strtolower($structure);

        $patterns = [];

        // Meta Key Filters
        if(strpos($structure, 'meta_key =') !== false)
		{
            $patterns[] = 'filter_exact_key';
        }
        if(strpos($structure, 'meta_key like') !== false)
		{
            $patterns[] = 'filter_key_like';
        }
        if(strpos($structure, 'meta_key in') !== false)
		{
            $patterns[] = 'filter_key_in';
        }

        // Meta Value Filters
        if(strpos($structure, 'meta_value =') !== false)
		{
            $patterns[] = 'filter_exact_value';
        }
        if(strpos($structure, 'meta_value like') !== false)
		{
            $patterns[] = 'filter_value_like';
        }
        if(preg_match('/meta_value\s*[<>]=?/', $structure))
		{
            $patterns[] = 'filter_value_range';
        }

        // Sorting
        if(strpos($structure, 'order by meta_value') !== false)
		{
            $patterns[] = 'sort_value';
        }
        if(strpos($structure, 'order by meta_key') !== false)
		{
            $patterns[] = 'sort_key';
        }

        // JOIN Pattern
        if(strpos($structure, 'post_id in') !== false)
		{
            $patterns[] = 'join_post_id';
        }

        return $patterns ?: ['unknown'];
    }

    public static function prepare_recommondations($meta_key, $patterns, $usage_count)
    {
        $indexes = [];

        $p = $patterns;

        // Ein Filter nur auf meta_key braucht keinen Index: WordPress legt meta_key(191) selbst an

        // meta_key + meta_value Kombination
        if(in_array('filter_exact_key', $p) && (in_array('filter_exact_value', $p) || in_array('filter_value_like', $p)))
		{
            $indexes[] = [
                'type' => 'KEY(meta_key, meta_value(50))',
                'sql' => 'ADD KEY idx_meta_key_value (`meta_key`, `meta_value`(50))',
                'reason' => __('Filters by both meta_key and meta_value.', 'support-wp'),
            ];
        }

        // Sortierung auf meta_value
        // (same columns as the meta_key + meta_value index above, so only when that one is not recommended)
        if(in_array('sort_value', $p) && empty($indexes)) {
            $indexes[] = [
                'type' => 'KEY(meta_key, meta_value(50))',
                'sql'  => 'ADD KEY idx_meta_sort (`meta_key`, `meta_value`(50))',
                'reason' =>	__('ORDER BY meta_value detected.', 'support-wp'),
            ];
        }

        // JOIN auf post_id
        if(in_array('join_post_id', $p)) {
            $indexes[] = [
                'type' => 'KEY(post_id, meta_key)',
                'sql'  => 'ADD KEY idx_post_id_meta_key (`post_id`, `meta_key`)',
                'reason' => __('JOIN on meta.post_id detected.', 'support-wp'),
            ];
        }

        // Gewichtung nach Häufigkeit
        return [
            'meta_key' => $meta_key,
            'usage' => $usage_count,
            'patterns' => $patterns,
            'recommendation' => $indexes
        ];
    }

	private function render_recommendations($recommendations)
	{
		if(empty($recommendations['recommendation']))
		{
			return '<em>'.esc_html__('No index recommendations.', 'support-wp').'</em>';
		}
		
		$out = '';
		foreach($recommendations['recommendation'] as $rec)
		{
			$out .= '<p><strong>'.esc_html($rec['type']).'</strong> – '.esc_html($rec['reason']).'</p>';
		}

		return $out;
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

		$support_wp_query_analytics_end = get_option('support_wp_query_analytics_meta_end');
		$now = empty($support_wp_query_analytics_end) ? new DateTime() : new DateTime($support_wp_query_analytics_end);
		$diff_days = (int)$now->diff($seen)->days;

		if($diff_days > 3)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.$last_seen.'</span>';
		}

		if($diff_days > 1)
		{
			return '<span class="support-wp-tag support-wp-tag-orange">'.$last_seen.'</span>';
		}

		return '<span class="support-wp-tag">'.$last_seen.'</span>';
	}

	private function render_json_value($value, $level = 0)
	{
		if(!is_array($value))
		{
			$decoded = json_decode($value, true);
			if(json_last_error() === JSON_ERROR_NONE && is_array($decoded))
			{
				$value = $decoded;
			}
			else
			{
				return esc_html($value);
			}
		}

		$output = '';
		foreach($value as $key => $item)
		{
			if(is_array($item))
			{
				$output .= '<br>'.$this->render_json_value($item, $level + 1);
			}
			else
			{
				$output .= esc_html($item).'<br>';
			}
		}

		return $output;
	}

	// Admin Notice
	function admin_bar_menu($nodes)
	{
		add_filter('support_wp_admin_bar_main_node_title_has_warning', function($has_warning){ return true; });
		$nodes[] = [
			'id' => 'support_wp_query_analytics_meta',
			'title' => '<span class="ab-icon support-wp-icon-alert"></span>'.__('Meta Analytics active', 'support-wp'),
			'href' => admin_url().'tools.php?page=support_wp#_support-wp-tab-database_meta',
			'parent' => 'support_wp'
		];
		return $nodes;
	}

	// Clear meta analytics data
	function support_wp_query_analytics_meta_clear()
	{
		if(isset($_REQUEST['action']) && $_REQUEST['action'] === 'support_wp_query_analytics_meta_clear')
		{
			if(current_user_can('manage_options') && isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_query_analytics_meta_clear'))
			{
				global $wpdb;

				$wpdb->query($wpdb->prepare("DELETE FROM %i", [
					$wpdb->prefix.'support_wp_info_database_meta'
				]));

				$location_url = admin_url().'tools.php?page=support_wp&action=support_wp_query_analytics_meta_clear_notice&_support_wp_nonce='.wp_create_nonce('support_wp_query_analytics_meta_clear_notice').'#_support-wp-tab-database_meta';
				wp_redirect($location_url, 301);
				exit;				
			}
		}
	}
	
	function support_wp_query_analytics_meta_clear_notice()
	{
		if(isset($_REQUEST['action']) && $_REQUEST['action'] === 'support_wp_query_analytics_meta_clear_notice')
		{
			if(isset($_REQUEST['_support_wp_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['_support_wp_nonce'])), 'support_wp_query_analytics_meta_clear_notice'))
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('Meta analytics has been emptied.', 'support-wp').'</div>';
			}
		}
	}

	function handle_update_support_wp_query_analytics_meta($old, $new)
	{
		global $wpdb;

    	if((empty($old) || $old === 'no') && $new === 'yes')
		{
        	update_option('support_wp_query_analytics_meta_start', current_time('mysql'));
			update_option('support_wp_query_analytics_meta_end', '');

			$wpdb->query($wpdb->prepare("DELETE FROM %i", [
				$wpdb->prefix.'support_wp_info_database_meta'
			]));
    	}

		if($old === 'yes' && empty($new))
		{
			update_option('support_wp_query_analytics_meta_end', current_time('mysql'));
		}
	}

	function support_wp_activate()
	{
		global $wpdb;
		
		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';
		
		$table_info_queries = $wpdb->base_prefix.'support_wp_info_database_meta';
		$charset_collate_info_queries = $wpdb->get_charset_collate();

		$sql_info_queries = "CREATE TABLE `$table_info_queries` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`meta_key` varchar(256) NOT NULL,
			`meta_value` TEXT NULL,
			`query_hash` CHAR(32) NOT NULL,
    		`query_structure` TEXT NULL,
			`usage_count` int(11) DEFAULT 0 NOT NULL,
			`first_seen` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			`last_seen` datetime DEFAULT CURRENT_TIMESTAMP NOT NULL ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (`id`)
		) $charset_collate_info_queries;";
		
		dbDelta($sql_info_queries);
	}
	
	function support_wp_deactivate()
	{

	}
	
	function support_wp_uninstall()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_info_database_meta'
		]));
	}
}