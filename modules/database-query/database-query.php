<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_DATABASE_QUERY
{
    private $url = '';

    public function __construct()
    {
        // URL definieren
        $this->url = admin_url().'tools.php?page=support_wp';
        if(is_multisite()) { $this->url = network_admin_url().'admin.php?page=support_wp_multisite'; }

        if(!is_multisite())
        {
            // Optionen
            add_action('admin_init', [$this, 'register_settings']);
            add_filter('support_wp_options', [$this, 'add_options']);

            // Tab
            add_filter('support_wp_tabs', [$this, 'add_tab'], 12);
            add_action('support_wp_settings_tab_database_queries', [$this, 'render_tab'], 1);
            add_filter('support_wp_settings_tab_groups', function($groups) { $groups['database_queries'] = 'support_wp_settings_database_queries'; return $groups; });

            // Clear-Handler
            add_action('admin_init', [$this, 'handle_clear']);
            add_action('support_wp_action', [$this, 'clear_notice']);
        }

        // On-Off Logik
        add_action('update_option_support_wp_query_analytics_slow', [$this, 'handle_update'], 10, 2);

        // Aktiviert?
        $active = get_option('support_wp_query_analytics_slow') === 'yes';
        if($active)
        {
            // hint to topbar
            add_filter('support_wp_admin_bar_nodes_before', [$this, 'admin_bar_notice']);

            // log slow queries
            if(!defined('SAVEQUERIES')) { define('SAVEQUERIES', true); }
            add_action('shutdown', [$this, 'collect_savequeries']);
        }

        // Tabelle erstellen / entfernen
        add_action('support_wp_activate', [$this, 'activate']);
        add_action('support_wp_uninstall', [$this, 'uninstall']);
    }

    // ----------------------------------------------------------
    // SETTINGS
    // ----------------------------------------------------------
    public function register_settings()
    {
        register_setting('support_wp_settings_database_queries', 'support_wp_query_analytics_slow');
        register_setting('support_wp_settings_database_queries', 'support_wp_query_threshold_ms');
    }

    public function add_options($options)
    {
        $options['support_wp_query_analytics_slow'] = 'no';
        $options['support_wp_query_threshold_ms'] = 20;
        $options['support_wp_query_analytics_slow_start'] = '';
        $options['support_wp_query_analytics_slow_end'] = '';
        return $options;
    }

    // ----------------------------------------------------------
    // ADMIN TAB
    // ----------------------------------------------------------
    public function add_tab($tabs)
    {
        $tabs['database_queries'] = __('Query Analytics', 'support-wp');
        return $tabs;
    }

    public function render_tab()
    {
        global $wpdb;

        $active = get_option('support_wp_query_analytics_slow');
        $threshold  = intval(get_option('support_wp_query_threshold_ms', 50));

        $support_wp_query_analytics_slow_start = get_option('support_wp_query_analytics_slow_start');
        $support_wp_query_analytics_slow_end = get_option('support_wp_query_analytics_slow_end');

        $date_format = get_option('date_format');
        $time_format = get_option('time_format');

        $table = $wpdb->prefix.'support_wp_info_database_query';
        $count = intval($wpdb->get_var("SELECT COUNT(id) FROM $table"));

        echo '<div class="support-wp-settings">';
            echo '<h2>'.esc_html__('Query Analytics', 'support-wp').'</h2>';

            echo '<div class="support-wp-settings-section">';

                echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Slow Query Tracking', 'support-wp').'</h3>';

                if(defined('SAVEQUERIES') && SAVEQUERIES === false)
                {
                    echo '<div class="support-wp-notice support-wp-notice-error">';
                        echo __('Warning: The PHP constant SAVEQUERIES is set to FALSE in wp-config.php. Query Analytics cannot collect any queries unless SAVEQUERIES is enabled.', 'support-wp');
                    echo '</div>';
                }

                // Checkbox
                echo '<div class="support-wp-settings-item">';
                    echo '<div class="support-wp-settings-item-label">';
                        echo '<label for="support_wp_query_analytics_slow">'.__('Enable Query Analytics?', 'support-wp').'</label>';
                    echo '</div>';
                    echo '<div class="support-wp-settings-item-input">';
                        echo '<input type="checkbox" id="support_wp_query_analytics_slow" name="support_wp_query_analytics_slow" value="yes" '.checked('yes', $active, false).'>';
                    echo '</div>';
                    echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.__('Logs slow SQL queries for performance analysis.', 'support-wp').'</span></div>';
                echo '</div>';

                // Threshold Input
                echo '<div class="support-wp-settings-item">';
                    echo '<div class="support-wp-settings-item-label">';
                        echo '<label for="support_wp_query_threshold_ms">'.__('Slow Query Threshold (ms)', 'support-wp').'</label>';
                    echo '</div>';
                    echo '<div class="support-wp-settings-item-input">';
                        echo '<input type="number" min="1" step="1" id="support_wp_query_threshold_ms" name="support_wp_query_threshold_ms" value="'.esc_attr($threshold).'">';
                    echo '</div>';
                    echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.__('Queries slower than this threshold are logged.', 'support-wp').'</span></div>';
                echo '</div>';

                // Warning
                if($active === 'yes')
                {
                    echo '<div class="support-wp-notice support-wp-notice-error">';
                        echo __('Slow Query Analytics is active. Disable after analysis.', 'support-wp');
                    echo '</div>';
                }

                // Info
                echo '<div class="support-wp-notice support-wp-notice-info">';
                    if($support_wp_query_analytics_slow_start && !$support_wp_query_analytics_slow_end)
                    {
                        echo '<p><strong>'.sprintf(__('Active since %s', 'support-wp'), date_i18n("$date_format $time_format", strtotime($support_wp_query_analytics_slow_start))).'</strong></p>';
                    }
                    if($support_wp_query_analytics_slow_start && $support_wp_query_analytics_slow_end)
                    {
                        echo '<p><strong>'.sprintf(__('Captured period: %s → %s', 'support-wp'), date_i18n("$date_format $time_format", strtotime($support_wp_query_analytics_slow_start)), date_i18n("$date_format $time_format", strtotime($support_wp_query_analytics_slow_end))).'</strong></p>';
                        echo '<p>'.__('When restarting, all collected data will be deleted.', 'support-wp').'</p>';
                    }

                    echo '<p>'.sprintf(__('%s queries logged.', 'support-wp'), $count).'</p>';
                    $clear_url = wp_nonce_url($this->url.'&action=support_wp_query_analytics_slow_clear#_support-wp-tab-database_queries', 'support_wp_query_analytics_slow_clear', '_support_wp_nonce');
                    echo '<p><a href="'.esc_url($clear_url).'" class="button button-secondary">'.__('Clear', 'support-wp').'</a></p>';
                echo '</div>';

                // TABLE
                echo '<h3 class="support-wp-settings-section-title">'.__('Query List', 'support-wp').'</h3>';
                echo '<p>'.__('List of slow database queries.', 'support-wp').'</p>';

                $prefix = 'qry';
                $group = $_GET[$prefix.'_flt_view'] ?? '';

                $columns = [
                    'query_text' => __('Query', 'support-wp'),
                    'duration'   => __('Duration', 'support-wp'),
                    'query_structure' => __('Structure', 'support-wp'),
                    'recommendation'  => __('Recommendation', 'support-wp'),
                    'created_at'      => __('Timestamp', 'support-wp')
                ];

                if($group === 'grouped')
                {
                    $columns = [
                        'query_hash'   => __('Query Hash', 'support-wp'),
                        'count_total'  => __('Total Count', 'support-wp'),
                        'duration_avg' => __('Avg Duration', 'support-wp'),
                        'recommendation' => __('Recommendation', 'support-wp'),
                        'created_at'   => __('Last Seen', 'support-wp')
                    ];
                }

                $this->render_table([
                    'table' => $table,
                    'hash'  => '#_support-wp-tab-database_queries',
                    'per_page' => 10,
                    'columns' => $columns,
                    'default_orderby' => 'duration',
                    'default_order'   => 'DESC',
                    'sortable' => [
                        'duration',
                        'created_at'
                    ],
                    'filters' => [
                        'view' => [
                            '' => __('Detailed view', 'support-wp'),
                            'grouped' => __('Grouped view', 'support-wp')
                        ]
                    ],
                    'param_prefix' => $prefix,
                    'render_cb' => function($row, $field) {
                        switch ($field) {
                            case 'duration': {
                                return $this->badge_duration($row->duration);
                            }
                            case 'recommendation': {
                                return $this->render_recommendations($row);
                            }
                            default: {
                                return esc_html($row->$field);
                            }
                        }
                    }
                ]);

            echo '</div>';
        echo '</div>';
    }

    public function collect_savequeries()
    {
        global $wpdb;

        if(empty($wpdb->queries)) { return; }

        $threshold_ms = intval(get_option('support_wp_query_threshold_ms', 20));
        $threshold = $threshold_ms / 1000;

        $table = $wpdb->prefix . 'support_wp_info_database_query';

        foreach($wpdb->queries as $entry)
        {
            // Format: [ sql, time, callstack ]
            if(!is_array($entry) || count($entry) < 2) { continue; }

            $sql = $entry[0];
            $time = floatval($entry[1]);

            if($time < $threshold) { continue; }

            $wpdb->insert($table, [
                'query_text'      => $sql,
                'duration'        => $time,
                'query_hash'      => md5($sql),
                'query_structure' => $this->extract_structure($sql),
                'created_at'      => current_time('mysql'),
            ], [
                '%s', '%f', '%s', '%s', '%s'
            ]);
        }
    }

    private function extract_structure($sql)
    {
        $where = '';
        $order = '';

        // WHERE extrahieren (endet vor ORDER BY, LIMIT oder Query-Ende)
        if(preg_match('/\bWHERE\b(.+?)(\bORDER\s+BY\b|\bLIMIT\b|$)/is', $sql, $m))
        {
            $where = trim($m[1]);
        }

        // ORDER BY extrahieren (endet vor LIMIT oder Query-Ende)
        if(preg_match('/\bORDER\s+BY\b(.+?)(\bLIMIT\b|$)/is', $sql, $m))
        {
            $order = trim($m[1]);
        }

        return "WHERE $where | ORDER $order";
    }

    // ----------------------------------------------------------
    // DURATION BADGE
    // ----------------------------------------------------------
    private function badge_duration($seconds)
    {
        $ms = round($seconds * 1000);

        if($ms > 300)
        {
            $cls = 'support-wp-tag support-wp-tag-red';
        }
        else if($ms > 150)
        {
            $cls = 'support-wp-tag support-wp-tag-orange';
        }
        else
        {
            $cls = 'support-wp-tag';
        }

        return '<span class="'.$cls.'">'.$ms.' ms</span>';
    }

    // ----------------------------------------------------------
    // RECOMMENDATIONS
    // ----------------------------------------------------------
    private function render_recommendations($row)
    {
        $s = strtolower($row->query_structure ?? '');
        $reco = [];

        if(strpos($s, 'order by') !== false)
        {
            $reco[] = __('Consider an index for ORDER BY fields.', 'support-wp');
        }
        if(strpos($s, 'join') !== false)
        {
            $reco[] = __('Check JOIN conditions for missing indexes.', 'support-wp');
        }
        if(strpos($s, 'meta_') !== false)
        {
            $reco[] = __('Meta queries detected — see Meta Analytics.', 'support-wp');
        }
        if(strlen($row->query_text) > 1500)
        {
            $reco[] = __('Query is large — consider caching.', 'support-wp');
        }

        if(empty($reco))
        {
            return '<em>'.__('No recommendations.', 'support-wp').'</em>';
        }

        $out = '';
        foreach($reco as $r)
        {
            $out .= "<p>$r</p>";
        }

        return $out;
    }

    // ----------------------------------------------------------
    // CLEAR
    // ----------------------------------------------------------
    public function handle_clear()
    {
        if(($_GET['action'] ?? '') !== 'support_wp_query_analytics_slow_clear') { return; }
        if(!current_user_can('manage_options')) { return; }
        if(!wp_verify_nonce($_GET['_support_wp_nonce'] ?? '', 'support_wp_query_analytics_slow_clear')) { return; }

        global $wpdb;
        $table = $wpdb->prefix.'support_wp_info_database_query';

        $wpdb->query("TRUNCATE TABLE $table");

        wp_redirect($this->url.'&action=support_wp_query_analytics_slow_clear_notice#_support-wp-tab-database_queries');
        exit;
    }

    public function clear_notice()
    {
        if(($_GET['action'] ?? '') === 'support_wp_query_analytics_slow_clear_notice')
        {
            echo '<div class="support-wp-notice support-wp-notice-success">'.__('Slow queries cleared.', 'support-wp').'</div>';
        }
    }

    // ----------------------------------------------------------
    // UPDATE HANDLER
    // ----------------------------------------------------------
    public function handle_update($old, $new)
    {
        global $wpdb;

        if(($old === 'no' || empty($old)) && $new === 'yes') 
        {
            update_option('support_wp_query_analytics_slow_start', current_time('mysql'));
            update_option('support_wp_query_analytics_slow_end', '');

            $wpdb->query("TRUNCATE TABLE {$wpdb->prefix}support_wp_info_database_query");
        }

        if($old === 'yes' && $new === '')
        {
            update_option('support_wp_query_analytics_slow_end', current_time('mysql'));
        }
    }

    // ----------------------------------------------------------
    // ADMIN BAR
    // ----------------------------------------------------------
    public function admin_bar_notice($nodes)
    {
        add_filter('support_wp_admin_bar_main_node_title_has_warning', function(){ return true; });
        $nodes[] = [
            'id' => 'support_wp_query_analytics_slow',
            'title' => '<span class="ab-icon support-wp-icon-alert"></span>'. __('Query Analytics active', 'support-wp'),
            'href' => $this->url.'#_support-wp-tab-database_queries',
            'parent' => 'support_wp'
        ];
        return $nodes;
    }

    // ----------------------------------------------------------
    // TABLE RENDERER
    // ----------------------------------------------------------
    private function sort_link($column, $orderby, $order, $hash, $param_ord, $param_dir)
    {
        $next = ($orderby === $column && $order === 'ASC') ? 'DESC' : 'ASC';

        return add_query_arg([
            $param_ord => $column,
            $param_dir => $next
        ]).$hash;
    }

    private function load_table_data($table, $allowed_columns, $per_page, $hash, $param_page, $param_ord, $param_dir, $param_filter_prefix, $filters=[], $sortable=[], $default_orderby='', $default_order='DESC')
    {
        global $wpdb;

        $page = isset($_GET[$param_page]) ? max(1, intval($_GET[$param_page])) : 1;
        $offset = ($page - 1) * $per_page;

        // orderby/order end up in the SQL: allow-list only, never the raw request value
        $orderby = $_GET[$param_ord] ?? $default_orderby;
        if(!in_array($orderby, $sortable, true)) { $orderby = $default_orderby; }

        $order = strtoupper($_GET[$param_dir] ?? $default_order);
        $order = ($order === 'ASC') ? 'ASC' : 'DESC';

        $group = $_GET[$param_filter_prefix.'view'] ?? '';

        // GROUPED
        if($group === 'grouped')
        {
            $select = "
                query_hash AS query_hash,
                COUNT(*) AS count_total,
                AVG(duration) AS duration_avg,
                MAX(created_at) AS created_at
            ";

            $sql = $wpdb->prepare("
                SELECT $select
                FROM $table
                GROUP BY query_hash
                ORDER BY %i $order
                LIMIT %d OFFSET %d
            ", $orderby, $per_page, $offset);

            $total_rows = intval($wpdb->get_var("SELECT COUNT(DISTINCT query_hash) FROM $table"));

            return [
                'rows' => $wpdb->get_results($sql),
                'current_page' => $page,
                'total_pages'  => max(1, ceil($total_rows / $per_page)),
                'orderby' => $orderby,
                'order' => $order,
                'offset' => $offset,
                'total_rows' => $total_rows
            ];
        }

        // DETAIL VIEW
        $total_rows = intval($wpdb->get_var("SELECT COUNT(*) FROM $table"));

        $sql = $wpdb->prepare("
            SELECT *
            FROM $table
            ORDER BY %i $order
            LIMIT %d OFFSET %d
        ", $orderby, $per_page, $offset);

        return [
            'rows' => $wpdb->get_results($sql),
            'current_page' => $page,
            'total_pages'  => max(1, ceil($total_rows / $per_page)),
            'orderby' => $orderby,
            'order' => $order,
            'offset' => $offset,
            'total_rows' => $total_rows
        ];
    }

    private function render_table($args)
    {
        $prefix = $args['param_prefix'];

        $args['param_page'] = $prefix.'_page';
        $args['param_ord']  = $prefix.'_ord';
        $args['param_dir']  = $prefix.'_dir';
        $args['param_filter_prefix'] = $prefix.'_flt_';

        $data = $this->load_table_data(
            $args['table'],
            array_keys($args['columns']),
            $args['per_page'],
            $args['hash'],
            $args['param_page'],
            $args['param_ord'],
            $args['param_dir'],
            $args['param_filter_prefix'],
            $args['filters'],
            $args['sortable'],
            $args['default_orderby'],
            $args['default_order']
        );

        // FILTERS
        if(!empty($args['filters']))
        {
            echo '<div class="support-wp-filters">';
            foreach($args['filters'] as $key => $opts)
            {
                $param = $args['param_filter_prefix'].$key;
                $current = $_GET[$param] ?? '';
                foreach($opts as $val => $label)
                {
                    $url = add_query_arg($param, $val).$args['hash'];
                    $cls = ($current === $val) ? 'button button-primary' : 'button';
                    echo '<a href="'.esc_url($url).'" class="'.$cls.'">'.esc_html($label).'</a>';
                }
            }
            echo '</div>';
        }

        // TABLE
        echo '<table class="widefat striped rounded">';
            echo '<thead><tr>';
                echo '<th style="width:50px"><strong>#</strong></th>';
                foreach($args['columns'] as $field => $label)
                {
                    echo '<th>';
                    if(in_array($field, $args['sortable'], true))
                    {
                        echo '<a href="'.esc_url($this->sort_link($field, $data['orderby'], $data['order'], $args['hash'], $args['param_ord'], $args['param_dir'])).'"><strong>'.esc_html($label).'</strong></a>';
                    }
                    else
                    {
                        echo '<strong>'.esc_html($label).'</strong>';
                    }
                    echo '</th>';
                }
            echo '</tr></thead>';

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
                echo '<tr><td colspan="'.(count($args['columns'])+1).'">'.__('No data available.', 'support-wp').'</td></tr>';
            }

            echo '</tbody>';
        echo '</table>';

        // PAGINATION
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

    // ----------------------------------------------------------
    // ACTIVATE / UNINSTALL
    // ----------------------------------------------------------
    public function activate()
    {
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        $table = $wpdb->prefix.'support_wp_info_database_query';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `$table` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `query_text` LONGTEXT NOT NULL,
            `duration` FLOAT(10,5) NOT NULL,
            `query_hash` CHAR(32) NOT NULL,
            `query_structure` TEXT NULL,
            `created_at` datetime NOT NULL,
            PRIMARY KEY (`id`),
            KEY `duration` (`duration`),
            KEY `query_hash` (`query_hash`)
        ) $charset;";

        dbDelta($sql);
    }

    public function uninstall()
    {
        global $wpdb;
        $table = $wpdb->prefix.'support_wp_info_database_query';
        $wpdb->query("DROP TABLE IF EXISTS $table");
    }
}