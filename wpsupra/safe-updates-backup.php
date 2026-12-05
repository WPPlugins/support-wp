<?php

if (!defined('ABSPATH')) { exit; }

/**
 * Backups of an update run, kept on the site only.
 *
 * Each run has its own folder in uploads/support-wp-backups/<random>/:
 *
 * - manifest.json: what was backed up and how far export or restore got.
 * - database-00001.sql.gz, ...: the database export in parts. Every
 *   statement is one line ending in ";". `zcat database-*.sql.gz | mysql`
 *   imports it by hand.
 * - items/*.zip: the files of each plugin, theme or core before its update.
 *
 * Export and restore run in steps of a few seconds each, so large databases
 * do not hit time limits. A step only becomes part of the backup once the
 * manifest lists it: a step that dies half way is simply repeated.
 *
 * A restore imports into temporary tables (swr_<table>) and swaps all
 * tables in a single RENAME TABLE at the end, so the site keeps working on
 * the current data until the restore is complete.
 *
 * The newest KEEP_RUNS run folders are kept, older ones are deleted when a
 * new export starts.
 *
 * The panel can name tables (without prefix) the export leaves out, e.g.
 * search indexes and logs. A restore keeps them as they are on the site.
 */
class SUPPORT_WP_SAFE_UPDATES_BACKUP {

    const DIR_OPTION = 'support_wp_safe_updates_dir';
    const KEEP_RUNS = 2;

    // Uncompressed SQL per part file
    const PART_MAX_BYTES = 16 * MB_IN_BYTES;
    const ROWS_PER_SELECT = 500;
    // Stays well below max_allowed_packet (4 MB on older MySQL)
    const INSERT_MAX_BYTES = MB_IN_BYTES;

    const STEP_BUDGET_DEFAULT = 20;
    const STEP_BUDGET_MAX = 50;

    const RESTORE_PREFIX = 'swr_';
    const OLD_PREFIX = 'swo_';

    /* Folders and manifest */

    /**
     * The backup folder, created with its protection on first use. Its name
     * is random so it cannot be guessed on servers that ignore .htaccess.
     */
    public static function base_dir() {
        $name = get_site_option(self::DIR_OPTION);
        if (!is_string($name) || !preg_match('/^[a-z0-9]{24}$/', $name)) {
            $name = strtolower(wp_generate_password(24, false, false));
            update_site_option(self::DIR_OPTION, $name);
        }

        $uploads = self::uploads_basedir();
        if ($uploads === '') {
            return new WP_Error('backup_dir', 'The uploads folder is unknown', ['status' => 500]);
        }

        $parent = $uploads . '/support-wp-backups';
        $dir = $parent . '/' . $name;

        foreach ([$parent, $dir] as $path) {
            if (!is_dir($path) && !wp_mkdir_p($path)) {
                return new WP_Error('backup_dir', 'The backup folder could not be created', ['status' => 500]);
            }
            self::protect_dir($path);
        }

        return $dir;
    }

    // Uploads of the main site, also when called on a subsite
    private static function uploads_basedir() {
        $switched = is_multisite() && !is_main_site();
        if ($switched) {
            switch_to_blog(get_main_site_id());
        }

        $uploads = wp_upload_dir(null, false);

        if ($switched) {
            restore_current_blog();
        }

        return untrailingslashit((string) ($uploads['basedir'] ?? ''));
    }

    private static function protect_dir($path) {
        $files = [
            '.htaccess'  => "Require all denied\nDeny from all\n",
            'index.php'  => "<?php\n// Silence is golden.\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
        ];

        foreach ($files as $file => $content) {
            if (!file_exists($path . '/' . $file)) {
                @file_put_contents($path . '/' . $file, $content);
            }
        }
    }

    public static function run_dir($run_id, $create = false) {
        $base = self::base_dir();
        if (is_wp_error($base)) {
            return $base;
        }

        $dir = $base . '/' . $run_id;

        if (!is_dir($dir)) {
            if (!$create) {
                return new WP_Error('backup_not_found', 'There is no backup of this run', ['status' => 404]);
            }
            if (!wp_mkdir_p($dir . '/items')) {
                return new WP_Error('backup_dir', 'The backup folder could not be created', ['status' => 500]);
            }
            self::protect_dir($dir);
            self::protect_dir($dir . '/items');
        }

        return $dir;
    }

    public static function read_manifest($run_id) {
        $dir = self::run_dir($run_id);
        if (is_wp_error($dir)) {
            return $dir;
        }

        $manifest = file_exists($dir . '/manifest.json')
            ? json_decode((string) file_get_contents($dir . '/manifest.json'), true)
            : null;

        return is_array($manifest) ? $manifest : self::new_manifest($run_id);
    }

