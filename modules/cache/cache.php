<?php

if(!defined('ABSPATH')) { exit; }

require_once __DIR__.'/cache-config.php';

class SUPPORT_WP_CACHE
{
	public function __construct()
	{
		// add tabs (the set "Cache", see default_tab_groups())
		$prefix = is_multisite() ? 'support_wp_multisite' : 'support_wp';
		add_filter($prefix.'_tabs', [$this, 'support_wp_tabs'], is_multisite() ? 5 : 10);
		foreach(['cache', 'cache_php', 'cache_object', 'cache_http'] as $tab)
		{
			add_action($prefix.'_settings_tab_'.$tab, [$this, 'support_wp_settings_tab_'.$tab], 1);
		}

		// cache actions run as ajax modals (single + multisite)
		add_action('wp_ajax_support_wp_cache_flush_object_cache', [$this, 'wp_ajax_support_wp_cache_flush_object_cache']);
		add_action('wp_ajax_support_wp_cache_opcache_reset', [$this, 'wp_ajax_support_wp_cache_opcache_reset']);
		add_action('wp_ajax_support_wp_cache_object_cache', [$this, 'wp_ajax_support_wp_cache_object_cache']);
	}

	// the tabs of the set "Cache", the check first
	private static function cache_tabs()
	{
		return [
			'cache' => esc_html__('Check', 'support-wp'),
			'cache_php' => esc_html__('PHP', 'support-wp'),
			'cache_object' => esc_html__('Object cache', 'support-wp'),
			'cache_http' => esc_html__('Page cache', 'support-wp'),
		];
	}

	function support_wp_tabs($tabs)
	{
		return array_merge($tabs, self::cache_tabs());
	}

	function support_wp_settings_tab_cache_php()
	{
		$this->render_sections(esc_html__('PHP cache', 'support-wp'), ['php']);
	}

	function support_wp_settings_tab_cache_object()
	{
		$this->render_sections(esc_html__('Object cache', 'support-wp'), ['wp', 'shared']);
	}

	function support_wp_settings_tab_cache_http()
	{
		$this->render_sections(esc_html__('Page cache', 'support-wp'), ['http', 'plugin']);
	}

	/** Tab a modal returns to: the cache tab it was opened from, otherwise $default */
	private static function return_tab_key($default)
	{
		$tab = isset($_REQUEST['return_tab']) ? sanitize_key(wp_unslash($_REQUEST['return_tab'])) : '';

		return isset(self::cache_tabs()[$tab]) ? $tab : $default;
	}

	private static function return_tab($default)
	{
		return '#support-wp-tab-'.self::return_tab_key($default);
	}

