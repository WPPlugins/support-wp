<?php

if(!defined('ABSPATH')) { exit; }

/**
 * Storage Usage analysis and file manager.
 *
 * Walks the WordPress root (ABSPATH) and shows the size of every item
 * (recursively for directories). Clicking a directory drills into it via
 * the ?storage_path query arg, which the lazy tab loader forwards back to admin-ajax.php
 * (see modules/tabs/tabs.php::apply_page_request_context()).
 *
 * Recursive sizes are cached in transients for CACHE_TTL seconds. The
 * "Recalculate" button bumps a cache version so every cached size is
 * invalidated at once without having to enumerate transient keys. The file
 * actions below only drop the cached sizes of the directories they touched
 * (see forget_sizes()).
 *
 * The root is ABSPATH. Only when wp-content has been moved outside of it
 * (WP_CONTENT_DIR not below ABSPATH) the root stays wp-content, so the
 * content files remain reachable (see storage_root()).
 *
 * File actions (all confined to the root):
 *  - download: files as-is, folders as a ZIP (ZipArchive, size capped);
 *  - upload, new folder, rename, delete, edit: only when WordPress can write
 *    to the filesystem natively, i.e. get_filesystem_method() is "direct"
 *    (no FTP/SSH credentials needed). DISALLOW_FILE_MODS and
 *    DISALLOW_FILE_EDIT are deliberately ignored (they target the core
 *    installers/updaters and plugin/theme editors);
 *  - the core folders (the root, wp-admin, wp-includes, wp-content, plugins,
 *    themes, uploads, mu-plugins, languages, the active theme and this
 *    plugin) and the core bootstrap files in the root (index.php,
 *    wp-config.php, wp-load.php, ...) can neither be deleted nor renamed,
 *    nor can any folder containing one of them. Nothing below wp-admin and
 *    wp-includes can be deleted or renamed either (core updates own them);
 *  - folders are deleted recursively in batches (DELETE_BATCH entries per
 *    request, auto-continued by the modal JS), symlinks are only unlinked,
 *    never followed.
 */
class SUPPORT_WP_STORAGE
{
	private $url = '';
	private $filesystem_direct = null;
	private $protected_paths = null;
	private $locked_trees = null;
	private $storage_root = null;

	private const CACHE_TTL = 600;   // seconds a recursive size stays cached
	private const MAX_ENTRIES = 200000; // safety cap for a single recursive scan (wp-content as a whole is one scan in the root listing)
	private const MAX_LIST = 250;    // rows rendered for one directory level

	private const DELETE_BATCH = 1000;              // filesystem entries removed per delete request
	private const EDIT_MAX_BYTES = 1048576;         // largest file the text editor opens (1 MB)
	private const ZIP_MAX_BYTES = 1073741824;       // largest folder offered as a ZIP download (1 GB)

	private const EDITABLE_EXTENSIONS = [
		'txt', 'md', 'log', 'csv', 'json', 'xml', 'svg', 'yml', 'yaml', 'ini', 'conf', 'htaccess', 'htpasswd',
		'css', 'scss', 'less', 'js', 'mjs', 'html', 'htm', 'twig', 'po', 'pot', 'sql', 'php',
	];

	public function __construct()
	{
		$this->url = admin_url().'tools.php?page=support_wp';
		if(is_multisite()) { $this->url = admin_url().'network/admin.php?page=support_wp_multisite'; }

		// the WordPress root is shared by the whole network (upload / edit PHP =
		// code execution), so on multisite the tab only exists in the network admin
		// and every endpoint requires manage_network_options (network_impact),
		// never the manage_options each site admin has on their own site.
		if(is_multisite())
		{
			add_filter('support_wp_multisite_tabs', [$this, 'support_wp_tabs'], 12);
			add_action('support_wp_multisite_settings_tab_storage_usage', [$this, 'support_wp_settings_tab_storage_usage'], 1);
		}
		else
		{
			add_filter('support_wp_tabs', [$this, 'support_wp_tabs'], 12);
			add_action('support_wp_settings_tab_storage_usage', [$this, 'support_wp_settings_tab_storage_usage'], 1);
		}

		// "recalculate" and the file actions run as ajax modals (no full page reload)
		add_action('wp_ajax_support_wp_storage_flush_cache', [$this, 'wp_ajax_support_wp_storage_flush_cache']);
		add_action('wp_ajax_support_wp_storage_upload', [$this, 'wp_ajax_support_wp_storage_upload']);
		add_action('wp_ajax_support_wp_storage_create_folder', [$this, 'wp_ajax_support_wp_storage_create_folder']);
		add_action('wp_ajax_support_wp_storage_rename', [$this, 'wp_ajax_support_wp_storage_rename']);
		add_action('wp_ajax_support_wp_storage_delete', [$this, 'wp_ajax_support_wp_storage_delete']);
		add_action('wp_ajax_support_wp_storage_edit', [$this, 'wp_ajax_support_wp_storage_edit']);

		// downloads are plain GET links streaming the file (not a modal)
		add_action('wp_ajax_support_wp_storage_download', [$this, 'wp_ajax_support_wp_storage_download']);
	}

	function support_wp_tabs($tabs)
	{
		$tabs['storage_usage'] = esc_html__('Files', 'support-wp');

		return $tabs;
	}

