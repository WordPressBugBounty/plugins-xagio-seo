<?php
if (!defined('ABSPATH'))
    exit; // Exit if accessed directly

if (!class_exists('XAGIO_MODEL_RESTORE')) {

    /**
     * A restore started by the panel. Nobody watches it, so it either finishes or leaves the site as it was:
     *  1. the archive is checked and its database loaded into tables of its own, next to the live ones;
     *  2. the files it will change are saved, then replaced;
     *  3. one RENAME TABLE, which MySQL does completely or not at all, puts the new tables in place.
     * Anything that goes wrong before the end of 3 puts the files back and drops the new tables.
     */
    class XAGIO_MODEL_RESTORE
    {
        const NEW_PREFIX = 'xagio_new_';
        const OLD_PREFIX = 'xagio_old_';

        // Files replaced so far: target => saved original, or null for a file that did not exist
        private static $changed = [];
        private static $newFolders = [];
        private static $running = false;
        // The new tables are in place: the restore counts, and it is too late to undo
        private static $swapped = false;

        /**
         * @param string $archive     Path of the downloaded archive; deleted as soon as it is unpacked.
         * @param string $backup_name Its name in the storage, which tells what kind of backup it is.
         * @return true|string|null True, or why the restore failed. Null: restored, but the panel connection could not be
         *                          carried over completely.
         */
        public static function run($archive, $backup_name)
        {
            global $wpdb;

            // The panel may stop waiting before a large site is done
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }

            // '0' means taken; null, that this server has no such locks
            if ($wpdb->get_var("SELECT GET_LOCK(CONCAT('xagio_restore_', MD5(DATABASE())), 0)") === '0') {
                return 'Another restore is still running on this website.';
            }

            self::$running = true;
            try {
                self::dropTables(self::NEW_PREFIX);
                self::dropTables(self::OLD_PREFIX);
                self::restore($archive, $backup_name);
                $result = true;
            } catch (Throwable $ex) {
                if (self::$swapped) {
                    $result = null;
                    self::dropTables(self::OLD_PREFIX);
                } else if (self::undo()) {
                    $result = $ex->getMessage() . ' The website was not changed.';
                } else {
                    $result = $ex->getMessage() . ' Some files could not be put back, please check the website.';
                }
            }
            self::$running = false;

            $wpdb->query("SELECT RELEASE_LOCK(CONCAT('xagio_restore_', MD5(DATABASE())))");
            return $result;
        }

        private static function restore($archive, $backup_name)
        {
            $folder = XAGIO_MODEL_BACKUPS::tempPath();
            self::unpack($archive, $folder);
            XAGIO_MODEL_BACKUPS::deleteTemp($archive);

            $dumpFolder = null;
            $hasFiles   = true;
            if (glob($folder . '/*.sql')) {
                $dumpFolder = $folder; // A database-only backup is the dump itself
                $hasFiles   = false;
            } else if (is_file($folder . '/mysql.zip')) {
                $dumpFolder = XAGIO_MODEL_BACKUPS::tempPath();
                self::unpack($folder . '/mysql.zip', $dumpFolder);
                XAGIO_MODEL_BACKUPS::deleteTemp($folder . '/mysql.zip');
            } else if (strpos($backup_name, '_files_') === false) {
                throw new Exception('The backup is incomplete: its database is missing.');
            }
            if ($hasFiles && !is_dir($folder . '/wp-content')) {
                throw new Exception('The backup is incomplete: its wp-content folder is missing.');
            }

            $tables = $dumpFolder ? self::loadDatabase($dumpFolder) : [];
            if ($dumpFolder && $dumpFolder !== $folder) {
                XAGIO_MODEL_BACKUPS::deleteTemp($dumpFolder);
            }
            if ($hasFiles) {
                self::replaceFiles($folder);
            }
            if ($tables) {
                self::swapTables($tables);
            }

            // From here on the restore is final
            self::$changed    = [];
            self::$newFolders = [];
        }

        private static function unpack($archive, $folder)
        {
            if (!class_exists('ZipArchive')) {
                throw new Exception('ZipArchive is not installed.');
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            if (!is_dir($folder) && !@mkdir($folder, 0700)) {
                throw new Exception('Could not create a folder for the backup.');
            }
            $zip = new ZipArchive();
            if ($zip->open($archive) !== true) {
                throw new Exception('The backup file is damaged or is not a zip archive.');
            }
            $done = $zip->numFiles > 0 && @$zip->extractTo($folder);
            $zip->close();
            if (!$done) {
                throw new Exception('The backup could not be unpacked. It is damaged, or the disk is full.');
            }
        }

        /* ---------------------------------------------------------------- database */

        private static function newName($table)
        {
            return self::NEW_PREFIX . substr(md5($table), 0, 16);
        }

        private static function oldName($table)
        {
            return self::OLD_PREFIX . substr(md5($table), 0, 16);
        }

        public static function isOwnTable($table)
        {
            return preg_match('/^(' . self::NEW_PREFIX . '|' . self::OLD_PREFIX . ')[0-9a-f]{16}$/', $table) === 1;
        }

        // Loads the dump into new tables and returns the names of the tables they are for
        private static function loadDatabase($folder)
        {
            global $wpdb;

            // Version 6 kept the rows in .csv files that lost every NULL, they can't be restored faithfully
            if (glob($folder . '/*.csv')) {
                throw new Exception('This backup was made by version 6 of the plugin, which this version cannot restore.');
            }

            self::execute('SET foreign_key_checks = 0');
            self::execute('SET unique_checks = 0');

            $tables = [];
            $files  = glob($folder . '/*.sql') ?: [];
            sort($files);
            foreach ($files as $file) {
                self::execute('START TRANSACTION');
                foreach (self::statements($file) as $sql) {
                    if (!preg_match('/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `([^`]+)`/', $sql, $match)) {
                        // A view holds no data, and the one on the website stays. Anything else is not ours
                        if (preg_match('/^CREATE [^(]*VIEW /', $sql)) {
                            break;
                        }
                        throw new Exception('The database in the backup has an unknown format.');
                    }
                    if ($match[1] === 'DROP TABLE IF EXISTS') {
                        continue;
                    }
                    if ($match[1] === 'CREATE TABLE') {
                        $tables[$match[2]] = true;
                        // Constraint names are unique in a database, and the live tables still hold them
                        $sql = preg_replace('/CONSTRAINT `[^`]+` (FOREIGN KEY|CHECK)/', '$1', $sql);
                        $sql = preg_replace_callback('/ REFERENCES `([^`]+)`/', function ($reference) {
                            return ' REFERENCES `' . self::newName($reference[1]) . '`';
                        }, $sql);
                    } else if (!isset($tables[$match[2]])) {
                        break; // The rows of a view
                    }
                    $sql = $match[1] . ' `' . self::newName($match[2]) . '`' . substr($sql, strlen($match[0]));
                    self::execute($sql, 'The database could not be restored, table ' . $match[2]);
                }
                self::execute('COMMIT');
            }

            self::execute('SET unique_checks = 1');
            self::execute('SET foreign_key_checks = 1');

            foreach ([$wpdb->options, $wpdb->users] as $table) {
                if (!isset($tables[$table])) {
                    throw new Exception('The backup does not belong to this website: table ' . $table . ' is not in it.');
                }
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if (!$wpdb->get_var('SELECT COUNT(*) FROM `' . self::newName($table) . '`')) {
                    throw new Exception('The backup is incomplete: table ' . $table . ' is empty.');
                }
            }

            return array_keys($tables);
        }

        // Reads one statement at a time: a table can be larger than the memory. Values may contain ";" and line breaks
        private static function statements($file)
        {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $handle = fopen($file, 'rb');
            if (!$handle) {
                throw new Exception('The database in the backup could not be read.');
            }
            $sql   = '';
            $quote = '';
            while (($line = fgets($handle)) !== false) {
                $length = strlen($line);
                $at     = 0;
                while (true) {
                    $at += strcspn($line, $quote === '' ? "'\"`" : $quote . '\\', $at);
                    if ($at >= $length) {
                        break;
                    }
                    if ($quote === '') {
                        $quote = $line[$at];
                    } else if ($line[$at] === '\\' && $quote !== '`') {
                        $at++;
                    } else if ($line[$at] === $quote) {
                        $quote = '';
                    }
                    $at++;
                    if ($at >= $length) {
                        break;
                    }
                }
                $sql .= $line;
                if ($quote === '' && substr(rtrim($line), -1) === ';') {
                    yield trim($sql);
                    $sql = '';
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($handle);
            if (trim($sql) !== '') {
                throw new Exception('The backup is incomplete: its database is cut off.');
            }
        }

        /**
         * Past $wpdb->query() on purpose: it refuses rows with bytes that are not valid text, which plugins do store
         * in binary columns, and one such row would stop the whole restore.
         */
        private static function execute($sql, $problem = 'The database could not be restored')
        {
            global $wpdb;

            $dbh = $wpdb->dbh;
            if ($dbh instanceof mysqli) {
                // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
                $done  = @mysqli_query($dbh, $sql);
                $error = $done ? '' : mysqli_error($dbh); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error
            } else {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $done  = $wpdb->query($sql) !== false;
                $error = $wpdb->last_error;
            }
            if (!$done) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new Exception($problem . ': ' . wp_strip_all_tags($error) . '.');
            }
        }

        private static function swapTables(array $tables)
        {
            global $wpdb;

            // Copying the files may have taken longer than MySQL keeps an idle connection
            $wpdb->check_connection(false);

            $connection = self::readConnection();
            $live       = array_flip($wpdb->get_col('SHOW TABLES'));
            $renames    = [];
            foreach ($tables as $table) {
                if (isset($live[$table])) {
                    $renames[] = '`' . $table . '` TO `' . self::oldName($table) . '`';
                }
                $renames[] = '`' . self::newName($table) . '` TO `' . $table . '`';
            }
            self::execute('RENAME TABLE ' . implode(', ', $renames), 'The restored database could not be put in place');

            self::$changed    = [];
            self::$newFolders = [];
            self::$swapped    = true;

            wp_cache_flush();
            self::writeConnection($connection);
            self::dropTables(self::OLD_PREFIX);
        }

        private static function dropTables($prefix)
        {
            global $wpdb;

            $tables = array_filter($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%')), [__CLASS__, 'isOwnTable']);
            if ($tables) {
                $wpdb->query('SET foreign_key_checks = 0');
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
                $wpdb->query('DROP TABLE IF EXISTS `' . implode('`, `', $tables) . '`');
                $wpdb->query('SET foreign_key_checks = 1');
            }
        }

        /* ---------------------------------------------------------------- panel connection */

        // The panel knows today's key, storage tokens and licence, not those from the day of the backup
        private static function readConnection()
        {
            global $wpdb;

            $login = explode(':', (string) base64_decode((string) get_option('XAGIO_API')))[0];
            $user  = $login !== '' ? get_user_by('login', $login) : false;

            return [
                'options'  => $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'XAGIO\\_API%' OR option_name LIKE 'XAGIO\\_LICENSE%' OR option_name LIKE 'XAGIO\\_BACKUP%'", ARRAY_A),
                'login'    => $login,
                'password' => $user ? self::panelPasswords($user->ID, true) : [],
            ];
        }

        private static function panelPasswords($user_id, $own)
        {
            $passwords = get_user_meta($user_id, '_application_passwords', true);
            return array_values(array_filter(is_array($passwords) ? $passwords : [], function ($item) use ($own) {
                return (isset($item['name']) && $item['name'] === 'XAGIO_API') === $own;
            }));
        }

        private static function writeConnection(array $connection)
        {
            global $wpdb;

            foreach ($connection['options'] as $option) {
                $wpdb->delete($wpdb->options, ['option_name' => $option['option_name']]);
                $wpdb->insert($wpdb->options, $option);
            }

            // A backup from before the plugin was active must not switch it off
            $active = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins'));
            $active = is_array(maybe_unserialize($active)) ? maybe_unserialize($active) : [];
            if (!is_multisite() && !in_array(XAGIO_SLUG, $active, true)) {
                $active[] = XAGIO_SLUG;
                $wpdb->update($wpdb->options, ['option_value' => serialize(array_values($active))], ['option_name' => 'active_plugins']);
            }
            wp_cache_flush();

            $user = $connection['login'] !== '' ? get_user_by('login', $connection['login']) : false;
            if ($user && $connection['password'] && is_super_admin($user->ID)) {
                update_user_meta($user->ID, '_application_passwords', array_merge(self::panelPasswords($user->ID, false), $connection['password']));
                update_network_option(get_main_network_id(), 'using_application_passwords', 1);
            } else if (XAGIO_CONNECTED) {
                // That administrator is not in the backup: make a new key and tell the panel
                update_option('XAGIO_API_UNREGISTERED', 1);
                XAGIO_API::getAPIKey(true);
                register_shutdown_function(['XAGIO_API', 'repairPanelKey']);
            }
        }

        /* ---------------------------------------------------------------- files */

        private static function replaceFiles($folder)
        {
            $root  = rtrim(ABSPATH, '/\\');
            $saved = XAGIO_MODEL_BACKUPS::tempPath();
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            if (!@mkdir($saved, 0700)) {
                throw new Exception('Could not create a folder for the current files.');
            }

            // First everything that can fail without touching the website
            $plan  = [];
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($files as $file) {
                $source   = $file->getPathname();
                $relative = str_replace('\\', '/', substr($source, strlen($folder) + 1));
                $target   = $root . '/' . $relative;
                if (!self::isRestored($relative, $source) || self::isSameFile($source, $target)) {
                    continue;
                }

                $original = null;
                if (file_exists($target)) {
                    $original = $saved . '/' . count($plan);
                    if (!is_file($target) || !self::isWritable($target) || !@copy($target, $original)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                        throw new Exception('The file ' . $relative . ' cannot be replaced.');
                    }
                } else {
                    $parent = dirname($target);
                    while (!file_exists($parent) && strlen($parent) > strlen($root)) {
                        $parent = dirname($parent);
                    }
                    if (!is_dir($parent) || !self::isWritable($parent)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                        throw new Exception('The file ' . $relative . ' cannot be created.');
                    }
                }
                $plan[] = [$source, $target, $original];
            }

            foreach ($plan as $item) {
                list($source, $target, $original) = $item;
                self::makeFolder(dirname($target));
                self::$changed[$target] = $original;
                if (!@copy($source, $target)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                    throw new Exception('The file ' . substr($target, strlen($root) + 1) . ' could not be written.');
                }
                self::forgetCompiled($target);
            }
        }

        private static function isWritable($path)
        {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
            return is_writable($path);
        }

        private static function isRestored($relative, $source)
        {
            // The plugin is running this restore, and an older version of it may not know the panel's key
            if (strpos($relative, 'wp-content/plugins/' . dirname(XAGIO_SLUG) . '/') === 0) {
                return false;
            }
            // Database access may have changed since the backup; the old one would take the website down
            if ($relative === 'wp-config.php') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $config = (string) file_get_contents($source);
                foreach (['DB_NAME' => DB_NAME, 'DB_USER' => DB_USER, 'DB_PASSWORD' => DB_PASSWORD, 'DB_HOST' => DB_HOST] as $name => $value) {
                    if (!preg_match('/define\(\s*[\'"]' . $name . '[\'"]\s*,\s*([\'"])(.*?)(?<!\\\\)\1\s*\)/', $config, $match) || stripslashes($match[2]) !== $value) {
                        return false;
                    }
                }
            }
            return true;
        }

        private static function isSameFile($a, $b)
        {
            return is_file($b) && filesize($a) === filesize($b) && md5_file($a) === md5_file($b);
        }

        private static function makeFolder($folder)
        {
            if (is_dir($folder)) {
                return;
            }
            self::makeFolder(dirname($folder));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            if (@mkdir($folder)) {
                self::$newFolders[] = $folder;
            }
        }

        private static function forgetCompiled($path)
        {
            if (substr($path, -4) === '.php' && function_exists('wp_opcache_invalidate')) {
                wp_opcache_invalidate($path, true);
            }
        }

        // Puts the files back and removes the new tables. False when a file could not be put back
        private static function undo()
        {
            $complete = true;
            foreach (array_reverse(self::$changed, true) as $target => $original) {
                if ($original === null) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    $done = !file_exists($target) || @unlink($target);
                } else {
                    $done = @copy($original, $target);
                }
                $complete = $complete && $done;
                self::forgetCompiled($target);
            }
            foreach (array_reverse(self::$newFolders) as $folder) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                @rmdir($folder);
            }
            self::$changed    = [];
            self::$newFolders = [];

            global $wpdb;
            $wpdb->query('ROLLBACK');
            $wpdb->query('SET unique_checks = 1');
            self::dropTables(self::NEW_PREFIX);

            return $complete;
        }

        // For a restore that ends in a fatal error or a timeout: no exception, but PHP still runs this
        public static function undoUnfinished($message = null)
        {
            if (self::$running) {
                self::$running = false;
                self::undo();
            }
            return $message;
        }

        // Must be called before the first temporary file exists: the saved files have to outlive the undo
        public static function watch()
        {
            register_shutdown_function([__CLASS__, 'undoUnfinished']);
            add_filter('wp_php_error_message', [__CLASS__, 'undoUnfinished'], 5);
        }

        /* ---------------------------------------------------------------- download */

        /**
         * Downloads straight to the disk: a backup is often larger than the memory PHP may use.
         *
         * @return array Empty, or ['error' => reason].
         */
        public static function download($url, array $args, $file)
        {
            $response = wp_remote_request($url, array_merge(['method' => 'GET', 'timeout' => 3600], $args, ['stream' => true, 'filename' => $file]));
            if (is_wp_error($response)) {
                return ['error' => $response->get_error_message()];
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code !== 200) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $detail = trim(wp_strip_all_tags((string) @file_get_contents($file, false, null, 0, 300)));
                return ['error' => 'HTTP ' . $code . ($detail !== '' ? ' ' . $detail : '')];
            }
            return [];
        }
    }
}