	/**
	 * Check: looks at OPcache, object cache and page cache right away and says what to do.
	 */
	function support_wp_settings_tab_cache()
	{
		global $supportWpHelper;

		$findings = self::check();
		// dashicon and text like the status column of the other tables
		$labels = [
			'good' => ['yes-alt', esc_html__('OK', 'support-wp')],
			'warning' => ['warning', esc_html__('Recommendation', 'support-wp')],
			'problem' => ['dismiss', esc_html__('Problem', 'support-wp')],
			'info' => ['info-outline', esc_html__('Info', 'support-wp')],
		];

		echo '<div class="support-wp-settings">';
			echo '<h2>'.esc_html__('Cache check', 'support-wp').'</h2>';

			echo '<table class="widefat striped rounded">';
				echo '<thead>';
					echo '<tr>';
						echo '<th style="width:160px"><strong>'.esc_html__('Cache', 'support-wp').'</strong></th>';
						echo '<th style="width:130px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Finding', 'support-wp').'</strong></th>';
						echo '<th><strong>'.esc_html__('Measure', 'support-wp').'</strong></th>';
					echo '</tr>';
				echo '</thead>';
				echo '<tbody>';
					foreach($findings as $finding)
					{
						list($icon, $label) = $labels[$finding['status']];
						echo '<tr>';
							echo '<td>'.esc_html($finding['cache']).'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.esc_attr($icon).'"></span> '.esc_html($label).'</td>';
							echo '<td>'.esc_html($finding['finding']).'</td>';
							echo '<td>';
								echo esc_html($finding['measure']);
								if(!empty($finding['button']))
								{
									list($button_label, $action) = $finding['button'];
									echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin" style="margin-top:8px;">';
										$supportWpHelper->modal_trigger_button($button_label, $action, $action, 'button button-secondary', ['return_tab' => 'cache']);
									echo '</div>';
								}
							echo '</td>';
						echo '</tr>';
					}
				echo '</tbody>';
			echo '</table>';
		echo '</div>';
	}

	/** @return array[] ['cache', 'status' (good, warning, problem, info), 'finding', 'measure', optional 'button' => [label, ajax action]] */
	public static function check()
	{
		global $wp_object_cache;

		if(!function_exists('get_dropins') || !function_exists('is_plugin_active'))
		{
			require_once ABSPATH.'wp-admin/includes/plugin.php';
		}

		$findings = [];
		$nothing = __('Nothing to do.', 'support-wp');

		// OPcache
		$opcache = function_exists('opcache_get_configuration') ? @opcache_get_configuration() : false;
		$opcache_status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
		if(!is_array($opcache) || empty($opcache['directives']['opcache.enable']))
		{
			$findings[] = [
				'cache' => 'OPcache',
				'status' => 'problem',
				'finding' => __('OPcache is off: PHP compiles every script again on every request.', 'support-wp'),
				'measure' => __('Ask the host to enable OPcache (opcache.enable=1). It is the most important cache for PHP.', 'support-wp'),
			];
		}
		else if(is_array($opcache_status))
		{
			$memory = $opcache_status['memory_usage'] ?? [];
			$total = (float) (($memory['used_memory'] ?? 0) + ($memory['free_memory'] ?? 0) + ($memory['wasted_memory'] ?? 0));
			$used = $total > 0 ? (($memory['used_memory'] ?? 0) + ($memory['wasted_memory'] ?? 0)) * 100 / $total : 0;
			$hits = (float) ($opcache_status['opcache_statistics']['hits'] ?? 0);
			$misses = (float) ($opcache_status['opcache_statistics']['misses'] ?? 0);
			$hit_rate = ($hits + $misses) > 0 ? $hits * 100 / ($hits + $misses) : 100;
			/* translators: 1: memory used in percent, 2: hit rate in percent */
			$state = sprintf(__('%1$s%% of the memory used, %2$s%% hit rate.', 'support-wp'), number_format_i18n($used, 0), number_format_i18n($hit_rate, 1));

			$full = !empty($opcache_status['cache_full']) || $used > 90;
			$findings[] = [
				'cache' => 'OPcache',
				'status' => $full ? 'warning' : 'good',
				'finding' => ($full ? __('OPcache is (almost) full, new scripts are no longer cached.', 'support-wp') : __('OPcache works.', 'support-wp')).' '.$state,
				'measure' => $full ? __('Ask the host to raise opcache.memory_consumption (e.g. to 256 MB) and opcache.max_accelerated_files.', 'support-wp') : $nothing,
			];
		}

		// object cache
		$object = __('Object cache', 'support-wp');
		$state = SUPPORT_WP_OBJECT_CACHE_MANAGER::file_state();
		$dropins = get_dropins();
		if($state === 'ours')
		{
			$config = (array) SUPPORT_WP_OBJECT_CACHE_MANAGER::current_config();
			$runtime = in_array($config['backend'] ?? '', ['redis', 'memcached'], true) ? SUPPORT_WP_CACHE_CONFIG::runtime($config['backend']) : null;
			$server = $runtime ? SUPPORT_WP_CACHE_CONFIG::describe($runtime) : ($config['backend'] ?? '').' '.($config['host'] ?? '').':'.($config['port'] ?? '');
			$info = SUPPORT_WP_OBJECT_CACHE_MANAGER::is_running() ? $wp_object_cache->info() : null;
			$off = [__('Settings', 'support-wp'), 'support_wp_cache_object_cache'];

			if($info && $info['connected'])
			{
				$total = $info['hits'] + $info['misses'];
				$findings[] = [
					'cache' => $object,
					'status' => 'good',
					/* translators: 1: backend and server, 2: hit rate of this page in percent */
					'finding' => sprintf(__('Support WP Object Cache is active (%1$s, encrypted), hit rate of this page %2$s%%.', 'support-wp'), $server, number_format_i18n($total > 0 ? $info['hits'] * 100 / $total : 0, 0)),
					'measure' => __('Nothing to do. If the website got slower since switching on, switch it off again.', 'support-wp'),
					'button' => $off,
				];
			}
			else
			{
				$findings[] = [
					'cache' => $object,
					'status' => 'problem',
					/* translators: %s: backend and server */
					'finding' => $info ? sprintf(__('Support WP Object Cache is switched on, but %s is not reachable.', 'support-wp'), $server) : __('Support WP Object Cache is switched on, but the drop-in is not loaded (missing PHP extension, OpenSSL or AUTH_KEY, or SUPPORT_WP_CACHE_DISABLED is set).', 'support-wp'),
					'measure' => __('The website runs without persistent cache. Check the cache server with the host or switch the object cache off.', 'support-wp'),
					'button' => $off,
				];
			}
		}
		else if(self::has_persistent_object_cache())
		{
			$findings[] = [
				'cache' => $object,
				'status' => 'good',
				/* translators: %s: name of the drop-in */
				'finding' => sprintf(__('A persistent object cache is active (%s).', 'support-wp'), $dropins['object-cache.php']['Name'] ?? 'object-cache.php'),
				'measure' => $nothing,
				'button' => [__('Settings', 'support-wp'), 'support_wp_cache_object_cache'],
			];
		}
		else if($state === 'foreign')
		{
			$findings[] = [
				'cache' => $object,
				'status' => 'warning',
				'finding' => __('wp-content/object-cache.php exists, but no persistent object cache is active (its plugin is probably deactivated or its server is missing).', 'support-wp'),
				'measure' => __('Activate the plugin it belongs to, or delete the file and use the Support WP Object Cache.', 'support-wp'),
				'button' => [__('Settings', 'support-wp'), 'support_wp_cache_object_cache'],
			];
		}
		else
		{
			$results = SUPPORT_WP_OBJECT_CACHE_MANAGER::detect();
			$best = SUPPORT_WP_OBJECT_CACHE_MANAGER::best($results);

			if($best === null)
			{
				$configured = SUPPORT_WP_CACHE_CONFIG::configured('redis') ?? SUPPORT_WP_CACHE_CONFIG::configured('memcached');
				$findings[] = [
					'cache' => $object,
					'status' => 'info',
					'finding' => $configured
						/* translators: 1: server, 2: error message */
						? sprintf(__('No persistent object cache. The connection saved in wp-config.php (%1$s) does not work: %2$s.', 'support-wp'), SUPPORT_WP_CACHE_CONFIG::describe($configured), $results[$configured['backend']]['error'] ?? '')
						: __('No persistent object cache, and no Redis or Memcached server answers on this server (localhost).', 'support-wp'),
					'measure' => __('If the host provides Redis or Memcached on another server or with a password (e.g. FlyWP), set up the connection. Otherwise ask the host for it. Without it WordPress loads options, users and posts from the database on every request.', 'support-wp'),
					'button' => [__('Settings', 'support-wp'), 'support_wp_cache_object_cache'],
				];
			}
			else
			{
				$latency = $results[$best]['latency'];
				$slow = SUPPORT_WP_OBJECT_CACHE_MANAGER::latency_warning($latency);
				$findings[] = [
					'cache' => $object,
					'status' => $slow ? 'info' : 'warning',
					/* translators: 1: Redis or Memcached, 2: host:port, 3: latency in ms */
					'finding' => sprintf(__('No persistent object cache. %1$s works on %2$s and answers in %3$s ms per read.', 'support-wp'), $best === 'redis' ? 'Redis' : 'Memcached', $results[$best]['host'].':'.$results[$best]['port'], number_format_i18n($latency, 2)),
					'measure' => $slow
						? __('The server answers slowly, the object cache may not help. Switch it on only together with a measurement of the page load time before and after.', 'support-wp')
						: __('Switch on the Support WP Object Cache: fewer database queries on every request. Measure the page load time before and after.', 'support-wp'),
					'button' => [__('Settings', 'support-wp'), 'support_wp_cache_object_cache'],
				];
			}
		}

		// page cache
		$page = __('Page cache', 'support-wp');
		$edge = self::detect_edge_cache();
		$page_cache = array_keys(array_filter($edge['results']));
		$page_dropin = $dropins['advanced-cache.php']['Name'] ?? '';
		$wp_cache = defined('WP_CACHE') && WP_CACHE;
		if($page_dropin !== '' && $wp_cache)
		{
			$page_cache[] = $page_dropin;
		}

		if($page_dropin !== '' && !$wp_cache)
		{
			$findings[] = [
				'cache' => $page,
				'status' => 'warning',
				/* translators: %s: name of the drop-in */
				'finding' => sprintf(__('The page cache drop-in (%s) is installed, but WP_CACHE is off, so it is not used.', 'support-wp'), $page_dropin),
				'measure' => __('Set WP_CACHE to true in wp-config.php, or let the caching plugin set it again (save its settings).', 'support-wp'),
			];
		}
		else if(count($page_cache) > 0)
		{
			$findings[] = [
				'cache' => $page,
				'status' => 'good',
				/* translators: %s: list of page caches */
				'finding' => sprintf(__('Pages are cached: %s.', 'support-wp'), implode(', ', array_unique($page_cache))),
				'measure' => $nothing,
			];
		}
		else
		{
			$findings[] = [
				'cache' => $page,
				'status' => $edge['ok'] ? 'warning' : 'info',
				'finding' => $edge['ok'] ? __('No page cache was found: every page is built by PHP for every visitor.', 'support-wp') : __('No page cache plugin was found, and the check for a server or CDN cache failed (loopback request).', 'support-wp'),
				'measure' => __('Set up a page cache: the cache of the host (server cache), Cloudflare or a caching plugin.', 'support-wp'),
			];
		}

		// several caching plugins
		$active_plugins = array_keys(array_filter(self::get_active_caching_plugins()));
		if(count($active_plugins) > 1)
		{
			$findings[] = [
				'cache' => __('Caching plugins', 'support-wp'),
				'status' => 'warning',
				/* translators: %s: list of plugin names */
				'finding' => sprintf(__('Several caching plugins are active: %s.', 'support-wp'), implode(', ', $active_plugins)),
				'measure' => __('Keep one plugin per job (page cache, object cache, optimization): two page caches or two object caches get in each other\'s way.', 'support-wp'),
			];
		}

		return $findings;
	}

	/** The overview sections of one cache tab: php, shared, wp, http, plugin */
	private function render_sections($title, array $sections)
	{
		global $wp_object_cache, $supportWpHelper;

		if(!function_exists('get_dropins') || !function_exists('is_plugin_active'))
		{
			require_once ABSPATH.'wp-admin/includes/plugin.php';
		}

		$apcu_enabled = (extension_loaded('apcu') && apcu_enabled()) ? true : false;
		$memcached_enabled = (class_exists('Memcached')) ? true : false;
		$opcache_enabled = (function_exists('opcache_get_configuration') && opcache_get_configuration()['directives']['opcache.enable']) ? true : false;
		$opcache_file_only = (function_exists('opcache_get_configuration') && opcache_get_configuration()['directives']['opcache.file_cache_only']) ? true : false;
		$opcache_validate_timestamps = (function_exists('opcache_get_configuration') && opcache_get_configuration()['directives']['opcache.validate_timestamps']) ? true : false;
		$redis_enabled = (class_exists('redis')) ? true : false;

		$dropins = get_dropins();
		$object_cache_dropin = isset($dropins['object-cache.php']) ? $dropins['object-cache.php'] : null;
		$page_cache_dropin = isset($dropins['advanced-cache.php']) ? $dropins['advanced-cache.php'] : null;
		$wp_cache_constant_enabled = (defined('WP_CACHE') && WP_CACHE) ? true : false;
		$persistent_object_cache = self::has_persistent_object_cache();

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html($title).'</h2>';

			if(in_array('php', $sections, true))
			{
			// ------------------------------------------------------------
			// PHP-Level Cache (PHP process: OPcache, APCu)
			// ------------------------------------------------------------
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('PHP-Level Cache', 'support-wp').'</h3>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('OPcache', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($opcache_enabled ? 'yes-alt' : 'marker').'"></span> '.($opcache_enabled ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('OPcache is a PHP opcode caching system that stores precompiled machine-readable versions of PHP scripts in memory to increase execution speed.', 'support-wp').'</td>';
						echo '</tr>';
						if($opcache_enabled)
						{
							echo '<tr>';
								echo '<td>'.esc_html__('OPcache (opcache.enable_cli)', 'support-wp').'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(self::opcache_enable_cli_active() ? 'yes-alt' : 'marker').'"></span> '.(self::opcache_enable_cli_active() ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
								echo '<td>'.esc_html__('Enables OPcache for PHP-CLI processes (e.g. WP-CLI, cron). This has no effect on regular web requests and is usually unnecessary.', 'support-wp').'</td>';
							echo '</tr>';
							echo '<tr>';
								echo '<td>'.esc_html__('OPcache (opcache.validate_timestamps)', 'support-wp').'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($opcache_validate_timestamps ? 'yes-alt' : 'marker').'"></span> '.($opcache_validate_timestamps ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
								echo '<td>'.esc_html__('When disabled, PHP never checks whether a script file changed on disk and keeps serving the cached version until OPcache is reset — deployed code changes will not show up on their own. When enabled, PHP re-checks file timestamps at the configured interval.', 'support-wp').'</td>';
							echo '</tr>';
							if($opcache_file_only)
							{
								echo '<tr>';
									echo '<td>'.esc_html__('OPcache (file_cache_only)', 'support-wp').'</td>';
									echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($opcache_file_only ? 'yes-alt' : 'marker').'"></span> '.($opcache_file_only ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
									echo '<td>'.esc_html__('The setting "file_cache_only" instructs OPcache to use only the file cache instead of the shared memory cache. The file cache stores the precompiled scripts on the hard drive instead of keeping them in memory.', 'support-wp').'</td>';
								echo '</tr>';
							}
							else
							{
								if(function_exists('opcache_get_status'))
								{
									$opcache_conf = opcache_get_configuration();
									$opcache_status = opcache_get_status();

									echo '<tr>';
										echo '<td>'.esc_html__('OPcache (cache_full)', 'support-wp').'</td>';
										echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(!empty($opcache_status['cache_full']) ? 'yes-alt' : 'marker').'"></span> '.(!empty($opcache_status['cache_full']) ? esc_html__('Full', 'support-wp') : esc_html__('Not full', 'support-wp')).'</td>';
										echo '<td>'.esc_html__('When the cache is full, PHP stops caching new scripts and falls back to recompiling them on every request, which can significantly hurt performance. Consider raising opcache.memory_consumption.', 'support-wp').'</td>';
									echo '</tr>';
									echo '<tr>';
										echo '<td>'.esc_html__('OPcache (restart_pending)', 'support-wp').'</td>';
										echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.(!empty($opcache_status['restart_pending']) ? 'yes-alt' : 'marker').'"></span> '.(!empty($opcache_status['restart_pending']) ? esc_html__('Pending', 'support-wp') : esc_html__('Not pending', 'support-wp')).'</td>';
										echo '<td>'.esc_html__('A cache restart has been scheduled (e.g. because the cache filled up) and will happen on the next request that is allowed to trigger it.', 'support-wp').'</td>';
									echo '</tr>';

									$opcache_total = $opcache_status['opcache_statistics']['hits'] + $opcache_status['opcache_statistics']['misses'];

									if((is_numeric($opcache_total) && $opcache_total > 0))
									{
										$opcache_percent_usage = ($opcache_status['memory_usage']['used_memory'] * 100) / $opcache_conf['directives']['opcache.memory_consumption'];
										$opcache_hits_percent = ($opcache_status['opcache_statistics']['hits'] * 100) / $opcache_total;
										$opcache_misses_percent = ($opcache_status['opcache_statistics']['misses'] * 100) / $opcache_total;

										echo '<tr>';
											echo '<td>'.esc_html__('OPcache (Memory)', 'support-wp').'</td>';
											echo '<td>'.esc_html($supportWpHelper->bsize($opcache_conf['directives']['opcache.memory_consumption']).' '.sprintf('(%.1f%%)', $opcache_percent_usage)).'</td>';
											echo '<td></td>';
										echo '</tr>';
										echo '<tr>';
											echo '<td>'.esc_html__('OPcache (Hits)', 'support-wp').'</td>';
											echo '<td>'.esc_html(number_format_i18n($opcache_status['opcache_statistics']['hits']).' '.sprintf('(%.1f%%)', $opcache_hits_percent)).'</td>';
											echo '<td></td>';
										echo '</tr>';
										echo '<tr>';
											echo '<td>'.esc_html__('OPcache (Misses)', 'support-wp').'</td>';
											echo '<td>'.esc_html(number_format_i18n($opcache_status['opcache_statistics']['misses']).' '.sprintf('(%.1f%%)', $opcache_misses_percent)).'</td>';
											echo '<td></td>';
										echo '</tr>';
									}
								}
							}
						}
					echo '</tbody>';
				echo '</table>';

				if($opcache_enabled && function_exists('opcache_reset'))
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label">'.esc_html__('OPcache', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
								$supportWpHelper->modal_trigger_button(esc_html__('Reset OPcache', 'support-wp'), 'support_wp_cache_opcache_reset', 'support_wp_cache_opcache_reset', 'button button-secondary');
							echo '</div>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Discards every precompiled script currently cached in memory. PHP recompiles scripts as they are requested again. This only affects OPcache, not the object cache.', 'support-wp').'</span></div>';
					echo '</div>';
				}

				echo '<br>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('APCu', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($apcu_enabled ? 'yes-alt' : 'marker').'"></span> '.($apcu_enabled ? esc_html__('Available', 'support-wp') : esc_html__('Not available', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('The APCu object cache enables the caching of PHP variables and temporarily stores data in RAM.', 'support-wp').'</td>';
						echo '</tr>';
						if($apcu_enabled)
						{
							$apcu_conf = apcu_cache_info(true);
							$apcu_memory = apcu_sma_info();
							$apcu_total = $apcu_conf['num_hits'] + $apcu_conf['num_misses'];
							$apcu_memory_size = $apcu_memory['num_seg'] * $apcu_memory['seg_size'];

							if((is_numeric($apcu_memory_size) && $apcu_memory_size > 0) && (is_numeric($apcu_total) && $apcu_total > 0))
							{
								$apcu_percent_usage = ($apcu_conf['mem_size'] * 100) / $apcu_memory_size;
								$apcu_hits_percent = ($apcu_conf['num_hits'] * 100) / $apcu_total;
								$apcu_misses_percent = ($apcu_conf['num_misses'] * 100) / $apcu_total;

								echo '<tr>';
									echo '<td>'.esc_html__('APCu (Memory)', 'support-wp').'</td>';
									echo '<td>'.esc_html($supportWpHelper->bsize($apcu_memory_size).' '.sprintf('(%.1f%%)', $apcu_percent_usage)).'</td>';
									echo '<td></td>';
								echo '</tr>';
								echo '<tr>';
									echo '<td>'.esc_html__('APCu (Hits)', 'support-wp').'</td>';
									echo '<td>'.esc_html(number_format_i18n($apcu_conf['num_hits']).' '.sprintf('(%.1f%%)', $apcu_hits_percent)).'</td>';
									echo '<td></td>';
								echo '</tr>';
								echo '<tr>';
									echo '<td>'.esc_html__('APCu (Misses)', 'support-wp').'</td>';
									echo '<td>'.esc_html(number_format_i18n($apcu_conf['num_misses']).' '.sprintf('(%.1f%%)', $apcu_misses_percent)).'</td>';
									echo '<td></td>';
								echo '</tr>';
							}
						}
					echo '</tbody>';
				echo '</table>';
			echo '</div>';
			}

			if(in_array('wp', $sections, true))
			{
			// ------------------------------------------------------------
			// WordPress-Level Cache (drop-ins, persistence, active backend stats)
			// ------------------------------------------------------------
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('WordPress-Level Cache', 'support-wp').'</h3>';

				// own drop-in: its state is the first row of the table, the switch follows the table
				$own_state = SUPPORT_WP_OBJECT_CACHE_MANAGER::file_state();
				$own_config = (array) SUPPORT_WP_OBJECT_CACHE_MANAGER::current_config();
				$own_info = ($own_state === 'ours' && SUPPORT_WP_OBJECT_CACHE_MANAGER::is_running()) ? $wp_object_cache->info() : null;
				if($own_state !== 'ours')
				{
					$own_status = ['marker', __('Not active', 'support-wp'), $own_state === 'foreign' ? __('Another object cache drop-in is installed. Remove it first to use the Support WP Object Cache.', 'support-wp') : ''];
				}
				else if($own_info && $own_info['connected'])
				{
					/* translators: 1: backend (redis/memcached), 2: host:port */
					$own_status = ['yes-alt', __('Active', 'support-wp'), sprintf(__('%1$s on %2$s, values encrypted.', 'support-wp'), $own_config['backend'] ?? '', ($own_config['host'] ?? '').':'.($own_config['port'] ?? ''))];
				}
				else if($own_info)
				{
					$own_status = ['warning', __('Not reachable', 'support-wp'), __('Switched on, but the cache server is currently not reachable. WordPress runs without persistent cache until it is back.', 'support-wp')];
				}
				else
				{
					$own_status = ['warning', __('Not loaded', 'support-wp'), __('Switched on, but the drop-in is not loaded (missing PHP extension, OpenSSL or AUTH_KEY, or SUPPORT_WP_CACHE_DISABLED is set). WordPress uses its own cache.', 'support-wp')];
				}

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Support WP Object Cache', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.esc_attr($own_status[0]).'"></span> '.esc_html($own_status[1]).'</td>';
							echo '<td>'.esc_html($own_status[2]).'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Object Cache Drop-in', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($object_cache_dropin ? 'yes-alt' : 'marker').'"></span> '.($object_cache_dropin ? esc_html($object_cache_dropin['Name']) : esc_html__('Not active', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('The object-cache.php drop-in replaces the default WordPress object cache with a persistent backend (e.g. Redis, Memcached or APCu).', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Persistence', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($persistent_object_cache ? 'yes-alt' : 'marker').'"></span> '.($persistent_object_cache ? esc_html__('Persistent', 'support-wp') : esc_html__('Not persistent', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('Without a persistent object cache, cached data only lives for the duration of a single request and is rebuilt from the database on every page load (including REST API requests).', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('Page Cache Drop-in', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($page_cache_dropin ? 'yes-alt' : 'marker').'"></span> '.($page_cache_dropin ? esc_html($page_cache_dropin['Name']) : esc_html__('Not active', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('The advanced-cache.php drop-in is used by full-page caching plugins (e.g. WP Rocket, W3 Total Cache, LiteSpeed Cache) and is only loaded when the WP_CACHE constant is enabled.', 'support-wp').'</td>';
						echo '</tr>';
						echo '<tr>';
							echo '<td>'.esc_html__('WP_CACHE constant', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($wp_cache_constant_enabled ? 'yes-alt' : 'marker').'"></span> '.($wp_cache_constant_enabled ? esc_html__('Enabled', 'support-wp') : esc_html__('Disabled', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('Set in wp-config.php. WordPress only loads the advanced-cache.php page cache drop-in when this constant is enabled.', 'support-wp').'</td>';
						echo '</tr>';
						if($persistent_object_cache && isset($wp_object_cache->cache_hits, $wp_object_cache->cache_misses))
						{
							$wp_object_cache_total = $wp_object_cache->cache_hits + $wp_object_cache->cache_misses;

							if((is_numeric($wp_object_cache_total) && $wp_object_cache_total > 0))
							{
								$wp_object_cache_hits_percent = ($wp_object_cache->cache_hits * 100) / $wp_object_cache_total;
								$wp_object_cache_misses_percent = ($wp_object_cache->cache_misses * 100) / $wp_object_cache_total;

								echo '<tr>';
									echo '<td>'.esc_html__('Object Cache (Hits)', 'support-wp').'</td>';
									echo '<td>'.esc_html(number_format_i18n($wp_object_cache->cache_hits).' '.sprintf('(%.1f%%)', $wp_object_cache_hits_percent)).'</td>';
									echo '<td></td>';
								echo '</tr>';
								echo '<tr>';
									echo '<td>'.esc_html__('Object Cache (Misses)', 'support-wp').'</td>';
									echo '<td>'.esc_html(number_format_i18n($wp_object_cache->cache_misses).' '.sprintf('(%.1f%%)', $wp_object_cache_misses_percent)).'</td>';
									echo '<td></td>';
								echo '</tr>';
							}
						}
					echo '</tbody>';
				echo '</table>';

				// own drop-in: on/off and connection in one dialog (it explains when another drop-in is installed)
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label">';
						echo '<label class="support-wp-label">'.esc_html__('Support WP Object Cache', 'support-wp').'</label>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-input">';
						echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
							$supportWpHelper->modal_trigger_button(esc_html__('Settings', 'support-wp'), 'support_wp_cache_object_cache', 'support_wp_cache_object_cache', 'button button-secondary', ['return_tab' => 'cache_object']);
						echo '</div>';
					echo '</div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Lean persistent object cache for Redis or Memcached: switch on or off and set up the connection (tested before it is saved in wp-config.php). Values are encrypted (key derived from AUTH_KEY), so other customers on a shared cache server can neither read nor forge them. If the server fails, the site keeps running without persistent cache.', 'support-wp').'</span></div>';
				echo '</div>';

				if($persistent_object_cache)
				{
					echo '<div class="support-wp-settings-item">';
						echo '<div class="support-wp-settings-item-label">';
							echo '<label class="support-wp-label">'.esc_html__('Object Cache', 'support-wp').'</label>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-input">';
							echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
								$supportWpHelper->modal_trigger_button(esc_html__('Flush object cache', 'support-wp'), 'support_wp_cache_flush_object_cache', 'support_wp_cache_flush_object_cache', 'button button-secondary');
							echo '</div>';
						echo '</div>';
						echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html__('Clears all cached objects from the active persistent object cache. WordPress and plugins rebuild whatever they still need from the database. Safe to run at any time.', 'support-wp').'</span></div>';
					echo '</div>';
				}
			echo '</div>';
			}

			if(in_array('shared', $sections, true))
			{
			// ------------------------------------------------------------
			// Shared Cache (external services: Redis, Memcached)
			// ------------------------------------------------------------
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Shared Cache', 'support-wp').'</h3>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Redis', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($redis_enabled ? 'yes-alt' : 'marker').'"></span> '.($redis_enabled ? esc_html__('Available', 'support-wp') : esc_html__('Not available', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('Redis is an in-memory database used for caching data and objects.', 'support-wp').'</td>';
						echo '</tr>';
						if($redis_enabled)
						{
							$redis_info = self::redis_info();

							echo '<tr>';
								echo '<td>'.esc_html__('Redis (Connection)', 'support-wp').'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($redis_info['reachable'] ? 'yes-alt' : 'marker').'"></span> '.($redis_info['reachable'] ? esc_html__('Reachable', 'support-wp') : esc_html__('Not reachable', 'support-wp')).'</td>';
								echo '<td>'.esc_html__('Result of a short connection test against the configured (or default) Redis host. Cached for a few minutes to avoid slowing down page loads.', 'support-wp').'</td>';
							echo '</tr>';

							if($redis_info['reachable'])
							{
								echo '<tr>';
									echo '<td>'.esc_html__('Redis (Memory)', 'support-wp').'</td>';
									echo '<td>'.($redis_info['used_memory'] !== null ? esc_html($supportWpHelper->bsize($redis_info['used_memory'])) : esc_html__('Unknown', 'support-wp')).'</td>';
									echo '<td></td>';
								echo '</tr>';
								echo '<tr>';
									echo '<td>'.esc_html__('Redis (Keys)', 'support-wp').'</td>';
									echo '<td>'.($redis_info['keys'] !== null ? esc_html(number_format_i18n($redis_info['keys'])) : esc_html__('Unknown', 'support-wp')).'</td>';
									echo '<td></td>';
								echo '</tr>';

								$redis_total = (int) $redis_info['hits'] + (int) $redis_info['misses'];
								if($redis_info['hits'] !== null && $redis_info['misses'] !== null && $redis_total > 0)
								{
									$redis_hits_percent = ($redis_info['hits'] * 100) / $redis_total;
									$redis_misses_percent = ($redis_info['misses'] * 100) / $redis_total;

									echo '<tr>';
										echo '<td>'.esc_html__('Redis (Hits)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($redis_info['hits']).' '.sprintf('(%.1f%%)', $redis_hits_percent)).'</td>';
										echo '<td></td>';
									echo '</tr>';
									echo '<tr>';
										echo '<td>'.esc_html__('Redis (Misses)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($redis_info['misses']).' '.sprintf('(%.1f%%)', $redis_misses_percent)).'</td>';
										echo '<td></td>';
									echo '</tr>';
								}

								if($redis_info['evicted_keys'] !== null)
								{
									echo '<tr>';
										echo '<td>'.esc_html__('Redis (Evicted keys)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($redis_info['evicted_keys'])).'</td>';
										echo '<td>'.esc_html__('Keys removed because Redis ran out of memory. A number that keeps growing usually means maxmemory is too low.', 'support-wp').'</td>';
									echo '</tr>';
								}

								if($redis_info['connected_clients'] !== null)
								{
									echo '<tr>';
										echo '<td>'.esc_html__('Redis (Connected clients)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($redis_info['connected_clients'])).'</td>';
										echo '<td></td>';
									echo '</tr>';
								}
							}
						}
					echo '</tbody>';
				echo '</table>';

				echo '<br>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						echo '<tr>';
							echo '<td>'.esc_html__('Memcached', 'support-wp').'</td>';
							echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($memcached_enabled ? 'yes-alt' : 'marker').'"></span> '.($memcached_enabled ? esc_html__('Available', 'support-wp') : esc_html__('Not available', 'support-wp')).'</td>';
							echo '<td>'.esc_html__('Memcached is a distributed in-memory caching system that speeds up websites by caching data and objects in RAM.', 'support-wp').'</td>';
						echo '</tr>';
						if($memcached_enabled)
						{
							$memcached_info = self::memcached_info();

							echo '<tr>';
								echo '<td>'.esc_html__('Memcached (Connection)', 'support-wp').'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($memcached_info['reachable'] ? 'yes-alt' : 'marker').'"></span> '.($memcached_info['reachable'] ? esc_html__('Reachable', 'support-wp') : esc_html__('Not reachable', 'support-wp')).'</td>';
								echo '<td>'.esc_html__('Result of a short connection test against the configured (or default) Memcached host. Cached for a few minutes to avoid slowing down page loads.', 'support-wp').'</td>';
							echo '</tr>';

							if($memcached_info['reachable'])
							{
								echo '<tr>';
									echo '<td>'.esc_html__('Memcached (Memory)', 'support-wp').'</td>';
									echo '<td>'.($memcached_info['used_memory'] !== null ? esc_html($supportWpHelper->bsize($memcached_info['used_memory'])) : esc_html__('Unknown', 'support-wp')).'</td>';
									echo '<td></td>';
								echo '</tr>';
								echo '<tr>';
									echo '<td>'.esc_html__('Memcached (Keys)', 'support-wp').'</td>';
									echo '<td>'.($memcached_info['keys'] !== null ? esc_html(number_format_i18n($memcached_info['keys'])) : esc_html__('Unknown', 'support-wp')).'</td>';
									echo '<td></td>';
								echo '</tr>';

								$memcached_total = (int) $memcached_info['hits'] + (int) $memcached_info['misses'];
								if($memcached_info['hits'] !== null && $memcached_info['misses'] !== null && $memcached_total > 0)
								{
									$memcached_hits_percent = ($memcached_info['hits'] * 100) / $memcached_total;
									$memcached_misses_percent = ($memcached_info['misses'] * 100) / $memcached_total;

									echo '<tr>';
										echo '<td>'.esc_html__('Memcached (Hits)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($memcached_info['hits']).' '.sprintf('(%.1f%%)', $memcached_hits_percent)).'</td>';
										echo '<td></td>';
									echo '</tr>';
									echo '<tr>';
										echo '<td>'.esc_html__('Memcached (Misses)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($memcached_info['misses']).' '.sprintf('(%.1f%%)', $memcached_misses_percent)).'</td>';
										echo '<td></td>';
									echo '</tr>';
								}

								if($memcached_info['evicted_keys'] !== null)
								{
									echo '<tr>';
										echo '<td>'.esc_html__('Memcached (Evicted keys)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($memcached_info['evicted_keys'])).'</td>';
										echo '<td>'.esc_html__('Keys removed because Memcached ran out of memory. A number that keeps growing usually means the memory limit is too low.', 'support-wp').'</td>';
									echo '</tr>';
								}

								if($memcached_info['connected_clients'] !== null)
								{
									echo '<tr>';
										echo '<td>'.esc_html__('Memcached (Connected clients)', 'support-wp').'</td>';
										echo '<td>'.esc_html(number_format_i18n($memcached_info['connected_clients'])).'</td>';
										echo '<td></td>';
									echo '</tr>';
								}
							}
						}
					echo '</tbody>';
				echo '</table>';
			echo '</div>';
			}

			if(in_array('http', $sections, true))
			{
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('HTTP-Level Cache', 'support-wp').'</h3>';

				$edge_caches = self::detect_edge_cache();

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						foreach($edge_caches['results'] as $edge_cache_label => $edge_cache_detected)
						{
							if($edge_cache_detected)
							{
								$edge_cache_icon = 'yes-alt';
								$edge_cache_status = esc_html__('Detected', 'support-wp');
							}
							else if(!$edge_caches['ok'])
							{
								$edge_cache_icon = 'editor-help';
								$edge_cache_status = esc_html__('Unknown (check failed)', 'support-wp');
							}
							else
							{
								$edge_cache_icon = 'marker';
								$edge_cache_status = esc_html__('Not detected', 'support-wp');
							}

							if(!$edge_cache_detected && !$edge_caches['ok'])
							{
								$edge_cache_description = esc_html__('Could not be checked: the loopback request from this server to its own homepage failed (blocked, timed out, or an SSL error). This does not necessarily mean no cache is present — it will be re-checked within the hour.', 'support-wp');
							}
							else if($edge_cache_label === 'Generic reverse proxy cache')
							{
								$edge_cache_description = esc_html__('Fallback for setups without a recognized vendor header (e.g. self-hosted Nginx FastCGI cache or Apache mod_cache): based on generic X-Cache / X-Cache-Status / X-Cache-Hits / Age response headers.', 'support-wp');
							}
							else
							{
								$edge_cache_description = '';
							}

							echo '<tr>';
								echo '<td>'.esc_html($edge_cache_label).'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.$edge_cache_icon.'"></span> '.$edge_cache_status.'</td>';
								echo '<td>'.$edge_cache_description.'</td>';
							echo '</tr>';
						}
					echo '</tbody>';
				echo '</table>';

			echo '</div>';
			}

			if(in_array('plugin', $sections, true))
			{
			echo '<div class="support-wp-settings-section">';
				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Plugin-Level Cache', 'support-wp').'</h3>';

				$known_caching_plugins = self::get_active_caching_plugins();

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:350px"><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th style="width:200px"><strong>'.esc_html__('Status', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Description', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';
						foreach($known_caching_plugins as $caching_plugin_name => $caching_plugin_active)
						{
							echo '<tr>';
								echo '<td>'.esc_html($caching_plugin_name).'</td>';
								echo '<td class="support-wp-nowrap"><span class="dashicons dashicons-'.($caching_plugin_active ? 'yes-alt' : 'marker').'"></span> '.($caching_plugin_active ? esc_html__('Active', 'support-wp') : esc_html__('Not active', 'support-wp')).'</td>';
								echo '<td></td>';
							echo '</tr>';
						}
					echo '</tbody>';
				echo '</table>';
			echo '</div>';
			}
		echo '</div>';
	}

	function wp_ajax_support_wp_cache_flush_object_cache()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cache_flush_object_cache', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$flushed = function_exists('wp_cache_flush') && wp_cache_flush();

			echo '<h2>'.esc_html__('Object Cache', 'support-wp').'</h2>';
			if($flushed)
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The object cache has been flushed.', 'support-wp').'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('The object cache could not be flushed.', 'support-wp').'</div>';
			}
			$supportWpHelper->modal_finish(ob_get_clean(), self::return_tab('cache_object'));
		}

		echo '<h2>'.esc_html__('Object Cache', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This clears all cached objects. WordPress and plugins will rebuild whatever they still need from the database.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_cache_flush_object_cache', 'support_wp_cache_flush_object_cache', ['return_tab' => self::return_tab_key('cache_object')]);
		$supportWpHelper->modal_form_buttons(esc_html__('Flush object cache', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/**
	 * Support WP Object Cache: on/off and connection in one dialog.
	 *
	 * The connection is tested with a real write/read and saved in wp-config.php as SUPPORT_WP_CACHE_* constants
	 * (the only configuration the cache uses). An empty server means the local server (localhost): the constants
	 * are removed. Switching on needs a working connection; switching off always works, the connection is then
	 * only saved when it works. An empty password keeps the saved one.
	 */
	function wp_ajax_support_wp_cache_object_cache()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cache_object_cache', true);

		ob_start();

		echo '<h2>'.esc_html__('Support WP Object Cache', 'support-wp').'</h2>';

		$state = SUPPORT_WP_OBJECT_CACHE_MANAGER::file_state();
		$values = self::object_cache_form_values($state);
		$errors = [];

		if($supportWpHelper->modal_is_submit())
		{
			// validate every value with the same rules used for writing wp-config.php
			if(!in_array($values['backend'], ['redis', 'memcached'], true))
			{
				$errors[] = __('Choose Redis or Memcached.', 'support-wp');
			}
			$checks = [
				'SUPPORT_WP_CACHE_HOST' => $values['host'],
				'SUPPORT_WP_CACHE_PORT' => $values['port'],
				'SUPPORT_WP_CACHE_USERNAME' => $values['username'],
				'SUPPORT_WP_CACHE_PASSWORD' => $values['password_new'],
				'SUPPORT_WP_CACHE_DATABASE' => $values['database'],
				'SUPPORT_WP_CACHE_KEY_PREFIX' => $values['key_prefix'],
			];
			foreach($checks as $constant => $value)
			{
				if($value !== '' && SUPPORT_WP_HELPER::cache_constant_literal($constant, $value) === null)
				{
					/* translators: %s: name of the constant */
					$errors[] = sprintf(__('The value of %s is not valid.', 'support-wp'), $constant);
				}
			}
			if($values['active'] && $state === 'foreign')
			{
				$errors[] = __('Another object-cache.php is installed and was not overwritten.', 'support-wp');
			}

			// real connection test: the entered server, otherwise the first local server that works
			$candidate = null;
			$test = ['ok' => false, 'latency' => null, 'error' => ''];
			if($errors === [])
			{
				$candidates = $values['host'] !== ''
					? [SUPPORT_WP_CACHE_CONFIG::from_values($values['backend'], [
						'host' => $values['host'],
						'port' => $values['port'] !== '' ? (int) $values['port'] : null,
						'username' => $values['username'],
						'password' => $values['password_effective'],
						'database' => (int) $values['database'],
						'tls' => $values['tls'],
						'key_prefix' => $values['key_prefix'],
					])]
					: SUPPORT_WP_CACHE_CONFIG::defaults($values['backend']);

				foreach($candidates as $try)
				{
					$candidate = $candidate ?? $try;
					$result = SUPPORT_WP_OBJECT_CACHE_MANAGER::test_server($try);
					if($result['ok'])
					{
						$candidate = $try;
						$test = $result;
						break;
					}
					$test = $test['error'] === '' ? $result : $test;
				}

				if($values['active'] && !$test['ok'])
				{
					/* translators: 1: server, 2: error message */
					$errors[] = sprintf(__('The connection test to %1$s failed: %2$s. Nothing was changed.', 'support-wp'), SUPPORT_WP_CACHE_CONFIG::describe($candidate), $test['error']);
				}
			}

			if($errors === [])
			{
				$notices = [];
				$manual = [];

				// 1. connection in wp-config.php, only when it works
				if($test['ok'])
				{
					$write = $values['host'] === '' ? array_fill_keys(SUPPORT_WP_CACHE_CONFIG::CONSTANTS, '') : [
						'SUPPORT_WP_CACHE_BACKEND' => $values['backend'],
						'SUPPORT_WP_CACHE_HOST' => $values['host'],
						'SUPPORT_WP_CACHE_PORT' => $values['port'] !== '' ? $values['port'] : ($values['backend'] === 'redis' ? '6379' : '11211'),
						'SUPPORT_WP_CACHE_USERNAME' => $values['username'],
						'SUPPORT_WP_CACHE_DATABASE' => (int) $values['database'] > 0 ? $values['database'] : '',
						'SUPPORT_WP_CACHE_TLS' => $values['tls'] ? 'true' : '',
						'SUPPORT_WP_CACHE_KEY_PREFIX' => $values['key_prefix'],
					];
					if($values['host'] !== '')
					{
						if($values['password_new'] !== '')
						{
							$write['SUPPORT_WP_CACHE_PASSWORD'] = $values['password_new'];
						}
						else if($values['password_remove'])
						{
							$write['SUPPORT_WP_CACHE_PASSWORD'] = '';
						}
					}

					foreach($write as $constant => $value)
					{
						$status = $value === '' ? $supportWpHelper->remove_from_wp_config($constant) : $supportWpHelper->put_into_wp_config($constant, $value);
						if($status === 'error')
						{
							$manual = array_merge($manual, (array) ($supportWpHelper->get_wp_config_manual()['lines'] ?? []));
						}
					}
				}
				else if($values['host'] !== '')
				{
					/* translators: 1: server, 2: error message */
					$notices[] = ['warning', sprintf(__('The connection was not saved, the test to %1$s failed: %2$s.', 'support-wp'), SUPPORT_WP_CACHE_CONFIG::describe($candidate), $test['error'])];
				}

				// 2. on or off
				if($values['active'])
				{
					$error = SUPPORT_WP_OBJECT_CACHE_MANAGER::enable($values['backend'], $candidate);
					$enable_errors = [
						'foreign_file' => __('Another object-cache.php is installed and was not overwritten.', 'support-wp'),
						'not_writable' => __('wp-content/object-cache.php could not be written (permissions).', 'support-wp'),
						'missing_dropin' => __('The drop-in file of the plugin is missing.', 'support-wp'),
					];
					if($error === '')
					{
						/* translators: 1: server, 2: latency in ms */
						$notices[] = ['success', sprintf(__('The object cache is switched on: %1$s, %2$s ms per read. It is used from the next page load on.', 'support-wp'), SUPPORT_WP_CACHE_CONFIG::describe($candidate), number_format_i18n($test['latency'], 2))];
						if(SUPPORT_WP_OBJECT_CACHE_MANAGER::latency_warning($test['latency']))
						{
							$notices[] = ['warning', __('The cache server answers slowly (often a busy shared server). A single cache read then costs more than a simple database query, so the site can even become slower. Measure the page load time before and after switching on.', 'support-wp')];
						}
					}
					else
					{
						$notices[] = ['error', $enable_errors[$error] ?? __('The object cache could not be switched on.', 'support-wp')];
					}
				}
				else
				{
					SUPPORT_WP_OBJECT_CACHE_MANAGER::disable();
					$notices[] = SUPPORT_WP_OBJECT_CACHE_MANAGER::file_state() === 'ours'
						? ['error', __('wp-content/object-cache.php could not be deleted (permissions).', 'support-wp')]
						: ['success', $test['ok']
							? __('The object cache is switched off, the connection has been saved. WordPress uses its own cache.', 'support-wp')
							: __('The object cache is switched off. WordPress uses its own cache.', 'support-wp')];
				}

				self::connection_changed();

				foreach($notices as list($type, $message))
				{
					echo '<div class="support-wp-notice support-wp-notice-'.esc_attr($type).'">'.esc_html($message).'</div>';
				}
				if($manual !== [])
				{
					echo self::wp_config_manual_notice(__('wp-config.php could not be updated. Change these lines manually:', 'support-wp'), $manual);
				}
				$supportWpHelper->modal_finish(ob_get_clean(), self::return_tab('cache_object'));
			}

			foreach($errors as $error)
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>';
			}
		}

		// current state
		if($state === 'foreign')
		{
			echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('Another object cache drop-in is installed. Remove it first to use the Support WP Object Cache.', 'support-wp').'</div>';
		}
		else if($state === 'ours')
		{
			$running = SUPPORT_WP_OBJECT_CACHE_MANAGER::is_running() ? $GLOBALS['wp_object_cache']->info() : null;
			echo '<p><span class="dashicons dashicons-'.($running && $running['connected'] ? 'yes-alt' : 'warning').'"></span> ';
				echo esc_html($running && $running['connected']
					/* translators: %s: server */
					? sprintf(__('Active on %s.', 'support-wp'), $running['server'])
					: __('Switched on, but the cache server is currently not reachable.', 'support-wp'));
			echo '</p>';
		}

		echo '<p class="support-wp-description">'.esc_html__('Values are encrypted (key derived from AUTH_KEY). If the server fails, the site keeps running without persistent cache. The connection is tested before it is saved in wp-config.php (SUPPORT_WP_CACHE_*). Leave the server empty for the local server (localhost).', 'support-wp').'</p>';

		$supportWpHelper->modal_form_open('support_wp_cache_object_cache', 'support_wp_cache_object_cache', ['return_tab' => self::return_tab_key('cache_object')]);

			$checkbox = function($name, $label, $checked, $description, $disabled = false)
			{
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label"><label class="support-wp-label" for="'.esc_attr($name).'">'.esc_html($label).'</label></div>';
					echo '<div class="support-wp-settings-item-input"><input type="checkbox" id="'.esc_attr($name).'" name="'.esc_attr($name).'" value="1"'.checked($checked, true, false).($disabled ? ' disabled' : '').'></div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html($description).'</span></div>';
				echo '</div>';
			};

			$checkbox('support_wp_cache_active', __('Active', 'support-wp'), $values['active'], __('Use the persistent object cache (writes wp-content/object-cache.php)', 'support-wp'), $state === 'foreign');

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label"><label class="support-wp-label" for="support_wp_cache_backend">'.esc_html__('Backend', 'support-wp').'</label></div>';
				echo '<div class="support-wp-settings-item-input"><select id="support_wp_cache_backend" name="support_wp_cache_backend">';
					echo '<option value="redis"'.selected($values['backend'], 'redis', false).'>Redis</option>';
					echo '<option value="memcached"'.selected($values['backend'], 'memcached', false).'>Memcached</option>';
				echo '</select></div>';
			echo '</div>';

			$fields = [
				['support_wp_cache_host', __('Server', 'support-wp'), 'text', $values['host'], __('Host name, IP address or path of a unix socket, e.g. redis or /var/run/redis/redis.sock. Empty: local server (localhost)', 'support-wp')],
				['support_wp_cache_port', __('Port', 'support-wp'), 'number', $values['port'], __('Empty: 6379 (Redis) or 11211 (Memcached)', 'support-wp')],
				['support_wp_cache_username', __('User', 'support-wp'), 'text', $values['username'], __('Optional: Redis ACL user or Memcached SASL user', 'support-wp')],
				['support_wp_cache_password', __('Password', 'support-wp'), 'password', '', $values['password_set'] ? __('A password is saved. Leave empty to keep it.', 'support-wp') : __('Optional', 'support-wp')],
				['support_wp_cache_database', __('Database', 'support-wp'), 'number', $values['database'], __('Optional, Redis only: number of the database', 'support-wp')],
				['support_wp_cache_key_prefix', __('Key prefix', 'support-wp'), 'text', $values['key_prefix'], __('Optional: prefix the server requires for every key, e.g. site_123_ for a Redis user per website', 'support-wp')],
			];
			foreach($fields as list($name, $label, $type, $value, $description))
			{
				echo '<div class="support-wp-settings-item">';
					echo '<div class="support-wp-settings-item-label"><label class="support-wp-label" for="'.esc_attr($name).'">'.esc_html($label).'</label></div>';
					echo '<div class="support-wp-settings-item-input"><input type="'.esc_attr($type).'" id="'.esc_attr($name).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'" autocomplete="off"'.($type === 'number' ? ' min="0" step="1"' : '').'></div>';
					echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html($description).'</span></div>';
				echo '</div>';
			}

			$checkbox('support_wp_cache_tls', __('TLS', 'support-wp'), $values['tls'], __('Redis only: encrypted connection', 'support-wp'));
			if($values['password_set'])
			{
				$checkbox('support_wp_cache_password_remove', __('Remove password', 'support-wp'), false, __('Remove the saved password from wp-config.php', 'support-wp'));
			}

		$supportWpHelper->modal_form_buttons(esc_html__('Test and save', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/** Values of the object cache dialog: posted values on submit, otherwise the current settings */
	private static function object_cache_form_values($state)
	{
		$post = function($name) { return isset($_POST[$name]) ? trim(sanitize_text_field(wp_unslash($_POST[$name]))) : ''; };
		// only what wp-config.php itself defines (the stub defines host/port of the local server)
		$configured = defined('SUPPORT_WP_CACHE_HOST') && $GLOBALS['supportWpHelper']->wp_config_defines('SUPPORT_WP_CACHE_HOST');
		$password_set = defined('SUPPORT_WP_CACHE_PASSWORD') && (string) SUPPORT_WP_CACHE_PASSWORD !== '';

		if(isset($_REQUEST['step']) && $_REQUEST['step'] === 'submit')
		{
			// the password is taken as entered (no trimming or tag stripping), validated before it is written
			$password_new = isset($_POST['support_wp_cache_password']) ? (string) wp_unslash($_POST['support_wp_cache_password']) : '';
			$password_remove = !empty($_POST['support_wp_cache_password_remove']);

			return [
				'active' => !empty($_POST['support_wp_cache_active']),
				'backend' => sanitize_key($post('support_wp_cache_backend')),
				'host' => $post('support_wp_cache_host'),
				'port' => $post('support_wp_cache_port'),
				'username' => $post('support_wp_cache_username'),
				'password_new' => $password_new,
				'password_remove' => $password_remove,
				'password_effective' => $password_new !== '' ? $password_new : (($password_set && !$password_remove) ? (string) SUPPORT_WP_CACHE_PASSWORD : ''),
				'password_set' => $password_set,
				'database' => $post('support_wp_cache_database'),
				'tls' => !empty($_POST['support_wp_cache_tls']),
				'key_prefix' => $post('support_wp_cache_key_prefix'),
			];
		}

		$stub = (array) SUPPORT_WP_OBJECT_CACHE_MANAGER::current_config();

		return [
			// off by default; when not switched on yet, suggest it
			'active' => $state === 'ours' || $state === 'none',
			'backend' => defined('SUPPORT_WP_CACHE_BACKEND') ? (string) SUPPORT_WP_CACHE_BACKEND : (string) ($stub['backend'] ?? 'redis'),
			'host' => $configured ? (string) SUPPORT_WP_CACHE_HOST : '',
			'port' => $configured && defined('SUPPORT_WP_CACHE_PORT') ? (string) SUPPORT_WP_CACHE_PORT : '',
			'username' => defined('SUPPORT_WP_CACHE_USERNAME') ? (string) SUPPORT_WP_CACHE_USERNAME : '',
			'password_new' => '',
			'password_remove' => false,
			'password_effective' => '',
			'password_set' => $password_set,
			'database' => defined('SUPPORT_WP_CACHE_DATABASE') && (int) SUPPORT_WP_CACHE_DATABASE > 0 ? (string) (int) SUPPORT_WP_CACHE_DATABASE : '',
			'tls' => defined('SUPPORT_WP_CACHE_TLS') && SUPPORT_WP_CACHE_TLS,
			'key_prefix' => defined('SUPPORT_WP_CACHE_KEY_PREFIX') ? (string) SUPPORT_WP_CACHE_KEY_PREFIX : '',
		];
	}

	/** After a change of the connection: fresh namespace for the running cache, fresh status */
	private static function connection_changed()
	{
		SUPPORT_WP_OBJECT_CACHE_MANAGER::mark_flush();
		delete_transient('support_wp_cache_redis_info');
		delete_transient('support_wp_cache_memcached_info');
	}

	/** Error notice with the lines to add/remove in wp-config.php manually */
	private static function wp_config_manual_notice($message, array $lines)
	{
		$html = '<div class="support-wp-notice support-wp-notice-error">'.esc_html($message);
		foreach($lines as $line)
		{
			$html .= '<code style="display:block;margin-top:6px;white-space:pre-wrap;word-break:break-all;user-select:all;">'.esc_html($line).'</code>';
		}
		return $html.'</div>';
	}

	function wp_ajax_support_wp_cache_opcache_reset()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_cache_opcache_reset', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$reset = function_exists('opcache_reset') && opcache_reset();

			echo '<h2>'.esc_html__('OPcache', 'support-wp').'</h2>';
			if($reset)
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('OPcache has been reset.', 'support-wp').'</div>';
			}
			else
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html__('OPcache could not be reset.', 'support-wp').'</div>';
			}
			$supportWpHelper->modal_finish(ob_get_clean(), self::return_tab('cache_php'));
		}

		echo '<h2>'.esc_html__('OPcache', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This discards every precompiled script currently cached in memory. PHP will recompile scripts as they are requested again.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_cache_opcache_reset', 'support_wp_cache_opcache_reset', ['return_tab' => self::return_tab_key('cache_php')]);
		$supportWpHelper->modal_form_buttons(esc_html__('Reset OPcache', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/**
	 * Whether WordPress is currently using a persistent (external) object
	 * cache, i.e. an object-cache.php drop-in is active. Without one, the
	 * built-in object cache only lives for the duration of a single request.
	 */
	public static function has_persistent_object_cache()
	{
		return function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache();
	}

	/**
	 * Whether opcache.enable_cli is turned on. This only affects PHP-CLI
	 * processes (WP-CLI, cron) and is unnecessary for regular web requests.
	 */
	public static function opcache_enable_cli_active()
	{
		if(!function_exists('opcache_get_configuration'))
		{
			return false;
		}

		$directives = opcache_get_configuration()['directives'];

		return !empty($directives['opcache.enable_cli']);
	}

	/**
	 * Connects to Redis (the connection in wp-config.php, SUPPORT_WP_CACHE_*,
	 * otherwise localhost:6379) and reads back basic usage stats via the
	 * INFO command (optional, a restricted ACL user may not run it). Returns an all-null array (reachable
	 * = null) when the Redis extension isn't loaded at all. The result
	 * is cached in a transient so this never runs on every page load.
	 *
	 * @return array{reachable: ?bool, used_memory: ?int, keys: ?int, hits: ?int, misses: ?int, evicted_keys: ?int, connected_clients: ?int}
	 */
	public static function redis_info()
	{
		$info = [
			'reachable' => null,
			'used_memory' => null,
			'keys' => null,
			'hits' => null,
			'misses' => null,
			'evicted_keys' => null,
			'connected_clients' => null,
		];

		if(!class_exists('Redis'))
		{
			return $info;
		}

		$cached = get_transient('support_wp_cache_redis_info');
		if(is_array($cached) && array_key_exists('reachable', $cached))
		{
			return $cached;
		}

		$info['reachable'] = false;

		// the server the object cache uses, otherwise the first configured one (see SUPPORT_WP_CACHE_CONFIG)
		$candidate = (defined('SUPPORT_WP_CACHE_BACKEND') && SUPPORT_WP_CACHE_BACKEND === 'redis') ? SUPPORT_WP_CACHE_CONFIG::runtime('redis') : null;
		$candidate = $candidate ?: (SUPPORT_WP_CACHE_CONFIG::candidates('redis')[0] ?? null);

		try
		{
			$redis = $candidate ? SUPPORT_WP_CACHE_CONFIG::connect_redis($candidate, 0.3) : null;
			if($redis)
			{
				$info['reachable'] = true;

				// statistics are optional: a restricted ACL user (e.g. FlyWP per site) may not run INFO/DBSIZE
				try
				{
					$redis_stats = @$redis->info();
				}
				catch(\Throwable $e)
				{
					$redis_stats = null;
				}
				if(is_array($redis_stats))
				{
					$info['used_memory'] = isset($redis_stats['used_memory']) ? (int) $redis_stats['used_memory'] : null;
					$info['hits'] = isset($redis_stats['keyspace_hits']) ? (int) $redis_stats['keyspace_hits'] : null;
					$info['misses'] = isset($redis_stats['keyspace_misses']) ? (int) $redis_stats['keyspace_misses'] : null;
					$info['evicted_keys'] = isset($redis_stats['evicted_keys']) ? (int) $redis_stats['evicted_keys'] : null;
					$info['connected_clients'] = isset($redis_stats['connected_clients']) ? (int) $redis_stats['connected_clients'] : null;
				}

				try
				{
					$redis_keys = @$redis->dbSize();
				}
				catch(\Throwable $e)
				{
					$redis_keys = null;
				}
				$info['keys'] = is_int($redis_keys) ? $redis_keys : null;

				$redis->close();
			}
		}
		catch(\Throwable $e)
		{
			$info['reachable'] = false;
		}

		set_transient('support_wp_cache_redis_info', $info, 15 * MINUTE_IN_SECONDS);

		return $info;
	}

	/**
	 * Connects to Memcached (the connection in wp-config.php, SUPPORT_WP_CACHE_*,
	 * otherwise localhost:11211) and reads back basic usage stats. Returns an all-null
	 * array (reachable = null) when the Memcached extension isn't loaded
	 * at all. The result is cached in a transient so this never runs on
	 * every page load.
	 *
	 * @return array{reachable: ?bool, used_memory: ?int, keys: ?int, hits: ?int, misses: ?int, evicted_keys: ?int, connected_clients: ?int}
	 */
	public static function memcached_info()
	{
		$info = [
			'reachable' => null,
			'used_memory' => null,
			'keys' => null,
			'hits' => null,
			'misses' => null,
			'evicted_keys' => null,
			'connected_clients' => null,
		];

		if(!class_exists('Memcached'))
		{
			return $info;
		}

		$cached = get_transient('support_wp_cache_memcached_info');
		if(is_array($cached) && array_key_exists('reachable', $cached))
		{
			return $cached;
		}

		$info['reachable'] = false;

		// the server the object cache uses, otherwise the first configured one (see SUPPORT_WP_CACHE_CONFIG)
		$candidate = (defined('SUPPORT_WP_CACHE_BACKEND') && SUPPORT_WP_CACHE_BACKEND === 'memcached') ? SUPPORT_WP_CACHE_CONFIG::runtime('memcached') : null;
		$candidate = $candidate ?: (SUPPORT_WP_CACHE_CONFIG::candidates('memcached')[0] ?? null);

		try
		{
			if(!$candidate)
			{
				throw new Exception('no server');
			}
			$memcached = SUPPORT_WP_CACHE_CONFIG::connect_memcached($candidate, 0.3);

			$memcached_stats = @$memcached->getStats();
			$server_stats = is_array($memcached_stats) ? reset($memcached_stats) : false;

			if(is_array($server_stats) && !empty($server_stats['pid']) && (int) $server_stats['pid'] > 0)
			{
				$info['reachable'] = true;
				$info['used_memory'] = isset($server_stats['bytes']) ? (int) $server_stats['bytes'] : null;
				$info['keys'] = isset($server_stats['curr_items']) ? (int) $server_stats['curr_items'] : null;
				$info['hits'] = isset($server_stats['get_hits']) ? (int) $server_stats['get_hits'] : null;
				$info['misses'] = isset($server_stats['get_misses']) ? (int) $server_stats['get_misses'] : null;
				$info['evicted_keys'] = isset($server_stats['evictions']) ? (int) $server_stats['evictions'] : null;
				$info['connected_clients'] = isset($server_stats['curr_connections']) ? (int) $server_stats['curr_connections'] : null;
			}
		}
		catch(\Throwable $e)
		{
			$info['reachable'] = false;
		}

		set_transient('support_wp_cache_memcached_info', $info, 15 * MINUTE_IN_SECONDS);

		return $info;
	}

	/**
	 * Checks for a reverse proxy / CDN cache in front of the site via the
	 * response headers of a loopback request to the homepage, plus a few
	 * well-known hosting constants. Result is cached in a transient.
	 *
	 * @return bool[] Every known edge cache label => whether it was detected,
	 *                e.g. ['Varnish' => false, 'Cloudflare' => true, ...].
	 */
	public static function detect_edge_cache()
	{
		$known = ['Cloudflare', 'Generic reverse proxy cache', 'Kinsta', 'LiteSpeed Cache', 'SiteGround', 'Varnish', 'WP Engine'];

		$cached = get_transient('support_wp_cache_edge_detect_v3');
		if(is_array($cached) && isset($cached['results']) && is_array($cached['results']))
		{
			// Rebuild against $known instead of trusting the cached shape
			// directly: an older version of this transient (or any
			// unexpected shape) must not leak extra/renumbered keys into
			// the result.
			$result = [];
			foreach($known as $label)
			{
				$result[$label] = !empty($cached['results'][$label]);
			}

			return [
				'results' => $result,
				'ok' => !empty($cached['ok']),
			];
		}

		$detected = array_fill_keys($known, false);
		$ttl = 12 * HOUR_IN_SECONDS;
		$ok = true;

		if(defined('WPE_CLUSTER_TYPE'))
		{
			$detected['WP Engine'] = true;
		}

		if(defined('KINSTA_CACHE_ZONE') || defined('KINSTA_VERSION'))
		{
			$detected['Kinsta'] = true;
		}

		$response = wp_remote_get(home_url('/'), [
			'timeout' => 3,
			'redirection' => 2,
			'sslverify' => false,
		]);

		if(is_wp_error($response))
		{
			$ttl = HOUR_IN_SECONDS;
			$ok = false;
		}
		else
		{
			$header_checks = [
				'Varnish' => ['x-varnish'],
				'Cloudflare' => ['cf-cache-status', 'cf-ray'],
				'LiteSpeed Cache' => ['x-litespeed-cache'],
				'Kinsta' => ['x-kinsta-cache'],
				'SiteGround' => ['x-proxy-cache'],
			];

			foreach($header_checks as $label => $header_names)
			{
				foreach($header_names as $header_name)
				{
					if(!empty(wp_remote_retrieve_header($response, $header_name)))
					{
						$detected[$label] = true;
						break;
					}
				}
			}

			// Cloudflare only caches HTML when cf-cache-status says so: DYNAMIC/BYPASS (or only cf-ray)
			// mean the site is proxied by Cloudflare, but pages are not cached
			if($detected['Cloudflare'])
			{
				$cf_status = strtoupper(trim((string) wp_remote_retrieve_header($response, 'cf-cache-status')));
				$detected['Cloudflare'] = in_array($cf_status, ['HIT', 'MISS', 'EXPIRED', 'STALE', 'REVALIDATED', 'UPDATING'], true);
			}

			$via = wp_remote_retrieve_header($response, 'via');
			$via = is_array($via) ? implode(' ', $via) : (string) $via;
			if($via !== '' && stripos($via, 'varnish') !== false)
			{
				$detected['Varnish'] = true;
			}

			// None of the named vendors above matched — fall back to generic
			// reverse-proxy / page-cache headers (self-hosted Nginx FastCGI
			// cache, Apache mod_cache, and similar VPS setups usually don't
			// send a vendor-specific header, but do send one of these).
			$named_vendor_detected = false;
			foreach($header_checks as $label => $header_names)
			{
				if(!empty($detected[$label]))
				{
					$named_vendor_detected = true;
					break;
				}
			}

			if(!$named_vendor_detected)
			{
				$generic_cache_headers = ['x-cache', 'x-cache-status', 'x-cache-hits'];

				foreach($generic_cache_headers as $header_name)
				{
					if(!empty(wp_remote_retrieve_header($response, $header_name)))
					{
						$detected['Generic reverse proxy cache'] = true;
						break;
					}
				}

				if(!$detected['Generic reverse proxy cache'] && wp_remote_retrieve_header($response, 'age') !== '')
				{
					$detected['Generic reverse proxy cache'] = true;
				}
			}
		}

		$payload = [
			'results' => $detected,
			'ok' => $ok,
		];

		set_transient('support_wp_cache_edge_detect_v3', $payload, $ttl);

		return $payload;
	}

	/**
	 * Known WordPress caching plugins and whether each one is currently
	 * active (site or network-wide) on this install.
	 *
	 * @return bool[] Plugin display name => active.
	 */
	public static function get_active_caching_plugins()
	{
		if(!function_exists('is_plugin_active'))
		{
			require_once ABSPATH.'wp-admin/includes/plugin.php';
		}

		$known_caching_plugins = [
			'aruba-hispeed-cache/aruba-hispeed-cache.php' => 'Aruba HiSpeed Cache',
			'breeze/breeze.php' => 'Breeze',
			'cache-enabler/cache-enabler.php' => 'Cache Enabler',
			'docket-cache/docket-cache.php' => 'Docket Cache',
			'flying-press/flying-press.php' => 'FlyingPress',
			'wp-hummingbird/wp-hummingbird.php' => 'Hummingbird Pro',
			'jetpack-boost/jetpack-boost.php' => 'Jetpack Boost',
			'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
			'nginx-helper/nginx-helper.php' => 'Nginx Helper',
			'nitropack/nitropack.php' => 'NitroPack',
			'optimole-wp/optimole-wp.php' => 'Optimole',
			'redis-cache/redis-cache.php' => 'Redis Object Cache',
			'sg-cachepress/sg-cachepress.php' => 'SiteGround Optimizer',
			'speedycache/speedycache.php' => 'SpeedyCache',
			'sqlite-object-cache/sqlite-object-cache.php' => 'SQLite Object Cache',
			'wp-cloudflare-page-cache/wp-cloudflare-page-cache.php' => 'Super Page Cache',
			'w3-total-cache/w3-total-cache.php' => 'W3 Total Cache',
			'wp-compress-image-optimizer/wp-compress-image-optimizer.php' => 'WP Compress',
			'wp-fastest-cache/wpFastestCache.php' => 'WP Fastest Cache',
			'wp-rocket/wp-rocket.php' => 'WP Rocket',
			'wp-super-cache/wp-cache.php' => 'WP Super Cache',
			'wp-optimize/wp-optimize.php' => 'WP-Optimize',
		];

		$plugins = [];

		foreach($known_caching_plugins as $file => $name)
		{
			$plugins[$name] = is_plugin_active($file) || is_plugin_active_for_network($file);
		}

		return $plugins;
	}
}