    private static function new_manifest($run_id) {
        return [
            'run_id'     => $run_id,
            'created_at' => time(),
            'database'   => ['status' => 'none'],
            'restore'    => ['status' => 'none'],
            'items'      => [],
        ];
    }

    // Written to a temporary file first, so a broken request never leaves half a manifest
    public static function write_manifest($run_id, array $manifest) {
        $dir = self::run_dir($run_id, true);
        if (is_wp_error($dir)) {
            return $dir;
        }

        $tmp = $dir . '/manifest.json.' . wp_generate_password(8, false, false);
        if (file_put_contents($tmp, wp_json_encode($manifest)) === false || !@rename($tmp, $dir . '/manifest.json')) {
            @unlink($tmp);
            return new WP_Error('backup_manifest', 'The backup manifest could not be written', ['status' => 500]);
        }

        return true;
    }

    /**
     * Deletes all run folders except the newest KEEP_RUNS. The given run
     * counts as the newest.
     */
    public static function enforce_retention($current_run_id) {
        $base = self::base_dir();
        if (is_wp_error($base)) {
            return;
        }

        $runs = [];
        foreach ((array) glob($base . '/*', GLOB_ONLYDIR) as $dir) {
            $run_id = basename($dir);
            if ($run_id === $current_run_id) {
                continue;
            }

            $manifest = file_exists($dir . '/manifest.json') ? json_decode((string) file_get_contents($dir . '/manifest.json'), true) : null;
            $runs[$run_id] = (int) ($manifest['created_at'] ?? filemtime($dir));
        }

        arsort($runs);

        foreach (array_slice(array_keys($runs), self::KEEP_RUNS - 1) as $run_id) {
            self::remove_path($base . '/' . $run_id);
        }
    }

    public static function delete_run($run_id) {
        $dir = self::run_dir($run_id);
        if (is_wp_error($dir)) {
            return $dir->get_error_code() === 'backup_not_found' ? ['deleted' => false] : $dir;
        }

        self::remove_path($dir);

        return ['deleted' => true];
    }

    public static function status($run_id) {
        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        return [
            'run_id'   => $run_id,
            'database' => self::database_payload($manifest),
            'restore'  => self::restore_payload($manifest),
            'items'    => array_values(array_map(function ($item) {
                unset($item['zip']);
                return $item;
            }, $manifest['items'])),
        ];
    }

    public static function remove_path($path) {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($path);
    }

    private static function step_deadline($budget) {
        $budget = is_numeric($budget) ? (int) $budget : self::STEP_BUDGET_DEFAULT;
        $budget = max(1, min(self::STEP_BUDGET_MAX, $budget));

        @set_time_limit($budget + 60);

        return microtime(true) + $budget;
    }

    /* Database export */

    public static function export_start($run_id, $skip_tables = []) {
        global $wpdb;

        $dir = self::run_dir($run_id, true);
        if (is_wp_error($dir)) {
            return $dir;
        }

        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        // A started or finished export of this run is kept
        if (in_array($manifest['database']['status'] ?? 'none', ['running', 'done'], true)) {
            return ['database' => self::database_payload($manifest)];
        }

        if (!function_exists('gzopen')) {
            return new WP_Error('backup_gzip', 'PHP zlib is not available', ['status' => 409]);
        }

        $skip = [];
        foreach ((array) $skip_tables as $name) {
            if (is_string($name) && preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name)) {
                $skip[$name] = true;
            }
        }

        $tables = self::list_tables();
        if (!$tables) {
            return new WP_Error('backup_tables', 'No tables found for prefix ' . $wpdb->base_prefix, ['status' => 500]);
        }

        $skipped = [];
        foreach ($tables as $index => $table) {
            if (isset($skip[self::unprefixed_name($table['name'])])) {
                $skipped[] = ['name' => $table['name'], 'rows_estimate' => $table['rows_estimate'], 'bytes' => $table['bytes']];
                unset($tables[$index]);
            }
        }
        $tables = array_values($tables);

        $manifest['database'] = [
            'status'      => 'running',
            'started_at'  => time(),
            'finished_at' => null,
            'charset'     => $wpdb->charset ?: 'utf8mb4',
            'tables'      => $tables,
            'skipped'     => $skipped,
            'table_index' => 0,
            'cursor'      => null,
            'parts'       => [],
            'rows'        => 0,
            'bytes'       => 0,
            'error'       => null,
        ];

        self::enforce_retention($run_id);

        $written = self::write_manifest($run_id, $manifest);
        if (is_wp_error($written)) {
            return $written;
        }

