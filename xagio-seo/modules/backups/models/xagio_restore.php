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
     *
     * The server can also kill PHP, and then nothing of this request runs any more. For that there is a marker in the
     * options table and, from step 2 on, a journal of the files. recover() finds them at the start of the next request.
     * The marker is replaced together with the options table in step 3, so it always tells on which side of it we are.
     */
    class XAGIO_MODEL_RESTORE
    {
        const NEW_PREFIX = 'xagio_new_';
        const OLD_PREFIX = 'xagio_old_';
        const MARKER     = 'XAGIO_RESTORE_MARKER';
        const MAX_TRIES  = 5;

        /**
         * The marker of the restore this request works on:
         *  phase      'prepare' (website untouched), 'files' (being replaced), 'swapped' (the backup is in place) or
         *             'report' (over, the panel has to hear about it)
         *  site       whose marker it is: a database can be copied to another website
         *  folder     the saved files, the journal and the lock file
         *  restore_id the panel's number for this restore, 0 when it did not send one
         */
        private static $marker = null;
        private static $lock = null;
        private static $running = false;
        // The panel's number, until the result was reported
        private static $restore_id = 0;

        /**
         * Must be called before the download, and before the first temporary file exists.
         *
         * @return true|string True, or why a restore can't start now.
         */
        public static function begin($backup_name)
        {
            self::noLimits();
            if (!self::lockDatabase()) {
                return 'Another restore is still running on this website.';
            }
            $marker = self::readMarker();
            if ($marker && $marker['phase'] === 'report') {
                // Over, only its report did not get through yet: last chance
                self::tellPanel($marker['restore_id'], $marker['status'], $marker['message']);
            } else if ($marker) {
                self::unlock();
                return 'Another restore is still running on this website, or is being undone.';
            }

            $folder = XAGIO_MODEL_BACKUPS::backupDir() . '/restore_' . bin2hex(random_bytes(32));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            if (!@mkdir($folder, 0700) || !self::lockFolder($folder, true)) {
                self::unlock();
                return 'Could not create a folder for the restore.';
            }

            self::$running = true;
            register_shutdown_function([__CLASS__, 'undoUnfinished']);
            add_filter('wp_php_error_message', [__CLASS__, 'undoUnfinished'], 5);

            self::writeMarker([
                'phase'      => 'prepare',
                'site'       => self::site(),
                'folder'     => $folder,
                'restore_id' => self::$restore_id,
                'success'    => XAGIO_MODEL_BACKUPS::restoredMessage($backup_name),
            ]);
            return true;
        }

        /**
         * @param string $archive     Path of the downloaded archive; deleted as soon as it is unpacked.
         * @param string $backup_name Its name in the storage, which tells what kind of backup it is.
         * @return array status and message, for the panel.
         */
        public static function run($archive, $backup_name)
        {
            try {
                self::dropTables(self::NEW_PREFIX);
                self::dropTables(self::OLD_PREFIX);
                self::restore($archive, $backup_name);
                return self::conclude('success', self::$marker['success']);
            } catch (Throwable $ex) {
                return self::fail($ex->getMessage());
            }
        }

        // Ends a restore that went wrong. Once the new tables are in place it counts, whatever happened after that
        public static function fail($reason)
        {
            if (self::$marker['phase'] === 'swapped') {
                self::dropTables(self::OLD_PREFIX);
                return self::conclude('success', self::$marker['success'] . " Please check the website's connection to Xagio.");
            }
            if (self::rollBack()) {
                return self::conclude('error', $reason . ' The website was not changed.');
            }
            return self::conclude('error', $reason . ' Some files could not be put back, please check the website.', true);
        }

        private static function conclude($status, $message, $keepFolder = false)
        {
            self::$running = false;
            if (!$keepFolder) {
                self::removeFolder(self::$marker['folder']);
            }
            if (self::$marker['restore_id']) {
                // Stays until the panel has answered: this request may still die
                self::writeMarker([
                    'phase'      => 'report',
                    'site'       => self::site(),
                    'restore_id' => self::$marker['restore_id'],
                    'status'     => $status,
                    'message'    => $message,
                    'tries'      => 0,
                    'next'       => 0,
                ]);
            } else {
                self::deleteMarker();
            }
            self::unlock();

            return [
                'status'  => $status,
                'message' => $message,
            ];
        }

        // For a restore that ends in a fatal error or a timeout: no exception, but PHP still runs this
        public static function undoUnfinished($message = null)
        {
            if (self::$running) {
                $result = self::fail('The restore was interrupted.');
                self::report($result['status'], $result['message']);
            }
            return $message;
        }

        /* ---------------------------------------------------------------- next request */

        /**
         * Called while the plugin loads, before the theme and the other plugins: those may be half replaced. WordPress has
         * no users, nonces or salts yet at this point, so this only does what needs none of them.
         */
        public static function recover()
        {
            self::$marker = self::readMarker();
            if (!self::$marker || self::$marker['site'] !== self::site()) {
                self::deleteMarker();
                return;
            }
            if (self::$marker['phase'] === 'report') {
                add_action('shutdown', [__CLASS__, 'reportLate']);
                return;
            }
            if (isset(self::$marker['next']) && self::$marker['next'] > time()) {
                return;
            }

            // Still running, or another request is already at it
            if (!self::lockDatabase()) {
                return;
            }
            if (!self::lockFolder(self::$marker['folder'])) {
                self::unlock();
                return;
            }
            self::$marker = self::readMarker();
            if (!self::$marker || self::$marker['phase'] === 'report') {
                self::unlock();
                return;
            }

            self::noLimits();
            if (self::$marker['phase'] === 'swapped') {
                // Needs users and the other models
                add_action('init', [__CLASS__, 'finishSwapped'], 11);
                return;
            }

            $tries = isset(self::$marker['tries']) ? self::$marker['tries'] + 1 : 1;
            if (self::rollBack()) {
                self::conclude('error', 'The server stopped the restore before it was finished. The website was not changed.');
            } else if ($tries >= self::MAX_TRIES) {
                self::conclude('error', 'The server stopped the restore before it was finished. Some files could not be put back, please check the website.', true);
            } else {
                self::writeMarker(array_merge(self::$marker, ['tries' => $tries, 'next' => time() + MINUTE_IN_SECONDS]));
                self::unlock();
            }
            if (self::readMarker()) {
                add_action('shutdown', [__CLASS__, 'reportLate']);
            }
        }

        public static function finishSwapped()
        {
            try {
                self::finishSwap(self::$marker['connection']);
                self::conclude('success', self::$marker['success']);
            } catch (Throwable $ex) {
                self::fail($ex->getMessage());
            }
            add_action('shutdown', [__CLASS__, 'reportLate']);
        }

        // True while the saved files of a restore may still be needed
        public static function isPending()
        {
            return self::readMarker() !== null;
        }

        /* ---------------------------------------------------------------- marker and locks */

        private static function site()
        {
            return md5(ABSPATH . '|' . DB_HOST . '|' . DB_NAME);
        }

        // Past the cache, which may be older than the last step of a killed request
        private static function readMarker()
        {
            global $wpdb;
            $marker = maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::MARKER)));
            return is_array($marker) && isset($marker['phase'], $marker['site']) ? $marker : null;
        }

        private static function writeMarker(array $marker)
        {
            self::$marker = $marker;
            // Autoloaded, so that looking for it costs nothing
            update_option(self::MARKER, $marker, true);
        }

        private static function deleteMarker()
        {
            global $wpdb;
            self::$marker = null;
            delete_option(self::MARKER);
            // delete_option() trusts a cache that may not know it
            $wpdb->delete($wpdb->options, ['option_name' => self::MARKER]);
            wp_cache_delete('alloptions', 'options');
        }

        /**
         * Two locks, both gone when PHP dies. The one in MySQL also works where the disk has no locks, but is lost when the
         * connection is; the one on the disk lasts as long as the request.
         */
        private static function lockDatabase()
        {
            global $wpdb;
            // '0' means taken; null, that this server has no such locks
            return $wpdb->get_var("SELECT GET_LOCK(CONCAT('xagio_restore_', MD5(DATABASE())), 0)") !== '0';
        }

        // False only when another request holds it
        private static function lockFolder($folder, $create = false)
        {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $lock = @fopen($folder . '/lock', $create ? 'c' : 'r+');
            if (!$lock) {
                return !$create;
            }
            $wouldBlock = 0;
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($lock);
                return false;
            }
            self::$lock = $lock;
            return true;
        }

        private static function unlock()
        {
            global $wpdb;
            if (self::$lock) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose(self::$lock);
                self::$lock = null;
            }
            $wpdb->query("SELECT RELEASE_LOCK(CONCAT('xagio_restore_', MD5(DATABASE())))");
        }

        private static function noLimits()
        {
            // The panel may stop waiting before a large site is done
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }
        }

        /* ---------------------------------------------------------------- restore */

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
            } else {
                self::restorePluginOrder();
            }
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
            if (!self::lockDatabase()) {
                throw new Exception('Another restore was started on this website.');
            }

            $connection = self::readConnection();
            $live       = array_flip($wpdb->get_col('SHOW TABLES'));
            $renames    = [];
            foreach ($tables as $table) {
                if (isset($live[$table])) {
                    $renames[] = '`' . $table . '` TO `' . self::oldName($table) . '`';
                }
                $renames[] = '`' . self::newName($table) . '` TO `' . $table . '`';
            }
            // The new options table brings its own marker: in one step the restore counts
            $marker  = array_merge(self::$marker, ['phase' => 'swapped', 'connection' => $connection]);
            $options = self::newName($wpdb->options);
            $wpdb->delete($options, ['option_name' => self::MARKER]);
            if (!$wpdb->insert($options, ['option_name' => self::MARKER, 'option_value' => serialize($marker), 'autoload' => 'yes'])) {
                throw new Exception('The restored database could not be prepared.');
            }
            self::execute('RENAME TABLE ' . implode(', ', $renames), 'The restored database could not be put in place');
            self::$marker = $marker;

            self::finishSwap($connection);
        }

        private static function finishSwap(array $connection)
        {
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
            } else if (count(array_intersect(array_column(array_filter($connection['options'], function ($option) {
                return !empty($option['option_value']);
            }), 'option_name'), ['XAGIO_LICENSE_EMAIL', 'XAGIO_LICENSE_KEY'])) === 2) {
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
            $saved = self::$marker['folder'];

            // First everything that can fail without touching the website
            $plan    = [];
            $missing = [];
            $files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($files as $file) {
                $source   = $file->getPathname();
                $relative = str_replace('\\', '/', substr($source, strlen($folder) + 1));
                $target   = $root . '/' . $relative;
                if (!self::isRestored($relative, $source) || self::isSameFile($source, $target)) {
                    continue;
                }

                $original = '';
                if (file_exists($target)) {
                    $original = (string) count($plan);
                    if (!is_file($target) || !self::isWritable($target) || !@copy($target, $saved . '/' . $original)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                        throw new Exception('The file ' . $relative . ' cannot be replaced.');
                    }
                } else {
                    $parent = dirname($target);
                    while (!file_exists($parent) && strlen($parent) > strlen($root)) {
                        $missing[$parent] = true;
                        $parent           = dirname($parent);
                    }
                    if (!is_dir($parent) || !self::isWritable($parent)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                        throw new Exception('The file ' . $relative . ' cannot be created.');
                    }
                }
                $plan[] = [$source, $target, $original];
            }
            if (!$plan) {
                return;
            }

            // Files that run before the plugin does, and so before recover(), come last
            usort($plan, function ($a, $b) use ($root) {
                return self::runsEarly($a[1], $root) - self::runsEarly($b[1], $root);
            });
            self::writeJournal($plan, array_keys($missing));
            self::putPluginFirst();

            foreach ($plan as $item) {
                list($source, $target) = $item;
                if (!is_dir(dirname($target))) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
                    @mkdir(dirname($target), 0777, true);
                }
                if (!self::putFile($source, $target)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                    throw new Exception('The file ' . substr($target, strlen($root) + 1) . ' could not be written.');
                }
            }
        }

        private static function runsEarly($target, $root)
        {
            return strpos($target, $root . '/wp-content/plugins/') === 0 || strpos($target, $root . '/wp-content/themes/') === 0 ? 0 : 1;
        }

        /**
         * Moves a file into place in one step, so that a killed PHP never leaves half a file that would stop WordPress. Only
         * where a move would change the owner, a link or the disk is it written in place.
         */
        private static function putFile($source, $target)
        {
            $exists = file_exists($target);
            $move   = !is_link($target) && @stat($source)['dev'] === @stat(dirname($target))['dev'];
            if ($move && $exists) {
                $move = fileowner($source) === fileowner($target) && filegroup($source) === filegroup($target);
                if ($move) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
                    @chmod($source, fileperms($target) & 0777);
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            $done = ($move && @rename($source, $target)) || @copy($source, $target);
            self::forgetCompiled($target);
            return $done;
        }

        // One line per file: the saved copy's name, or nothing for a new file, and the path. Then the new folders
        private static function writeJournal(array $plan, array $folders)
        {
            $lines = '';
            foreach ($plan as $item) {
                $lines .= 'F ' . $item[2] . ' ' . base64_encode($item[1]) . "\n";
            }
            foreach ($folders as $folder) {
                $lines .= 'D  ' . base64_encode($folder) . "\n";
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            if (@file_put_contents(self::$marker['folder'] . '/journal', $lines) !== strlen($lines)) {
                throw new Exception('The current files could not be saved.');
            }
            self::writeMarker(array_merge(self::$marker, ['phase' => 'files']));
        }

        /**
         * Puts the files back and removes the new tables. Can be repeated. Every file in the journal was saved before the
         * first one was replaced.
         *
         * @return bool False when a file could not be put back.
         */
        private static function rollBack()
        {
            global $wpdb;

            $complete = true;
            if (self::$marker['phase'] === 'files') {
                $saved    = self::$marker['folder'];
                $journal  = @file($saved . '/journal', FILE_IGNORE_NEW_LINES);
                $complete = is_array($journal);
                $folders  = [];
                foreach ($complete ? $journal : [] as $line) {
                    list($kind, $original, $path) = explode(' ', $line);
                    $path = base64_decode($path);
                    if ($kind === 'D') {
                        $folders[] = $path;
                    } else if ($original === '') {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                        $complete = (!file_exists($path) || @unlink($path)) && $complete;
                        self::forgetCompiled($path);
                    } else if (!self::isSameFile($saved . '/' . $original, $path)) {
                        // The saved copy stays until everything is back
                        $complete = @copy($saved . '/' . $original, $saved . '/put') && self::putFile($saved . '/put', $path) && $complete;
                    }
                }
                // The deepest first
                usort($folders, function ($a, $b) {
                    return strlen($b) - strlen($a);
                });
                foreach ($folders as $folder) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                    @rmdir($folder);
                }
                self::restorePluginOrder();
            }

            $wpdb->query('ROLLBACK');
            $wpdb->query('SET unique_checks = 1');
            self::dropTables(self::NEW_PREFIX);

            return $complete;
        }

        /**
         * WordPress loads the plugins in the order of this option. While files are being replaced this one goes first, so
         * that a broken one can't keep recover() from running.
         */
        private static function putPluginFirst()
        {
            $plugins = get_option('active_plugins');
            if (is_multisite() || !is_array($plugins) || !in_array(XAGIO_SLUG, $plugins, true)) {
                return;
            }
            $first = array_merge([XAGIO_SLUG], array_values(array_diff($plugins, [XAGIO_SLUG])));
            self::writeMarker(array_merge(self::$marker, ['plugins' => $plugins]));
            update_option('active_plugins', $first);
        }

        private static function restorePluginOrder()
        {
            if (!isset(self::$marker['plugins'])) {
                return;
            }
            $before  = self::$marker['plugins'];
            $current = get_option('active_plugins');
            // Unless somebody switched a plugin on or off meanwhile
            if (is_array($current) && count($current) === count($before) && !array_diff($current, $before)) {
                update_option('active_plugins', $before);
            }
        }

        private static function removeFolder($folder)
        {
            foreach (glob($folder . '/*') ?: [] as $file) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                @unlink($file);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
            @rmdir($folder);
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

        private static function forgetCompiled($path)
        {
            if (substr($path, -4) !== '.php') {
                return;
            }
            if (function_exists('wp_opcache_invalidate')) {
                wp_opcache_invalidate($path, true);
            } else if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }
        }

        /* ---------------------------------------------------------------- report */

        /**
         * A proxy in front of the website often stops waiting before a large restore is done, and the answer is lost. So
         * the result also goes to the panel by itself, once, if the panel sent a number for it. Without that number the
         * panel would take the report for a new backup.
         */
        public static function expectReport($restore_id)
        {
            self::$restore_id = absint($restore_id);
        }

        public static function report($status, $message)
        {
            $restore_id       = self::$restore_id;
            self::$restore_id = 0;
            if ($restore_id === 0) {
                return;
            }
            $told = self::tellPanel($restore_id, $status, $message);
            // Not the marker of another restore, which may be the reason for this answer
            if ($told && self::$marker && self::$marker['phase'] === 'report' && self::$marker['restore_id'] === $restore_id) {
                self::deleteMarker();
            }
        }

        // The report of a request that was killed, or that the panel did not get. Tried a few times, then given up
        public static function reportLate()
        {
            global $wpdb;

            $marker = self::readMarker();
            if (!$marker || $marker['phase'] !== 'report' || $marker['next'] > time()) {
                return;
            }
            $mine = array_merge($marker, ['tries' => $marker['tries'] + 1, 'next' => time() + 5 * MINUTE_IN_SECONDS]);
            // Only one request gets to change it
            if (!$wpdb->update($wpdb->options, ['option_value' => serialize($mine)], ['option_name' => self::MARKER, 'option_value' => serialize($marker)])) {
                return;
            }
            wp_cache_delete('alloptions', 'options');

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            if (self::tellPanel($mine['restore_id'], $mine['status'], $mine['message']) || $mine['tries'] >= self::MAX_TRIES) {
                self::deleteMarker();
            }
        }

        // False when it makes sense to try again
        private static function tellPanel($restore_id, $status, $message)
        {
            if (!XAGIO_LICENSE::isLicenseSet()) {
                return true;
            }
            $http_code = 0;
            XAGIO_API::apiRequest('backups', 'POST', [
                'restore_id' => $restore_id,
                'status'     => $status,
                'message'    => $message,
                'domain'     => wp_parse_url(site_url(), PHP_URL_HOST),
            ], $http_code);
            return (int) $http_code >= 200 && (int) $http_code < 500;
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
