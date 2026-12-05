<?php

if(!defined('ABSPATH')) { exit; }

class SUPPORT_WP_DATABASE
{
	// Days the Action Scheduler keeps finished actions and log entries while the cleanup is on
	const ACTIONSCHEDULER_RETENTION_DAYS = 7;
	const DATABASE_CLEANUP_DAYS = 90;
	const DATABASE_CLEANUP_BATCH = 5000;
	const DATABASE_CLEANUP_BATCH_TASKS = 50;

	private string $url = '';
	private array $optimised_tables = [
		'populated' => 'no',
		'results' => []
	];

	// Batch sizing for the orphaned-data cleanup: every submit processes at
	// most this many rows per selected item (via an id list, not a raw LIMIT
	// on a multi-table DELETE, and never an unbounded wp_delete_post() loop
	// over every matching post). One submit = one batch, so a site with a
	// lot of orphaned rows or posts of an unregistered type is cleaned up
	// over several quick submits - each one safely fast - instead of one
	// request that risks a timeout. This also makes the progress bar (see
	// wp_ajax_support_wp_database_delete_orphaned_data()) advance visibly
	// instead of the whole thing finishing before it can ever be shown.
	private const ORPHANED_META_BATCH_SIZE = 200;
	private const ORPHANED_POSTS_BATCH_SIZE = 20;