        return ['database' => self::database_payload($manifest)];
    }

    /**
     * Exports as many rows as fit into the step budget. Each step writes
     * new part files; the manifest lists them only at the end of the step.
     */
    public static function export_step($run_id, $budget = null) {
        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        $db = &$manifest['database'];
        if (($db['status'] ?? 'none') !== 'running') {
            return ['database' => self::database_payload($manifest)];
        }

        $deadline = self::step_deadline($budget);
        $dir = self::run_dir($run_id);
        $part = null;

        try {
            while ($db['table_index'] < count($db['tables'])) {
                if ($part === null) {
                    $part = self::open_part($dir, $db);
                }

                $table = &$db['tables'][$db['table_index']];

                if ($db['cursor'] === null) {
                    self::write_part($part, $db, self::table_header($table['name']));
                    $db['cursor'] = ['last_key' => null, 'offset' => 0];
                }

                $rows = self::fetch_rows($table, $db['cursor']);

                if (!$rows) {
                    $table['done'] = true;
                    unset($table);
                    $db['table_index']++;
                    $db['cursor'] = null;
                } else {
                    foreach (self::insert_statements($table, $rows) as $statement) {
                        self::write_part($part, $db, $statement);
                    }

                    $db['rows'] += count($rows);
                    $db['cursor']['offset'] += count($rows);
                    if ($table['key'] !== null) {
                        $db['cursor']['last_key'] = end($rows)[$table['key']];
                    }
                    unset($table);
                }

                if ($part['bytes'] >= self::PART_MAX_BYTES) {
                    self::close_part($part, $db);
                    $part = null;
                }

                if (microtime(true) >= $deadline) {
                    break;
                }
            }

            if ($db['table_index'] >= count($db['tables'])) {
                if ($part === null) {
                    $part = self::open_part($dir, $db);
                }
                self::write_part($part, $db, "SET foreign_key_checks = 1;\n");
                self::close_part($part, $db);
                $part = null;

                $db['status'] = 'done';
                $db['finished_at'] = time();
            } elseif ($part !== null) {
                self::close_part($part, $db);
                $part = null;
            }
        } catch (Throwable $e) {
            if ($part !== null) {
                @gzclose($part['handle']);
            }

            // The manifest on disk still points to the last complete step;
            // only a failure that repeats needs the panel to give up
            return new WP_Error('backup_export_failed', $e->getMessage(), ['status' => 500]);
        }

        unset($db);

        $written = self::write_manifest($run_id, $manifest);
        if (is_wp_error($written)) {
            return $written;
        }

        return ['database' => self::database_payload($manifest)];
    }

    private static function database_payload($manifest) {
        $db = $manifest['database'] ?? ['status' => 'none'];

        if (($db['status'] ?? 'none') === 'none') {
            return ['status' => 'none'];
        }

        return [
            'status'        => $db['status'],
            'started_at'    => gmdate('c', (int) $db['started_at']),
            'finished_at'   => $db['finished_at'] ? gmdate('c', (int) $db['finished_at']) : null,
            'tables'        => count($db['tables']),
            'tables_done'   => (int) $db['table_index'],
            'rows'          => (int) $db['rows'],
            'rows_estimate' => array_sum(array_column($db['tables'], 'rows_estimate')),
            'parts'         => count($db['parts']),
            'bytes'         => (int) $db['bytes'],
            'skipped_tables' => count($db['skipped'] ?? []),
            'skipped_bytes' => array_sum(array_column($db['skipped'] ?? [], 'bytes')),
            'error'         => $db['error'] ?? null,
        ];
    }

    /**
     * Name of a table without the prefix of the site or of a site of the
     * network (wp_, wp_2_), as in the table definitions of the panel.
     */
    public static function unprefixed_name($name) {
        global $wpdb;

        $prefix = $wpdb->base_prefix;
        if (!str_starts_with($name, $prefix)) {
            return $name;
        }

        $rest = substr($name, strlen($prefix));
        if (is_multisite() && preg_match('/^\d+_(.+)$/', $rest, $match)) {
            return $match[1];
        }

        return $rest;
    }

    /**
     * This site's tables (all sites of a network): name, primary key for
     * paging, binary columns and estimated rows.
     */
    private static function list_tables() {
        global $wpdb;

        $prefix = $wpdb->base_prefix;
        $rows = $wpdb->get_results("SHOW FULL TABLES", ARRAY_N);
        $estimates = $wpdb->get_results($wpdb->prepare(
            "SELECT table_name AS name, table_rows AS estimate, data_length + index_length AS bytes FROM information_schema.TABLES WHERE table_schema = %s",
            DB_NAME
        ), OBJECT_K);

        $tables = [];
        foreach ((array) $rows as $row) {
            $name = (string) $row[0];
            $type = (string) ($row[1] ?? 'BASE TABLE');

            if ($type !== 'BASE TABLE' || !str_starts_with($name, $prefix)
                || str_starts_with($name, self::RESTORE_PREFIX) || str_starts_with($name, self::OLD_PREFIX)) {
                continue;
            }

            $columns = $wpdb->get_results($wpdb->prepare("SHOW COLUMNS FROM %i", $name), ARRAY_A);
            $binary = [];
            $types = [];
            foreach ((array) $columns as $column) {
                $types[$column['Field']] = strtolower($column['Type']);
                if (preg_match('/blob|binary|^bit/', strtolower($column['Type']))) {
                    $binary[] = $column['Field'];
                }
            }

            $unique = self::unique_key($name, $types);

            // Fast paging only for a single integer key
            $key = count($unique) === 1 && preg_match('/int/', $types[$unique[0]] ?? '') ? $unique[0] : null;

            $tables[] = [
                'name'          => $name,
                'key'           => $key,
                'order'         => $unique,
                'binary'        => $binary,
                'rows_estimate' => (int) ($estimates[$name]->estimate ?? 0),
                'bytes'         => (int) ($estimates[$name]->bytes ?? 0),
                'done'          => false,
            ];
        }

        return $tables;
    }

    /**
     * Columns that identify each row of the table: the primary key, else a
     * unique index whose columns are all NOT NULL (a unique index allows
     * several NULLs). A single integer column is preferred, it pages fast.
     * [] if there is none.
     */
    private static function unique_key($name, array $types) {
        global $wpdb;

        $indexes = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare("SHOW KEYS FROM %i", $name), ARRAY_A) as $row) {
            if ((int) $row['Non_unique'] !== 0) {
                continue;
            }
            $index = &$indexes[$row['Key_name']];
            $index['columns'][(int) $row['Seq_in_index']] = $row['Column_name'];
            $index['nullable'] = !empty($index['nullable']) || $row['Null'] === 'YES';
            unset($index);
        }

        if (isset($indexes['PRIMARY'])) {
            ksort($indexes['PRIMARY']['columns']);
            return array_values($indexes['PRIMARY']['columns']);
        }

        // Fewest columns wins, a single integer column before all others
        $rank = function ($columns) use ($types) {
            return count($columns) === 1 && preg_match('/int/', $types[$columns[0]] ?? '') ? 0 : count($columns);
        };

        $best = [];
        foreach ($indexes as $index) {
            if ($index['nullable']) {
                continue;
            }
            ksort($index['columns']);
            $columns = array_values($index['columns']);
            if (!$best || $rank($columns) < $rank($best)) {
                $best = $columns;
            }
        }

        return $best;
    }

    private static function fetch_rows($table, $cursor) {
        global $wpdb;

        $name = self::quote_identifier($table['name']);

        if ($table['key'] !== null) {
            $key = self::quote_identifier($table['key']);
            $where = $cursor['last_key'] === null ? '' : $wpdb->prepare(" WHERE $key > %d", $cursor['last_key']);
            $sql = "SELECT * FROM $name$where ORDER BY $key LIMIT " . self::ROWS_PER_SELECT;
        } else {
            $order = $table['order'] ? ' ORDER BY ' . implode(', ', array_map([self::class, 'quote_identifier'], $table['order'])) : '';
            $sql = "SELECT * FROM $name$order LIMIT " . self::ROWS_PER_SELECT . ' OFFSET ' . (int) $cursor['offset'];
        }

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new Exception('Reading ' . $table['name'] . ' failed: ' . $wpdb->last_error);
        }

        return (array) $rows;
    }

    private static function table_header($name) {
        global $wpdb;

        $row = $wpdb->get_row("SHOW CREATE TABLE " . self::quote_identifier($name), ARRAY_N);
        if (!$row || empty($row[1])) {
            throw new Exception('Reading the structure of ' . $name . ' failed: ' . $wpdb->last_error);
        }

        // One statement per line
        $create = preg_replace('/\s*\R\s*/', ' ', $row[1]);

        return 'DROP TABLE IF EXISTS ' . self::quote_identifier($name) . ";\n" . $create . ";\n";
    }

    // INSERT statements for the rows, each one line and at most INSERT_MAX_BYTES
    private static function insert_statements($table, $rows) {
        $binary = array_flip($table['binary']);
        $prefix = 'INSERT INTO ' . self::quote_identifier($table['name']) . ' VALUES ';
        $statements = [];
        $values = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $encoded = [];
            foreach ($row as $column => $value) {
                if ($value === null) {
                    $encoded[] = 'NULL';
                } elseif (isset($binary[$column])) {
                    $encoded[] = $value === '' ? "''" : '0x' . bin2hex($value);
                } else {
                    $encoded[] = "'" . self::escape($value) . "'";
                }
            }

            $tuple = '(' . implode(',', $encoded) . ')';

            if ($values && $bytes + strlen($tuple) > self::INSERT_MAX_BYTES) {
                $statements[] = $prefix . implode(',', $values) . ";\n";
                $values = [];
                $bytes = 0;
            }

            $values[] = $tuple;
            $bytes += strlen($tuple) + 1;
        }

        if ($values) {
            $statements[] = $prefix . implode(',', $values) . ";\n";
        }

        return $statements;
    }

    private static function escape($value) {
        global $wpdb;

        // _real_escape() adds WordPress' placeholder escape for %, which must not end up in the dump
        return $wpdb->remove_placeholder_escape($wpdb->_real_escape((string) $value));
    }

    private static function quote_identifier($name) {
        return '`' . str_replace('`', '``', (string) $name) . '`';
    }

    private static function open_part($dir, &$db) {
        $file = sprintf('database-%05d.sql.gz', count($db['parts']) + 1);
        $handle = gzopen($dir . '/' . $file, 'wb6');

        if (!$handle) {
            throw new Exception('The backup file could not be opened');
        }

        $part = ['file' => $file, 'handle' => $handle, 'bytes' => 0];

        if (!$db['parts']) {
            $header = "-- Support WP database export\n"
                . "SET NAMES " . preg_replace('/[^a-z0-9_]/i', '', $db['charset']) . ";\n"
                . "SET foreign_key_checks = 0;\n"
                . "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n";
            self::write_part($part, $db, $header);
        }

        return $part;
    }

    private static function write_part(&$part, &$db, $data) {
        if (gzwrite($part['handle'], $data) === false) {
            throw new Exception('Writing the backup file failed (disk full?)');
        }

        $part['bytes'] += strlen($data);
    }

    private static function close_part($part, &$db) {
        if (!gzclose($part['handle'])) {
            throw new Exception('Closing the backup file failed (disk full?)');
        }

        $db['parts'][] = $part['file'];
        $db['bytes'] += $part['bytes'];
    }

    /* Database restore */

    public static function restore_start($run_id) {
        global $wpdb;

        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        if (($manifest['database']['status'] ?? 'none') !== 'done') {
            return new WP_Error('backup_incomplete', 'The database export of this run is not complete', ['status' => 409]);
        }

        if (($manifest['restore']['status'] ?? 'none') === 'running') {
            return ['restore' => self::restore_payload($manifest)];
        }

        foreach ($manifest['database']['tables'] as $table) {
            if (strlen(self::RESTORE_PREFIX . $table['name']) > 64) {
                return new WP_Error('backup_table_name', 'Table name too long for a restore: ' . $table['name'], ['status' => 409]);
            }
        }

        // Leftovers of an earlier restore that did not finish
        foreach ($manifest['database']['tables'] as $table) {
            $wpdb->query('DROP TABLE IF EXISTS ' . self::quote_identifier(self::RESTORE_PREFIX . $table['name']));
        }

        $manifest['restore'] = [
            'status'      => 'running',
            'started_at'  => time(),
            'finished_at' => null,
            'part_index'   => 0,
            'line'         => 0,
            'statements'   => 0,
            'foreign_keys' => [],
            'warnings'     => [],
            'error'        => null,
        ];

        $written = self::write_manifest($run_id, $manifest);
        if (is_wp_error($written)) {
            return $written;
        }

        return ['restore' => self::restore_payload($manifest)];
    }

    /**
     * Imports statements into the temporary tables until the step budget is
     * used up. After the last part, all tables are swapped at once.
     */
    public static function restore_step($run_id, $budget = null) {
        global $wpdb;

        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        $restore = &$manifest['restore'];
        if (($restore['status'] ?? 'none') !== 'running') {
            return ['restore' => self::restore_payload($manifest)];
        }

        $deadline = self::step_deadline($budget);
        $dir = self::run_dir($run_id);
        $parts = $manifest['database']['parts'];

        $wpdb->query('SET foreign_key_checks = 0');
        $wpdb->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");

        $error = null;

        while ($restore['part_index'] < count($parts) && $error === null && microtime(true) < $deadline) {
            $handle = gzopen($dir . '/' . $parts[$restore['part_index']], 'rb');
            if (!$handle) {
                $error = 'The backup file ' . $parts[$restore['part_index']] . ' could not be opened';
                break;
            }

            // Statements done in an earlier step
            for ($i = 0; $i < $restore['line'] && !gzeof($handle); $i++) {
                gzgets($handle);
            }

            while (!gzeof($handle)) {
                $line = gzgets($handle);
                if ($line === false) {
                    break;
                }

                $statement = rtrim($line, "\r\n");
                $restore['line']++;

                if ($statement === '' || str_starts_with($statement, '-- ')) {
                    continue;
                }

                $statement = self::restore_statement($statement, $restore);
                if (is_wp_error($statement)) {
                    $error = 'Line ' . $restore['line'] . ' of ' . $parts[$restore['part_index']] . ': ' . $statement->get_error_message();
                    break;
                }
                if ($statement === null) {
                    continue;
                }

                $wpdb->check_current_query = false;
                if ($wpdb->query($statement) === false) {
                    $error = 'Line ' . $restore['line'] . ' of ' . $parts[$restore['part_index']] . ': ' . $wpdb->last_error;
                    break;
                }

                $restore['statements']++;

                if (microtime(true) >= $deadline) {
                    break;
                }
            }

            $finished = gzeof($handle);
            gzclose($handle);

            if ($error === null && $finished) {
                $restore['part_index']++;
                $restore['line'] = 0;
            }
        }

        if ($error === null && $restore['part_index'] >= count($parts)) {
            $swapped = self::swap_tables($manifest['database']['tables'], $restore['foreign_keys']);
            if (is_wp_error($swapped)) {
                $error = $swapped->get_error_message();
            } else {
                $restore['status'] = 'done';
                $restore['finished_at'] = time();
                $restore['warnings'] = $swapped['warnings'];
            }
        }

        if ($error !== null) {
            $restore['status'] = 'failed';
            $restore['error'] = $error;
        }

        unset($restore);

        $written = self::write_manifest($run_id, $manifest);
        if (is_wp_error($written)) {
            return $written;
        }

        return ['restore' => self::restore_payload($manifest)];
    }

    /**
     * Points a statement of the export at the temporary table. Session
     * settings are set by the restore itself.
     *
     * Foreign keys are left out of the temporary tables: their constraint
     * names would clash with the current tables, and they would follow the
     * current tables when those are renamed. They are added again after the
     * swap.
     */
    private static function restore_statement($statement, &$restore) {
        if (str_starts_with($statement, 'SET ')) {
            return null;
        }

        if (!preg_match('/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `((?:[^`]|``)+)`/', $statement, $match)) {
            return new WP_Error('backup_restore', 'Unexpected statement in the backup: ' . substr($statement, 0, 80));
        }

        $table = str_replace('``', '`', $match[2]);
        $statement = $match[1] . ' ' . self::quote_identifier(self::RESTORE_PREFIX . $table) . substr($statement, strlen($match[0]));

        if ($match[1] === 'CREATE TABLE') {
            $statement = preg_replace_callback(
                '/,\s*(CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY \([^)]*\) REFERENCES `(?:[^`]|``)+` \([^)]*\)(?: ON (?:DELETE|UPDATE) (?:RESTRICT|CASCADE|SET NULL|NO ACTION|SET DEFAULT))*)/',
                function ($m) use (&$restore, $table) {
                    // Keyed, so a statement repeated after a broken step adds it once
                    $restore['foreign_keys'][md5($table . ' ' . $m[1])] = ['table' => $table, 'clause' => $m[1]];
                    return '';
                },
                $statement
            );
        }

        return $statement;
    }

    /**
     * Swaps the restored tables in with one RENAME TABLE, which MySQL runs
     * atomically. Tables that exist now but not in the backup stay as they
     * are. The connection to the panel, the run lock and the backup folder
     * keep their current values.
     */
    private static function swap_tables($tables, $foreign_keys) {
        global $wpdb;

        // Connection of the network, stored on the main site (SUPPORT_WP_AUTH::on_main_site())
        $keep_connection = SUPPORT_WP_AUTH::get_stored();
        $keep_site_options = [
            SUPPORT_WP_SAFE_UPDATES::LOCK_OPTION => get_site_option(SUPPORT_WP_SAFE_UPDATES::LOCK_OPTION),
            self::DIR_OPTION                    => get_site_option(self::DIR_OPTION),
        ];

        $existing = array_flip((array) $wpdb->get_col('SHOW TABLES'));

        $renames = [];
        foreach ($tables as $table) {
            $name = $table['name'];

            if (!isset($existing[self::RESTORE_PREFIX . $name])) {
                return new WP_Error('backup_restore', 'Restored table missing: ' . $name);
            }

            if (isset($existing[$name])) {
                $wpdb->query('DROP TABLE IF EXISTS ' . self::quote_identifier(self::OLD_PREFIX . $name));
                $renames[] = self::quote_identifier($name) . ' TO ' . self::quote_identifier(self::OLD_PREFIX . $name);
            }
            $renames[] = self::quote_identifier(self::RESTORE_PREFIX . $name) . ' TO ' . self::quote_identifier($name);
        }

        if ($wpdb->query('RENAME TABLE ' . implode(', ', $renames)) === false) {
            return new WP_Error('backup_restore', 'Swapping the tables failed: ' . $wpdb->last_error);
        }

        foreach ($tables as $table) {
            $wpdb->query('DROP TABLE IF EXISTS ' . self::quote_identifier(self::OLD_PREFIX . $table['name']));
        }

        // The constraint names are free again now that the old tables are gone
        $warnings = [];
        foreach ((array) $foreign_keys as $foreign_key) {
            if ($wpdb->query('ALTER TABLE ' . self::quote_identifier($foreign_key['table']) . ' ADD ' . $foreign_key['clause']) === false) {
                $warnings[] = 'Foreign key on ' . $foreign_key['table'] . ' not restored: ' . $wpdb->last_error;
            }
        }

        wp_cache_flush();

        $keep_connection === false ? SUPPORT_WP_AUTH::forget() : SUPPORT_WP_AUTH::store($keep_connection);
        foreach ($keep_site_options as $option => $value) {
            $value === false ? delete_site_option($option) : update_site_option($option, $value);
        }

        return ['warnings' => $warnings];
    }

    private static function restore_payload($manifest) {
        $restore = $manifest['restore'] ?? ['status' => 'none'];

        if (($restore['status'] ?? 'none') === 'none') {
            return ['status' => 'none'];
        }

        return [
            'status'      => $restore['status'],
            'started_at'  => gmdate('c', (int) $restore['started_at']),
            'finished_at' => $restore['finished_at'] ? gmdate('c', (int) $restore['finished_at']) : null,
            'parts'       => count($manifest['database']['parts'] ?? []),
            'parts_done'  => (int) $restore['part_index'],
            'statements'  => (int) $restore['statements'],
            'warnings'    => $restore['warnings'] ?? [],
            'error'       => $restore['error'] ?? null,
        ];
    }

    /* Item files */

    /**
     * Zips the files of an item before its update. A second call in the same
     * run keeps the first backup: it holds the version before the run.
     */
    public static function backup_item($run_id, $item, $from_version, $was_active, $network_active) {
        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            $manifest = self::new_manifest($run_id);
        }

        $key = $item['type'] . ':' . $item['slug'];
        if (isset($manifest['items'][$key])) {
            return $manifest['items'][$key];
        }

        if (!class_exists('ZipArchive')) {
            return new WP_Error('backup_zip', 'PHP ZipArchive is not available', ['status' => 409]);
        }

        $dir = self::run_dir($run_id, true);
        if (is_wp_error($dir)) {
            return $dir;
        }

        $source = self::item_source($item);
        if (is_wp_error($source)) {
            return $source;
        }

        $zip_file = $item['type'] . '-' . sanitize_file_name(str_replace('/', '-', $item['slug'])) . '-' . strtolower(wp_generate_password(8, false, false)) . '.zip';
        $zip_path = $dir . '/items/' . $zip_file;

        @set_time_limit(300);

        $zip = new ZipArchive();
        if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return new WP_Error('backup_zip', 'The backup zip could not be created', ['status' => 500]);
        }

        foreach ($source['paths'] as $path) {
            self::zip_add($zip, $path, $source['base']);
        }

        if (!$zip->close()) {
            @unlink($zip_path);
            return new WP_Error('backup_zip', 'The backup zip could not be written (disk full?)', ['status' => 500]);
        }

        $entry = [
            'type'           => $item['type'],
            'slug'           => $item['slug'],
            'from_version'   => $from_version,
            'to_version'     => null,
            'was_active'     => (bool) $was_active,
            'network_active' => (bool) $network_active,
            'status'         => 'backed_up',
            'zip'            => $zip_file,
            'size'           => (int) filesize($zip_path),
            'created_at'     => time(),
        ];

        $manifest['items'][$key] = $entry;

        $written = self::write_manifest($run_id, $manifest);
        if (is_wp_error($written)) {
            return $written;
        }

        return $entry;
    }

    public static function update_item_entry($run_id, $item, array $changes) {
        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        $key = $item['type'] . ':' . $item['slug'];
        if (!isset($manifest['items'][$key])) {
            return null;
        }

        $manifest['items'][$key] = array_merge($manifest['items'][$key], $changes);
        self::write_manifest($run_id, $manifest);

        return $manifest['items'][$key];
    }

    public static function get_item_entry($run_id, $item) {
        $manifest = self::read_manifest($run_id);
        if (is_wp_error($manifest)) {
            return $manifest;
        }

        return $manifest['items'][$item['type'] . ':' . $item['slug']] ?? null;
    }

    /**
     * What an item's backup holds: the paths to zip and the folder the zip
     * paths are relative to.
     */
    private static function item_source($item) {
        if ($item['type'] === 'plugin') {
            $folder = dirname($item['slug']);
            $path = $folder === '.' ? WP_PLUGIN_DIR . '/' . $item['slug'] : WP_PLUGIN_DIR . '/' . $folder;

            return file_exists($path)
                ? ['base' => WP_PLUGIN_DIR, 'paths' => [$path]]
                : new WP_Error('backup_source', 'Plugin files not found', ['status' => 409]);
        }

        if ($item['type'] === 'theme') {
            $root = get_theme_root($item['slug']);
            $path = $root . '/' . $item['slug'];

            return is_dir($path)
                ? ['base' => $root, 'paths' => [$path]]
                : new WP_Error('backup_source', 'Theme files not found', ['status' => 409]);
        }

        // Core: wp-admin, wp-includes and the PHP files in the root, without wp-config.php
        $paths = [untrailingslashit(ABSPATH) . '/wp-admin', untrailingslashit(ABSPATH) . '/' . WPINC];
        foreach ((array) glob(ABSPATH . '*.php') as $file) {
            if (basename($file) !== 'wp-config.php') {
                $paths[] = $file;
            }
        }

        return ['base' => untrailingslashit(ABSPATH), 'paths' => $paths];
    }

    private static function zip_add(ZipArchive $zip, $path, $base) {
        $base = wp_normalize_path(untrailingslashit($base)) . '/';

        if (is_file($path)) {
            $zip->addFile($path, substr(wp_normalize_path($path), strlen($base)));
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        $zip->addEmptyDir(substr(wp_normalize_path($path), strlen($base)));

        foreach ($files as $file) {
            $relative = substr(wp_normalize_path($file->getPathname()), strlen($base));

            if ($file->isDir()) {
                $zip->addEmptyDir($relative);
            } elseif ($file->isFile() && $file->isReadable()) {
                $zip->addFile($file->getPathname(), $relative);
            }
        }
    }

    /**
     * Puts the files of an item back as they were before the run. Plugin
     * and theme folders are swapped in whole (files added by the update are
     * gone afterwards); core files are copied over the current ones.
     */
    public static function restore_item($run_id, $item) {
        $entry = self::get_item_entry($run_id, $item);
        if (is_wp_error($entry)) {
            return $entry;
        }
        if (!$entry) {
            return new WP_Error('backup_not_found', 'There is no backup of this item in this run', ['status' => 404]);
        }

        $dir = self::run_dir($run_id);
        $zip_path = $dir . '/items/' . $entry['zip'];
        if (!file_exists($zip_path)) {
            return new WP_Error('backup_not_found', 'The backup zip of this item is missing', ['status' => 404]);
        }

        if (!class_exists('ZipArchive')) {
            return new WP_Error('backup_zip', 'PHP ZipArchive is not available', ['status' => 409]);
        }

        @set_time_limit(300);

        $work = WP_CONTENT_DIR . '/upgrade/support-wp-restore-' . strtolower(wp_generate_password(8, false, false));
        if (!wp_mkdir_p($work . '/new')) {
            return new WP_Error('backup_restore', 'The temporary restore folder could not be created', ['status' => 500]);
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($zip_path) !== true || !$zip->extractTo($work . '/new')) {
                return new WP_Error('backup_restore', 'The backup zip could not be extracted', ['status' => 500]);
            }
            $zip->close();

            $restored = $item['type'] === 'core'
                ? self::restore_core_files($work . '/new')
                : self::swap_item_files($item, $work);

            if (is_wp_error($restored)) {
                return $restored;
            }
        } finally {
            self::remove_path($work);
        }

        if (function_exists('opcache_reset') && ini_get('opcache.enable')) {
            @opcache_reset();
        }

        if ($item['type'] === 'plugin') {
            wp_clean_plugins_cache(false);
        } elseif ($item['type'] === 'theme') {
            wp_clean_themes_cache(false);
        }

        return self::update_item_entry($run_id, $item, ['status' => 'rolled_back', 'rolled_back_at' => time()]);
    }

    private static function swap_item_files($item, $work) {
        if ($item['type'] === 'plugin') {
            $folder = dirname($item['slug']);
            $name = $folder === '.' ? $item['slug'] : $folder;
            $target = WP_PLUGIN_DIR . '/' . $name;
        } else {
            $name = $item['slug'];
            $target = get_theme_root($item['slug']) . '/' . $name;
        }

        $restored = $work . '/new/' . $name;
        if (!file_exists($restored)) {
            return new WP_Error('backup_restore', 'The backup zip does not contain ' . $name, ['status' => 500]);
        }

        // Current files aside, restored files in; the current files come back if that fails
        $aside = $work . '/old-' . $name;
        if (file_exists($target) && !@rename($target, $aside)) {
            return new WP_Error('backup_restore', 'The current files could not be moved aside', ['status' => 500]);
        }

        if (!@rename($restored, $target)) {
            if (file_exists($aside)) {
                @rename($aside, $target);
            }
            return new WP_Error('backup_restore', 'The restored files could not be moved into place', ['status' => 500]);
        }

        return true;
    }

    private static function restore_core_files($source) {
        global $wp_filesystem;

        require_once ABSPATH . 'wp-admin/includes/file.php';

        if (!WP_Filesystem() || !$wp_filesystem) {
            return new WP_Error('backup_restore', 'The filesystem is not available', ['status' => 500]);
        }

        $copied = copy_dir($source, untrailingslashit(ABSPATH));
        if (is_wp_error($copied)) {
            return new WP_Error('backup_restore', 'Copying the core files failed: ' . $copied->get_error_message(), ['status' => 500]);
        }

        return true;
    }
}