	function support_wp_settings_tab_storage_usage()
	{
		global $supportWpHelper;

		$requested = isset($_GET['storage_path']) ? wp_unslash($_GET['storage_path']) : '';
		$current = $this->resolve_path($requested);
		$rel = $this->relative_path($current);
		$root_label = $this->root_label();

		$entries = $this->list_entries($current);
		$total = 0;
		foreach($entries as $entry) { $total += $entry['bytes']; }

		$list_truncated = false;
		if(count($entries) > self::MAX_LIST)
		{
			$entries = array_slice($entries, 0, self::MAX_LIST);
			$list_truncated = true;
		}

		$can_modify = $this->can_modify();
		$can_zip = class_exists('ZipArchive');
		$download_nonce = wp_create_nonce('support_wp_storage_download');

		echo '<div class="support-wp-settings">';

			echo '<h2>'.esc_html__('Files', 'support-wp').'</h2>';

			// Disk space as one line above the files (the partition, see the title)
			$disk_total = @disk_total_space(ABSPATH);
			$disk_free = @disk_free_space(ABSPATH);
			echo '<p class="support-wp-description" title="'.esc_attr__('Space used on the filesystem partition hosting this WordPress installation. On classic shared hosting with a disk quota, this may reflect the whole shared partition rather than your personal quota.', 'support-wp').'">';
				if($disk_total !== false && $disk_free !== false && $disk_total > 0)
				{
					$disk_used = $disk_total - $disk_free;
					$disk_used_percent = (float) $supportWpHelper->percent($disk_used, $disk_total, 0);

					$percent_class = 'support-wp-tag';
					if($disk_used_percent >= 90) { $percent_class = 'support-wp-tag support-wp-tag-red'; }
					else if($disk_used_percent >= 75) { $percent_class = 'support-wp-tag support-wp-tag-orange'; }

					echo esc_html__('Disk space', 'support-wp').': ';
					echo '<span class="'.esc_attr($percent_class).'">'.esc_html($this->format_bytes($disk_used).' / '.$this->format_bytes($disk_total).' ('.$disk_used_percent.'%)').'</span> ';
					echo esc_html(sprintf(__('%s free', 'support-wp'), $this->format_bytes($disk_free)));
				}
				else
				{
					echo esc_html__('This host does not expose disk space information via PHP.', 'support-wp');
				}
			echo '</p>';

			echo '<div class="support-wp-settings-section">';

				echo '<h3 class="support-wp-settings-section-title">'.esc_html__('Directory sizes', 'support-wp').'</h3>';

				echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';
					if($can_modify)
					{
						$supportWpHelper->modal_trigger_button(esc_html__('Upload files', 'support-wp'), 'support_wp_storage_upload', 'support_wp_storage_upload', 'button button-secondary', ['storage_path' => (string) $rel]);
						$supportWpHelper->modal_trigger_button(esc_html__('New folder', 'support-wp'), 'support_wp_storage_create_folder', 'support_wp_storage_create_folder', 'button button-secondary', ['storage_path' => (string) $rel]);
					}
					$supportWpHelper->modal_trigger_button(esc_html__('Recalculate (clear cache)', 'support-wp'), 'support_wp_storage_flush_cache', 'support_wp_storage_flush_cache', 'button button-secondary', ['storage_path' => (string) $rel]);
				echo '</div>';

				$modify_reason = $this->modify_unavailable_reason();
				if($modify_reason !== '')
				{
					echo '<div class="support-wp-notice support-wp-notice-info"><p>'.esc_html($modify_reason).'</p></div>';
				}

				echo '<div class="support-wp-notice support-wp-notice-info"><p>';
					echo sprintf(
						esc_html__('Total for %1$s: %2$s', 'support-wp'),
						'<code>'.esc_html($rel === '' ? $root_label : $root_label.'/'.$rel).'</code>',
						'<strong>'.esc_html($this->format_bytes($total)).'</strong>'
					);
				echo '</p></div>';

				// breadcrumb
				echo '<p>';
					echo '<a href="'.esc_url(remove_query_arg('storage_path').'#support-wp-tab-storage_usage').'"><strong>'.esc_html($root_label).'</strong></a>';
					if($rel !== '')
					{
						$acc = '';
						foreach(explode('/', $rel) as $part)
						{
							$acc = ($acc === '') ? $part : $acc.'/'.$part;
							echo ' <span>/</span> ';
							echo '<a href="'.esc_url(add_query_arg('storage_path', $acc).'#support-wp-tab-storage_usage').'">'.esc_html($part).'</a>';
						}
					}
				echo '</p>';

				echo '<table class="widefat striped rounded">';
					echo '<thead>';
						echo '<tr>';
							echo '<th style="width:40px"><strong>#</strong></th>';
							echo '<th><strong>'.esc_html__('Name', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Type', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Size', 'support-wp').'</strong></th>';
							echo '<th style="width:180px"><strong>'.esc_html__('Share', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Contents', 'support-wp').'</strong></th>';
							echo '<th><strong>'.esc_html__('Actions', 'support-wp').'</strong></th>';
						echo '</tr>';
					echo '</thead>';
					echo '<tbody>';

						if(empty($entries))
						{
							echo '<tr><td colspan="7">'.esc_html__('This directory is empty or not readable.', 'support-wp').'</td></tr>';
						}
						else
						{
							$i = 1;
							foreach($entries as $entry)
							{
								$share = ($total > 0) ? (int) round($entry['bytes'] / $total * 100) : 0;
								$is_openable_dir = ($entry['type'] === 'dir' && !$entry['is_link']);

								echo '<tr>';
									echo '<td>'.esc_html($i).'</td>';

									echo '<td>';
										if($is_openable_dir)
										{
											echo '<a href="'.esc_url(add_query_arg('storage_path', $entry['rel']).'#support-wp-tab-storage_usage').'"><strong>'.esc_html($entry['name']).'</strong></a>';
										}
										else
										{
											echo esc_html($entry['name']);
										}
										if($entry['is_link']) { echo ' <span class="support-wp-tag">'.esc_html__('symlink', 'support-wp').'</span>'; }
									echo '</td>';

									echo '<td>'.($entry['type'] === 'dir' ? esc_html__('Folder', 'support-wp') : esc_html__('File', 'support-wp')).'</td>';

									echo '<td>'.$this->size_tag($entry['bytes']).'</td>';

									echo '<td>';
										echo '<span style="display:inline-block;width:90px;height:8px;background:#e0e0e0;border-radius:4px;overflow:hidden;vertical-align:middle;">';
											echo '<span style="display:block;height:100%;width:'.esc_attr(max(1, min(100, $share))).'%;background:#3858e9;"></span>';
										echo '</span> '.esc_html($share).'%';
									echo '</td>';

									echo '<td>';
										if($is_openable_dir)
										{
											echo esc_html(sprintf(
												/* translators: %s: number of files */
												__('%s files', 'support-wp'),
												number_format_i18n($entry['files'])
											));
											if($entry['dirs'] > 0)
											{
												echo ', '.esc_html(sprintf(
													/* translators: %s: number of folders */
													__('%s folders', 'support-wp'),
													number_format_i18n($entry['dirs'])
												));
											}
											if($entry['truncated'])
											{
												echo ' <span class="support-wp-tag support-wp-tag-orange">'.esc_html__('partial scan', 'support-wp').'</span>';
											}
										}
										else
										{
											echo '&dash;';
										}
									echo '</td>';

									echo '<td>';
										$this->render_row_actions($entry, $can_modify, $can_zip, $download_nonce);
									echo '</td>';
								echo '</tr>';
								$i++;
							}
						}

					echo '</tbody>';
				echo '</table>';

				if($list_truncated)
				{
					echo '<div class="support-wp-notice support-wp-notice-warning">'.sprintf(
						/* translators: %s: number of rows */
						esc_html__('Only the %s largest items in this directory are shown.', 'support-wp'),
						esc_html(number_format_i18n(self::MAX_LIST))
					).'</div>';
				}

			echo '</div>';

		echo '</div>';
	}

	private function render_row_actions($entry, $can_modify, $can_zip, $download_nonce)
	{
		global $supportWpHelper;

		$item = ['support_wp_storage_item' => (string) $entry['rel']];
		$is_protected = $this->is_protected($entry['abs']);

		echo '<div class="support-wp-settings-buttons support-wp-settings-buttons-no-margin">';

			// symlinks are never followed, so there is nothing to download behind one
			$downloadable = !$entry['is_link'] && ($entry['type'] === 'file' || ($can_zip && !$entry['truncated'] && $entry['bytes'] <= self::ZIP_MAX_BYTES));
			if($downloadable)
			{
				$download_url = add_query_arg([
					'action' => 'support_wp_storage_download',
					'support_wp_storage_item' => rawurlencode($entry['rel']),
					'_support_wp_nonce' => $download_nonce,
				], admin_url('admin-ajax.php'));

				echo '<a class="button button-small" href="'.esc_url($download_url).'">'.($entry['type'] === 'dir' ? esc_html__('Download ZIP', 'support-wp') : esc_html__('Download', 'support-wp')).'</a>';
			}

			if($can_modify && $this->is_editable_file($entry['abs']))
			{
				$supportWpHelper->modal_trigger_button(esc_html__('Edit', 'support-wp'), 'support_wp_storage_edit', 'support_wp_storage_edit', 'button button-small', $item, true);
			}

			if($can_modify && !$is_protected)
			{
				$supportWpHelper->modal_trigger_button(esc_html__('Rename', 'support-wp'), 'support_wp_storage_rename', 'support_wp_storage_rename', 'button button-small', $item);
				$supportWpHelper->modal_trigger_button(esc_html__('Delete', 'support-wp'), 'support_wp_storage_delete', 'support_wp_storage_delete', 'button button-small', $item);
			}

			if($can_modify && $is_protected)
			{
				echo '<span class="support-wp-tag">'.esc_html__('protected', 'support-wp').'</span>';
			}

		echo '</div>';
	}

	/* ============================================================
	 * Filesystem helpers
	 * ============================================================ */

	private function content_root()
	{
		$root = realpath(WP_CONTENT_DIR);

		return ($root !== false) ? $root : WP_CONTENT_DIR;
	}

	/**
	 * Top directory of the file browser: ABSPATH, or wp-content when it has
	 * been moved outside of ABSPATH (it would not be reachable otherwise).
	 */
	private function storage_root()
	{
		if($this->storage_root !== null) { return $this->storage_root; }

		$content = $this->content_root();

		$root = realpath(ABSPATH);
		if($root === false) { $root = rtrim(ABSPATH, '/\\'); }

		$inside = (strpos($this->normalize_path($content).'/', $this->normalize_path($root).'/') === 0);

		$this->storage_root = $inside ? $root : $content;

		return $this->storage_root;
	}

	// Name shown for the root in the breadcrumb and in paths (e.g. "public_html").
	private function root_label()
	{
		$label = wp_basename($this->storage_root());

		return ($label !== '') ? $label : '/';
	}

	/**
	 * Resolve a user supplied relative path to an absolute directory that is
	 * guaranteed to sit inside the root. Any invalid or out-of-bounds input
	 * falls back to the root.
	 */
	private function resolve_path($relative)
	{
		$dir = $this->resolve_dir($relative);

		return ($dir !== false) ? $dir : $this->storage_root();
	}

	/**
	 * Strict variant of resolve_path(): the absolute (realpath) directory for
	 * $relative, or false when it does not exist or leaves the root. An
	 * empty $relative is the root itself.
	 */
	private function resolve_dir($relative)
	{
		$root = $this->storage_root();

		$relative = str_replace('\\', '/', (string) $relative);
		$relative = trim($relative, '/');

		if($relative === '') { return $root; }

		if(in_array('..', explode('/', $relative), true)) { return false; }

		$candidate = realpath($root.'/'.$relative);
		if($candidate === false || !is_dir($candidate))
		{
			return false;
		}

		if($candidate !== $root && strpos($candidate, $root.DIRECTORY_SEPARATOR) !== 0)
		{
			return false;
		}

		return $candidate;
	}

	/**
	 * Absolute path of an existing file, folder or symlink below the root,
	 * or false. Only the parent directory is resolved via realpath(), the
	 * last segment is kept as-is so a symlink stays the link itself (renaming
	 * or deleting it must never touch its target).
	 */
	private function resolve_item($relative)
	{
		$relative = trim(str_replace('\\', '/', (string) $relative), '/');
		if($relative === '') { return false; }

		$pos = strrpos($relative, '/');
		$parent_rel = ($pos === false) ? '' : substr($relative, 0, $pos);
		$name = ($pos === false) ? $relative : substr($relative, $pos + 1);

		if(!$this->is_valid_name($name)) { return false; }

		$parent = $this->resolve_dir($parent_rel);
		if($parent === false) { return false; }

		$full = $parent.DIRECTORY_SEPARATOR.$name;
		if(!file_exists($full) && !is_link($full)) { return false; }

		return $full;
	}

	private function relative_path($absolute)
	{
		$root = $this->storage_root();

		if($absolute === $root) { return ''; }

		$rel = ltrim(substr($absolute, strlen($root)), '/\\');

		return str_replace('\\', '/', $rel);
	}

	// A single path segment as typed by the user (new folder, rename, upload).
	private function is_valid_name($name)
	{
		$name = (string) $name;

		if($name === '' || $name === '.' || $name === '..') { return false; }
		if(strlen($name) > 255) { return false; }
		if(strpbrk($name, '/\\') !== false) { return false; }
		if(preg_match('/[\x00-\x1F\x7F]/', $name)) { return false; }

		return true;
	}

	/**
	 * Immediate children of $path, directories sized recursively, sorted by
	 * size descending.
	 */
	private function list_entries($path)
	{
		$entries = [];

		$dh = @opendir($path);
		if($dh === false) { return $entries; }

		while(($name = readdir($dh)) !== false)
		{
			if($name === '.' || $name === '..') { continue; }

			$full = $path.DIRECTORY_SEPARATOR.$name;
			$is_link = is_link($full);

			if(is_dir($full))
			{
				$size = ($is_link)
					? ['bytes' => 0, 'files' => 0, 'dirs' => 0, 'truncated' => false]
					: $this->directory_size($full);

				$entries[] = [
					'name' => $name,
					'type' => 'dir',
					'is_link' => $is_link,
					'bytes' => $size['bytes'],
					'files' => $size['files'],
					'dirs' => $size['dirs'],
					'truncated' => $size['truncated'],
					'rel' => $this->relative_path($full),
					'abs' => $full,
				];
			}
			else
			{
				$entries[] = [
					'name' => $name,
					'type' => 'file',
					'is_link' => $is_link,
					'bytes' => $is_link ? 0 : (int) @filesize($full),
					'files' => 0,
					'dirs' => 0,
					'truncated' => false,
					'rel' => $this->relative_path($full),
					'abs' => $full,
				];
			}
		}
		closedir($dh);

		usort($entries, function($a, $b) { return $b['bytes'] <=> $a['bytes']; });

		return $entries;
	}

	private function directory_size($path)
	{
		$key = $this->size_cache_key($path);

		$cached = get_transient($key);
		if(is_array($cached)) { return $cached; }

		$result = $this->scan_directory_size($path);
		set_transient($key, $result, self::CACHE_TTL);

		return $result;
	}

	private function size_cache_key($path)
	{
		return 'support_wp_storage_'.$this->cache_version().'_'.md5($path);
	}

	private function scan_directory_size($path)
	{
		$bytes = 0;
		$files = 0;
		$dirs = 0;
		$truncated = false;

		try
		{
			$flags = FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO;

			$directory = new RecursiveDirectoryIterator($path, $flags);

			// never descend into symlinked directories
			$filter = new RecursiveCallbackFilterIterator($directory, function($current) {
				return !$current->isLink();
			});

			$iterator = new RecursiveIteratorIterator(
				$filter,
				RecursiveIteratorIterator::SELF_FIRST,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		}
		catch(Exception $e)
		{
			return ['bytes' => 0, 'files' => 0, 'dirs' => 0, 'truncated' => false];
		}

		$count = 0;
		foreach($iterator as $item)
		{
			$count++;
			if($count > self::MAX_ENTRIES) { $truncated = true; break; }

			try
			{
				if($item->isDir())
				{
					$dirs++;
				}
				else if($item->isFile())
				{
					$files++;
					$bytes += (int) $item->getSize();
				}
			}
			catch(Exception $e)
			{
				// unreadable entry – ignore it
			}
		}

		return ['bytes' => $bytes, 'files' => $files, 'dirs' => $dirs, 'truncated' => $truncated];
	}

	/* ============================================================
	 * Permissions / protection
	 * ============================================================ */

	private function load_filesystem_api()
	{
		if(!function_exists('get_filesystem_method'))
		{
			require_once rtrim(ABSPATH, '/').'/wp-admin/includes/file.php';
		}
	}

	private function is_filesystem_direct()
	{
		if($this->filesystem_direct === null)
		{
			$this->load_filesystem_api();
			$this->filesystem_direct = (get_filesystem_method([], $this->content_root()) === 'direct');
		}

		return $this->filesystem_direct;
	}

	// Why upload/delete/rename/edit are unavailable ('' = they are available).
	private function modify_unavailable_reason()
	{
		if(!$this->is_filesystem_direct())
		{
			return __('Uploading, creating, renaming, editing and deleting files is not available because WordPress cannot write to wp-content directly on this host (it would need FTP/SSH credentials).', 'support-wp');
		}

		return '';
	}

	private function can_modify()
	{
		return $this->is_filesystem_direct();
	}

	// Initialized WP_Filesystem (direct method, see can_modify()).
	private function filesystem()
	{
		$this->load_filesystem_api();

		WP_Filesystem();

		global $wp_filesystem;

		return $wp_filesystem;
	}

	/**
	 * Folders that must never be deleted or renamed, each in its literal and
	 * its realpath() form (so a symlinked plugins/ folder is covered too).
	 */
	private function protected_paths()
	{
		if($this->protected_paths !== null) { return $this->protected_paths; }

		$root = $this->storage_root();
		$content = $this->content_root();
		$abspath = rtrim(ABSPATH, '/\\');

		$paths = [$root, $abspath, $content, WP_CONTENT_DIR];

		foreach(['plugins', 'themes', 'uploads', 'mu-plugins', 'languages'] as $dir)
		{
			$paths[] = $content.DIRECTORY_SEPARATOR.$dir;
		}

		// core folders and the bootstrap files a request runs through
		foreach(['wp-admin', 'wp-includes', 'index.php', 'wp-config.php', 'wp-load.php', 'wp-settings.php', 'wp-blog-header.php'] as $entry)
		{
			$paths[] = $abspath.DIRECTORY_SEPARATOR.$entry;
		}

		$uploads = wp_upload_dir(null, false);

		$paths[] = WP_PLUGIN_DIR;
		$paths[] = WPMU_PLUGIN_DIR;
		$paths[] = get_theme_root();
		$paths[] = get_stylesheet_directory();
		$paths[] = get_template_directory();
		$paths[] = SUPPORT_WP_DIR;
		if(!empty($uploads['basedir'])) { $paths[] = $uploads['basedir']; }

		$normalized = [];
		foreach($paths as $path)
		{
			$normalized[] = $this->normalize_path($path);

			$real = realpath($path);
			if($real !== false) { $normalized[] = $this->normalize_path($real); }
		}

		$this->protected_paths = array_unique($normalized);

		return $this->protected_paths;
	}

	/**
	 * Core folders whose whole content is protected as well (wp-admin,
	 * wp-includes): they are only ever changed by core updates.
	 */
	private function locked_trees()
	{
		if($this->locked_trees !== null) { return $this->locked_trees; }

		$this->locked_trees = [];

		foreach(['wp-admin', 'wp-includes'] as $dir)
		{
			$path = rtrim(ABSPATH, '/\\').DIRECTORY_SEPARATOR.$dir;

			$this->locked_trees[] = $this->normalize_path($path);

			$real = realpath($path);
			if($real !== false) { $this->locked_trees[] = $this->normalize_path($real); }
		}

		$this->locked_trees = array_unique($this->locked_trees);

		return $this->locked_trees;
	}

	/**
	 * True when $absolute is a protected entry, contains one (deleting or
	 * renaming a parent would take the protected entry with it) or sits
	 * below wp-admin / wp-includes.
	 */
	private function is_protected($absolute)
	{
		$candidates = [$this->normalize_path($absolute)];

		// a real folder is also compared by its resolved path; a symlink only
		// by its own path - removing the link leaves its target untouched
		if(!is_link($absolute))
		{
			$real = realpath($absolute);
			if($real !== false) { $candidates[] = $this->normalize_path($real); }
		}

		foreach($this->protected_paths() as $protected)
		{
			foreach($candidates as $candidate)
			{
				if($protected === $candidate || strpos($protected, $candidate.'/') === 0)
				{
					return true;
				}
			}
		}

		// the parent is compared by its resolved path, so a symlink below
		// wp-admin is locked too while its target elsewhere is not
		$parent = realpath(dirname($absolute));
		$parent = $this->normalize_path(($parent !== false) ? $parent : dirname($absolute));

		foreach($this->locked_trees() as $locked)
		{
			if($parent === $locked || strpos($parent, $locked.'/') === 0)
			{
				return true;
			}
		}

		return false;
	}

	private function normalize_path($path)
	{
		$path = rtrim(str_replace('\\', '/', (string) $path), '/');

		// Windows paths are case-insensitive
		if(DIRECTORY_SEPARATOR === '\\') { $path = strtolower($path); }

		return $path;
	}

	private function is_editable_file($absolute)
	{
		if(is_link($absolute) || !is_file($absolute) || !is_readable($absolute)) { return false; }

		$extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
		if(!in_array($extension, self::EDITABLE_EXTENSIONS, true)) { return false; }

		return ((int) @filesize($absolute) <= self::EDIT_MAX_BYTES);
	}

	/**
	 * Drops the cached recursive size of $absolute and of every directory
	 * above it up to the root, so the listings reflect a change right away
	 * without invalidating the whole cache.
	 */
	private function forget_sizes($absolute)
	{
		$root = $this->storage_root();
		$path = $absolute;

		while(strlen($path) >= strlen($root))
		{
			delete_transient($this->size_cache_key($path));

			if($path === $root) { break; }

			$parent = dirname($path);
			if($parent === $path) { break; }
			$path = $parent;
		}
	}

	private function request_item()
	{
		return isset($_REQUEST['support_wp_storage_item']) ? (string) wp_unslash($_REQUEST['support_wp_storage_item']) : '';
	}

	private function display_path($absolute)
	{
		$rel = $this->relative_path($absolute);

		return ($rel === '') ? $this->root_label() : $this->root_label().'/'.$rel;
	}

	// Ends a modal form step with an error notice (no further step).
	private function modal_error($title, $message)
	{
		global $supportWpHelper;

		echo '<h2>'.esc_html($title).'</h2>';
		echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($message).'</div>';
		$supportWpHelper->modal_die(ob_get_clean());
	}

	/* ============================================================
	 * Formatting
	 * ============================================================ */

	private function format_bytes($bytes, $decimals = 1)
	{
		$units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
		$i = 0;
		$value = (float) $bytes;

		while($value >= 1024 && $i < count($units) - 1)
		{
			$value /= 1024;
			$i++;
		}

		return round($value, ($i === 0) ? 0 : $decimals).' '.$units[$i];
	}

	private function size_tag($bytes)
	{
		$formatted = esc_html($this->format_bytes($bytes));

		if($bytes >= 1024 * 1024 * 1024)
		{
			return '<span class="support-wp-tag support-wp-tag-red">'.$formatted.'</span>';
		}

		if($bytes >= 100 * 1024 * 1024)
		{
			return '<span class="support-wp-tag support-wp-tag-orange">'.$formatted.'</span>';
		}

		return '<span class="support-wp-tag">'.$formatted.'</span>';
	}

	/* ============================================================
	 * Cache invalidation
	 * ============================================================ */

	private function cache_version()
	{
		return (int) get_option('support_wp_storage_cache_version', 0);
	}

	private function flush_cache()
	{
		update_option('support_wp_storage_cache_version', $this->cache_version() + 1);
	}

	function wp_ajax_support_wp_storage_flush_cache()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_storage_flush_cache', true);

		ob_start();

		if($supportWpHelper->modal_is_submit())
		{
			$this->flush_cache();

			echo '<h2>'.esc_html__('Storage Usage', 'support-wp').'</h2>';
			echo '<div class="support-wp-notice support-wp-notice-success">'.esc_html__('The storage size cache has been cleared.', 'support-wp').'</div>';
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
		}

		echo '<h2>'.esc_html__('Storage Usage', 'support-wp').'</h2>';
		echo '<p>'.esc_html__('This clears the cached directory sizes so they are recalculated on the next view.', 'support-wp').'</p>';
		$supportWpHelper->modal_form_open('support_wp_storage_flush_cache', 'support_wp_storage_flush_cache');
		$supportWpHelper->modal_form_buttons(esc_html__('Recalculate (clear cache)', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/* ============================================================
	 * Upload
	 * ============================================================ */

	// Form step: file picker (multiple) for the directory currently shown.
	// Submit step: moves every uploaded file into that directory. The form is
	// sent as multipart FormData by settings.js because it holds a file input;
	// data-support-wp-max-bytes/-files let the JS stop an oversized request
	// before PHP silently drops it (an over-post_max_size request arrives with
	// an empty $_POST, i.e. without nonce).
	function wp_ajax_support_wp_storage_upload()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_storage_upload', true);

		$title = __('Upload files', 'support-wp');

		ob_start();

		if(!$this->can_modify()) { $this->modal_error($title, $this->modify_unavailable_reason()); }

		$dir = $this->resolve_dir(isset($_REQUEST['storage_path']) ? wp_unslash($_REQUEST['storage_path']) : '');
		if($dir === false) { $this->modal_error($title, __('This folder no longer exists.', 'support-wp')); }
		if(!wp_is_writable($dir)) { $this->modal_error($title, __('This folder is not writable.', 'support-wp')); }

		if($supportWpHelper->modal_is_submit())
		{
			$overwrite = !empty($_POST['support_wp_storage_overwrite']);
			$files = $this->uploaded_files('support_wp_storage_files');

			$uploaded = [];
			$errors = [];

			if(empty($files))
			{
				$errors[] = __('No file was uploaded.', 'support-wp');
			}

			$filesystem = $this->filesystem();

			foreach($files as $file)
			{
				// $_FILES is not slashed by wp_magic_quotes()
				$name = wp_basename($file['name']);

				if((int) $file['error'] !== UPLOAD_ERR_OK)
				{
					$errors[] = $name.': '.$this->upload_error_message((int) $file['error']);
					continue;
				}

				if(!$this->is_valid_name($name) || !is_uploaded_file($file['tmp_name']))
				{
					$errors[] = $name.': '.__('Invalid file name.', 'support-wp');
					continue;
				}

				$target = $dir.DIRECTORY_SEPARATOR.$name;

				if(is_link($target) || is_dir($target))
				{
					$errors[] = $name.': '.__('A folder or symlink with this name already exists.', 'support-wp');
					continue;
				}

				if(file_exists($target) && !$overwrite)
				{
					$errors[] = $name.': '.__('A file with this name already exists (enable "Overwrite existing files" to replace it).', 'support-wp');
					continue;
				}

				if(!@move_uploaded_file($file['tmp_name'], $target))
				{
					$errors[] = $name.': '.__('The file could not be saved.', 'support-wp');
					continue;
				}

				$filesystem->chmod($target, FS_CHMOD_FILE);
				$uploaded[] = $name;
			}

			$this->forget_sizes($dir);

			echo '<h2>'.esc_html($title).'</h2>';
			if(!empty($uploaded))
			{
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(
					/* translators: 1: number of files, 2: folder */
					esc_html__('%1$s file(s) uploaded to %2$s.', 'support-wp'),
					esc_html(number_format_i18n(count($uploaded))),
					'<code>'.esc_html($this->display_path($dir)).'</code>'
				).'</div>';
			}
			foreach($errors as $error)
			{
				echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>';
			}
			$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
		}

		$max_bytes = (int) wp_max_upload_size();
		$max_files = (int) ini_get('max_file_uploads');

		echo '<h2>'.esc_html($title).'</h2>';
		echo '<p>'.sprintf(esc_html__('Target folder: %s', 'support-wp'), '<code>'.esc_html($this->display_path($dir)).'</code>').'</p>';

		$supportWpHelper->modal_form_open('support_wp_storage_upload', 'support_wp_storage_upload', [
			'storage_path' => $this->relative_path($dir),
		]);

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_storage_files">'.esc_html__('Files', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="file" id="support_wp_storage_files" name="support_wp_storage_files[]" multiple required'
						.' data-support-wp-max-bytes="'.esc_attr($max_bytes).'"'
						.' data-support-wp-max-files="'.esc_attr($max_files).'"'
						.' data-support-wp-limit-text="'.esc_attr(sprintf(
							/* translators: 1: max upload size, 2: max number of files */
							__('The selection exceeds the upload limit of this server (%1$s in total, %2$s files at once).', 'support-wp'),
							$this->format_bytes($max_bytes),
							number_format_i18n($max_files)
						)).'">';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.esc_html(sprintf(
					/* translators: 1: max upload size, 2: max number of files */
					__('All file types are allowed. Upload limit of this server: %1$s in total, up to %2$s files at once.', 'support-wp'),
					$this->format_bytes($max_bytes),
					number_format_i18n($max_files)
				)).'</span></div>';
			echo '</div>';

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_storage_overwrite">'.esc_html__('Overwrite existing files', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="checkbox" id="support_wp_storage_overwrite" name="support_wp_storage_overwrite" value="1">';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description"></span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Upload', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	// $_FILES[$key] (a name="$key[]" multiple input) as a list of per-file arrays.
	private function uploaded_files($key)
	{
		if(!isset($_FILES[$key]) || !is_array($_FILES[$key]['name']))
		{
			return [];
		}

		$files = [];
		foreach($_FILES[$key]['name'] as $index => $name)
		{
			if($name === '' && (int) $_FILES[$key]['error'][$index] === UPLOAD_ERR_NO_FILE) { continue; }

			$files[] = [
				'name' => (string) $name,
				'tmp_name' => (string) $_FILES[$key]['tmp_name'][$index],
				'error' => (int) $_FILES[$key]['error'][$index],
			];
		}

		return $files;
	}

	private function upload_error_message($code)
	{
		switch($code)
		{
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return __('The file exceeds the maximum upload size of this server.', 'support-wp');
			case UPLOAD_ERR_PARTIAL:
				return __('The file was only partially uploaded.', 'support-wp');
			case UPLOAD_ERR_NO_TMP_DIR:
				return __('Missing a temporary folder.', 'support-wp');
			case UPLOAD_ERR_CANT_WRITE:
				return __('Failed to write file to disk.', 'support-wp');
			default:
				return __('The file could not be uploaded.', 'support-wp');
		}
	}

	/* ============================================================
	 * New folder / rename
	 * ============================================================ */

	function wp_ajax_support_wp_storage_create_folder()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_storage_create_folder', true);

		$title = __('New folder', 'support-wp');

		ob_start();

		if(!$this->can_modify()) { $this->modal_error($title, $this->modify_unavailable_reason()); }

		$dir = $this->resolve_dir(isset($_REQUEST['storage_path']) ? wp_unslash($_REQUEST['storage_path']) : '');
		if($dir === false) { $this->modal_error($title, __('This folder no longer exists.', 'support-wp')); }

		$name = isset($_POST['support_wp_storage_name']) ? trim((string) wp_unslash($_POST['support_wp_storage_name'])) : '';
		$error = '';

		if($supportWpHelper->modal_is_submit())
		{
			$target = $dir.DIRECTORY_SEPARATOR.$name;

			if(!$this->is_valid_name($name))
			{
				$error = __('Please enter a valid name (no slashes or control characters).', 'support-wp');
			}
			else if(file_exists($target) || is_link($target))
			{
				$error = __('An item with this name already exists.', 'support-wp');
			}
			else if(!$this->filesystem()->mkdir($target, FS_CHMOD_DIR))
			{
				$error = __('The folder could not be created.', 'support-wp');
			}
			else
			{
				$this->forget_sizes($dir);

				echo '<h2>'.esc_html($title).'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(
					esc_html__('The folder %s has been created.', 'support-wp'),
					'<code>'.esc_html($this->display_path($target)).'</code>'
				).'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
			}
		}

		echo '<h2>'.esc_html($title).'</h2>';
		if($error !== '') { echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>'; }
		echo '<p>'.sprintf(esc_html__('Parent folder: %s', 'support-wp'), '<code>'.esc_html($this->display_path($dir)).'</code>').'</p>';

		$supportWpHelper->modal_form_open('support_wp_storage_create_folder', 'support_wp_storage_create_folder', [
			'storage_path' => $this->relative_path($dir),
		]);
			$this->render_name_field(__('Folder name', 'support-wp'), $name);
		$supportWpHelper->modal_form_buttons(esc_html__('Create folder', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	function wp_ajax_support_wp_storage_rename()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_storage_rename', true);

		$title = __('Rename', 'support-wp');

		ob_start();

		if(!$this->can_modify()) { $this->modal_error($title, $this->modify_unavailable_reason()); }

		$item = $this->resolve_item($this->request_item());
		if($item === false) { $this->modal_error($title, __('This item no longer exists.', 'support-wp')); }
		if($this->is_protected($item)) { $this->modal_error($title, __('This item is protected and cannot be renamed.', 'support-wp')); }

		$old_name = wp_basename($item);
		$name = isset($_POST['support_wp_storage_name']) ? trim((string) wp_unslash($_POST['support_wp_storage_name'])) : $old_name;
		$error = '';

		if($supportWpHelper->modal_is_submit())
		{
			$target = dirname($item).DIRECTORY_SEPARATOR.$name;

			if(!$this->is_valid_name($name))
			{
				$error = __('Please enter a valid name (no slashes or control characters).', 'support-wp');
			}
			else if($name === $old_name)
			{
				$error = __('Please enter a different name.', 'support-wp');
			}
			else if((file_exists($target) || is_link($target)) && !$this->is_same_entry($item, $target))
			{
				$error = __('An item with this name already exists.', 'support-wp');
			}
			// plain rename(): WP_Filesystem::move() refuses case-only renames on
			// case-insensitive filesystems and would copy instead of move a symlink
			else if(!@rename($item, $target))
			{
				$error = __('The item could not be renamed.', 'support-wp');
			}
			else
			{
				$this->forget_sizes($item);

				echo '<h2>'.esc_html($title).'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(
					esc_html__('%1$s has been renamed to %2$s.', 'support-wp'),
					'<code>'.esc_html($old_name).'</code>',
					'<code>'.esc_html($name).'</code>'
				).'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
			}
		}

		echo '<h2>'.esc_html($title).'</h2>';
		if($error !== '') { echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>'; }
		echo '<p><code>'.esc_html($this->display_path($item)).'</code></p>';

		$supportWpHelper->modal_form_open('support_wp_storage_rename', 'support_wp_storage_rename', [
			'support_wp_storage_item' => $this->relative_path($item),
		]);
			$this->render_name_field(__('New name', 'support-wp'), $name);
		$supportWpHelper->modal_form_buttons(esc_html__('Rename', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	// True when $target is just a case variant of $item on a case-insensitive
	// filesystem (a case-only rename), i.e. both names point to the same entry.
	private function is_same_entry($item, $target)
	{
		if(strtolower(wp_basename($item)) !== strtolower(wp_basename($target))) { return false; }

		$item_stat = @lstat($item);
		$target_stat = @lstat($target);
		if($item_stat === false || $target_stat === false) { return false; }

		// Windows may report inode 0 - there, case variants are always the same entry
		if(DIRECTORY_SEPARATOR === '\\' && (int) $item_stat['ino'] === 0) { return true; }

		return $item_stat['dev'] === $target_stat['dev'] && $item_stat['ino'] === $target_stat['ino'];
	}

	private function render_name_field($label, $value)
	{
		echo '<div class="support-wp-settings-item">';
			echo '<div class="support-wp-settings-item-label">';
				echo '<label class="support-wp-label" for="support_wp_storage_name">'.esc_html($label).'</label>';
			echo '</div>';
			echo '<div class="support-wp-settings-item-input">';
				echo '<input type="text" id="support_wp_storage_name" name="support_wp_storage_name" value="'.esc_attr($value).'" required>';
			echo '</div>';
			echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description"></span></div>';
		echo '</div>';
	}

	/* ============================================================
	 * Delete
	 * ============================================================ */

	// Files and symlinks are removed in one step. Folders need the folder name
	// typed as confirmation and are then removed recursively, DELETE_BATCH
	// entries per request: as long as something is left, the submit step
	// re-emits its form with the _support_wp_autocontinue marker (see
	// settings.js modalRequest()) plus the running count, so a huge folder is
	// deleted over several short requests with a progress bar instead of one
	// request running into a timeout.
	function wp_ajax_support_wp_storage_delete()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_storage_delete', true);

		$title = __('Delete', 'support-wp');

		ob_start();

		if(!$this->can_modify()) { $this->modal_error($title, $this->modify_unavailable_reason()); }

		$item = $this->resolve_item($this->request_item());
		if($item === false) { $this->modal_error($title, __('This item no longer exists.', 'support-wp')); }
		if($this->is_protected($item)) { $this->modal_error($title, __('This item is protected and cannot be deleted.', 'support-wp')); }

		$name = wp_basename($item);
		$is_folder = is_dir($item) && !is_link($item);
		$hidden = ['support_wp_storage_item' => $this->relative_path($item)];
		$error = '';

		if($supportWpHelper->modal_is_submit())
		{
			$confirm = isset($_POST['support_wp_storage_confirm']) ? trim((string) wp_unslash($_POST['support_wp_storage_confirm'])) : '';

			if(!$is_folder)
			{
				if(!$this->remove_entry($item))
				{
					$this->modal_error($title, __('The item could not be deleted.', 'support-wp'));
				}

				$this->forget_sizes(dirname($item));

				echo '<h2>'.esc_html($title).'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(
					esc_html__('%s has been deleted.', 'support-wp'),
					'<code>'.esc_html($this->display_path($item)).'</code>'
				).'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
			}

			if($confirm !== $name)
			{
				$error = __('The folder name you entered does not match.', 'support-wp');
			}
			else
			{
				$target = isset($_POST['support_wp_storage_target']) ? (int) $_POST['support_wp_storage_target'] : 0;
				$deleted_before = isset($_POST['support_wp_storage_deleted']) ? (int) $_POST['support_wp_storage_deleted'] : 0;

				$budget = self::DELETE_BATCH;
				$deleted = 0;
				$done = $this->delete_tree_batch($item, $budget, $deleted);
				$deleted_total = $deleted_before + $deleted;

				$this->forget_sizes(dirname($item));

				if($done)
				{
					echo '<h2>'.esc_html($title).'</h2>';
					echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(
						/* translators: 1: folder, 2: number of entries */
						esc_html__('The folder %1$s has been deleted (%2$s entries).', 'support-wp'),
						'<code>'.esc_html($this->display_path($item)).'</code>',
						esc_html(number_format_i18n($deleted_total))
					).'</div>';
					$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
				}

				// nothing could be removed in this whole batch (permissions) -
				// stop instead of auto-continuing forever
				if($deleted === 0)
				{
					echo '<h2>'.esc_html($title).'</h2>';
					echo '<div class="support-wp-notice support-wp-notice-error">'.sprintf(
						/* translators: 1: folder, 2: number of entries */
						esc_html__('The folder %1$s could not be deleted completely, some entries are not writable (%2$s entries deleted).', 'support-wp'),
						'<code>'.esc_html($this->display_path($item)).'</code>',
						esc_html(number_format_i18n($deleted_total))
					).'</div>';
					$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
				}

				$percent = $target > 0 ? min(99, (int) floor(($deleted_total / $target) * 100)) : 0;

				echo '<h2>'.esc_html($title).'</h2>';
				echo '<div class="support-wp-progress"><div class="support-wp-progress-bar" style="width:'.esc_attr($percent).'%"></div></div>';
				echo '<p class="support-wp-progress-label">'.sprintf(
					/* translators: 1: percent, 2: entries deleted, 3: entries total */
					esc_html__('Deleting&hellip; %1$s%% complete (%2$s of %3$s entries deleted).', 'support-wp'),
					esc_html($percent),
					esc_html(number_format_i18n($deleted_total)),
					esc_html(number_format_i18n(max($target, $deleted_total)))
				).'</p>';

				$supportWpHelper->modal_form_open('support_wp_storage_delete', 'support_wp_storage_delete', array_merge($hidden, [
					'support_wp_storage_confirm' => $name,
					'support_wp_storage_target' => $target,
					'support_wp_storage_deleted' => $deleted_total,
				]));
				echo '<input type="hidden" name="_support_wp_autocontinue" value="1">';
				$supportWpHelper->modal_form_buttons(esc_html__('Continue deleting', 'support-wp'));

				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
			}
		}

		echo '<h2>'.esc_html($title).'</h2>';
		if($error !== '') { echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>'; }

		if(!$is_folder)
		{
			echo '<p>'.sprintf(
				esc_html__('Do you really want to permanently delete %s?', 'support-wp'),
				'<code>'.esc_html($this->display_path($item)).'</code>'
			).'</p>';
			if(is_link($item))
			{
				echo '<p>'.esc_html__('Only the symlink itself is removed, its target is not touched.', 'support-wp').'</p>';
			}

			$supportWpHelper->modal_form_open('support_wp_storage_delete', 'support_wp_storage_delete', $hidden);
			$supportWpHelper->modal_form_buttons(esc_html__('Delete', 'support-wp'));

			$supportWpHelper->modal_die(ob_get_clean());
		}

		$size = $this->directory_size($item);
		$target = $size['files'] + $size['dirs'] + 1;

		echo '<div class="support-wp-notice support-wp-notice-warning">'.sprintf(
			/* translators: 1: folder, 2: size, 3: number of files, 4: number of folders */
			esc_html__('The folder %1$s and everything in it (%2$s, %3$s files, %4$s folders) will be permanently deleted. This cannot be undone.', 'support-wp'),
			'<code>'.esc_html($this->display_path($item)).'</code>',
			esc_html($this->format_bytes($size['bytes'])),
			esc_html(number_format_i18n($size['files'])),
			esc_html(number_format_i18n($size['dirs']))
		).'</div>';

		$supportWpHelper->modal_form_open('support_wp_storage_delete', 'support_wp_storage_delete', array_merge($hidden, [
			'support_wp_storage_target' => $target,
		]));

			echo '<div class="support-wp-settings-item">';
				echo '<div class="support-wp-settings-item-label">';
					echo '<label class="support-wp-label" for="support_wp_storage_confirm">'.esc_html__('Confirmation', 'support-wp').'</label>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-input">';
					echo '<input type="text" id="support_wp_storage_confirm" name="support_wp_storage_confirm" value="" autocomplete="off" required>';
				echo '</div>';
				echo '<div class="support-wp-settings-item-extra"><span class="support-wp-description">'.sprintf(
					esc_html__('Type the folder name %s to confirm.', 'support-wp'),
					'<code>'.esc_html($name).'</code>'
				).'</span></div>';
			echo '</div>';

		$supportWpHelper->modal_form_buttons(esc_html__('Delete folder', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	/**
	 * Deletes $dir depth-first, attempting at most $budget entries (failed
	 * attempts count too, so one batch always terminates). Symlinks are
	 * unlinked, never followed. $deleted counts the entries actually removed.
	 * Returns true once $dir itself is gone.
	 */
	private function delete_tree_batch($dir, &$budget, &$deleted)
	{
		$dh = @opendir($dir);
		if($dh === false) { return false; }

		$names = [];
		while(($name = readdir($dh)) !== false)
		{
			if($name !== '.' && $name !== '..') { $names[] = $name; }
		}
		closedir($dh);

		foreach($names as $name)
		{
			if($budget <= 0) { return false; }

			$path = $dir.DIRECTORY_SEPARATOR.$name;

			if(is_dir($path) && !is_link($path))
			{
				$this->delete_tree_batch($path, $budget, $deleted);
				continue;
			}

			$budget--;
			if($this->remove_entry($path)) { $deleted++; }
		}

		if(@rmdir($dir))
		{
			$deleted++;
			return true;
		}

		return false;
	}

	// Removes a file, a symlink (file or directory link) or an empty folder.
	private function remove_entry($path)
	{
		if(is_link($path))
		{
			// a directory symlink/junction needs rmdir() on Windows
			return @unlink($path) || @rmdir($path);
		}

		if(is_dir($path)) { return @rmdir($path); }

		return @unlink($path);
	}

	/* ============================================================
	 * Edit
	 * ============================================================ */

	// Text editor for the extensions in EDITABLE_EXTENSIONS (UTF-8, at most
	// EDIT_MAX_BYTES). A hash of the content as opened is carried along, so a
	// file changed in the meantime is not silently overwritten, and PHP code
	// is syntax checked (token_get_all(TOKEN_PARSE)) before it is written,
	// since a broken file could take the site down.
	function wp_ajax_support_wp_storage_edit()
	{
		global $supportWpHelper;
		$supportWpHelper->modal_guard('support_wp_storage_edit', true);

		$title = __('Edit file', 'support-wp');

		ob_start();

		if(!$this->can_modify()) { $this->modal_error($title, $this->modify_unavailable_reason()); }

		$item = $this->resolve_item($this->request_item());
		if($item === false) { $this->modal_error($title, __('This item no longer exists.', 'support-wp')); }
		if(!$this->is_editable_file($item)) { $this->modal_error($title, __('This file cannot be edited here.', 'support-wp')); }

		$current = (string) @file_get_contents($item);
		if(strpos($current, "\0") !== false || !$this->is_utf8($current))
		{
			$this->modal_error($title, __('This file is not a UTF-8 text file and cannot be edited here.', 'support-wp'));
		}

		$is_php = (strtolower(pathinfo($item, PATHINFO_EXTENSION)) === 'php');
		$content = $current;
		$hash = md5($current);
		$error = '';

		if($supportWpHelper->modal_is_submit())
		{
			$content = isset($_POST['support_wp_storage_content']) ? (string) wp_unslash($_POST['support_wp_storage_content']) : '';
			$opened_hash = isset($_POST['support_wp_storage_hash']) ? sanitize_key(wp_unslash($_POST['support_wp_storage_hash'])) : '';

			// browsers submit textarea line breaks as CRLF - keep LF files LF
			if(strpos($current, "\r\n") === false)
			{
				$content = str_replace("\r\n", "\n", $content);
			}

			if(!is_writable($item))
			{
				$error = __('This file is not writable.', 'support-wp');
			}
			else if($opened_hash !== $hash)
			{
				$error = __('The file has been changed by someone else since you opened it. Your version is shown below; save again to overwrite the file.', 'support-wp');
			}
			else if(strlen($content) > self::EDIT_MAX_BYTES)
			{
				$error = __('The content is too large.', 'support-wp');
			}
			else if($is_php && ($syntax_error = $this->php_syntax_error($content)) !== '')
			{
				$error = sprintf(__('The file was not saved because of a PHP syntax error: %s', 'support-wp'), $syntax_error);
			}
			else if(!$this->write_file($item, $content))
			{
				$error = __('The file could not be saved.', 'support-wp');
			}
			else
			{
				if($is_php && function_exists('opcache_invalidate')) { @opcache_invalidate($item, true); }

				clearstatcache(true, $item);
				$this->forget_sizes(dirname($item));

				echo '<h2>'.esc_html($title).'</h2>';
				echo '<div class="support-wp-notice support-wp-notice-success">'.sprintf(
					esc_html__('%s has been saved.', 'support-wp'),
					'<code>'.esc_html($this->display_path($item)).'</code>'
				).'</div>';
				$supportWpHelper->modal_finish(ob_get_clean(), '#support-wp-tab-storage_usage');
			}
		}

		echo '<h2>'.esc_html($title).'</h2>';
		echo '<p><code>'.esc_html($this->display_path($item)).'</code></p>';
		if($error !== '') { echo '<div class="support-wp-notice support-wp-notice-error">'.esc_html($error).'</div>'; }
		if($is_php)
		{
			echo '<div class="support-wp-notice support-wp-notice-warning">'.esc_html__('Careful: this is PHP code that runs on your site. The syntax is checked before saving, but a logic error can still break the site. Make sure you have FTP/SSH access to undo a change.', 'support-wp').'</div>';
		}

		$supportWpHelper->modal_form_open('support_wp_storage_edit', 'support_wp_storage_edit', [
			'support_wp_storage_item' => $this->relative_path($item),
			'support_wp_storage_hash' => $hash,
		]);
			echo '<textarea name="support_wp_storage_content" rows="25" spellcheck="false" wrap="off" style="width:100%;font-family:Consolas,Monaco,monospace;font-size:12px;tab-size:4;">'.esc_textarea($content).'</textarea>';
		$supportWpHelper->modal_form_buttons(esc_html__('Save', 'support-wp'));

		$supportWpHelper->modal_die(ob_get_clean());
	}

	// Overwrites an existing file, keeping its permissions.
	private function write_file($path, $content)
	{
		$filesystem = $this->filesystem();

		$mode = @fileperms($path);
		$mode = ($mode !== false) ? ($mode & 0777) : FS_CHMOD_FILE;

		return $filesystem->put_contents($path, $content, $mode);
	}

	private function is_utf8($string)
	{
		if($string === '') { return true; }

		return function_exists('mb_check_encoding') ? mb_check_encoding($string, 'UTF-8') : (bool) preg_match('//u', $string);
	}

	// '' when $code parses, otherwise the parser message incl. line number.
	private function php_syntax_error($code)
	{
		try
		{
			token_get_all($code, TOKEN_PARSE);
		}
		catch(\ParseError $e)
		{
			return sprintf(
				/* translators: 1: parser message, 2: line number */
				__('%1$s on line %2$s', 'support-wp'),
				$e->getMessage(),
				$e->getLine()
			);
		}

		return '';
	}

	/* ============================================================
	 * Download
	 * ============================================================ */

	// Streams a file as-is or a folder as a temporary ZIP archive. Reached via
	// a plain GET link (admin-ajax.php), so errors end in a wp_die() page.
	function wp_ajax_support_wp_storage_download()
	{
		global $supportWpHelper;

		if(!current_user_can($supportWpHelper->required_capability(true))
			|| !isset($_GET['_support_wp_nonce'])
			|| !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_support_wp_nonce'])), 'support_wp_storage_download'))
		{
			wp_die(esc_html__('This action could not be completed. Please reload the page and try again.', 'support-wp'), '', ['response' => 403]);
		}

		$item = $this->resolve_item($this->request_item());
		if($item === false || is_link($item))
		{
			wp_die(esc_html__('This item no longer exists.', 'support-wp'), '', ['response' => 404]);
		}

		@set_time_limit(0);

		if(is_file($item))
		{
			if(!is_readable($item))
			{
				wp_die(esc_html__('This file is not readable.', 'support-wp'), '', ['response' => 403]);
			}

			$this->send_file($item, wp_basename($item), 'application/octet-stream');
			exit;
		}

		if(!class_exists('ZipArchive'))
		{
			wp_die(esc_html__('ZIP downloads need the PHP extension "zip", which is not available on this server.', 'support-wp'));
		}

		$size = $this->scan_directory_size($item);
		if($size['truncated'] || $size['bytes'] > self::ZIP_MAX_BYTES)
		{
			wp_die(esc_html(sprintf(
				__('This folder is too large to be downloaded as a ZIP archive (limit: %s).', 'support-wp'),
				$this->format_bytes(self::ZIP_MAX_BYTES)
			)));
		}

		$this->load_filesystem_api();
		$zip_file = wp_tempnam('support-wp-storage.zip');

		$zip = new ZipArchive();
		if($zip->open($zip_file, ZipArchive::OVERWRITE) !== true)
		{
			@unlink($zip_file);
			wp_die(esc_html__('The ZIP archive could not be created.', 'support-wp'));
		}

		$base = wp_basename($item);
		$zip->addEmptyDir($base);
		$this->zip_add_directory($zip, $item, $base);
		$zip->close();

		$this->send_file($zip_file, $base.'.zip', 'application/zip');
		@unlink($zip_file);
		exit;
	}

	private function zip_add_directory($zip, $dir, $prefix)
	{
		$dh = @opendir($dir);
		if($dh === false) { return; }

		while(($name = readdir($dh)) !== false)
		{
			if($name === '.' || $name === '..') { continue; }

			$path = $dir.DIRECTORY_SEPARATOR.$name;

			// symlinks are never followed (see scan_directory_size())
			if(is_link($path)) { continue; }

			if(is_dir($path))
			{
				$zip->addEmptyDir($prefix.'/'.$name);
				$this->zip_add_directory($zip, $path, $prefix.'/'.$name);
			}
			else if(is_readable($path))
			{
				$zip->addFile($path, $prefix.'/'.$name);
			}
		}
		closedir($dh);
	}

	private function send_file($path, $filename, $content_type)
	{
		while(ob_get_level() > 0) { ob_end_clean(); }

		$ascii_name = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $filename);

		nocache_headers();
		header('Content-Type: '.$content_type);
		header('Content-Disposition: attachment; filename="'.$ascii_name.'"; filename*=UTF-8\'\''.rawurlencode($filename));
		header('Content-Length: '.(string) filesize($path));
		header('X-Content-Type-Options: nosniff');

		readfile($path);
	}
}