	public function __construct()
	{
		// the settings page url
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		if(is_multisite())
		{
			// add options & settings
			add_filter('support_wp_multisite_options', [$this, 'support_wp_options']);
			
			// add tab
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 7);
			add_action('support_wp_multisite_settings_tab_database', [$this, 'support_wp_settings_tab_database'], 1);
			add_action('support_wp_multisite_settings_tab_database_cleanup', [$this, 'support_wp_settings_tab_database_cleanup'], 1);
			add_action('support_wp_multisite_settings_tab_database_tables', [$this, 'support_wp_settings_tab_database_tables'], 1);
		}
		else
		{
			// add options & settings
			add_action('admin_init', [$this, 'admin_init_register_settings']);
			add_filter('support_wp_options', [$this, 'support_wp_options']);

			// add tab
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 12);
			add_action('support_wp_settings_tab_database', [$this, 'support_wp_settings_tab_database'], 1);
			add_action('support_wp_settings_tab_database_cleanup', [$this, 'support_wp_settings_tab_database_cleanup'], 1);
			add_action('support_wp_settings_tab_database_tables', [$this, 'support_wp_settings_tab_database_tables'], 1);
			// only the cleanup tab has settings (revisions, cleanup jobs, Action Scheduler)
			add_filter('support_wp_settings_tab_groups', function($groups) { $groups['database_cleanup'] = 'support_wp_settings_database'; return $groups; });
		}

		// database actions run as ajax modals (single + multisite; info tables are network-wide)
		add_action('wp_ajax_support_wp_database_download_tables_info', [$this, 'wp_ajax_support_wp_database_download_tables_info']);
		add_action('wp_ajax_support_wp_database_view_table', [$this, 'wp_ajax_support_wp_database_view_table']);
		add_action('wp_ajax_support_wp_database_add_row', [$this, 'wp_ajax_support_wp_database_add_row']);
		add_action('wp_ajax_support_wp_database_edit_row', [$this, 'wp_ajax_support_wp_database_edit_row']);
		add_action('wp_ajax_support_wp_database_delete_row', [$this, 'wp_ajax_support_wp_database_delete_row']);
		add_action('wp_ajax_support_wp_database_truncate_table', [$this, 'wp_ajax_support_wp_database_truncate_table']);
		add_action('wp_ajax_support_wp_database_drop_table', [$this, 'wp_ajax_support_wp_database_drop_table']);
		add_action('wp_ajax_support_wp_database_bulk_drop_tables', [$this, 'wp_ajax_support_wp_database_bulk_drop_tables']);
		add_action('wp_ajax_support_wp_database_restore_indexes', [$this, 'wp_ajax_support_wp_database_restore_indexes']);
		add_action('wp_ajax_support_wp_database_delete_expired_transients', [$this, 'wp_ajax_support_wp_database_delete_expired_transients']);
		add_action('wp_ajax_support_wp_database_delete_all_transients', [$this, 'wp_ajax_support_wp_database_delete_all_transients']);
		add_action('wp_ajax_support_wp_database_delete_orphaned_data', [$this, 'wp_ajax_support_wp_database_delete_orphaned_data']);

		// the actions fired by cron
		add_action('support_wp_download_tables_information_from_cdn', [$this, 'download_tables_information_from_cdn']);
		add_action('support_wp_actionscheduler_cleanup', [$this, 'support_wp_actionscheduler_cleanup']);
		add_action('support_wp_database_cleanup', [$this, 'support_wp_database_cleanup']);
		add_action('support_wp_limit_revisions', [$this, 'support_wp_limit_revisions_now']);

		// Action Scheduler queue runner tuning (batch size / concurrency / time limit); each
		// filter only overrides the Action Scheduler default when a value was explicitly set
		add_filter('action_scheduler_queue_runner_batch_size', [$this, 'support_wp_actionscheduler_batch_size']);
		add_filter('action_scheduler_queue_runner_concurrent_batches', [$this, 'support_wp_actionscheduler_concurrent_batches']);
		add_filter('action_scheduler_queue_runner_time_limit', [$this, 'support_wp_actionscheduler_time_limit']);
		// With the cleanup on, the Action Scheduler's own cleaner keeps finished actions 7 days (default 31)
		add_filter('action_scheduler_retention_period', [$this, 'support_wp_actionscheduler_retention_period']);

		// create or delete extra tables
		add_action('support_wp_activate', [$this, 'support_wp_activate']);
		add_action('support_wp_deactivate', [$this, 'support_wp_deactivate']);
		add_action('support_wp_uninstall', [$this, 'support_wp_uninstall']);
	}
	
	function admin_init_register_settings()
	{
		register_setting('support_wp_settings_database', 'support_wp_cron_actionscheduler_cleanup');
		register_setting('support_wp_settings_database', 'support_wp_cron_database_cleanup');
		register_setting('support_wp_settings_database', 'support_wp_post_revisions_to_keep');
		register_setting('support_wp_settings_database', 'support_wp_post_revisions_to_keep', ['sanitize_callback' => [$this, 'sanitize_revisions']]);
		register_setting('support_wp_settings_database', 'support_wp_actionscheduler_batch_size', ['sanitize_callback' => [$this, 'sanitize_actionscheduler_tuning_value']]);
		register_setting('support_wp_settings_database', 'support_wp_actionscheduler_concurrent_batches', ['sanitize_callback' => [$this, 'sanitize_actionscheduler_tuning_value']]);
		register_setting('support_wp_settings_database', 'support_wp_actionscheduler_time_limit', ['sanitize_callback' => [$this, 'sanitize_actionscheduler_tuning_value']]);
	}
	
	function support_wp_options($options)
	{
		$options['_support_wp_download_tables_information_from_cdn_last_updated'] = '';
		$options['support_wp_cron_actionscheduler_cleanup'] = 'yes';
		$options['support_wp_cron_database_cleanup'] = 'yes';
		$options['support_wp_post_revisions_to_keep'] = '0';
		$options['support_wp_actionscheduler_batch_size'] = '';
		$options['support_wp_actionscheduler_concurrent_batches'] = '';
		$options['support_wp_actionscheduler_time_limit'] = '';

		return $options;
	}
	
	function support_wp_tabs($tabs)
	{
		// Three tabs, shown as one menu entry with a tab bar (see default_tab_groups())
		$tabs['database'] = esc_html__('Overview', 'support-wp');
		$tabs['database_cleanup'] = esc_html__('Cleanup', 'support-wp');
		$tabs['database_tables'] = esc_html__('Tables', 'support-wp');
		
		return $tabs;
	}
	
	function support_wp_settings_tab_database()
	{
		global $wpdb, $supportWpHelper;

		$gmt_offset_seconds = get_option('gmt_offset') * 3600;

		echo '<div class="support-wp-settings">';
		
			echo '<h2>'.esc_html__('Database', 'support-wp').'</h2>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Database server', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
					
						echo '<tr>';
							echo '<td>'.esc_html__('Host name of the database server', 'support-wp').'</td>';
							echo '<td>'.esc_html(DB_HOST).'</td>';
							echo '<td></td>';
						echo '</tr>';
						
						// WordPress.DB.DirectDatabaseQuery.DirectQuery	: No alternative
						// WordPress.DB.DirectDatabaseQuery.NoCaching : Is only executed once when loading the plugin settings
						$server_result = $wpdb->get_results("SELECT VERSION() version,
							1 canreindex,
							0 unconstrained,
							CAST(SUBSTRING_INDEX(VERSION(), '.', 1) AS UNSIGNED) major,
							CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(), '.', 2), '.', -1) AS UNSIGNED) minor,
							CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(REPLACE(VERSION(), '-', '.'), '.', 3), '.', -1) AS UNSIGNED) build,
						'' fork, '' distro");
						if(!empty($server_result))
						{
							echo '<tr>';
								echo '<td>'.esc_html__('Database server version', 'support-wp').'</td>';
								echo '<td>'.esc_html($server_result[0]->version).'</td>';
								echo '<td></td>';
							echo '</tr>';
						}
						
						// WordPress.DB.DirectDatabaseQuery.DirectQuery	: No alternative
						// WordPress.DB.DirectDatabaseQuery.NoCaching : Is only executed once when loading the plugin settings
						$uptime_result = $wpdb->get_results("SHOW GLOBAL STATUS LIKE 'Uptime'");
						if(!empty($uptime_result))
						{
							$uptime_seconds = $uptime_result[0]->Value;
							$uptime_since_date = time() - $uptime_seconds;
							echo '<tr>';
								echo '<td>'.esc_html__('Database server has been running since', 'support-wp').'</td>';
								echo '<td>'.esc_html(date_i18n('d.m.Y - H:i', $uptime_since_date + $gmt_offset_seconds)).'</td>';
								echo '<td></td>';
							echo '</tr>';
						}
						
						// WordPress.DB.DirectDatabaseQuery.DirectQuery	: No alternative
						// WordPress.DB.DirectDatabaseQuery.NoCaching : Is only executed once when loading the plugin settings
						$info_result = $wpdb->get_results("SELECT SUM(IF(ENGINE='InnoDB' AND TABLE_SCHEMA = DATABASE(), DATA_LENGTH,0)) innodb_data_len, 
							SUM(IF(ENGINE='InnoDB' AND TABLE_SCHEMA = DATABASE(), INDEX_LENGTH,0)) innodb_key_len, 
							SUM(IF(ENGINE='InnoDB' AND TABLE_SCHEMA = DATABASE(), 1,0)) innodb_table_count, 
							SUM(IF(ENGINE='InnoDB', DATA_LENGTH,0)) innodb_data_total, 
							SUM(IF(ENGINE='InnoDB', INDEX_LENGTH,0)) innodb_key_total, 
							SUM(IF(ENGINE='InnoDB', 1,0)) innodb_table_total, 
							COUNT(DISTINCT TABLE_SCHEMA) database_count
							FROM information_schema.TABLES
							WHERE TABLE_SCHEMA NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys')");
						if(!empty($info_result) && isset($info_result[0]))
						{
							if(isset($info_result[0]->database_count) && $info_result[0]->database_count > 0)
							{
								echo '<tr>';
									echo '<td>'.esc_html__('Total number of databases on this server', 'support-wp').'</td>';
									echo '<td>'.esc_html($info_result[0]->database_count).'</td>';
									echo '<td>';
										echo sprintf(esc_html__('Database servers on shared hosting can contain more than these %s databases.', 'support-wp'),
											esc_html($info_result[0]->database_count)
										);
									echo '</td>';
								echo '</tr>';
							}
							
							if(isset($info_result[0]->innodb_data_total) && isset($info_result[0]->innodb_key_total))
							{
								$server_total = $info_result[0]->innodb_data_total + $info_result[0]->innodb_key_total;
								echo '<tr>';
									echo '<td>'.esc_html__('Total size of all databases on this server', 'support-wp').'</td>';
									echo '<td>';
										echo sprintf(esc_html__('%1$s (%2$s%% Data, %3$s%% Keys)', 'support-wp'),
											esc_html($supportWpHelper->bsize($server_total)),
											esc_html($supportWpHelper->percent($info_result[0]->innodb_data_total, $server_total)),
											esc_html($supportWpHelper->percent($info_result[0]->innodb_key_total, $server_total)),
										);
									echo '</td>';
									echo '<td>';
										echo sprintf(esc_html__('Database servers on shared hosting may contain more than this %s.', 'support-wp'),
											esc_html($supportWpHelper->bsize($server_total))
										);
									echo '</td>';
								echo '</tr>';
							}
							
							if(isset($info_result[0]->innodb_table_total) && $info_result[0]->innodb_table_total > 0)
							{
								echo '<tr>';
									echo '<td>'.esc_html__('Total number of tables on this server', 'support-wp').'</td>';
									echo '<td>'.esc_html($info_result[0]->innodb_table_total).'</td>';
									echo '<td>';
										echo sprintf(esc_html__('Database servers on shared hosting can contain more than these %s tables.', 'support-wp'),
											esc_html($info_result[0]->innodb_table_total)
										);
									echo '</td>';
								echo '</tr>';
							}
						}

						// WordPress.DB.DirectDatabaseQuery.DirectQuery	: No alternative
						// WordPress.DB.DirectDatabaseQuery.NoCaching : Is only executed once when loading the plugin settings
						$buffer_result = $wpdb->get_results("SHOW GLOBAL VARIABLES LIKE 'innodb_buffer_pool_size'");
						$buffer_pool_bytes_data_result = $wpdb->get_results("SHOW STATUS LIKE 'Innodb_buffer_pool_bytes_data'");
						$buffer_pool_bytes_dirty = $wpdb->get_results("SHOW STATUS LIKE 'Innodb_buffer_pool_bytes_dirty'");
						if(!empty($buffer_result) && isset($buffer_result[0]) && !empty($buffer_pool_bytes_data_result) && isset($buffer_pool_bytes_data_result[0]) && !empty($buffer_pool_bytes_dirty) && isset($buffer_pool_bytes_dirty[0]))
						{
							echo '<tr>';
								echo '<td>'.esc_html__('Buffer pool for all databases on the server', 'support-wp').'</td>';
								echo '<td>';
									echo sprintf(esc_html__('%1$s (%2$s%% used, of which %3$s%% is outdated)', 'support-wp'),
										esc_html($supportWpHelper->bsize($buffer_result[0]->Value)),
										esc_html($supportWpHelper->percent($buffer_pool_bytes_data_result[0]->Value, $buffer_result[0]->Value)),
										esc_html($supportWpHelper->percent($buffer_pool_bytes_dirty[0]->Value, $buffer_result[0]->Value)),
									);
								echo '</td>';
								echo '<td></td>';
							echo '</tr>';
						}
						
						// WordPress.DB.DirectDatabaseQuery.DirectQuery	: No alternative
						// WordPress.DB.DirectDatabaseQuery.NoCaching : Is only executed once when loading the plugin settings
						$max_connections_result = $wpdb->get_results("SHOW GLOBAL VARIABLES LIKE 'max_connections'");
						$threads_connected_result = $wpdb->get_results("SHOW STATUS LIKE 'Threads_connected'");
						$max_used_connections_result = $wpdb->get_results("SHOW STATUS LIKE 'Max_used_connections'");
						if(!empty($max_connections_result) && isset($max_connections_result[0]) && !empty($threads_connected_result) && isset($threads_connected_result[0]) && !empty($max_used_connections_result) && isset($max_used_connections_result[0]))
						{
							echo '<tr>';
								echo '<td>'.esc_html__('Number of connections to the database server', 'support-wp').'</td>';
								echo '<td>';
									echo sprintf(esc_html__('Current %1$s, Limit %2$s, Peak %3$s', 'support-wp'),
										esc_html($threads_connected_result[0]->Value),
										esc_html($max_connections_result[0]->Value),
										esc_html($max_used_connections_result[0]->Value),
									);
								echo '</td>';
								echo '<td></td>';
							echo '</tr>';
						}

					echo '</tbody>';
				echo '</table>';
			echo '</div>';
			
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Database of this website', 'support-wp').'</h3>';
				
				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						
						echo '<tr>';
							echo '<td>'.esc_html__('Name of this website\'s database', 'support-wp').'</td>';
							echo '<td>'.esc_html(DB_NAME).'</td>';
							echo '<td></td>';
						echo '</tr>';

						echo '<tr>';
							echo '<td>'.esc_html__('Prefix of this website\'s database', 'support-wp').'</td>';
							echo '<td>'.esc_html($wpdb->prefix).'</td>';
							echo '<td></td>';
						echo '</tr>';
						
						if(!empty($info_result) && isset($info_result[0]))
						{
							if(isset($info_result[0]->innodb_data_len) && isset($info_result[0]->innodb_key_len))
							{
								$website_total = $info_result[0]->innodb_data_len + $info_result[0]->innodb_key_len;
								echo '<tr>';
									echo '<td>'.esc_html__('Size of this website\'s database', 'support-wp').'</td>';
									echo '<td>';
										echo sprintf(esc_html__('%1$s (%2$s%% Data, %3$s%% Keys)', 'support-wp'),
											esc_html($supportWpHelper->bsize($website_total)),
											esc_html($supportWpHelper->percent($info_result[0]->innodb_data_len, $website_total)),
											esc_html($supportWpHelper->percent($info_result[0]->innodb_key_len, $website_total)),
										);
									echo '</td>';
									echo '<td></td>';
								echo '</tr>';
							}
							
							if(isset($info_result[0]->innodb_table_count) && $info_result[0]->innodb_table_count > 0)
							{
								echo '<tr>';
									echo '<td>'.esc_html__('Number of tables in this website\'s database', 'support-wp').'</td>';
									echo '<td>'.esc_html($info_result[0]->innodb_table_count).'</td>';
									echo '<td></td>';
								echo '</tr>';
							}
							
							echo '<tr>';
								echo '<td>'.esc_html__('Default charset and collate of this website\'s database', 'support-wp').'</td>';
								echo '<td>'.esc_html($wpdb->get_charset_collate()).'</td>';
								echo '<td></td>';
							echo '</tr>';							
						}

					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			// Storege Engines & Row Formats
			$storage_info = $wpdb->get_results("
				SELECT 
					/* Storage Engines */
					SUM(IF(ENGINE='InnoDB', 1, 0)) AS innodb_count,
					SUM(IF(ENGINE='MyISAM', 1, 0)) AS myisam_count,
					SUM(IF(ENGINE NOT IN ('InnoDB','MyISAM'), 1, 0)) AS other_engine_count,

					/* Barracuda Row Formats */
					SUM(IF(ENGINE='InnoDB' AND ROW_FORMAT='DYNAMIC', 1, 0)) AS dynamic_count,
					SUM(IF(ENGINE='InnoDB' AND ROW_FORMAT='COMPRESSED', 1, 0)) AS compressed_count,

					/* Antelope Row Formats */
					SUM(IF(ENGINE='InnoDB' AND ROW_FORMAT='COMPACT', 1, 0)) AS compact_count,
					SUM(IF(ENGINE='InnoDB' AND ROW_FORMAT='REDUNDANT', 1, 0)) AS redundant_count,

					/* Total Tables */
					COUNT(*) AS total_tables

				FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = DATABASE()
			");

			$antelope = $storage_info[0]->compact_count + $storage_info[0]->redundant_count;
			$barracuda = $storage_info[0]->dynamic_count + $storage_info[0]->compressed_count;
			if($barracuda === 0 && $antelope === 0) { $barracuda = $storage_info[0]->innodb_count; }

			$storage_default_format = $wpdb->get_var("SHOW VARIABLES LIKE 'innodb_default_row_format'", 1);
			$storage_file_per_table = $wpdb->get_var("SHOW VARIABLES LIKE 'innodb_file_per_table'", 1);

			$format_badge = '';
			if($barracuda > 0 && $antelope > 0)
			{
				$format_badge = '<span class="support-wp-tag support-wp-tag-green">Barracuda</span> '.'<span class="support-wp-tag support-wp-tag-yellow">Antelope</span>';

			}
			else if($barracuda > 0)
			{
				$format_badge = '<span class="support-wp-tag support-wp-tag-green">Barracuda</span>';

			}
			else if($antelope > 0)
			{
				$format_badge = '<span class="support-wp-tag support-wp-tag-yellow">Antelope</span>';
			}
			else
			{
				if(strtoupper($storage_default_format) === 'DYNAMIC' && strtoupper($storage_file_per_table) === 'ON')
				{
					$format_badge = '<span class="support-wp-tag support-wp-tag-green">Barracuda (Default)</span>';
				}
				else
				{
					$format_badge = '<span class="support-wp-tag support-wp-tag-red">Unknown</span>';
				}
			}

			$innodb_badge = '<span class="support-wp-tag support-wp-tag-green">InnoDB</span>';
			$myisam_badge = $storage_info[0]->myisam_count > 0 ? '<span class="support-wp-tag support-wp-tag-red">MyISAM</span>' : '<span class="support-wp-tag support-wp-tag-green">None</span>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Database Storage Formats', 'support-wp').'</h3>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Value', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Detected InnoDB File Format', 'support-wp').'</td>';
							echo '<td>'.$format_badge.'</td>';
							echo '<td>'.esc_html__('Determined by table row formats and server defaults.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('InnoDB Tables', 'support-wp').'</td>';
							echo '<td>'.intval($storage_info[0]->innodb_count).'</td>';
							echo '<td>'.esc_html__('Number of tables using the InnoDB storage engine.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('MyISAM Tables', 'support-wp').'</td>';
							echo '<td>'.intval($storage_info[0]->myisam_count).'</td>';
							echo '<td>'.esc_html__('Legacy MyISAM tables detected. Converting them to InnoDB is recommended.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Barracuda Row Formats', 'support-wp').'</td>';
							echo '<td>'.intval($barracuda).'</td>';
							echo '<td>'.esc_html__('Tables using DYNAMIC or COMPRESSED (Barracuda).', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Antelope Row Formats', 'support-wp').'</td>';
							echo '<td>'.intval($antelope).'</td>';
							echo '<td>'.esc_html__('Tables using COMPACT or REDUNDANT (Antelope).', 'support-wp').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

		echo '</div>';
	}

	// Tab Cleanup: revisions, transients, cleanup jobs and orphaned data (the settings form of the database)
	function support_wp_settings_tab_database_cleanup()
	{
		global $wpdb, $supportWpHelper;
		
		$support_wp_cron_actionscheduler_cleanup = get_site_option('support_wp_cron_actionscheduler_cleanup');
		$support_wp_cron_database_cleanup = get_site_option('support_wp_cron_database_cleanup');
		$support_wp_post_revisions_to_keep = defined('WP_POST_REVISIONS') && is_numeric(WP_POST_REVISIONS) ? (int) WP_POST_REVISIONS : '';
		$support_wp_actionscheduler_batch_size = get_site_option('support_wp_actionscheduler_batch_size');
		$support_wp_actionscheduler_concurrent_batches = get_site_option('support_wp_actionscheduler_concurrent_batches');
		$support_wp_actionscheduler_time_limit = get_site_option('support_wp_actionscheduler_time_limit');
		
		
		// get revision stats with transient caching
		$revision_stats = get_transient('support_wp_revision_stats');
		if(!$revision_stats)
		{
			$revision_stats = $wpdb->get_row("
				SELECT 
					MAX(rev_count) AS max_revisions,
					AVG(rev_count) AS avg_revisions,
					SUM(rev_count) AS total_revisions
				FROM (
					SELECT post_parent, COUNT(*) AS rev_count
					FROM $wpdb->posts
					WHERE post_type = 'revision'
					GROUP BY post_parent
				) AS counts
			");

			if(!$revision_stats)
			{
				$revision_stats = (object) [
					'max_revisions' => 0,
					'avg_revisions' => 0,
					'total_revisions' => 0
				];
			}

			set_transient('support_wp_revision_stats', $revision_stats, 12 * HOUR_IN_SECONDS);
		}

		$max_revisions = (int) $revision_stats->max_revisions;
		$avg_revisions = is_numeric($revision_stats->avg_revisions) ? round($revision_stats->avg_revisions, 1) : 0;
		$total_revisions = (int) $revision_stats->total_revisions;

		// Transients abrufen
		$transients = $wpdb->get_results("SELECT option_name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE option_name LIKE '_transient_%'");

		// Timeout-Transients
		$timeouts = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_%'");

		$total_transients = count($transients);
		$total_timeouts = count($timeouts);

		// Berechnung der abgelaufenen Transients
		$transient_expired = 0;
		$transient_now = time();

		foreach($timeouts as $timeout)
		{
			if((int)$timeout->option_value < $transient_now)
			{
				$transient_expired++;
			}
		}

		$transient_active = $total_transients - $transient_expired;

		$transient_sizes = wp_list_pluck($transients, 'size');
		$transient_max_size = !empty($transient_sizes) ? max($transient_sizes) : 0;
		$transient_avg_size = !empty($transient_sizes) ? array_sum($transient_sizes) / count($transient_sizes) : 0;

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Cleanup', 'support-wp').'</h2>';

			// Revisions
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Revisions', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_post_revisions_to_keep">'.esc_html__('Number of revisions to keep', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="number" id="support_wp_post_revisions_to_keep" name="support_wp_post_revisions_to_keep" value="'.esc_attr($support_wp_post_revisions_to_keep).'">';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Enter the number of post revisions to keep. Enter 0 or leave blank to keep all revisions. Warning: All revisions exceeding this threshold will be permanently deleted.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Count', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Total Revisions', 'support-wp').'</td>';
							echo '<td>'.$total_revisions.'</td>';
							echo '<td>'.esc_html__('Total number of stored revisions in the database.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Max Revisions per Post', 'support-wp').'</td>';
							echo '<td>'.$max_revisions.'</td>';
							echo '<td>'.esc_html__('The highest number of revisions found for a single post.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Average Revisions per Post', 'support-wp').'</td>';
							echo '<td>'.$avg_revisions.'</td>';
							echo '<td>'.esc_html__('Shows the average number of revisions across all posts.', 'support-wp').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';

			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Transients', 'support-wp').'</h3>';
			
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_delete_transients">'.esc_html__('Clean up transients', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
							$supportWpHelper->modal_trigger_button(esc_html__('Delete expired transients', 'support-wp'), 'support_wp_database_delete_expired_transients', 'support_wp_database_delete_expired_transients', 'button button-secondary');
							$supportWpHelper->modal_trigger_button(esc_html__('Delete all transients', 'support-wp'), 'support_wp_database_delete_all_transients', 'support_wp_database_delete_all_transients', 'button button-secondary');
						echo '</div>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Transients are temporary pieces of cached data that WordPress stores for a limited time to improve performance and avoid repeating expensive operations. Because they are only a cache and not the original source of the data, it is completely safe to delete them. WordPress and plugins will automatically recreate any required transients when they are needed.', 'support-wp').'</span></div>';
				echo '</div>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Info', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Value', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Total Transients', 'support-wp').'</td>';
							echo '<td>'.esc_html($total_transients).'</td>';
							echo '<td>'.esc_html__('All stored transients in the database.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Expired Transients', 'support-wp').'</td>';
							echo '<td>'.esc_html($transient_expired).'</td>';
							echo '<td>'.esc_html__('Transients have a defined lifetime, usually a few minutes or hours. Once this time has passed, the transient is considered expired, but it may still remain in the database until WordPress or a cleanup process removes it.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Active Transients', 'support-wp').'</td>';
							echo '<td>'.esc_html($transient_active).'</td>';
							echo '<td>'.esc_html__('Active transients are cached data entries that have not yet reached their expiration time. They are still valid and used by WordPress or plugins to speed up processes and reduce repeated computations.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Largest Transient (KB)', 'support-wp').'</td>';
							echo '<td>'.esc_html(round($transient_max_size / 1024, 2)).'</td>';
							echo '<td>'.esc_html__('The largest stored transient value in kilobytes.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Average Size (KB)', 'support-wp').'</td>';
							echo '<td>'.esc_html(round($transient_avg_size / 1024, 2)).'</td>';
							echo '<td>'.esc_html__('The average data size of all transients.', 'support-wp').'</td>';
						echo '</tr>';
					echo '</tbody>';
				echo '</table>';

			echo '</div>';

			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Maintenance & Cleaning', 'support-wp').'</h3>';

				// WP und Woo actionscheduler
				if(class_exists('ActionScheduler'))
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_cron_actionscheduler_cleanup">'.esc_html__('Regular automatic cleanup of the action scheduler', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<input type="checkbox" id="support_wp_cron_actionscheduler_cleanup" name="support_wp_cron_actionscheduler_cleanup" value="yes" '.checked('yes', $support_wp_cron_actionscheduler_cleanup, false).'>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">';
							echo sprintf(esc_html__('Finished actions (completed, failed, canceled) and their log entries only serve for troubleshooting, but can make the database grow quickly. With this option they are kept for %3$d days: the Action Scheduler tables %1$s and %2$s are cleaned up once a day, and the cleanup of the Action Scheduler itself uses the same period. Pending actions are never deleted.', 'support-wp'),
								'<code>'.esc_html('actionscheduler_actions').'</code>',
								'<code>'.esc_html('actionscheduler_logs').'</code>',
								self::ACTIONSCHEDULER_RETENTION_DAYS
							);
						echo '</span></div>';
					echo '</div>';

					// Action Scheduler queue runner tuning
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_actionscheduler_batch_size">'.esc_html__('Action Scheduler batch size', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<input type="number" min="1" step="1" id="support_wp_actionscheduler_batch_size" name="support_wp_actionscheduler_batch_size" placeholder="25" value="'.esc_attr($support_wp_actionscheduler_batch_size).'">';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('How many pending actions are processed per batch (Action Scheduler default: 25). Leave blank to keep the default.', 'support-wp').'</span></div>';
					echo '</div>';

					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_actionscheduler_concurrent_batches">'.esc_html__('Action Scheduler concurrent batches', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<input type="number" min="1" step="1" id="support_wp_actionscheduler_concurrent_batches" name="support_wp_actionscheduler_concurrent_batches" placeholder="5" value="'.esc_attr($support_wp_actionscheduler_concurrent_batches).'">';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('How many batches may run in parallel (Action Scheduler default: 5). Raising this increases database load and, without a real system cron, can exhaust PHP workers on weaker hosting. Leave blank to keep the default.', 'support-wp').'</span></div>';
					echo '</div>';

					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label" for="support_wp_actionscheduler_time_limit">'.esc_html__('Action Scheduler time limit (seconds)', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<input type="number" min="1" step="1" id="support_wp_actionscheduler_time_limit" name="support_wp_actionscheduler_time_limit" placeholder="30" value="'.esc_attr($support_wp_actionscheduler_time_limit).'">';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Maximum runtime of a single queue runner pass (Action Scheduler default: 30 seconds). This is capped by PHP\'s max_execution_time; raising it beyond that limit has no effect and the runner is killed mid-batch. Leave blank to keep the default.', 'support-wp').'</span></div>';
					echo '</div>';
				}

				// Allgemein
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_cron_database_cleanup">'.esc_html__('Regular automatic cleanup of specific database tables', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<input type="checkbox" id="support_wp_cron_database_cleanup" name="support_wp_cron_database_cleanup" value="yes" '.checked('yes', $support_wp_cron_database_cleanup, false).'>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">';
						echo sprintf(esc_html__('Some plugins or themes collect log or statistical data indefinitely without cleaning it up. Enabling this option will delete all entries in the following tables that are older than 90 days: %1$s, %2$s, %3$s.', 'support-wp'),
							'<code>'.esc_html('et_divi_ab_testing_stats').'</code>',
							'<code>'.esc_html('mailpoet_scheduled_tasks').'</code>',
							'<code>'.esc_html('mailpoet_scheduled_task_subscribers').'</code>',
						);
					echo '</span></div>';
				echo '</div>';

				// Orphaned data
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label" for="support_wp_database_delete_orphaned_data">'.esc_html__('Clean up orphaned data', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
							$supportWpHelper->modal_trigger_button(esc_html__('Scan for orphaned data', 'support-wp'), 'support_wp_database_delete_orphaned_data', 'support_wp_database_delete_orphaned_data', 'button button-secondary');
						echo '</div>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Scans for post, comment, term and user metadata whose parent record no longer exists, as well as posts of a type that is not currently registered by any active plugin or theme (for example because that plugin is deactivated). Nothing is removed automatically: the scan result is shown first and you choose exactly what to clean up. Everything you select is permanently deleted, so make sure a listed post type is genuinely no longer needed and not just temporarily deactivated before removing its posts.', 'support-wp').'</span></div>';
				echo '</div>';

			echo '</div>';
			
		echo '</div>';
	}

	// Tab Tables: the tables of the database (without prefix, WordPress tables per site of a multisite)
	function support_wp_settings_tab_database_tables()
	{
		global $wpdb, $supportWpHelper;

		$gmt_offset_seconds = get_option('gmt_offset') * 3600;
		$all_plugins = get_plugins();

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Tables', 'support-wp').'</h2>';

			// get tables from database
			// WordPress.DB.DirectDatabaseQuery.DirectQuery	: No alternative
			// WordPress.DB.DirectDatabaseQuery.NoCaching : Is only executed once when loading the plugin settings
			$database_tables = $wpdb->get_results($wpdb->prepare("SHOW TABLE STATUS FROM %i", [
				DB_NAME
			]));

			$database_tables_by_prefix = [
				'no_prefix' => [],
				'by_prefix' => []
			];

			// Fetch all Database tables and split by prefixes (for multisite) and sort out tables with no prefix
			if(isset($database_tables) && is_array($database_tables) && count($database_tables) > 0)
			{
				foreach($database_tables as $database_table)
				{
					if(substr($database_table->Name, 0, strlen($wpdb->base_prefix)) === $wpdb->base_prefix)
					{
						$matches = [];
						$pattern = '/^('.$wpdb->base_prefix.'(\d*_)?)[a-zA-Z0-9_]*$/';
						preg_match($pattern, $database_table->Name, $matches);

						if(isset($matches[1]) && strlen($matches[1]) > 0)
						{
							$database_tables_by_prefix['by_prefix'][$matches[1]][] = $database_table;
						}
						else
						{	
							echo sprintf(esc_html__('Error in regular expression %1$s for string %2$s', 'support-wp'),
								'<code>'.esc_html($pattern).'</code>',
								'<code>'.esc_html($database_table->Name).'</code>'
							);
							echo '<br>';
						}
					}
					else
					{
						$database_tables_by_prefix['no_prefix'][] = $database_table;
					}
				}
			}
				
			// Show all Tables with no prefix
			if(isset($database_tables_by_prefix['no_prefix']) && is_array($database_tables_by_prefix['no_prefix']) && count($database_tables_by_prefix['no_prefix']) > 0)
			{
				echo '<div class="support-wp-settings-section">';

					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Tables without prefix', 'support-wp').'</h3>';
				
					echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('The database contains tables that are not named with the prefix %1$s associated with this WordPress installation and may therefore not be related to this WordPress installation.', 'support-wp'),
						'<code>'.esc_html($wpdb->base_prefix).'</code>',
					).'</div>';
					
					echo '<table class="widefat striped rounded">';
						echo '<thead>';
							echo '<tr>';
								echo '<th style="width:350px"><strong>'.esc_html__('Table', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Storage engine', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Number of lines', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Storage space', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
							echo '</tr>';
						echo '</thead>';
						echo '<tbody>';
							foreach($database_tables_by_prefix['no_prefix'] as $row)
							{
								$table_name = $row->Name;

								// calculate table size
								$table_size = $row->Data_length + $row->Index_length;
								
								$table_size_formatted = $supportWpHelper->bsize($table_size);
								$table_size_formatted_class = 'support-wp-tag';
								$table_size_formatted_text = $table_size_formatted;
								
								if($table_size > (500*1024*1024))
								{
									$table_size_formatted_class = 'support-wp-tag support-wp-tag-red';
								}
								else if($table_size > 100*1024*1024)
								{
									$table_size_formatted_class = 'support-wp-tag support-wp-tag-orange';
								}

								// storage engine formatted
								$storage_engine = $row->Engine;
								$storage_engine_formatted_class = 'support-wp-tag';
								$storage_engine_formatted_text = $storage_engine;
								
								if($storage_engine !== 'InnoDB')
								{
									$storage_engine_formatted_class = 'support-wp-tag support-wp-tag-red';
								}
								
								echo '<tr>';
									echo '<td>'.esc_html($table_name).'</td>';
									echo '<td><span class="'.esc_attr($storage_engine_formatted_class).'">'.esc_html($storage_engine).'</span></td>';
									echo '<td>'.esc_html(number_format_i18n($row->Rows)).'</td>';
									echo '<td><span class="'.esc_attr($table_size_formatted_class).'">'.sprintf(esc_attr($table_size_formatted_text), esc_attr($table_size_formatted)).'</td>';
									echo '<td>';
										echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
											$supportWpHelper->modal_trigger_button(esc_html__('View', 'support-wp'), 'support_wp_database_view_table', 'support_wp_database_view_table', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name], true);
											$supportWpHelper->modal_trigger_button(esc_html__('Empty', 'support-wp'), 'support_wp_database_truncate_table', 'support_wp_database_truncate_table', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name]);
											$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_database_drop_table', 'support_wp_database_drop_table', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name]);
										echo '</div>';
									echo '</td>';
								echo '</tr>';
							}
						echo '</tbody>';
					echo '</table>';

				echo '</div>';
			}

			// Show tables by prefix
			$site_prefix_selected = isset($_GET['site_prefix']) ? sanitize_text_field(wp_unslash($_GET['site_prefix'])) : $wpdb->base_prefix;
			if(isset($database_tables_by_prefix['by_prefix'][$site_prefix_selected]) && is_array($database_tables_by_prefix['by_prefix'][$site_prefix_selected]) && count($database_tables_by_prefix['by_prefix'][$site_prefix_selected]) > 0)
			{
				echo '<div class="support-wp-settings-section">';

					echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WordPress Tables', 'support-wp').'</h3>';

					$_support_wp_download_tables_information_from_cdn_last_updated = get_site_option('_support_wp_download_tables_information_from_cdn_last_updated');
					echo '<div class="support-wp-settings-buttons">';
						$supportWpHelper->modal_trigger_button(
							sprintf(esc_html__('Update information now (Last updated: %s)', 'support-wp'),
								(!empty($_support_wp_download_tables_information_from_cdn_last_updated) ? esc_attr(date_i18n('d.m.Y - H:i', $_support_wp_download_tables_information_from_cdn_last_updated + $gmt_offset_seconds)) : esc_html__('never', 'support-wp'))
							),
							'support_wp_database_download_tables_info', 'support_wp_database_download_tables_info'
						);
						$supportWpHelper->modal_bulk_trigger_button(esc_html__('Delete selected', 'support-wp'), 'support_wp_database_bulk_drop_tables', 'support_wp_database_bulk_drop_tables', '#support-wp-database-tables-table', 'support_wp_database_table_names');
					echo '</div>';
				
					// prevent unnecessary database queries per run
					$this->populate_optimised_tables();
					
					if(is_multisite())
					{
						$sites = get_sites();	
						if(isset($sites) && is_array($sites) && count($sites) > 0)
						{
							echo '<p>';
								echo '<label for="site_prefix">'.esc_html__('Display tables on the following page:', 'support-wp').'</label>&nbsp;';
								echo '<select id="site_prefix" name="site_prefix" data-reload>';
									foreach($sites as $site)
									{
										$site_prefix = $wpdb->get_blog_prefix($site->blog_id);
										echo '<option value="'.esc_attr($site_prefix).'" '.selected($site_prefix_selected, $site_prefix).' data-location="'.esc_url($this->url).'&site_prefix='.esc_attr($site_prefix).'#support-wp-tab-database_tables">'.esc_html($site->domain).'</option>';
									}
								echo '</select>';
							echo '</p>';
						}
					}
					
					echo '<table class="widefat striped rounded" id="support-wp-database-tables-table">';
						echo '<thead>';
							echo '<tr>';
								echo '<th style="width:32px"><input type="checkbox" data-support-wp-bulk-select-all="#support-wp-database-tables-table"></th>';
								echo '<th style="width:350px"><strong>'.esc_html__('Table', 'support-wp').'</strong></th>';
								echo '<th style="width:350px"><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Origin', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Indexes', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Storage engine', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Number of lines', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Storage space', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Threshold', 'support-wp').'</strong></th>';
								echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
							echo '</tr>';
						echo '</thead>';
						echo '<tbody>';
							$core_index_blueprints = $this->support_wp_core_index_blueprints();
							$wpml_index_blueprints = $this->support_wp_wpml_index_blueprints();
							$woocommerce_index_blueprints_classic = $this->support_wp_woocommerce_classic_index_blueprints();
							$woocommerce_index_blueprints_hpos = $this->support_wp_woocommerce_hpos_index_blueprints();
							foreach($database_tables_by_prefix['by_prefix'][$site_prefix_selected] as $row)
							{	
								// get table name without prefix
								$table_name = $row->Name;
								$table_name_without_prefix = esc_html__('Unknown', 'support-wp');
								if(substr($table_name, 0, strlen($wpdb->base_prefix)) === $wpdb->base_prefix)
								{
									$matches = [];
									$pattern = '/^('.$wpdb->base_prefix.'(\d*_)?)[a-zA-Z0-9_]*$/';
									preg_match($pattern, $table_name, $matches);

									if(isset($matches[1]) && strlen($matches[1]) > 0)
									{
										$table_name_without_prefix = substr($table_name, strlen($matches[1]));
									}
								}

								// get table indexes
								$table_indexes = $this->support_wp_get_table_indexes($table_name);
								
								// calculate table size
								$table_size = $row->Data_length + $row->Index_length;
								
								$table_size_formatted = $supportWpHelper->bsize($table_size);
								$table_size_formatted_class = 'support-wp-tag';
								$table_size_formatted_text = $table_size_formatted;
								
								if($table_size > (500*1024*1024))
								{
									$table_size_formatted_class = 'support-wp-tag support-wp-tag-red';
								}
								else if($table_size > 100*1024*1024)
								{
									$table_size_formatted_class = 'support-wp-tag support-wp-tag-orange';
								}

								// storage engine formatted
								$storage_engine = $row->Engine;
								$storage_engine_formatted_class = 'support-wp-tag';
								$storage_engine_formatted_text = $storage_engine;
								
								if($storage_engine !== 'InnoDB')
								{
									$storage_engine_formatted_class = 'support-wp-tag support-wp-tag-red';
								}
								
								$threshold_formatted = false;
								if(isset($this->optimised_tables['results'][$table_name_without_prefix]['threshold']) && $this->optimised_tables['results'][$table_name_without_prefix]['threshold'] > 0)
								{
									// add extra info to table size
									if($table_size < $this->optimised_tables['results'][$table_name_without_prefix]['threshold'])
									{
										$table_size_formatted_class = 'support-wp-tag support-wp-tag-green';
										$table_size_formatted_text = esc_html__('Normal storage needs (%s)', 'support-wp');
									}
									else
									{
										$table_size_formatted_class = 'support-wp-tag support-wp-tag-orange';
										$table_size_formatted_text = esc_html__('High storage needs (%s)', 'support-wp');
									}
									
									$threshold_formatted = $supportWpHelper->bsize($this->optimised_tables['results'][$table_name_without_prefix]['threshold']);
								}

								$table_indexes_formatted = '';
								if(isset($core_index_blueprints[$table_name_without_prefix]) && is_array($core_index_blueprints[$table_name_without_prefix]) && count($core_index_blueprints[$table_name_without_prefix]) > 0)
								{
									$missing = $this->support_wp_compare_indexes($table_indexes, $core_index_blueprints[$table_name_without_prefix]);
									if(empty($missing))
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-green">'.__('Indexes OK', 'support-wp').'</span></p>';
									}
									else
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-orange">'.__('Index differences', 'support-wp').'</span></p>';
										$table_indexes_formatted .= '<ul>';
											foreach($missing as $k => $cols)
											{
												$table_indexes_formatted .= '<li>'.sprintf(__('Expected %1$s on (%2$s)', 'support-wp'), esc_html($k), esc_html(implode(', ', $cols))).'</li>';
											}
										$table_indexes_formatted .= '</ul>';
										ob_start();
										$supportWpHelper->modal_trigger_button(esc_html__('Restore default indexes', 'support-wp'), 'support_wp_database_restore_indexes', 'support_wp_database_restore_indexes', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name]);
									$table_indexes_formatted .= ob_get_clean();
									}
								}
								if(isset($wpml_index_blueprints[$table_name_without_prefix]) && is_array($wpml_index_blueprints[$table_name_without_prefix]) && count($wpml_index_blueprints[$table_name_without_prefix]) > 0)
								{
									$missing = $this->support_wp_compare_indexes($table_indexes, $wpml_index_blueprints[$table_name_without_prefix]);
									if(empty($missing))
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-green">'.__('Indexes OK', 'support-wp').'</span></p>';
									}
									else
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-orange">'.__('Index differences', 'support-wp').'</span></p>';
										$table_indexes_formatted .= '<ul>';
											foreach($missing as $k => $cols)
											{
												$table_indexes_formatted .= '<li>'.sprintf(__('Expected %1$s on (%2$s)', 'support-wp'), esc_html($k), esc_html(implode(', ', $cols))).'</li>';
											}
										$table_indexes_formatted .= '</ul>';
									}
								}
								if(isset($woocommerce_index_blueprints_hpos[$table_name_without_prefix]) && is_array($woocommerce_index_blueprints_hpos[$table_name_without_prefix]) && count($woocommerce_index_blueprints_hpos[$table_name_without_prefix]) > 0)
								{
									$missing = $this->support_wp_compare_indexes($table_indexes, $woocommerce_index_blueprints_hpos[$table_name_without_prefix]);
									if(empty($missing))
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-green">'.__('Indexes OK', 'support-wp').'</span></p>';
									}
									else
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-orange">'.__('Index differences', 'support-wp').'</span></p>';
										$table_indexes_formatted .= '<ul>';
											foreach($missing as $k => $cols)
											{
												$table_indexes_formatted .= '<li>'.sprintf(__('Expected %1$s on (%2$s)', 'support-wp'), esc_html($k), esc_html(implode(', ', $cols))).'</li>';
											}
										$table_indexes_formatted .= '</ul>';
									}
								}
								if(isset($woocommerce_index_blueprints_classic[$table_name_without_prefix]) && is_array($woocommerce_index_blueprints_classic[$table_name_without_prefix]) && count($woocommerce_index_blueprints_classic[$table_name_without_prefix]) > 0)
								{
									$missing = $this->support_wp_compare_indexes($table_indexes, $woocommerce_index_blueprints_classic[$table_name_without_prefix]);
									if(empty($missing))
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-green">'.__('Indexes OK', 'support-wp').'</span></p>';
									}
									else
									{
										$table_indexes_formatted = '<p><span class="support-wp-tag support-wp-tag-orange">'.__('Index differences', 'support-wp').'</span></p>';
										$table_indexes_formatted .= '<ul>';
											foreach($missing as $k => $cols)
											{
												$table_indexes_formatted .= '<li>'.sprintf(__('Expected %1$s on (%2$s)', 'support-wp'), esc_html($k), esc_html(implode(', ', $cols))).'</li>';
											}
										$table_indexes_formatted .= '</ul>';
									}
								}
								
								echo '<tr>';
									echo '<td><input type="checkbox" data-support-wp-bulk-checkbox value="'.esc_attr($table_name).'"></td>';
									echo '<td>'.esc_html($table_name).'</td>';
									echo '<td>';
										if(isset($this->optimised_tables['results'][$table_name_without_prefix]['description']))
										{
											echo '<span class="support-wp-description">'.esc_html($this->optimised_tables['results'][$table_name_without_prefix]['description']).'</span>';
										}
									echo '</td>';
									echo '<td>';
										if(isset($this->optimised_tables['results'][$table_name_without_prefix]))
										{
											if(isset($this->optimised_tables['results'][$table_name_without_prefix]['deprecated']) && $this->optimised_tables['results'][$table_name_without_prefix]['deprecated'] === 'yes')
											{
												echo '<span class="support-wp-tag support-wp-tag-red">';
													echo sprintf(esc_html__('This table is outdated and is no longer needed by the plugin %s.', 'support-wp'),
														esc_html($this->optimised_tables['results'][$table_name_without_prefix]['origin'])
													);
												echo '</span>';
											}
											else
											{	
												if(isset($this->optimised_tables['results'][$table_name_without_prefix]['origin']) && is_array($this->optimised_tables['results'][$table_name_without_prefix]['origin']) && count($this->optimised_tables['results'][$table_name_without_prefix]['origin']) > 0)
												{
													$count_may_origin_exists = 0;
													$list_origin_exists = [];
													
													if(isset($this->optimised_tables['results'][$table_name_without_prefix]['source']))
													{
														foreach($this->optimised_tables['results'][$table_name_without_prefix]['origin'] as $origin)
														{
															// Skip the core check as it is not a plugin and will never appear in the list of plugins
															if($this->optimised_tables['results'][$table_name_without_prefix]['source'] === 'core')
															{		
																$count_may_origin_exists++;
																$list_origin_exists[] = $origin;
															}
															// Skip the multisite check as it is not a plugin and will never appear in the list of plugins
															else if($this->optimised_tables['results'][$table_name_without_prefix]['source'] === 'multisite')
															{
																$count_may_origin_exists++;
																$list_origin_exists[] = $origin;
															}
															// Check presence of the plugin
															else if($this->optimised_tables['results'][$table_name_without_prefix]['source'] === 'plugin')
															{
																if(array_key_exists($origin, $all_plugins))
																{
																	$count_may_origin_exists++;
																	$list_origin_exists[] = $origin;
																}
															}
														}
													}

													if($count_may_origin_exists === 0)
													{
														echo ' <span class="support-wp-tag support-wp-tag-red">';
															echo sprintf(esc_html__('The corresponding plugin %s is no longer installed.', 'support-wp'),
																esc_html(implode(', ', $this->optimised_tables['results'][$table_name_without_prefix]['origin']))
															);
														echo '</span>';
													}
													else
													{
														echo '<span class="support-wp-tag support-wp-tag-green">'.esc_html(implode(', ', $list_origin_exists)).'</span>';	
													}
												}
												else
												{
													echo '<span class="support-wp-tag">'.esc_html__('Unknown', 'support-wp').'</span>';
												}
											}
										}
										else
										{
											echo '<span class="support-wp-tag">'.esc_html__('Unknown', 'support-wp').'</span>';
										}
									echo '</td>';
									echo '<td>'.$table_indexes_formatted.'</span></td>';
									echo '<td><span class="'.esc_attr($storage_engine_formatted_class).'">'.esc_html($storage_engine).'</span></td>';
									echo '<td>'.esc_html(number_format_i18n($row->Rows)).'</td>';
									echo '<td><span class="'.esc_attr($table_size_formatted_class).'">'.sprintf(esc_attr($table_size_formatted_text), esc_attr($table_size_formatted)).'</td>';
									echo '<td>'.(($threshold_formatted === false) ? '&ndash;' : esc_html($threshold_formatted)).'</td>';
									echo '<td>';
										echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
											$supportWpHelper->modal_trigger_button(esc_html__('View', 'support-wp'), 'support_wp_database_view_table', 'support_wp_database_view_table', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name], true);
											$supportWpHelper->modal_trigger_button(esc_html__('Empty', 'support-wp'), 'support_wp_database_truncate_table', 'support_wp_database_truncate_table', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name]);
											$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_database_drop_table', 'support_wp_database_drop_table', 'button button-secondary', ['support_wp_database_table_name' => (string) $table_name]);
										echo '</div>';
									echo '</td>';
								echo '</tr>';
							}
						echo '</tbody>';
					echo '</table>';

				echo '</div>';
			}

		echo '</div>';
	}
	
	/**
	 * The tables of this site (all sites of a network) without prefix, with
	 * size, rows and the number of sites that have them.
	 */
	private function collect_database_tables()
	{
		global $wpdb;

		$prefix = $wpdb->base_prefix;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT table_name AS name, table_rows AS row_count, data_length + index_length AS bytes FROM information_schema.TABLES WHERE table_schema = %s AND table_type = 'BASE TABLE'",
			DB_NAME
		));

		$tables = [];
		foreach((array) $rows as $row)
		{
			$name = (string) $row->name;
			if(!str_starts_with($name, $prefix))
			{
				continue;
			}

			$short = substr($name, strlen($prefix));
			if(is_multisite() && preg_match('/^\d+_(.+)$/', $short, $match))
			{
				$short = $match[1];
			}
			if($short === '' || !preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $short))
			{
				continue;
			}

			if(!isset($tables[$short]))
			{
				$tables[$short] = ['name' => $short, 'size' => 0, 'rows' => 0, 'sites' => 0];
			}
			$tables[$short]['size'] += (int) $row->bytes;
			$tables[$short]['rows'] += (int) $row->row_count;
			$tables[$short]['sites']++;
		}

		return array_values($tables);
	}

	/**
	 * Sends the tables of this site to WP Supra, signed with the site secret,
	 * and stores the definitions of exactly those tables it gets back. Only
	 * for sites connected to WP Supra; there is no public way to them.
	 * Runs daily (the hook keeps its old name) and on demand.
	 */
	function download_tables_information_from_cdn()
	{
		global $supportWpHelper, $wpdb;

		if(!class_exists('SUPPORT_WP_AUTH'))
		{
			return new WP_Error('not_connected', __('This website is not connected to WP Supra.', 'support-wp'));
		}

		$connection = SUPPORT_WP_AUTH::get_connection();
		$app_url = isset($connection['app_url']) ? untrailingslashit($connection['app_url']) : '';
		$website_id = isset($connection['website_id']) ? $connection['website_id'] : '';
		if(empty($app_url) || empty($website_id))
		{
			return new WP_Error('not_connected', __('This website is not connected to WP Supra.', 'support-wp'));
		}

		try
		{
			$token = SUPPORT_WP_AUTH::app_jwt(['db-tables:sync']);
		}
		catch(Exception $e)
		{
			return new WP_Error('not_connected', $e->getMessage());
		}

		$response = wp_remote_post($app_url.'/api/wp/sites/'.rawurlencode($website_id).'/db-tables', [
			'timeout' => 20,
			'headers' => [
				'Authorization' => 'Bearer '.$token,
				'Content-Type' => 'application/json',
				'Accept' => 'application/json',
			],
			'body' => wp_json_encode(['tables' => $this->collect_database_tables()]),
		]);

		if(is_wp_error($response))
		{
			return $response;
		}
		if(wp_remote_retrieve_response_code($response) !== 200)
		{
			return new WP_Error('sync_failed', sprintf(__('WP Supra answered with status %d.', 'support-wp'), wp_remote_retrieve_response_code($response)));
		}

		$body = json_decode(wp_remote_retrieve_body($response), true);
		if(!is_array($body) || !isset($body['definitions']) || !is_array($body['definitions']))
		{
			return new WP_Error('sync_failed', __('WP Supra sent no table definitions.', 'support-wp'));
		}

		$info_table = $wpdb->base_prefix.'support_wp_info_tables';
		$wpdb->query($wpdb->prepare("DELETE FROM %i", [$info_table]));
		$wpdb->query($wpdb->prepare("ALTER TABLE %i AUTO_INCREMENT = 1", [$info_table]));

		foreach($body['definitions'] as $table)
		{
			if(!is_array($table) || !isset($table['name']))
			{
				continue;
			}
			$wpdb->insert($info_table, [
				'name' => (string) $table['name'],
				'description' => (string) ($table['description'] ?? ''),
				'source' => (string) ($table['source'] ?? ''),
				'origin' => wp_json_encode(is_array($table['origin'] ?? null) ? $table['origin'] : []),
				'threshold' => (int) ($table['threshold'] ?? 0),
				'deprecated' => ($table['deprecated'] ?? 'no') === 'yes' ? 'yes' : 'no',
			]);
		}

		update_site_option('_support_wp_download_tables_information_from_cdn_last_updated', time());
		$supportWpHelper->wp_cache_delete('support-wp-optimised-info-tables');

		return true;
	}

	/* ============================================================
	 * Database actions – rendered as ajax modals
	 * (shared plumbing: SUPPORT_WP_HELPER::modal_*)
	 * ============================================================ */

	private function database_table_exists($table_name)
	{
		global $wpdb;

		return !is_null($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name))));
	}

	function wp_ajax_support_wp_database_download_tables_info()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_download_tables_info', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$result = $this->download_tables_information_from_cdn();

			echo '<h2>'.esc_html__('Database table information', 'support-wp').'</h2>';
			if(is_wp_error($result))
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($result->get_error_message()).'</div>';
				$supportWpHelper->modal_die(ob_get_clean());
			}
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The information on the database tables has been updated.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
		}

		echo '<h2>'.esc_html__('Database table information', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This sends the names and sizes of this website\'s database tables to WP Supra and refreshes the descriptions and thresholds of the known ones.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_download_tables_info', 'support_wp_database_download_tables_info');
		$supportWpHelper->modal_form_buttons(esc_html__('Update information now', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	// Table browser: search, pagination, and now add/edit/delete of single
	// records all stay inside the modal – every interaction re-posts a form
	// and the handlers always answer with modal_die() so the modal body is
	// simply replaced, never closed (modal_finish() – which closes the modal
	// and reloads a tab – would interrupt the workflow of editing several
	// records in a row). Add/edit/delete re-render this same table view with
	// a success/error notice on top instead of returning to a blank state.
	function wp_ajax_support_wp_database_view_table()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_view_table', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<h2>'.esc_html__('View table records', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		$this->render_view_table_records($table_name);

		$supportWpHelper->modal_die(ob_get_clean());
	}

	private function render_view_table_records($table_name, $notice = '')
	{
		global $wpdb, $supportWpHelper;

		$per_page = 20;
		$search = isset($_REQUEST['support_wp_database_view_search']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_view_search'])) : '';
		$paged = isset($_REQUEST['support_wp_database_view_page']) ? max(1, intval($_REQUEST['support_wp_database_view_page'])) : 1;

		$pk_columns = $this->get_table_primary_key_columns($table_name);

		echo '<h2>'.sprintf(esc_html__('Table: %s', 'support-wp'), esc_html($table_name)).'</h2>';

		if($notice !== '')
		{
			echo $notice;
		}

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, table name comes from a validated SHOW TABLES LIKE check
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table content by design
		$columns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', [$table_name]));
		if(empty($columns))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This table has no columns or could not be read.', 'support-wp').'</div>';
			return;
		}

		$column_names = wp_list_pluck($columns, 'Field');

		// Blob/binary columns are neither searched nor printed as raw bytes
		$blob_columns = [];
		$searchable_columns = [];
		foreach($columns as $column)
		{
			if(preg_match('/^(tiny|medium|long)?blob|^(var)?binary|^geometry|^point|^linestring|^polygon/i', $column->Type))
			{
				$blob_columns[$column->Field] = true;
			}
			else
			{
				$searchable_columns[] = $column->Field;
			}
		}

		$where_sql = '';
		$where_args = [];
		if($search !== '' && !empty($searchable_columns))
		{
			$like = '%'.$wpdb->esc_like($search).'%';
			$clauses = [];
			foreach($searchable_columns as $column_name)
			{
				$clauses[] = '%i LIKE %s';
				$where_args[] = $column_name;
				$where_args[] = $like;
			}
			$where_sql = 'WHERE ('.implode(' OR ', $clauses).')';
		}

		$count_sql = 'SELECT COUNT(*) FROM %i'.($where_sql !== '' ? ' '.$where_sql : '');
		$total_rows = (int) $wpdb->get_var($wpdb->prepare($count_sql, array_merge([$table_name], $where_args)));
		$total_pages = max(1, (int) ceil($total_rows / $per_page));
		$paged = min($paged, $total_pages);
		$offset = ($paged - 1) * $per_page;

		$data_sql = 'SELECT * FROM %i'.($where_sql !== '' ? ' '.$where_sql : '').' ORDER BY %i ASC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results($wpdb->prepare($data_sql, array_merge([$table_name], $where_args, [$column_names[0], $per_page, $offset])));

		echo '<form method="post" data-support-wp-modal-form>';
			echo '<input type="hidden" name="action" value="support_wp_database_view_table">';
			echo '<input type="hidden" name="_support_wp_nonce" value="'.esc_attr(wp_create_nonce('support_wp_database_view_table')).'">';
			echo '<input type="hidden" name="support_wp_database_table_name" value="'.esc_attr($table_name).'">';
			if(is_network_admin())
			{
				echo '<input type="hidden" name="context" value="multisite">';
			}

			echo '<div class="support-wp-modal-search">';
				echo '<input type="text" name="support_wp_database_view_search" value="'.esc_attr($search).'" placeholder="'.esc_attr__('Search', 'support-wp').'">';
				echo '<button type="submit" class="button button-secondary">'.esc_html__('Search', 'support-wp').'</button>';
				$supportWpHelper->modal_trigger_button(esc_html__('Add record', 'support-wp'), 'support_wp_database_add_row', 'support_wp_database_add_row', 'button button-secondary', [
					'support_wp_database_table_name' => $table_name,
					'support_wp_database_view_search' => $search,
					'support_wp_database_view_page' => $paged,
				], true);
			echo '</div>';

			echo '<div class="support-wp-modal-table-wrap">';
				echo '<table class="widefat striped rounded">';
					echo '<thead><tr>';
						foreach($column_names as $column_name)
						{
							echo '<th><strong>'.esc_html($column_name).'</strong></th>';
						}
						echo '<th class="support-wp-modal-table-actions"><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
					echo '</tr></thead>';
					echo '<tbody>';
						if(!empty($rows))
						{
							foreach($rows as $row)
							{
								echo '<tr>';
									foreach($column_names as $column_name)
									{
										if(isset($blob_columns[$column_name]))
										{
											echo '<td><em>'.esc_html__('(binary data)', 'support-wp').'</em></td>';
											continue;
										}

										$value = $row->$column_name;
										if(is_null($value))
										{
											echo '<td><em>NULL</em></td>';
											continue;
										}

										$value = (string) $value;
										if(strlen($value) > 200)
										{
											$value = substr($value, 0, 200).'…';
										}
										echo '<td>'.nl2br(esc_html($value)).'</td>';
									}

									echo '<td class="support-wp-nowrap support-wp-modal-table-actions">';
										if(!empty($pk_columns))
										{
											$row_identifier = [];
											foreach($pk_columns as $pk_column)
											{
												$row_identifier[$pk_column] = (string) $row->$pk_column;
											}
											$row_identifier_json = wp_json_encode($row_identifier);

											$supportWpHelper->modal_trigger_button(esc_html__('Edit', 'support-wp'), 'support_wp_database_edit_row', 'support_wp_database_edit_row', 'button button-small', [
												'support_wp_database_table_name' => $table_name,
												'support_wp_database_row_pk' => $row_identifier_json,
												'support_wp_database_view_search' => $search,
												'support_wp_database_view_page' => $paged,
											], true);
											echo ' ';
											$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_database_delete_row', 'support_wp_database_delete_row', 'button button-small', [
												'support_wp_database_table_name' => $table_name,
												'support_wp_database_row_pk' => $row_identifier_json,
												'support_wp_database_view_search' => $search,
												'support_wp_database_view_page' => $paged,
											]);
										}
										else
										{
											echo '<em class="support-wp-description">'.esc_html__('No primary key', 'support-wp').'</em>';
										}
									echo '</td>';
								echo '</tr>';
							}
						}
						else
						{
							echo '<tr><td colspan="'.(count($column_names) + 1).'">'.esc_html__('No records found.', 'support-wp').'</td></tr>';
						}
					echo '</tbody>';
				echo '</table>';
			echo '</div>';

			if($total_pages > 1)
			{
				echo '<div class="tablenav bottom">';
					echo '<div class="tablenav-pages">';
						echo '<span class="displaying-num">'.sprintf(esc_html__('%s items', 'support-wp'), number_format_i18n($total_rows)).'</span>';
						echo '<span class="pagination-links">';

							if($paged > 1)
							{
								echo '<button type="submit" class="button" name="support_wp_database_view_page" value="1" aria-label="'.esc_attr__('First page', 'support-wp').'">&laquo;</button>&nbsp;';
								echo '<button type="submit" class="button" name="support_wp_database_view_page" value="'.($paged - 1).'" aria-label="'.esc_attr__('Previous page', 'support-wp').'">&lsaquo;</button>&nbsp;';
							}
							else
							{
								echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span>&nbsp;';
								echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>&nbsp;';
							}

							echo '<span class="paging-input">'.sprintf(esc_html__('%1$s of %2$s', 'support-wp'), esc_html($paged), esc_html($total_pages)).'</span>&nbsp;';

							if($paged < $total_pages)
							{
								echo '<button type="submit" class="button" name="support_wp_database_view_page" value="'.($paged + 1).'" aria-label="'.esc_attr__('Next page', 'support-wp').'">&rsaquo;</button>&nbsp;';
								echo '<button type="submit" class="button" name="support_wp_database_view_page" value="'.$total_pages.'" aria-label="'.esc_attr__('Last page', 'support-wp').'">&raquo;</button>';
							}
							else
							{
								echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>&nbsp;';
								echo '<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>';
							}

						echo '</span>';
					echo '</div>';
				echo '</div>';
			}
		echo '</form>';
	}

	// Ordered list of the table's PRIMARY KEY column(s), or [] if it has
	// none. Composite keys are supported (e.g. wp_term_relationships) – all
	// columns of the key are used together to identify a single row. Tables
	// without a primary key cannot be reliably matched to a single row, so
	// edit/delete are not offered for them (see render_view_table_records()).
	private function get_table_primary_key_columns($table_name)
	{
		global $wpdb;

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, table name comes from a validated SHOW TABLES LIKE check
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table structure by design
		$keys = $wpdb->get_results($wpdb->prepare("SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", [$table_name]));
		if(empty($keys)) { return []; }

		usort($keys, function($a, $b) { return $a->Seq_in_index <=> $b->Seq_in_index; });

		return wp_list_pluck($keys, 'Column_name');
	}

	private function database_column_is_blob($column)
	{
		return (bool) preg_match('/^(tiny|medium|long)?blob|^(var)?binary|^geometry|^point|^linestring|^polygon/i', $column->Type);
	}

	// Maps a MySQL column type to the kind of form field it should render as.
	private function database_column_input_type($column)
	{
		$type = strtolower($column->Type);

		if(strpos($type, 'enum(') === 0) { return 'enum'; }
		if(preg_match('/^tinyint\(1\)/', $type)) { return 'bool'; }
		if(preg_match('/^(int|bigint|smallint|mediumint|tinyint)\b/', $type)) { return 'int'; }
		if(preg_match('/^(decimal|float|double|numeric)\b/', $type)) { return 'number'; }
		if($type === 'date') { return 'date'; }
		if($type === 'time') { return 'time'; }
		if(strpos($type, 'datetime') === 0 || strpos($type, 'timestamp') === 0) { return 'datetime'; }
		if(preg_match('/^(tiny|medium|long)?text/', $type)) { return 'textarea'; }

		return 'text';
	}

	// Parses the quoted option list out of a column type like
	// enum('draft','publish','trash') as reported by SHOW COLUMNS.
	private function database_column_enum_options($column)
	{
		$options = [];
		if(preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $column->Type, $matches))
		{
			foreach($matches[1] as $raw)
			{
				$options[] = stripslashes($raw);
			}
		}

		return $options;
	}

	// Renders one form field for a column: input type follows the column's
	// MySQL type (see database_column_input_type()), plus a "NULL" checkbox
	// for nullable columns. $value is the current value (null-editing form)
	// or '' (add-record form).
	private function render_database_row_field($column, $value)
	{
		$field = $column->Field;
		$input_type = $this->database_column_input_type($column);
		$is_null = is_null($value);
		$nullable = strtoupper($column->Null) === 'YES';

		$name = 'support_wp_database_row_field['.$field.']';
		$string_value = $is_null ? '' : (string) $value;

		echo '<div class="support-wp-settings-item">';
			echo '<div class="support-wp-settings-item-label"><label class="support-wp-label">'.esc_html($field).'</label> <span class="support-wp-description">'.esc_html($column->Type).'</span></div>';
			echo '<div class="support-wp-settings-item-input">';

				// PHP serialize() length-prefixes every string with its exact
				// byte count (s:22:"..."), so editing serialized data as plain
				// text almost always breaks it unless the new value happens to
				// keep every prefix in sync - a well known footgun with any
				// raw DB editor (phpMyAdmin included). Warn instead of guessing.
				if(is_string($string_value) && $string_value !== '' && is_serialized($string_value))
				{
					echo '<div class="support-wp-notice support-wp-notice-warning" style="margin:0 0 6px 0;">'.esc_html__('This value looks like serialized PHP data. Editing it as plain text will very likely corrupt it (string lengths are encoded byte-exact) unless you know exactly what you are doing.', 'support-wp').'</div>';
				}

				if($input_type === 'enum')
				{
					echo '<select name="'.esc_attr($name).'">';
						echo '<option value=""'.selected($string_value, '', false).'></option>';
						foreach($this->database_column_enum_options($column) as $option)
						{
							echo '<option value="'.esc_attr($option).'"'.selected($string_value, $option, false).'>'.esc_html($option).'</option>';
						}
					echo '</select>';
				}
				else if($input_type === 'bool')
				{
					echo '<input type="checkbox" name="'.esc_attr($name).'" value="1" '.checked($string_value !== '' && $string_value !== '0', true, false).'>';
				}
				else if($input_type === 'textarea')
				{
					echo '<textarea name="'.esc_attr($name).'">'.esc_textarea($string_value).'</textarea>';
				}
				else
				{
					$html_types = ['int' => 'number', 'number' => 'number', 'date' => 'date', 'time' => 'time', 'datetime' => 'datetime-local'];
					$html_type = $html_types[$input_type] ?? 'text';
					$step = $input_type === 'number' ? ' step="any"' : '';

					if($input_type === 'datetime' && $string_value !== '')
					{
						$string_value = str_replace(' ', 'T', substr($string_value, 0, 16));
					}

					echo '<input type="'.esc_attr($html_type).'"'.$step.' name="'.esc_attr($name).'" value="'.esc_attr($string_value).'">';
				}

				if($nullable)
				{
					echo '<label class="support-wp-description" style="display:block;margin-top:4px;">';
						echo '<input type="checkbox" name="support_wp_database_row_null['.esc_attr($field).']" value="1" '.checked($is_null, true, false).'> ';
						echo esc_html__('NULL', 'support-wp');
					echo '</label>';
				}

			echo '</div>';
		echo '</div>';
	}

	// A literal NUL byte (0x00) in a value - as PHP's serialize() embeds
	// before protected/private property names - cannot be round-tripped
	// through this modal: the HTML parser replaces any NUL byte with
	// U+FFFD the moment the browser turns the ajax response into DOM via
	// innerHTML (see modalRequest() in settings.js), regardless of how
	// carefully the server escapes it. Editing such a value here would
	// silently save that already-mangled replacement back to the database.
	private function database_value_has_null_byte($value)
	{
		return is_string($value) && strpos($value, "\0") !== false;
	}

	// Renders the add/edit form for one record. $existing_row (an object
	// from $wpdb->get_row(), or null when adding) pre-fills the fields;
	// $skip_columns lists columns that are not part of the form at all
	// (the primary key on edit – changing a row's identity is not
	// supported here – and any auto_increment column on add, so the
	// database assigns it). Must stay in sync with collect_database_row_values()
	// below, which independently re-derives the same "not editable" set so a
	// field that isn't rendered here can never be overwritten by a submit.
	private function render_database_row_form($ajax_action, $table_name, $columns, $skip_columns, $existing_row, $hidden)
	{
		global $supportWpHelper;

		$supportWpHelper->modal_form_open($ajax_action, $ajax_action, $hidden);

			foreach($columns as $column)
			{
				if(in_array($column->Field, $skip_columns, true)) { continue; }

				if($this->database_column_is_blob($column))
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label"><label class="support-wp-label">'.esc_html($column->Field).'</label> <span class="support-wp-description">'.esc_html($column->Type).'</span></div>';
						echo '<div class="support-wp-settings-item-input"><em class="support-wp-description">'.esc_html__('Binary data cannot be edited here.', 'support-wp').'</em></div>';
					echo '</div>';
					continue;
				}

				$value = $existing_row ? $existing_row->{$column->Field} : '';

				if($existing_row && $this->database_value_has_null_byte($value))
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label"><label class="support-wp-label">'.esc_html($column->Field).'</label> <span class="support-wp-description">'.esc_html($column->Type).'</span></div>';
						echo '<div class="support-wp-settings-item-input"><em class="support-wp-description">'.esc_html__('This value contains a NUL byte (common in serialized data with protected/private properties). Browsers cannot safely round-trip NUL bytes through this modal, so it cannot be edited here without corrupting it. Use WP-CLI or direct database access instead.', 'support-wp').'</em></div>';
					echo '</div>';
					continue;
				}

				$this->render_database_row_field($column, $value);
			}

		$this->render_database_row_form_buttons(esc_html__('Save', 'support-wp'), $table_name, [
			'support_wp_database_view_search' => $hidden['support_wp_database_view_search'] ?? '',
			'support_wp_database_view_page' => $hidden['support_wp_database_view_page'] ?? 1,
		]);
	}

	// Closes a form opened by modal_form_open() with a submit button and a
	// "Cancel" that - unlike the generic
	// data-support-wp-modal-close button used by every other modal in this
	// plugin - doesn't just close the modal, but takes the user back to the
	// table it came from (re-runs the view_table action with the same
	// search/page they had open), since add/edit/delete are steps inside
	// browsing a table, not one-off standalone actions.
	private function render_database_row_form_buttons($submit_label, $table_name, $view_context)
	{
		global $supportWpHelper;

		echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
			echo '<button type="submit" class="button button-primary">'.esc_html($submit_label).'</button>';
			$supportWpHelper->modal_trigger_button(esc_html__('Cancel', 'support-wp'), 'support_wp_database_view_table', 'support_wp_database_view_table', 'button button-secondary', array_merge([
				'support_wp_database_table_name' => $table_name,
			], $view_context), true);
		echo '</div>';
		echo '</form>';
	}

	// Reads the posted field values back into an ordered [column => ['null'
	// => bool, 'value' => string]] map, skipping blob columns (never
	// editable), $skip_columns (identity/auto-increment columns kept out of
	// the form by render_database_row_form()), and - when editing - any
	// column whose current value has a NUL byte (see
	// database_value_has_null_byte(): render_database_row_form() doesn't
	// render an input for those either, so without this they'd fall back to
	// '' below and silently wipe the column). Values are only
	// wp_unslash()'d, not further sanitized: this is a raw record editor for
	// administrators, and columns legitimately hold HTML/serialized data
	// that sanitize_text_field() would corrupt. SQL safety comes from
	// $wpdb->prepare()'s %s binding wherever the value is used, not from
	// stripping the input here.
	private function collect_database_row_values($columns, $skip_columns, $existing_row = null)
	{
		$posted_values = isset($_POST['support_wp_database_row_field']) && is_array($_POST['support_wp_database_row_field']) ? wp_unslash($_POST['support_wp_database_row_field']) : [];
		$posted_nulls = isset($_POST['support_wp_database_row_null']) && is_array($_POST['support_wp_database_row_null']) ? wp_unslash($_POST['support_wp_database_row_null']) : [];

		$values = [];
		foreach($columns as $column)
		{
			$field = $column->Field;
			if(in_array($field, $skip_columns, true)) { continue; }
			if($this->database_column_is_blob($column)) { continue; }
			if($existing_row && $this->database_value_has_null_byte($existing_row->$field)) { continue; }

			$is_null = isset($posted_nulls[$field]) && $posted_nulls[$field] === '1';
			$raw = isset($posted_values[$field]) ? (string) $posted_values[$field] : '';
			$input_type = $this->database_column_input_type($column);

			if($input_type === 'bool')
			{
				$raw = $raw === '1' ? '1' : '0';
			}
			else if($input_type === 'datetime' && $raw !== '')
			{
				$raw = str_replace('T', ' ', $raw);
				if(strlen($raw) === 16) { $raw .= ':00'; }
			}

			$values[$field] = ['null' => $is_null, 'value' => $raw];
		}

		return $values;
	}

	// Decodes and validates the JSON row identifier (primary key column(s)
	// => current value) carried by the edit/delete buttons and their modal
	// forms. Returns null if it doesn't map 1:1 onto $pk_columns, so callers
	// never build a WHERE clause from unvalidated column names.
	private function decode_row_identifier($raw_json, $pk_columns)
	{
		if(empty($pk_columns) || !is_string($raw_json) || $raw_json === '') { return null; }

		$decoded = json_decode(wp_unslash($raw_json), true);
		if(!is_array($decoded)) { return null; }

		$identifier = [];
		foreach($pk_columns as $pk_column)
		{
			if(!array_key_exists($pk_column, $decoded) || is_array($decoded[$pk_column])) { return null; }
			$identifier[$pk_column] = (string) $decoded[$pk_column];
		}

		return $identifier;
	}

	// Fetches the single row matching $identifier (primary key => value), or
	// null if it no longer exists (e.g. deleted by someone else in between
	// opening the edit modal and submitting it).
	private function fetch_row_by_identifier($table_name, $identifier)
	{
		global $wpdb;

		$where_sql = [];
		$args = [$table_name];
		foreach($identifier as $field => $value)
		{
			$where_sql[] = '%i = %s';
			$args[] = $field;
			$args[] = $value;
		}

		return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE '.implode(' AND ', $where_sql).' LIMIT 1', $args));
	}

	private function update_database_row($table_name, $row_values, $identifier)
	{
		global $wpdb;

		if(empty($row_values)) { return; }

		$set_sql = [];
		$args = [$table_name];
		foreach($row_values as $field => $info)
		{
			$set_sql[] = $info['null'] ? '%i = NULL' : '%i = %s';
			$args[] = $field;
			if(!$info['null']) { $args[] = $info['value']; }
		}

		$where_sql = [];
		foreach($identifier as $field => $value)
		{
			$where_sql[] = '%i = %s';
			$args[] = $field;
			$args[] = $value;
		}

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, column/table names bound via %i, values via %s
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Write operation
		$wpdb->query($wpdb->prepare('UPDATE %i SET '.implode(', ', $set_sql).' WHERE '.implode(' AND ', $where_sql).' LIMIT 1', $args));
	}

	private function insert_database_row($table_name, $row_values)
	{
		global $wpdb;

		if(empty($row_values))
		{
			$wpdb->query($wpdb->prepare('INSERT INTO %i () VALUES ()', [$table_name]));
			return;
		}

		$fields = [];
		$placeholders = [];
		$args = [$table_name];
		$bound_values = [];
		foreach($row_values as $field => $info)
		{
			$fields[] = $field;
			$placeholders[] = $info['null'] ? 'NULL' : '%s';
			if(!$info['null']) { $bound_values[] = $info['value']; }
		}

		$args = array_merge($args, $fields, $bound_values);
		$columns_sql = implode(', ', array_fill(0, count($fields), '%i'));

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, column/table names bound via %i, values via %s
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Write operation
		$wpdb->query($wpdb->prepare('INSERT INTO %i ('.$columns_sql.') VALUES ('.implode(', ', $placeholders).')', $args));
	}

	private function delete_database_row($table_name, $identifier)
	{
		global $wpdb;

		$where_sql = [];
		$args = [$table_name];
		foreach($identifier as $field => $value)
		{
			$where_sql[] = '%i = %s';
			$args[] = $field;
			$args[] = $value;
		}

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, column/table names bound via %i, values via %s
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Write operation
		$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE '.implode(' AND ', $where_sql).' LIMIT 1', $args));
	}

	function wp_ajax_support_wp_database_add_row()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_add_row', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';
		$view_context = [
			'support_wp_database_view_search' => isset($_REQUEST['support_wp_database_view_search']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_view_search'])) : '',
			'support_wp_database_view_page' => isset($_REQUEST['support_wp_database_view_page']) ? max(1, intval($_REQUEST['support_wp_database_view_page'])) : 1,
		];

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<h2>'.esc_html__('Add record', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, table name comes from a validated SHOW TABLES LIKE check
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table structure by design
		$columns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', [$table_name]));

		$auto_increment_columns = [];
		foreach($columns as $column)
		{
			if(strpos($column->Extra, 'auto_increment') !== false) { $auto_increment_columns[] = $column->Field; }
		}

		if($supportWpHelper->modal_is_submit())
		{
			$row_values = $this->collect_database_row_values($columns, $auto_increment_columns);
			$this->insert_database_row($table_name, $row_values);

			if($wpdb->last_error !== '')
			{
				echo '<h2>'.esc_html__('Add record', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('The record could not be added: %s', 'support-wp'), esc_html($wpdb->last_error)).'</div>';
				$this->render_database_row_form('support_wp_database_add_row', $table_name, $columns, $auto_increment_columns, null, array_merge([
					'support_wp_database_table_name' => $table_name,
				], $view_context));
				$supportWpHelper->modal_die(ob_get_clean());
			}

			$this->render_view_table_records($table_name, '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The record has been added.', 'support-wp').'</div>');
			$supportWpHelper->modal_die(ob_get_clean());
		}

		echo '<h2>'.sprintf(esc_html__('Add record to "%s"', 'support-wp'), esc_html($table_name)).'</h2>';
		$this->render_database_row_form('support_wp_database_add_row', $table_name, $columns, $auto_increment_columns, null, array_merge([
			'support_wp_database_table_name' => $table_name,
		], $view_context));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_edit_row()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_edit_row', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';
		$view_context = [
			'support_wp_database_view_search' => isset($_REQUEST['support_wp_database_view_search']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_view_search'])) : '',
			'support_wp_database_view_page' => isset($_REQUEST['support_wp_database_view_page']) ? max(1, intval($_REQUEST['support_wp_database_view_page'])) : 1,
		];

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<h2>'.esc_html__('Edit record', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		$pk_columns = $this->get_table_primary_key_columns($table_name);
		$identifier = isset($_REQUEST['support_wp_database_row_pk']) ? $this->decode_row_identifier($_REQUEST['support_wp_database_row_pk'], $pk_columns) : null;

		if($identifier === null)
		{
			echo '<h2>'.esc_html__('Edit record', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This table has no primary key, so records cannot be safely identified for editing.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		$row = $this->fetch_row_by_identifier($table_name, $identifier);
		if(!$row)
		{
			echo '<h2>'.esc_html__('Edit record', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This record no longer exists.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative, table name comes from a validated SHOW TABLES LIKE check
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table structure by design
		$columns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', [$table_name]));

		$hidden = array_merge([
			'support_wp_database_table_name' => $table_name,
			'support_wp_database_row_pk' => wp_json_encode($identifier),
		], $view_context);

		if($supportWpHelper->modal_is_submit())
		{
			$row_values = $this->collect_database_row_values($columns, $pk_columns, $row);
			$this->update_database_row($table_name, $row_values, $identifier);

			if($wpdb->last_error !== '')
			{
				echo '<h2>'.esc_html__('Edit record', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('The record could not be updated: %s', 'support-wp'), esc_html($wpdb->last_error)).'</div>';
				$this->render_database_row_form('support_wp_database_edit_row', $table_name, $columns, $pk_columns, $row, $hidden);
				$supportWpHelper->modal_die(ob_get_clean());
			}

			$this->render_view_table_records($table_name, '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The record has been updated.', 'support-wp').'</div>');
			$supportWpHelper->modal_die(ob_get_clean());
		}

		echo '<h2>'.sprintf(esc_html__('Edit record in "%s"', 'support-wp'), esc_html($table_name)).'</h2>';
		$this->render_database_row_form('support_wp_database_edit_row', $table_name, $columns, $pk_columns, $row, $hidden);

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_delete_row()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_delete_row', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';
		$view_context = [
			'support_wp_database_view_search' => isset($_REQUEST['support_wp_database_view_search']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_view_search'])) : '',
			'support_wp_database_view_page' => isset($_REQUEST['support_wp_database_view_page']) ? max(1, intval($_REQUEST['support_wp_database_view_page'])) : 1,
		];

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<h2>'.esc_html__('Delete record', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		$pk_columns = $this->get_table_primary_key_columns($table_name);
		$identifier = isset($_REQUEST['support_wp_database_row_pk']) ? $this->decode_row_identifier($_REQUEST['support_wp_database_row_pk'], $pk_columns) : null;

		if($identifier === null)
		{
			echo '<h2>'.esc_html__('Delete record', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('This table has no primary key, so records cannot be safely identified for deletion.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$this->delete_database_row($table_name, $identifier);

			if($wpdb->last_error !== '')
			{
				echo '<h2>'.esc_html__('Delete record', 'support-wp').'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('The record could not be deleted: %s', 'support-wp'), esc_html($wpdb->last_error)).'</div>';
				$supportWpHelper->modal_die(ob_get_clean());
			}

			$this->render_view_table_records($table_name, '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The record has been deleted.', 'support-wp').'</div>');
			$supportWpHelper->modal_die(ob_get_clean());
		}

		$identifier_description = [];
		foreach($identifier as $field => $value)
		{
			$identifier_description[] = esc_html($field).' = '.esc_html($value);
		}

		echo '<h2>'.esc_html__('Are you sure you want to delete this record?', 'support-wp').'</h2>';
		echo '<p class="support-wp-description">'.sprintf(esc_html__('The record in table "%s" identified by %s will be permanently deleted.', 'support-wp'), esc_html($table_name), implode(', ', $identifier_description)).'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_delete_row', 'support_wp_database_delete_row', array_merge([
			'support_wp_database_table_name' => $table_name,
			'support_wp_database_row_pk' => wp_json_encode($identifier),
		], $view_context));
		$this->render_database_row_form_buttons(esc_html__('Delete', 'support-wp'), $table_name, $view_context);

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_truncate_table()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_truncate_table', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->query($wpdb->prepare("TRUNCATE TABLE %i", [$table_name]));

			echo '<h2>'.sprintf(esc_html__('Are you sure you want to empty the table "%s"?', 'support-wp'), esc_attr($table_name)).'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The table "%s" has been emptied.', 'support-wp'), esc_attr($table_name)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to empty the table "%s"?', 'support-wp'), esc_attr($table_name)).'</h2>';
		echo '<p class="support-wp-description">'.sprintf(esc_html__('All contents of the table "%s" will be emptied! Please create a backup first to ensure that no important data is lost.', 'support-wp'), esc_html($table_name)).'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_truncate_table', 'support_wp_database_truncate_table', [
			'support_wp_database_table_name' => $table_name,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Empty', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_drop_table()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_drop_table', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [$table_name]));

			echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the table "%s"?', 'support-wp'), esc_attr($table_name)).'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The table "%s" has been deleted.', 'support-wp'), esc_attr($table_name)).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete the table "%s"?', 'support-wp'), esc_attr($table_name)).'</h2>';
		echo '<p class="support-wp-description">'.sprintf(esc_html__('The table "%s" and all its contents will be deleted! Please create a backup first to ensure that no important data is lost.', 'support-wp'), esc_html($table_name)).'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_drop_table', 'support_wp_database_drop_table', [
			'support_wp_database_table_name' => $table_name,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_bulk_drop_tables()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_bulk_drop_tables', true);

		$table_names = array_values(array_filter($supportWpHelper->modal_bulk_request_values('support_wp_database_table_names'), [$this, 'database_table_exists']));

		ob_start();

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to delete %s selected tables?', 'support-wp'), count($table_names)).'</h2>';

		if(empty($table_names))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('No tables were selected.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			$deleted = 0;
			foreach($table_names as $table_name)
			{
				if($this->database_table_exists($table_name))
				{
					$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [$table_name]));
					$deleted++;
				}
			}

			echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('%s tables have been deleted.', 'support-wp'), $deleted).'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
		}

		echo '<ul class="support-wp-description">';
			foreach($table_names as $table_name)
			{
				echo '<li>'.esc_html($table_name).'</li>';
			}
		echo '</ul>';
		echo '<p class="support-wp-description">'.esc_html__('The selected tables and all their contents will be deleted! Please create a backup first to ensure that no important data is lost.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_bulk_drop_tables', 'support_wp_database_bulk_drop_tables', [
			'support_wp_database_table_names' => $table_names,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_restore_indexes()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_restore_indexes', true);

		$table_name = isset($_REQUEST['support_wp_database_table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['support_wp_database_table_name'])) : '';

		ob_start();

		if(!$this->database_table_exists($table_name))
		{
			echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Database table does not exist.', 'support-wp').'</div>';
			if($supportWpHelper->modal_is_submit())
			{
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
			}
			$supportWpHelper->modal_die(ob_get_clean());
		}

		if($supportWpHelper->modal_is_submit())
		{
			echo '<h2>'.sprintf(esc_html__('Are you sure you want to restore the default indexes of the table %s?', 'support-wp'), esc_attr($table_name)).'</h2>';

			require_once ABSPATH.'wp-admin/includes/upgrade.php';

			$all_schemas = wp_get_db_schema('all');

			if(is_string($all_schemas))
			{
				$needle_regex = '/CREATE\s+TABLE\s+`?'.preg_quote($table_name, '/').'`?\s*\(/i';
				if(preg_match($needle_regex, $all_schemas, $m, PREG_OFFSET_CAPTURE))
				{
					$start = $m[0][1];
					$semicolonPos = strpos($all_schemas, ';', $start);
					if($semicolonPos !== false)
					{
						$schema_sql = substr($all_schemas, $start, $semicolonPos - $start + 1);
						if(!empty($schema_sql))
						{
							dbDelta($schema_sql);
							echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(esc_html__('The table %s has been restored to its default indexes.', 'support-wp'), esc_attr($table_name)).'</div>';
						}
						else
						{
							echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('Could not extract schema SQL for table %s.', 'support-wp'), esc_html($table_name)).'</div>';
						}
					}
					else
					{
						echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('Could not find statement terminator ";" for table %s.', 'support-wp'), esc_html($table_name)).'</div>';
					}
				}
				else
				{
					echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('Table not found in schema: %s.', 'support-wp'), esc_html($table_name)).'</div>';
				}
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(esc_html__('wp_get_db_schema("all") did not return a string for table %s.', 'support-wp'), esc_html($table_name)).'</div>';
			}

			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_tables');
		}

		echo '<h2>'.sprintf(esc_html__('Are you sure you want to restore the default indexes of the table %s?', 'support-wp'), esc_attr($table_name)).'</h2>';
		echo '<p class="support-wp-description">'.sprintf(esc_html__('The indexes of table %s are being rebuilt! Please create a backup first to ensure that no important data is lost.', 'support-wp'), esc_html($table_name)).'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_restore_indexes', 'support_wp_database_restore_indexes', [
			'support_wp_database_table_name' => $table_name,
		]);
		$supportWpHelper->modal_form_buttons(esc_html__('Restore default indexes', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_delete_expired_transients()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_delete_expired_transients', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->query("
				DELETE FROM {$wpdb->options}
				WHERE option_name LIKE '_transient_timeout_%'
				AND option_value < UNIX_TIMESTAMP()
			");

			$wpdb->query("
				DELETE o FROM {$wpdb->options} AS o
				INNER JOIN {$wpdb->options} AS t
					ON t.option_name = CONCAT('_transient_timeout_', SUBSTRING(o.option_name, 12))
				WHERE o.option_name LIKE '_transient_%'
				AND o.option_name NOT LIKE '_transient_timeout_%'
				AND t.option_value < UNIX_TIMESTAMP()
			");

			$wpdb->query("
				DELETE FROM {$wpdb->options}
				WHERE option_name LIKE '_site_transient_timeout_%'
				AND option_value < UNIX_TIMESTAMP()
			");

			$wpdb->query("
				DELETE o FROM {$wpdb->options} AS o
				INNER JOIN {$wpdb->options} AS t
					ON t.option_name = CONCAT('_site_transient_timeout_', SUBSTRING(o.option_name, 18))
				WHERE o.option_name LIKE '_site_transient_%'
				AND o.option_name NOT LIKE '_site_transient_timeout_%'
				AND t.option_value < UNIX_TIMESTAMP()
			");

			if(is_multisite() && !empty($wpdb->sitemeta))
			{
				$wpdb->query("
					DELETE FROM {$wpdb->sitemeta}
					WHERE meta_key LIKE '_site_transient_timeout_%'
					AND meta_value < UNIX_TIMESTAMP()
				");

				$wpdb->query("
					DELETE sm FROM {$wpdb->sitemeta} AS sm
					INNER JOIN {$wpdb->sitemeta} AS tm
						ON tm.meta_key = CONCAT('_site_transient_timeout_', SUBSTRING(sm.meta_key, 18))
					WHERE sm.meta_key LIKE '_site_transient_%'
					AND sm.meta_key NOT LIKE '_site_transient_timeout_%'
					AND tm.meta_value < UNIX_TIMESTAMP()
				");
			}

			echo '<h2>'.esc_html__('Clean up transients', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The expired transients have been deleted.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_cleanup');
		}

		echo '<h2>'.esc_html__('Clean up transients', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This removes cached transients whose lifetime has already expired.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_delete_expired_transients', 'support_wp_database_delete_expired_transients');
		$supportWpHelper->modal_form_buttons(esc_html__('Delete expired transients', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_database_delete_all_transients()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_delete_all_transients', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$wpdb->query("
				DELETE FROM {$wpdb->options}
				WHERE option_name LIKE '_transient_%'
				OR option_name LIKE '_site_transient_%'
			");

			if(is_multisite() && !empty($wpdb->sitemeta))
			{
				$wpdb->query("
					DELETE FROM {$wpdb->sitemeta}
					WHERE meta_key LIKE '_site_transient_%'
				");
			}

			echo '<h2>'.esc_html__('Clean up transients', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('All transients have been deleted.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_cleanup');
		}

		echo '<h2>'.esc_html__('Clean up transients', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This removes every transient, expired or not. Plugins will rebuild the ones they still need.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_database_delete_all_transients', 'support_wp_database_delete_all_transients');
		$supportWpHelper->modal_form_buttons(esc_html__('Delete all transients', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	// Table/column definitions for the four orphaned meta types, shared by
	// delete_orphaned_meta_batch() and the submit handler below.
	private function orphaned_meta_definitions()
	{
		global $wpdb;

		return [
			'postmeta' => [$wpdb->postmeta, 'meta_id', 'post_id', $wpdb->posts, 'ID'],
			'commentmeta' => [$wpdb->commentmeta, 'meta_id', 'comment_id', $wpdb->comments, 'comment_ID'],
			'termmeta' => [$wpdb->termmeta, 'meta_id', 'term_id', $wpdb->terms, 'term_id'],
			'usermeta' => [$wpdb->usermeta, 'umeta_id', 'user_id', $wpdb->users, 'ID'],
		];
	}

	// Deletes a single batch (at most self::ORPHANED_META_BATCH_SIZE rows, as
	// an id list, never a single unbounded multi-table DELETE) of orphaned
	// rows from $meta_table. One call = one batch; the submit handler below
	// calls this again on the next submit for as long as $done comes back
	// false. Returns [deleted_count, done].
	private function delete_orphaned_meta_batch($meta_table, $meta_pk, $fk_column, $parent_table, $parent_pk)
	{
		global $wpdb;

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table content by design
		$ids = $wpdb->get_col("
			SELECT m.{$meta_pk} FROM {$meta_table} m
			LEFT JOIN {$parent_table} p ON p.{$parent_pk} = m.{$fk_column}
			WHERE p.{$parent_pk} IS NULL
			LIMIT ".self::ORPHANED_META_BATCH_SIZE."
		");

		if(empty($ids))
		{
			return [0, true];
		}

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative
		$wpdb->query("DELETE FROM {$meta_table} WHERE {$meta_pk} IN (".implode(',', array_map('intval', $ids)).")");

		return [count($ids), false];
	}

	// Counts meta rows whose parent record no longer exists. Used only to
	// display exact numbers before anything is deleted.
	private function count_orphaned_meta()
	{
		global $wpdb;

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table content by design
		return [
			'postmeta' => (int) $wpdb->get_var("
				SELECT COUNT(pm.meta_id) FROM {$wpdb->postmeta} pm
				LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE p.ID IS NULL
			"),
			'commentmeta' => (int) $wpdb->get_var("
				SELECT COUNT(cm.meta_id) FROM {$wpdb->commentmeta} cm
				LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
				WHERE c.comment_ID IS NULL
			"),
			'termmeta' => (int) $wpdb->get_var("
				SELECT COUNT(tm.meta_id) FROM {$wpdb->termmeta} tm
				LEFT JOIN {$wpdb->terms} t ON t.term_id = tm.term_id
				WHERE t.term_id IS NULL
			"),
			'usermeta' => (int) $wpdb->get_var("
				SELECT COUNT(um.umeta_id) FROM {$wpdb->usermeta} um
				LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id
				WHERE u.ID IS NULL
			"),
		];
	}

	// Post types that have posts in the database but are not currently
	// registered by any active plugin or theme. This is NOT the same as
	// "orphaned": a deactivated plugin will show up here too, so these are
	// only ever offered for review, never deleted automatically or by cron.
	private function find_unregistered_post_types()
	{
		global $wpdb;

		$found = [];

		// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative
		// WordPress.DB.DirectDatabaseQuery.NoCaching : Reflects live table content by design
		$rows = $wpdb->get_results("SELECT post_type, COUNT(*) AS post_count FROM {$wpdb->posts} GROUP BY post_type");
		if(is_array($rows))
		{
			foreach($rows as $row)
			{
				if(!post_type_exists($row->post_type))
				{
					$found[$row->post_type] = (int) $row->post_count;
				}
			}
		}

		return $found;
	}

	// Orphaned data cleanup – two-step modal:
	//  - initial render (GET): scans this site's tables and shows exactly
	//    what was found, each finding with its own checkbox and count;
	//  - submit step: permanently deletes the checked meta types and posts
	//    of the checked unregistered post types, one bounded batch per
	//    selected item per submit (see ORPHANED_*_BATCH_SIZE above), so a
	//    large amount of orphaned data is cleaned up over several quick,
	//    safe submits instead of risking a timeout on one huge request. The
	//    JS auto-resubmits the form (_support_wp_autocontinue) and a
	//    progress bar advances with each batch until everything is done.
	function wp_ajax_support_wp_database_delete_orphaned_data()
	{
		global $wpdb, $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_database_delete_orphaned_data', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$selected = $supportWpHelper->modal_bulk_request_values('support_wp_database_orphaned_data');

			// how many entries this run started out with in total, used only to
			// render the progress bar below - snapshotted once on the very first
			// submit and then carried through unchanged via a hidden field, since
			// re-counting on every batch would just add extra queries
			if(isset($_REQUEST['support_wp_database_orphaned_target']))
			{
				$target = (int) $_REQUEST['support_wp_database_orphaned_target'];
			}
			else
			{
				$target = 0;

				$target_meta_counts = $this->count_orphaned_meta();
				foreach($target_meta_counts as $meta_key => $meta_count)
				{
					if(in_array($meta_key, $selected, true)) { $target += $meta_count; }
				}

				foreach($this->find_unregistered_post_types() as $post_type => $post_count)
				{
					if(in_array('posttype:'.$post_type, $selected, true)) { $target += $post_count; }
				}
			}

			// running totals carried across batches: each submit processes only
			// one batch per selected item (see below), so a large cleanup
			// spans several submits (see the "still cleaning up" branch
			// further down)
			$totals = [];
			if(isset($_REQUEST['support_wp_database_orphaned_totals']) && is_array($_REQUEST['support_wp_database_orphaned_totals']))
			{
				foreach(wp_unslash($_REQUEST['support_wp_database_orphaned_totals']) as $totals_key => $totals_value)
				{
					$totals[sanitize_text_field($totals_key)] = (int) $totals_value;
				}
			}

			// one submit = one batch per selected item (see the class constants
			// above) - the "still cleaning up" branch further down feeds
			// $remaining_selected back in as the next submit's selection, so a
			// large cleanup is a quick, safe round trip per batch instead of
			// one request doing everything (and risking a timeout) or looping
			// internally until a time budget is hit (which hid the progress
			// bar whenever a whole cleanup fit in one request)
			$remaining_selected = [];

			foreach($this->orphaned_meta_definitions() as $key => $definition)
			{
				if(!in_array($key, $selected, true)) { continue; }

				list($meta_table, $meta_pk, $fk_column, $parent_table, $parent_pk) = $definition;

				try
				{
					list($deleted, $done) = $this->delete_orphaned_meta_batch($meta_table, $meta_pk, $fk_column, $parent_table, $parent_pk);
				}
				catch(\Throwable $e)
				{
					// something (most likely a plugin hooked into a query/db filter) blew
					// up this batch - keep it in $remaining_selected so "Continue cleanup"
					// retries it, rather than letting one bad batch break the whole
					// response (admin-ajax.php would then return HTML/a fatal error trace
					// instead of JSON, which is what causes the generic "AJAX Fehler")
					$deleted = 0;
					$done = false;
				}

				$totals[$key] = (isset($totals[$key]) ? $totals[$key] : 0) + $deleted;

				if(!$done) { $remaining_selected[] = $key; }
			}

			foreach($selected as $value)
			{
				if(strpos($value, 'posttype:') !== 0) { continue; }

				$post_type = substr($value, strlen('posttype:'));

				// the plugin registering it may have been reactivated between scan and submit - skip it then, nothing to clean up
				if(post_type_exists($post_type)) { continue; }

				// WordPress.DB.DirectDatabaseQuery.DirectQuery : No alternative
				$post_ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT %d", $post_type, self::ORPHANED_POSTS_BATCH_SIZE));

				$deleted_this_batch = 0;

				// wp_delete_post(..., true) forces permanent deletion (bypasses trash) and
				// also cascades to that post's own meta, comments/commentmeta and term
				// relationships, so this cleanup does not immediately create new orphans.
				// Each post is deleted in its own try/catch: wp_delete_post() runs
				// arbitrary third-party hooks (some belonging to the very plugin that
				// stopped registering this post type), and one throwing must not abort
				// the whole batch and break the JSON response for the others.
				foreach($post_ids as $post_id)
				{
					try
					{
						if(wp_delete_post((int) $post_id, true)) { $deleted_this_batch++; }
					}
					catch(\Throwable $e) {}
				}

				$totals[$value] = (isset($totals[$value]) ? $totals[$value] : 0) + $deleted_this_batch;

				if(!empty($post_ids)) { $remaining_selected[] = $value; }
			}

			echo '<h2>'.esc_html__('Clean up orphaned data', 'support-wp').'</h2>';

			if(!empty($remaining_selected))
			{
				// at least one selected item still had rows/posts left after
				// its batch - carry the totals, the fixed target and the
				// still-unfinished items into another submit. The JS (see
				// settings.js) auto-submits this form via the hidden
				// _support_wp_autocontinue marker, so this shows as one
				// continuous cleanup with a progress bar to the user.
				$done_count = array_sum($totals);
				$percent = $target > 0 ? min(100, (int) floor(($done_count / $target) * 100)) : 100;

				echo '<div class="support-wp-progress"><div class="support-wp-progress-bar" style="width:'.esc_attr($percent).'%"></div></div>';
				echo '<p class="support-wp-progress-label">'.sprintf(esc_html__('Cleaning up&hellip; %1$s%% complete (%2$s of %3$s entries processed).', 'support-wp'),
					esc_html($percent),
					number_format_i18n($done_count),
					number_format_i18n($target)
				).'</p>';

				$supportWpHelper->modal_form_open('support_wp_database_delete_orphaned_data', 'support_wp_database_delete_orphaned_data');

				echo '<input type="hidden" name="_support_wp_autocontinue" value="1">';
				echo '<input type="hidden" name="support_wp_database_orphaned_target" value="'.esc_attr($target).'">';

				foreach($remaining_selected as $value)
				{
					echo '<input type="hidden" name="support_wp_database_orphaned_data[]" value="'.esc_attr($value).'">';
				}

				foreach($totals as $totals_key => $totals_value)
				{
					echo '<input type="hidden" name="support_wp_database_orphaned_totals['.esc_attr($totals_key).']" value="'.esc_attr($totals_value).'">';
				}

				$supportWpHelper->modal_form_buttons(esc_html__('Continue cleanup', 'support-wp'));

				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_cleanup');
			}

			$results = [];

			$meta_result_formats = [
				'postmeta' => esc_html__('%s orphaned post meta entries deleted.', 'support-wp'),
				'commentmeta' => esc_html__('%s orphaned comment meta entries deleted.', 'support-wp'),
				'termmeta' => esc_html__('%s orphaned term meta entries deleted.', 'support-wp'),
				'usermeta' => esc_html__('%s orphaned user meta entries deleted.', 'support-wp'),
			];

			foreach($meta_result_formats as $key => $format)
			{
				if(empty($totals[$key])) { continue; }
				$results[] = sprintf($format, number_format_i18n((int) $totals[$key]));
			}

			foreach($totals as $totals_key => $count)
			{
				if(strpos($totals_key, 'posttype:') !== 0 || (int) $count === 0) { continue; }

				$post_type = substr($totals_key, strlen('posttype:'));
				$results[] = sprintf(esc_html__('%1$s posts of the unregistered type "%2$s" permanently deleted.', 'support-wp'), number_format_i18n((int) $count), esc_html($post_type));
			}

			if(empty($results))
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('Nothing was selected.', 'support-wp').'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-success">';
					foreach($results as $line) { echo esc_html($line).'<br>'; }
				echo '</div>';
			}

			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-database_cleanup');
		}

		$meta_counts = $this->count_orphaned_meta();
		$post_types = $this->find_unregistered_post_types();

		echo '<h2>'.esc_html__('Clean up orphaned data', 'support-wp').'</h2>';

		if(array_sum($meta_counts) === 0 && empty($post_types))
		{
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('No orphaned data was found.', 'support-wp').'</div>';
			$supportWpHelper->modal_die(ob_get_clean());
		}

		echo '<p class="support-wp-description">'.esc_html__('Select what to remove. Everything selected here is permanently deleted, including posts of an unregistered type and all of their own meta, comments and term relationships. Make sure the responsible plugin is really no longer needed before deleting its posts &ndash; if it was only deactivated for troubleshooting, reactivate it instead.', 'support-wp').'</p>';

		$supportWpHelper->modal_form_open('support_wp_database_delete_orphaned_data', 'support_wp_database_delete_orphaned_data');

		$meta_labels = [
			'postmeta' => esc_html__('Orphaned post meta', 'support-wp'),
			'commentmeta' => esc_html__('Orphaned comment meta', 'support-wp'),
			'termmeta' => esc_html__('Orphaned term meta', 'support-wp'),
			'usermeta' => esc_html__('Orphaned user meta', 'support-wp'),
		];

		foreach($meta_labels as $key => $label)
		{
			if($meta_counts[$key] === 0) { continue; }

			echo '<div class="support-wp-settings-item">';
				echo '<label>';
					echo '<input type="checkbox" name="support_wp_database_orphaned_data[]" value="'.esc_attr($key).'"> ';
					echo $label.' &ndash; '.sprintf(esc_html__('%s entries', 'support-wp'), number_format_i18n($meta_counts[$key]));
				echo '</label>';
			echo '</div>';
		}

		foreach($post_types as $post_type => $count)
		{
			echo '<div class="support-wp-settings-item">';
				echo '<label>';
					echo '<input type="checkbox" name="support_wp_database_orphaned_data[]" value="'.esc_attr('posttype:'.$post_type).'"> ';
					echo sprintf(esc_html__('Posts of the unregistered type "%1$s" &ndash; %2$s entries', 'support-wp'), esc_html($post_type), number_format_i18n($count));
				echo '</label>';
			echo '</div>';
		}

		$supportWpHelper->modal_form_buttons(esc_html__('Delete selected', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	private function populate_optimised_tables()
	{
		// Early exit if already populated
		if(isset($this->optimised_tables['populated']) && $this->optimised_tables['populated'] === 'yes') { return; }
		
		// Use previously defined global values
		global $wpdb, $supportWpHelper;
		
		// Try and retrieve from the cache.
		$optimised_tables_from_cache = $supportWpHelper->wp_cache_get('support-wp-optimised-info-tables');
		if(is_array($optimised_tables_from_cache))
		{
			$this->optimised_tables = $optimised_tables_from_cache;
			return;
		}

		// add empty array to prevent fatal error on access $this->optimised_plugins later
		$this->optimised_tables['populated'] = 'yes';
		$this->optimised_tables['results'] = [];
		
		// Fetch cached information from the pr24 database directory to enrich the table information
		$tables = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i", [
			$wpdb->base_prefix.'support_wp_info_tables'
		]));

		if(isset($tables) && is_array($tables) && count($tables) > 0)
		{
			foreach($tables as $table)
			{
				$this->optimised_tables['results'][$table->name] = [
					'name' => $table->name,
					'description' => $table->description,
					'source' => $table->source,
					'origin' => json_decode($table->origin),
					'threshold' => $table->threshold,
					'deprecated' => $table->deprecated
				];
			}
		}
		
		$supportWpHelper->wp_cache_set('support-wp-optimised-info-tables', $this->optimised_tables);
	}
	
	// Finished actions (complete, failed, canceled) and log entries older than ACTIONSCHEDULER_RETENTION_DAYS;
	// pending and running actions stay. Canceled actions that never ran count from their scheduled date.
	// The columns are GMT, so the cut-off is UTC_TIMESTAMP(), not the server's local NOW().
	private function actionscheduler_cleanup_tables($actions_table, $logs_table)
	{
		global $wpdb;

		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $actions_table)) !== $actions_table)
		{
			return;
		}

		$days = self::ACTIONSCHEDULER_RETENTION_DAYS;

		$wpdb->query($wpdb->prepare(
			"DELETE FROM %i WHERE `status` IN ('canceled', 'failed', 'complete')
				AND (`last_attempt_gmt` < UTC_TIMESTAMP() - INTERVAL %d DAY
					OR (`last_attempt_gmt` = '0000-00-00 00:00:00' AND `scheduled_date_gmt` < UTC_TIMESTAMP() - INTERVAL %d DAY))",
			[$actions_table, $days, $days]
		));

		if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $logs_table)) === $logs_table)
		{
			$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE `log_date_gmt` < UTC_TIMESTAMP() - INTERVAL %d DAY", [$logs_table, $days]));
		}
	}

	function support_wp_actionscheduler_cleanup()
	{
		global $wpdb;

		if(class_exists('ActionScheduler'))
		{
			$support_wp_cron_actionscheduler_cleanup = get_site_option('support_wp_cron_actionscheduler_cleanup');
			if(isset($support_wp_cron_actionscheduler_cleanup) && $support_wp_cron_actionscheduler_cleanup === 'yes')
			{
				$prefixes = [];
				if(is_multisite())
				{
					foreach(get_sites(['number' => 0, 'fields' => 'ids']) as $blog_id)
					{
						$prefixes[] = $wpdb->get_blog_prefix($blog_id);
					}
				}
				else
				{
					$prefixes[] = $wpdb->prefix;
				}

				foreach($prefixes as $prefix)
				{
					$this->actionscheduler_cleanup_tables($prefix.'actionscheduler_actions', $prefix.'actionscheduler_logs');
				}
			}
		}
	}
	
	// Daily cleanup of tables that grow without limit, only while the cleanup option is on: Divi A/B
	// testing stats and MailPoet task subscribers, both older than DATABASE_CLEANUP_DAYS. Deletes in
	// batches within a time budget, so a big table is never locked for long; the rest follows the next day.
	function support_wp_database_cleanup()
	{
		global $wpdb;

		if(get_site_option('support_wp_cron_database_cleanup') !== 'yes') { return; }

		$prefixes = [];
		if(is_multisite())
		{
			foreach(get_sites(['number' => 0, 'fields' => 'ids']) as $blog_id)
			{
				$prefixes[] = $wpdb->get_blog_prefix($blog_id);
			}
		}
		else
		{
			$prefixes[] = $wpdb->prefix;
		}

		// both plugins store local WordPress time
		$cutoff = gmdate('Y-m-d H:i:s', current_time('timestamp') - self::DATABASE_CLEANUP_DAYS * DAY_IN_SECONDS);
		$deadline = microtime(true) + 20;

		foreach($prefixes as $prefix)
		{
			// the table only exists where Divi ran A/B tests, so no theme check is needed
			$this->database_cleanup_divi($prefix.'et_divi_ab_testing_stats', $cutoff, $deadline);
			$this->database_cleanup_mailpoet($prefix.'mailpoet_scheduled_task_subscribers', $prefix.'mailpoet_scheduled_tasks', $cutoff, $deadline);
		}
	}

	private function cleanup_table_exists($table)
	{
		global $wpdb;

		return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
	}

	private function database_cleanup_divi($table, $cutoff, $deadline)
	{
		global $wpdb;

		if(!$this->cleanup_table_exists($table)) { return; }

		do
		{
			$deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE `record_date` < %s LIMIT %d", [$table, $cutoff, self::DATABASE_CLEANUP_BATCH]));
		}
		while($deleted === self::DATABASE_CLEANUP_BATCH && microtime(true) < $deadline);
	}

	// Removes the subscriber rows of completed tasks older than the cut-off and the rows whose task no
	// longer exists; the tasks themselves stay (MailPoet's statistics point to them)
	private function database_cleanup_mailpoet($subscribers_table, $tasks_table, $cutoff, $deadline)
	{
		global $wpdb;

		if(!$this->cleanup_table_exists($subscribers_table) || !$this->cleanup_table_exists($tasks_table)) { return; }

		$queries = [
			$wpdb->prepare("SELECT DISTINCT ts.task_id FROM %i ts INNER JOIN %i t ON t.id = ts.task_id
				WHERE t.status = 'completed' AND t.scheduled_at < %s LIMIT %d", [$subscribers_table, $tasks_table, $cutoff, self::DATABASE_CLEANUP_BATCH_TASKS]),
			$wpdb->prepare("SELECT DISTINCT ts.task_id FROM %i ts LEFT JOIN %i t ON t.id = ts.task_id
				WHERE t.id IS NULL LIMIT %d", [$subscribers_table, $tasks_table, self::DATABASE_CLEANUP_BATCH_TASKS]),
		];

		foreach($queries as $query)
		{
			while(microtime(true) < $deadline)
			{
				$task_ids = array_map('intval', (array) $wpdb->get_col($query));
				if(!$task_ids) { break; }

				foreach($task_ids as $task_id)
				{
					do
					{
						$deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE `task_id` = %d LIMIT %d", [$subscribers_table, $task_id, self::DATABASE_CLEANUP_BATCH]));
					}
					while($deleted === self::DATABASE_CLEANUP_BATCH && microtime(true) < $deadline);

					if(microtime(true) >= $deadline) { return; }
				}

				if(count($task_ids) < self::DATABASE_CLEANUP_BATCH_TASKS) { break; }
			}
		}
	}

	// Applied to action_scheduler_retention_period (seconds): the same 7 days as our daily cleanup,
	// only while the cleanup option is on
	public function support_wp_actionscheduler_retention_period($period)
	{
		return get_site_option('support_wp_cron_actionscheduler_cleanup') === 'yes' ? self::ACTIONSCHEDULER_RETENTION_DAYS * DAY_IN_SECONDS : $period;
	}

	// Applied to action_scheduler_queue_runner_batch_size; only overrides the Action
	// Scheduler default (25) when an admin explicitly set a value.
	public function support_wp_actionscheduler_batch_size($batch_size)
	{
		$value = get_site_option('support_wp_actionscheduler_batch_size');

		return (is_numeric($value) && (int) $value > 0) ? (int) $value : $batch_size;
	}

	// Applied to action_scheduler_queue_runner_concurrent_batches; only overrides the
	// Action Scheduler default (5) when an admin explicitly set a value.
	public function support_wp_actionscheduler_concurrent_batches($concurrent_batches)
	{
		$value = get_site_option('support_wp_actionscheduler_concurrent_batches');

		return (is_numeric($value) && (int) $value > 0) ? (int) $value : $concurrent_batches;
	}

	// Applied to action_scheduler_queue_runner_time_limit; only overrides the Action
	// Scheduler default (30 seconds) when an admin explicitly set a value. Note this
	// is still capped by PHP's max_execution_time.
	public function support_wp_actionscheduler_time_limit($time_limit)
	{
		$value = get_site_option('support_wp_actionscheduler_time_limit');

		return (is_numeric($value) && (int) $value > 0) ? (int) $value : $time_limit;
	}

	// Shared sanitize callback for the Action Scheduler queue runner tuning fields:
	// keeps a positive integer, blanks out anything else so the Action Scheduler
	// default applies again.
	public function sanitize_actionscheduler_tuning_value($value)
	{
		$value = trim((string) $value);

		return (ctype_digit($value) && intval($value) > 0) ? (string) intval($value) : '';
	}

	public function sanitize_revisions($value)
	{
		global $supportWpHelper;

		$value = trim($value);

		// If the value is a positive integer, set the WP_POST_REVISIONS constant and limit existing revisions accordingly.
		if(ctype_digit($value) && intval($value) > 0)
		{
			$int = intval($value);

			if($supportWpHelper->put_into_wp_config('WP_POST_REVISIONS', $int) !== 'success')
			{
				$supportWpHelper->stash_notice($supportWpHelper->wp_config_error_notice(), 'database_cleanup');
			}
			$this->support_wp_limit_revisions_now($int);

			// Set flag so that a redirect occurs after all settings have been completed (constants are only reloaded in the new request).
			update_option('support_wp_redirect_after_save', 1);

			return $int;
		}

		if($supportWpHelper->remove_from_wp_config('WP_POST_REVISIONS') === 'error')
		{
			$supportWpHelper->stash_notice($supportWpHelper->wp_config_error_notice(), 'database_cleanup');
		}

		// Set flag so that a redirect occurs after all settings have been completed (constants are only reloaded in the new request).
		update_option('support_wp_redirect_after_save', 1);

		return '';
	}

	// Deletes the revisions beyond $limit per post, oldest first, within a time budget of 20 seconds;
	// when that is used up, a single cron event continues with the rest (support_wp_limit_revisions)
	function support_wp_limit_revisions_now($limit)
	{
		global $wpdb;

		$limit = intval($limit);
		if($limit < 1) { return; }

		$deadline = microtime(true) + 20;
		$done = true;

		$parents = $wpdb->get_col($wpdb->prepare("
			SELECT post_parent
			FROM $wpdb->posts
			WHERE post_type = 'revision'
			GROUP BY post_parent
			HAVING COUNT(*) > %d
		", $limit));

		foreach((array) $parents as $parent_id)
		{
			$revision_ids = $wpdb->get_col($wpdb->prepare("
				SELECT ID
				FROM $wpdb->posts
				WHERE post_type = 'revision'
				AND post_parent = %d
				ORDER BY post_date DESC, ID DESC
				LIMIT 18446744073709551615 OFFSET %d
			", $parent_id, $limit));

			foreach($revision_ids as $rid)
			{
				if(microtime(true) >= $deadline) { $done = false; break 2; }
				wp_delete_post_revision($rid);
			}
		}

		delete_transient('support_wp_revision_stats');

		if(!$done && !wp_next_scheduled('support_wp_limit_revisions', [$limit]))
		{
			wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'support_wp_limit_revisions', [$limit]);
		}
	}

	function support_wp_get_table_indexes($table_name)
	{
		global $wpdb;

		$result = [];
		$indexes = $wpdb->get_results("SHOW INDEX FROM {$table_name}");
		if($indexes && is_array($indexes) && count($indexes) > 0)
		{
			foreach($indexes as $ix)
			{
				$key = $ix->Key_name;
				if(!isset($result[$key]))
				{
					$result[$key] = [
						'non_unique' => (int) $ix->Non_unique,
						'columns' => [],
					];
				}
				$result[$key]['columns'][ (int) $ix->Seq_in_index ] = [
					'column' => $ix->Column_name,
					'sub' => isset($ix->Sub_part) ? (int) $ix->Sub_part : null,
				];
			}

			foreach($result as $k => $def)
			{
				ksort($result[ $k ]['columns'], SORT_NUMERIC);
				$cols = [];
				foreach($result[ $k ]['columns'] as $part)
				{
					$cols[] = $part['column'].($part['sub'] ? "({$part['sub']})" : '');
				}
				$result[$k]['columns'] = $cols;
			}
		}
		return $result;
	}

	function support_wp_core_index_blueprints()
	{
		$blueprints = [
			'commentmeta' => [
				'PRIMARY' => ['meta_id'],
				'comment_id' => ['comment_id'],
				'meta_key' => ['meta_key(191)'],
			],
			'comments' => [
				'PRIMARY' => ['comment_ID'],
				'comment_post_ID' => ['comment_post_ID'],
				'comment_approved_date_gmt' => ['comment_approved','comment_date_gmt'],
				'comment_date_gmt' => ['comment_date_gmt'],
				'comment_parent' => ['comment_parent'],
				'comment_author_email' => ['comment_author_email(10)'],
			],
			'links' => [
				'PRIMARY' => ['link_id'],
				'link_visible' => ['link_visible'],
			],
			'options' => [
				'PRIMARY' => ['option_id'],
				'option_name' => ['option_name','UNIQUE'],
				'autoload' => ['autoload'],
			],
			'postmeta' => [
				'PRIMARY'=> ['meta_id'],
				'post_id'=> ['post_id'],
				'meta_key'=> ['meta_key(191)'],
			],
			'posts' => [
				'PRIMARY'=> ['ID'],
				'post_name'=> ['post_name(191)'],
				'type_status_date'=> ['post_type','post_status','post_date','ID'],
				'post_parent'=> ['post_parent'],
				'post_author'=> ['post_author'],
			],
			'terms' => [
				'PRIMARY'=> ['term_id'],
				'slug'=> ['slug(191)'],
				'name'=> ['name(191)'],
			],
			'termmeta' => [
				'PRIMARY' => ['meta_id'],
				'term_id' => ['term_id'],
				'meta_key' => ['meta_key(191)'],
			],
			'term_relationships' => [
				'PRIMARY'=> ['object_id','term_taxonomy_id'],
				'term_taxonomy_id' => ['term_taxonomy_id'],
			],
			'term_taxonomy' => [
				'PRIMARY' => ['term_taxonomy_id'],
				'term_id_taxonomy' => ['term_id','taxonomy','UNIQUE'],
				'taxonomy' => ['taxonomy'],
			],
			'usermeta' => [
				'PRIMARY'=> ['umeta_id'],
				'user_id'=> ['user_id'],
				'meta_key'=> ['meta_key(191)'],
			],
			'users' => [
				'PRIMARY' => ['ID'],
				'user_login_key' => ['user_login'],
				'user_nicename' => ['user_nicename'],
			],
		];

		return $blueprints;
	}

	function support_wp_woocommerce_classic_index_blueprints()
	{
		$blueprints = [];

		return $blueprints;
	}

	function support_wp_woocommerce_hpos_index_blueprints()
	{
		$blueprints = [
			'wc_orders' => [
				'PRIMARY' => ['id'],
				'status' => ['status'],
				'billing_email' => ['billing_email'],
				'customer_id_billing_email' => ['customer_id', 'billing_email'],
				'date_created' => ['date_created_gmt'],
				'date_updated' => ['date_updated_gmt'],
				'parent_order_id' => ['parent_order_id'],
				'type_status_date' => ['type', 'status', 'date_created_gmt'],
			],
			'wc_order_addresses' => [
				'PRIMARY' => ['id'],
				'order_id' => ['order_id'],
				'address_type_order_id' => ['address_type', 'order_id'],
				'email' => ['email'],
				'phone' => ['phone'],
			],
			'wc_order_operational_data' => [
				'PRIMARY' => ['id'],
				'order_id' => ['order_id'],
				'order_key' => ['order_key'],
			],
			'wc_orders_meta' => [
				'PRIMARY' => ['id'],
				'meta_key_value' => ['meta_key', 'meta_value'],
				'order_id_meta_key_meta_value' => ['order_id', 'meta_key', 'meta_value'],
			],
		];

		return $blueprints;
	}

	function support_wp_wpml_index_blueprints()
	{
		$blueprints = [
			'wp_icl_strings' => [
				'PRIMARY' => ['id'],
				'language' => ['language'],
				'context' => ['context'],
				'gettext_context' => ['gettext_context'],
				'name' => ['name'],
				'value' => ['value(50)'],
			],
			'wp_icl_string_translations' => [
				'PRIMARY' => ['id'],
				'string_id' => ['string_id'],
				'language' => ['language'],
				'translator_id' => ['translator_id'],
				'status' => ['status'],
			],
			'wp_icl_string_packages' => [
				'PRIMARY' => ['ID'],
				'kind' => ['kind'],
				'name' => ['name'],
			],
			'wp_icl_string_status' => [
				'PRIMARY' => ['id'],
				'string_id' => ['string_id'],
				'status' => ['status'],
			],
			'wp_icl_core_status' => [
				'PRIMARY' => ['id'],
				'module' => ['module'],
			],
			'wp_icl_translation_batches' => [
				'PRIMARY' => ['id'],
				'status' => ['status'],
			],
			'wp_icl_translate' => [
				'PRIMARY' => ['id'],
				'job_id' => ['job_id'],
				'field_type' => ['field_type'],
				'field_hash' => ['field_hash'],
				'md5' => ['md5'],
			],
			'wp_icl_translate_job' => [
				'PRIMARY' => ['job_id'],
				'translator_id' => ['translator_id'],
				'status' => ['status'],
			],
			'wp_icl_translations' => [
				'PRIMARY' => ['translation_id'],
				'element_id' => ['element_id'],
				'trid' => ['trid'],
				'language_code' => ['language_code'],
				'source_language_code' => ['source_language_code'],
				'element_type' => ['element_type'],
				'element_type_element_id' => ['element_type', 'element_id'],
			],
			'wp_icl_translation_status' => [
				'PRIMARY' => ['rid'],
				'translation_id' => ['translation_id'],
				'needs_update' => ['needs_update'],
				'status' => ['status'],
			],
		];

		return $blueprints;
	}

	function support_wp_compare_indexes($actual, $expected)
	{
		$missing = [];

		foreach($expected as $key_name => $columns)
		{
			// Extract UNIQUE from expectation list
			$unique_required = false;
			$expected_cols = [];
			foreach($columns as $col)
			{
				if(strtoupper($col) === 'UNIQUE')
				{
					$unique_required = true;
				}
				else
				{
					$col = preg_replace('/\(\d+\)$/', '', $col);
					$expected_cols[] = $col;
				}
			}

			// If index is missing → missing.
			if(!isset($actual[$key_name]))
			{
				$missing[$key_name] = $columns;
				continue;
			}

			// Normalize actual columns as well (remove length specifiers)
			$actual_cols = array_map(function($c) {
				return preg_replace('/\(\d+\)$/', '', $c);
			}, $actual[$key_name]['columns']);

			// Compare column list
			if(implode('|', $actual_cols) !== implode('|', $expected_cols))
			{
				$missing[$key_name] = $columns;
				continue;
			}

			// Check UNIQUE
			if($unique_required && (int)$actual[$key_name]['non_unique'] !== 0)
			{
				$missing[$key_name] = $columns;
				continue;
			}
		}

		return $missing;
	}

	function support_wp_activate()
	{
		global $wpdb;
		
		require_once rtrim(ABSPATH, '/').'/wp-admin/includes/upgrade.php';
		
		$table_name_info_tables = $wpdb->base_prefix.'support_wp_info_tables';
		$charset_collate_info_tables = $wpdb->get_charset_collate();

		$sql_info_tables = "CREATE TABLE `$table_name_info_tables` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`name` varchar(256) NOT NULL,
			`description` text NOT NULL,
			`source` varchar(256) NOT NULL,
			`origin` text NOT NULL,
			`threshold` bigint(20) NOT NULL,
			`deprecated` varchar(12) NOT NULL,
			PRIMARY KEY (`id`)
		) $charset_collate_info_tables;";
		
		dbDelta($sql_info_tables);

		if(!wp_next_scheduled('support_wp_download_tables_information_from_cdn'))
		{
			wp_schedule_event(time(), 'daily', 'support_wp_download_tables_information_from_cdn');
		}
		
		if(!wp_next_scheduled('support_wp_actionscheduler_cleanup'))
		{
			wp_schedule_event(time(), 'daily', 'support_wp_actionscheduler_cleanup');
		}

		if(!wp_next_scheduled('support_wp_database_cleanup'))
		{
			wp_schedule_event(time(), 'daily', 'support_wp_database_cleanup');
		}
	}
	
	function support_wp_deactivate()
	{
		wp_clear_scheduled_hook('support_wp_download_tables_information_from_cdn');
		wp_clear_scheduled_hook('support_wp_actionscheduler_cleanup');
		wp_clear_scheduled_hook('support_wp_database_cleanup');
		wp_unschedule_hook('support_wp_limit_revisions');
	}
	
	function support_wp_uninstall()
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare("DROP TABLE IF EXISTS %i", [
			$wpdb->base_prefix.'support_wp_info_tables'
		]));
		
		wp_clear_scheduled_hook('support_wp_download_tables_information_from_cdn');
		wp_clear_scheduled_hook('support_wp_actionscheduler_cleanup');
		wp_clear_scheduled_hook('support_wp_database_cleanup');
		wp_unschedule_hook('support_wp_limit_revisions');
	}
}