<?php
if (!defined('ABSPATH'))
    exit; // Exit if accessed directly

if (!class_exists("XAGIO_MODEL_BACKUPS")) {
    class XAGIO_MODEL_BACKUPS
    {
        // Paths that must not outlive the current request
        private static $tempPaths = [];

        // Shared lock held while this request owns temp files; null when it owns none
        private static $tempLock = null;
        // The lock that says a backup is being made: one at a time, because each can take gigabytes and an hour
        private static $creating = null;
        const CREATING = 'creating.lock';
        const RUNNING  = 'A backup of this website is already being created (started %s UTC). Please wait until it is finished: it appears under Restore when it is ready.';
        const UPLOADING = 'A backup of this website is still being uploaded to its storage. Please wait until the upload is finished.';

        const NO_FOLDER = 'There is no folder where backups can be stored. Make sure that the uploads folder is writable.';

        private static $tempWorkStarted = false;
        private static $tempHandlersRegistered = false;

        // Folder of this site's backups, see backupDir(); null until it was looked up
        private static $backupDir = null;

        // Folder names hosts use for the public part of an account
        const WEB_ROOT_NAMES = ['public_html', 'public', 'htdocs', 'httpdocs', 'httpsdocs', 'html', 'www', 'web', 'webroot', 'wwwroot'];

        /**
         * Backups live above the web root, where no URL leads. Only where PHP can't write there do they go into a
         * hidden folder in uploads, closed for Apache by .htaccess and for nginx by its permissions (when nginx runs
         * as another user than PHP) and by its secret name.
         *
         * WP-CLI may be allowed to write where the web server is not, so it uses the folder the web requests chose.
         */
        public static function backupDir()
        {
            if (self::$backupDir === null) {
                if (PHP_SAPI === 'cli') {
                    foreach (self::knownFolders() as $folder) {
                        if (@is_writable($folder)) {
                            self::$backupDir = $folder;
                            return $folder;
                        }
                    }
                }

                $folders         = self::privateFolders();
                self::$backupDir = self::uploadsFolder();
                foreach ($folders as $folder) {
                    if (@is_dir($folder) ? @is_writable($folder) : @is_writable(dirname($folder))) {
                        self::$backupDir = $folder;
                        break;
                    }
                }
            }
            return self::$backupDir;
        }

        // Same as backupDir(), but the folder exists and is closed. False when there is nowhere to put a backup
        public static function makeBackupDir()
        {
            $folders = array_unique(array_merge([self::backupDir()], self::privateFolders(), [self::uploadsFolder()]));
            foreach ($folders as $folder) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
                if (!@is_dir($folder) && !@mkdir($folder, 0700)) {
                    continue;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
                if (!@is_writable($folder)) {
                    continue;
                }
                self::$backupDir = $folder;
                self::protectBackupFolder($folder);
                self::rememberFolder($folder);
                return $folder;
            }
            return false;
        }

        /**
         * Folders used so far, the current one first. The place can change (new salts, new permissions), and the old one
         * must still be found. The option travels with the database into a clone, hence the check on the path.
         */
        private static function knownFolders()
        {
            $known = get_option('XAGIO_BACKUP_FOLDERS');
            if (!is_array($known) || !isset($known['site'], $known['folders']) || $known['site'] !== ABSPATH || !is_array($known['folders'])) {
                return [];
            }
            return array_filter($known['folders'], function ($folder) {
                return is_string($folder) && strpos(basename($folder), 'xagio-backups-') !== false && @is_dir($folder);
            });
        }

        private static function rememberFolder($folder)
        {
            $known   = array_values(self::knownFolders());
            $folders = PHP_SAPI === 'cli' ? array_merge($known, [$folder]) : array_merge([$folder], $known);
            $folders = array_values(array_unique($folders));
            if ($folders !== $known) {
                update_option('XAGIO_BACKUP_FOLDERS', ['site' => ABSPATH, 'folders' => $folders]);
            }
        }

        private static function privateFolders()
        {
            $root = rtrim(wp_normalize_path(ABSPATH), '/');

            // WordPress in a subfolder of the site: one level above it is still public
            $subfolder = trim((string) wp_parse_url(site_url(), PHP_URL_PATH), '/');
            if ($subfolder !== '' && substr($root, -strlen('/' . $subfolder)) === '/' . $subfolder) {
                $root = substr($root, 0, -strlen('/' . $subfolder));
            }
            if (!empty($_SERVER['DOCUMENT_ROOT'])) {
                $documentRoot = sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT']));
                foreach ([$documentRoot, (string) @realpath($documentRoot)] as $public) {
                    $public = rtrim(wp_normalize_path($public), '/');
                    if ($public !== '' && strpos($root . '/', $public . '/') === 0) {
                        $root = $public;
                    }
                }
            }

            // An addon domain lies inside the public folder of the main one, so keep going up until it is private
            $parent = dirname($root);
            for ($level = 0; $level < 3 && self::looksPublic($parent); $level++) {
                $parent = dirname($parent);
            }
            if ($parent === dirname($parent) || self::looksPublic($parent)) {
                return [];
            }

            $name    = '/xagio-backups-' . substr(hash('sha256', wp_normalize_path(ABSPATH)), 0, 16);
            $folders = [];
            // Hosts that lock PHP into the web root (HestiaCP) leave this folder open for exactly this
            if (@is_dir($parent . '/private')) {
                $folders[] = $parent . '/private' . $name;
            }
            $folders[] = $parent . $name;

            return $folders;
        }

        private static function looksPublic($folder)
        {
            if (in_array(strtolower(basename($folder)), self::WEB_ROOT_NAMES, true)) {
                return true;
            }
            foreach (['index.php', 'index.html', 'index.htm', '.htaccess', 'wp-load.php'] as $file) {
                if (@file_exists($folder . '/' . $file)) {
                    return true;
                }
            }
            return false;
        }

        private static function uploadsFolder()
        {
            $uploads = wp_upload_dir(null, false);
            return rtrim($uploads['basedir'], '/\\') . '/.xagio-backups-' . hash_hmac('sha256', 'xagio-backups', wp_salt('auth'));
        }

        // Places that held backups before: the plugin folder, uploads once a private folder is possible, other known ones
        private static function oldFolders()
        {
            $folders = array_unique(array_merge([XAGIO_PATH . '/backups', self::uploadsFolder()], self::knownFolders()));
            return array_filter($folders, function ($folder) {
                return $folder !== self::backupDir() && @is_dir($folder);
            });
        }

        /**
         * Moves finished backups into backupDir() and removes the old folder. Uploads still waiting in cron refer to
         * the old path; currentPath() finds them again.
         */
        private static function moveOldBackups()
        {
            foreach (self::oldFolders() as $folder) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                $lock       = @fopen($folder . '/index.html', 'c');
                $wouldBlock = 0;
                if ($lock && !flock($lock, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($lock);
                    continue; // A backup is running
                }

                $backups = self::backupsIn($folder);
                $target  = empty($backups) ? false : self::makeBackupDir();
                foreach ($target && $target !== $folder ? $backups : [] as $path) {
                    $time = @filemtime($path);
                    // To another disk this is a copy, which may die halfway: it gets its real name only when complete
                    $partial = $target . '/tmp_' . bin2hex(random_bytes(32)) . '.zip';
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                    if (@rename($path, $partial) && @rename($partial, $target . '/' . basename($path)) && $time) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
                        @touch($target . '/' . basename($path), $time);
                    }
                }

                foreach (array_merge(glob($folder . '/tmp_*') ?: [], glob($folder . '/*.zip.*') ?: []) as $path) {
                    self::removePath($path);
                }

                // No backup is running in it (the exclusive lock above), so its creating.lock is left over too
                if (!array_diff(@scandir($folder) ?: ['unreadable'], ['.', '..', 'index.html', '.htaccess', self::CREATING])) {
                    self::removePath($folder);
                }
                if ($lock) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($lock);
                }
            }
        }

        // The current place of a backup that may have been moved since its path was written down
        public static function currentPath($path)
        {
            if (file_exists($path)) {
                return $path;
            }
            $found = self::findBackup(basename((string) $path));
            return $found ? $found : $path;
        }

        public static function findBackup($name)
        {
            foreach (self::localBackups() as $path) {
                if (basename($path) === $name) {
                    return $path;
                }
            }
            return false;
        }

        // Local backups of one type (full, files or mysql), newest first
        public static function listBackups($type)
        {
            $backups = array_filter(self::localBackups(), function ($path) use ($type) {
                return strpos(basename($path), '_' . $type . '_') !== false;
            });
            usort($backups, function ($a, $b) {
                return filemtime($b) - filemtime($a);
            });
            return $backups;
        }

        public static function deleteAllBackups()
        {
            foreach (array_merge([self::backupDir()], self::oldFolders()) as $folder) {
                self::removePath($folder);
            }
        }

        /**
         * Returns an unguessable path in the backup folder that is deleted when the request ends, however it ends.
         * The name must stay out of the *_full_*, *_files_* and *_mysql_* patterns the backups page lists.
         */
        public static function tempPath($suffix = '')
        {
            self::beginTempWork();
            $path = self::backupDir() . '/tmp_' . bin2hex(random_bytes(32)) . $suffix;
            self::guardTemp($path);
            return $path;
        }

        public static function guardTemp($path)
        {
            self::beginTempWork();
            self::$tempPaths[$path] = true;
        }

        public static function deleteTemp($path)
        {
            self::removePath($path);
            unset(self::$tempPaths[$path]);
        }

        // Moves mysql.zip out of an extracted backup, so that copying the folder can't put it in the web root
        public static function takeDump($folder)
        {
            $source = rtrim($folder, '/\\') . '/mysql.zip';
            $target = self::tempPath('.zip');

            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            if (is_file($source) && !@rename($source, $target)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy
                @copy($source, $target);
                self::removePath($source);
            }

            return $target;
        }

        // $releaseCreating false: the temp files go, but the backup is not over yet (its upload follows)
        public static function cleanupTemp($releaseCreating = true)
        {
            foreach (array_keys(self::$tempPaths) as $path) {
                self::removePath($path);
            }
            self::$tempPaths = [];

            if (self::$tempLock) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose(self::$tempLock);
            }
            self::$tempLock        = null;
            self::$tempWorkStarted = false;

            if ($releaseCreating !== false) {
                self::releaseCreating();
            }
        }

        /**
         * Claims the right to make a backup (true), or says why not. An upload to remote storage goes on in later cron
         * runs, one part each, after its request has let the lock go: it counts as running while its parts keep coming. The lock is an flock,
         * which the system drops when the process ends in any way (finished, fatal, killed), so a crashed backup can't
         * block the next one. Where flock does not work at all, backups are not limited, as before.
         */
        private static function claimCreating($type)
        {
            if (self::$creating) {
                return true;
            }
            $folder = self::makeBackupDir();
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $handle = $folder ? @fopen($folder . '/' . self::CREATING, 'c+') : false;
            if (!$handle) {
                return true;
            }
            $wouldBlock = 0;
            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if (!$wouldBlock) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($handle);
                    return true;
                }
                $started = self::creatingStarted($handle);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($handle);
                return sprintf(self::RUNNING, gmdate('H:i', $started ?: time()));
            }
            if (self::uploadInProgress()) {
                flock($handle, LOCK_UN);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($handle);
                return self::UPLOADING;
            }
            ftruncate($handle, 0);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            fwrite($handle, wp_json_encode(['started' => time(), 'type' => (string) $type]));
            fflush($handle);
            self::$creating = $handle;
            return true;
        }

        private static function releaseCreating()
        {
            if (!self::$creating) {
                return;
            }
            ftruncate(self::$creating, 0);
            flock(self::$creating, LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose(self::$creating);
            self::$creating = null;
        }

        private static function creatingStarted($handle)
        {
            rewind($handle);
            $data = json_decode((string) stream_get_contents($handle), true);
            return is_array($data) && !empty($data['started']) ? (int) $data['started'] : 0;
        }

        /**
         * The backup being made right now, for the page: ['started' => time, 'type' => …], or null. A lock that can be
         * taken belongs to nobody, whatever its file still says.
         */
        public static function runningBackup()
        {
            if (self::$creating) {
                return null; // This request is the one making it
            }
            $folder = self::backupDir();
            $path   = $folder ? $folder . '/' . self::CREATING : '';
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $handle = $path && is_file($path) ? @fopen($path, 'r') : false;
            if (!$handle) {
                return null;
            }
            $wouldBlock = 0;
            $free       = flock($handle, LOCK_SH | LOCK_NB, $wouldBlock);
            $running    = null;
            $uploading  = $free ? self::uploadInProgress() : 0;
            if ($uploading) {
                $running = ['started' => $uploading, 'type' => 'full', 'uploading' => true];
            }
            if (!$free && $wouldBlock) {
                rewind($handle);
                $data    = json_decode((string) stream_get_contents($handle), true);
                $running = [
                    'started' => is_array($data) && !empty($data['started']) ? (int) $data['started'] : 0,
                    'type'    => is_array($data) && in_array($data['type'] ?? '', ['full', 'files', 'mysql'], true) ? $data['type'] : 'full',
                ];
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($handle);
            return $running;
        }

        /**
         * When an archive waits in the upload queue and its last part ran within the hour (startUpload() touches it), the
         * time of that part; otherwise 0. A queue that stopped moving does not block backups: after an hour
         * abandonedUploads() takes over.
         */
        private static function uploadInProgress()
        {
            $latest = 0;
            foreach (array_keys(self::queuedUploads()) as $name) {
                $path = self::isBackupName((string) $name) ? self::findBackup($name) : false;
                $time = $path ? (int) @filemtime($path) : 0;
                if ($time > time() - HOUR_IN_SECONDS) {
                    $latest = max($latest, $time);
                }
            }
            return $latest;
        }

        /**
         * WP's fatal error handler ends in wp_die(), and exiting inside a shutdown function cancels the
         * remaining ones. This filter fires just before that die, so fatals and timeouts still get cleaned up.
         */
        public static function cleanupTempOnFatal($message)
        {
            self::cleanupTemp();
            return $message;
        }

        /**
         * Deletes what a dead request left behind. A killed process (OOM, FPM timeout) runs no PHP at all,
         * so this runs on every request and is what finally catches those leftovers. Backups in progress
         * hold a shared lock which the OS drops when they die, so holding the exclusive one means nothing
         * is still using these files.
         */
        public static function sweepTemp()
        {
            self::moveOldBackups();

            $folder = self::backupDir();

            $stale = array_merge(
                glob($folder . '/tmp_*') ?: [],
                self::abandonedClones(),
                // Uploads nobody confirmed
                array_filter(glob($folder . '/upload_*.zip') ?: [], function ($path) {
                    return @filemtime($path) < time() - HOUR_IN_SECONDS;
                }),
                // ZipArchive's unfinished output files
                glob($folder . '/*.zip.*') ?: [],
                glob(ABSPATH . 'mysql.zip.*') ?: []
            );

            // Fixed locations used by previous versions of the plugin
            foreach (['backups_mysql', 'restore_mysql', 'restore_full', 'restore_files'] as $legacyFolder) {
                if (file_exists(XAGIO_PATH . '/' . $legacyFolder)) {
                    $stale[] = XAGIO_PATH . '/' . $legacyFolder;
                }
            }
            if (self::isOwnDump(ABSPATH . 'mysql.zip')) {
                $stale[] = ABSPATH . 'mysql.zip';
            }

            // The saved files of a restore belong to XAGIO_MODEL_RESTORE as long as its marker exists. What is left after
            // that could not be put back, so it stays for a week, in case somebody needs it
            $saved = array_filter(glob($folder . '/restore_*') ?: [], function ($path) {
                return @filemtime($path) < time() - WEEK_IN_SECONDS;
            });
            if ($saved && !XAGIO_MODEL_RESTORE::isPending()) {
                $stale = array_merge($stale, $saved);
            }

            $stale = array_merge($stale, self::expiredBackups(), self::abandonedUploads());

            if (empty($stale)) {
                return;
            }

            $free = !is_dir($folder);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $lock = $free ? false : @fopen($folder . '/index.html', 'c');

            if ($lock) {
                $wouldBlock = 0;
                $free       = flock($lock, LOCK_EX | LOCK_NB, $wouldBlock);
                if (!$free && $wouldBlock) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($lock);
                    return; // A backup is running
                }
            }

            foreach ($stale as $path) {
                // Without working locks, only the age can tell whether a file is abandoned
                if ($free || @filemtime($path) < time() - 6 * HOUR_IN_SECONDS) {
                    self::removePath($path);
                }
            }

            if ($lock) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($lock);
            }
        }

        // A new empty folder for a copy of another site, which holds that site's wp-config.php and database
        public static function makeCloneFolder()
        {
            $folder = self::makeBackupDir();
            if ($folder) {
                $folder .= '/clone_' . bin2hex(random_bytes(32));
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
                if (@mkdir($folder, 0700)) {
                    return $folder;
                }
            }
            return false;
        }

        public static function isCloneFolder($path)
        {
            return dirname($path) === self::backupDir() && preg_match('/^clone_[0-9a-f]{64}$/', basename($path)) === 1 && is_dir($path);
        }

        // Copies of another site wait here between two steps of a clone, so only their age tells that nobody needs them
        private static function abandonedClones()
        {
            return array_filter(glob(self::backupDir() . '/clone_*') ?: [], function ($path) {
                return @filemtime($path) < time() - 6 * HOUR_IN_SECONDS;
            });
        }

        // Archives made for cloud storage whose upload died with its request, so that finishUpload() never ran
        private static function abandonedUploads()
        {
            $abandoned = array_filter(self::localBackups(), function ($path) {
                return preg_match('/_backup_(full|files|mysql)_/', basename($path)) && @filemtime($path) < time() - HOUR_IN_SECONDS;
            });
            if (empty($abandoned)) {
                return [];
            }
            $queued = self::queuedUploads();
            return array_filter($abandoned, function ($path) use ($queued) {
                return !isset($queued[basename($path)]);
            });
        }

        // Finished archives, whether made by doCloneBackup or doBackup; old folders only if moving failed
        private static function localBackups()
        {
            $backups = [];
            foreach (array_merge([self::backupDir()], self::oldFolders()) as $folder) {
                $backups = array_merge($backups, self::backupsIn($folder));
            }
            return $backups;
        }

        private static function backupsIn($folder)
        {
            $backups = [];
            foreach (glob($folder . '/*.zip') ?: [] as $path) {
                if (self::isBackupName(basename($path))) {
                    $backups[] = $path;
                }
            }
            return $backups;
        }

        private static function isBackupName($name)
        {
            return strpos($name, 'tmp_') !== 0 && preg_match('/^[A-Za-z0-9._-]+_(full|files|mysql)_[A-Za-z0-9._-]+\.zip$/', $name) === 1;
        }

        // A backup still waiting to be uploaded in chunks must keep its name, the cron events refer to it
        private static function queuedUploads()
        {
            $queued     = [];
            $cron_array = _get_cron_array();
            if (!is_array($cron_array)) {
                return $queued;
            }

            foreach ($cron_array as $cron_hooks) {
                if (!is_array($cron_hooks)) {
                    continue;
                }
                foreach (self::UPLOAD_HOOKS as $xagio_hook) {
                    if (empty($cron_hooks[$xagio_hook])) {
                        continue;
                    }
                    foreach ($cron_hooks[$xagio_hook] as $xagio_event) {
                        if (isset($xagio_event['args'][0])) {
                            $queued[basename((string) $xagio_event['args'][0])] = true;
                        }
                    }
                }
            }

            return $queued;
        }

        private static function expiredBackups()
        {
            $expired = [];
            foreach (self::localBackups() as $path) {
                if (@filemtime($path) < time() - 72 * HOUR_IN_SECONDS) {
                    $expired[] = $path;
                }
            }

            if (!empty($expired)) {
                // Backups from before this limit existed get the same 72 hours, counted from the update.
                // Their old URLs are already dead by then: createTable() has renamed them.
                $rotatedAt = (int) get_option('XAGIO_BACKUP_NAMES_ROTATED');
                if (!$rotatedAt || $rotatedAt > time() - 72 * HOUR_IN_SECONDS) {
                    return [];
                }

                $queued  = self::queuedUploads();
                $expired = array_filter($expired, function ($path) use ($queued) {
                    return !isset($queued[basename($path)]);
                });
            }

            return $expired;
        }

        // Only matters for the folder in uploads, but costs nothing elsewhere. nginx does not read .htaccess
        private static function protectBackupFolder($folder)
        {
            if (!file_exists($folder . '/index.html')) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                @file_put_contents($folder . '/index.html', 'Access Denied');
            }
            if (!file_exists($folder . '/.htaccess')) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                @file_put_contents(
                    $folder . '/.htaccess',
                    "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
                );
            }
        }

        // Earlier names carried only 32 random bits and were shown in the admin HTML, so they can't stay
        private static function rotateBackupNames()
        {
            if (get_option('XAGIO_BACKUP_NAMES_ROTATED')) {
                return;
            }

            $queued = self::queuedUploads();

            foreach (self::localBackups() as $path) {
                $name = basename($path);
                if (isset($queued[$name])) {
                    continue;
                }

                $newName = preg_replace('/(_[0-9a-f]{64})?\.zip$/', '', $name) . '_' . bin2hex(random_bytes(32)) . '.zip';

                // A file that can't be renamed keeps its old URL only until the 72 hour limit removes it
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                @rename($path, dirname($path) . '/' . $newName);
            }

            update_option('XAGIO_BACKUP_NAMES_ROTATED', time());
        }

        // Runs on activation and on every version change
        public static function createTable()
        {
            self::moveOldBackups();
            self::rotateBackupNames();
        }

        /**
         * A one-time URL for one backup, which doesn't reveal the backup's file name.
         *
         * Must keep a single query parameter: older clone.js posts this URL to its own site without
         * encoding it, so a "&" here would cut the URL short and break cloning from those versions.
         */
        private static function createDownloadUrl($backupFile, $deleteAfterDownload)
        {
            $token = bin2hex(random_bytes(32));

            set_transient('xagio_backup_dl_' . hash('sha256', $token), [
                'file'   => basename($backupFile),
                'delete' => $deleteAfterDownload,
            ], HOUR_IN_SECONDS);

            return add_query_arg('xagio_backup_download', $token, home_url('/'));
        }

        // The token is the credential: the site doing the clone downloads this anonymously
        public static function serveDownloadToken()
        {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (empty($_GET['xagio_backup_download'])) {
                return;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $token = sanitize_text_field(wp_unslash($_GET['xagio_backup_download']));
            $key   = 'xagio_backup_dl_' . hash('sha256', $token);
            $entry = false;

            // A HEAD from a link scanner must not use up the token
            if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
                $entry = get_transient($key);
            }

            if (!is_array($entry) || empty($entry['file'])) {
                self::backupNotFound();
            }

            delete_transient($key);

            $path = self::findBackup(basename($entry['file']));
            if (!$path) {
                self::backupNotFound();
            }

            self::streamBackup($path, !empty($entry['delete']));
        }

        public static function localDownloadUrl($name)
        {
            return add_query_arg([
                'action'       => 'xagio_download_local_backup',
                'name'         => rawurlencode($name),
                '_xagio_nonce' => wp_create_nonce('xagio_nonce'),
            ], admin_url('admin-post.php'));
        }

        public static function downloadLocalBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!current_user_can('manage_options')) {
                wp_send_json_error(['message' => 'Permission denied'], 403);
            }

            $name = isset($_GET['name']) ? basename(sanitize_text_field(wp_unslash($_GET['name']))) : '';
            $path = self::findBackup($name);

            if (!$path) {
                self::backupNotFound();
            }

            self::streamBackup($path, false);
        }

        private static function backupNotFound()
        {
            status_header(404);
            nocache_headers();
            exit;
        }

        private static function streamBackup($path, $deleteAfterDownload)
        {
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            @ini_set('zlib.output_compression', 'Off');
            while (ob_get_level()) {
                ob_end_clean();
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $handle = @fopen($path, 'rb');
            if (!$handle) {
                self::backupNotFound();
            }

            $size = filesize($path);

            nocache_headers();
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
            header('CDN-Cache-Control: no-store');
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Content-Type-Options: nosniff');
            header('Content-Type: application/zip');
            header('Content-Length: ' . $size);
            // The saved file doesn't need the secret part of the name
            header('Content-Disposition: attachment; filename="' . preg_replace('/_[0-9a-f]{64}\.zip$/', '.zip', basename($path)) . '"');

            $sent = 0;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_feof
            while (!feof($handle)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                $chunk = fread($handle, 1024 * 1024);
                if ($chunk === false) {
                    break;
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                echo $chunk;
                flush();
                $sent += strlen($chunk);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($handle);

            // A dropped connection ends PHP inside the loop above, so the archive survives for the 72 hour limit
            if ($deleteAfterDownload && $sent === $size && !connection_aborted()) {
                self::removePath($path);
            }

            exit;
        }

        private static function beginTempWork()
        {
            if (self::$tempWorkStarted) {
                return;
            }
            self::$tempWorkStarted = true;

            self::sweepTemp();

            $folder = self::makeBackupDir();
            if (!$folder) {
                return;
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            $lock = @fopen($folder . '/index.html', 'c');
            if ($lock) {
                flock($lock, LOCK_SH);
                self::$tempLock = $lock;
            }

            if (!self::$tempHandlersRegistered) {
                self::$tempHandlersRegistered = true;
                register_shutdown_function(['XAGIO_MODEL_BACKUPS', 'cleanupTemp']);
                add_filter('wp_php_error_message', ['XAGIO_MODEL_BACKUPS', 'cleanupTempOnFatal']);
            }
        }

        // Tells our dump from a mysql.zip the site owner put there: dumps start with 000000_<table>.sql.
        // Versions 5 and 6 put a slash before the name, and version 6 adds a .csv that sorts before its .sql
        private static function isOwnDump($file)
        {
            if (!is_file($file) || !class_exists('ZipArchive')) {
                return false;
            }

            $zip = new ZipArchive();
            if ($zip->open($file) !== true) {
                return false;
            }
            $firstEntry = $zip->getNameIndex(0);
            $isDump     = is_string($firstEntry)
                          && preg_match('~^(/?\d{6}_.+)\.(sql|csv)$~', $firstEntry, $match) === 1
                          && $zip->locateName($match[1] . '.sql') !== false;
            $zip->close();

            return $isDump;
        }

        // Plain PHP on purpose: this runs while the request is dying, when WP_Filesystem may be unusable
        private static function removePath($path)
        {
            try {
                // ZipArchive writes to "<name>.XXXXXX" until it closes
                foreach (glob($path . '.*') ?: [] as $partial) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    @unlink($partial);
                }

                if (is_dir($path) && !is_link($path)) {
                    $items = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($items as $item) {
                        if ($item->isDir() && !$item->isLink()) {
                            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                            @rmdir($item->getPathname());
                        } else {
                            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                            @unlink($item->getPathname());
                        }
                    }
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                    @rmdir($path);
                } elseif (file_exists($path) || is_link($path)) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                    @unlink($path);
                }

                // Sites on FTP filesystems may own these files under a different user
                global $wp_filesystem;
                if (file_exists($path) && !empty($wp_filesystem)) {
                    $wp_filesystem->delete($path, true);
                }
            } catch (Exception $ex) {
                // Whatever survives here gets picked up by the next sweep
                unset($ex);
            }
        }

        private static function defines()
        {
            define('XAGIO_BACKUPS_IGNORE_DOMAINS', filter_var(get_option('XAGIO_BACKUPS_IGNORE_DOMAINS'), FILTER_VALIDATE_BOOLEAN));
        }

        public static function scriptData()
        {
            $xagio_bs = get_option('XAGIO_BACKUP_SPEED', []);
            $bz = get_option('XAGIO_BACKUP_SIZE', '');

            $backup_speed = [
                'grade'      => isset($xagio_bs['grade']) ? esc_html($xagio_bs['grade']) : '',
                'time_taken' => isset($xagio_bs['time_taken']) ? esc_html($xagio_bs['time_taken']) : ''
            ];

            wp_localize_script('xagio_backup', 'xagio_backup', [
                'backup_speed' => $backup_speed,
                'backup_size'  => esc_html($bz)
            ]);
        }

        // Upload action hooks shared by processUploadQueues() and purgeDeadUploadEvents().
        // The first argument of every one of these events is the local backup path.
        const UPLOAD_HOOKS = array(
            'XAGIO_OnedriveClient_Process_Upload',
            'XAGIO_GoogleDrive_Process_Upload',
            'XAGIO_Dropbox_Process_Upload',
            'XAGIO_S3_Process_Upload',
        );

        /**
         * Remove every scheduled upload event whose local backup file no longer exists.
         *
         * wp_unschedule_event() keys on md5(serialize($args)) and silently misses when the
         * stored key no longer matches, which leaves an event that fires on every page load
         * and reports the same error to the Panel each time. This rewrites the cron array
         * directly, so it does not depend on the args hash.
         *
         * @param string|null $only_path Limit the purge to events for this file. NULL purges all dead upload events.
         *
         * @return int Number of events removed.
         */
        public static function purgeDeadUploadEvents($only_path = null)
        {
            $cron_array = _get_cron_array();
            if (empty($cron_array) || !is_array($cron_array)) {
                return 0;
            }

            $removed = 0;

            foreach ($cron_array as $xagio_timestamp => $cron_hooks) {
                // The cron option carries a top-level 'version' key next to the timestamp buckets.
                if (!is_int($xagio_timestamp) || !is_array($cron_hooks)) {
                    continue;
                }

                foreach (self::UPLOAD_HOOKS as $xagio_hook) {
                    if (empty($cron_hooks[$xagio_hook])) {
                        continue;
                    }

                    foreach ($cron_hooks[$xagio_hook] as $xagio_unique_id => $xagio_event) {
                        $xagio_path = isset($xagio_event['args'][0]) ? (string) $xagio_event['args'][0] : '';

                        if ($only_path !== null && $xagio_path !== $only_path) {
                            continue;
                        }

                        if ($xagio_path !== '' && file_exists(self::currentPath($xagio_path))) {
                            continue;
                        }

                        unset($cron_array[$xagio_timestamp][$xagio_hook][$xagio_unique_id]);
                        $removed++;
                    }

                    if (empty($cron_array[$xagio_timestamp][$xagio_hook])) {
                        unset($cron_array[$xagio_timestamp][$xagio_hook]);
                    }
                }

                if (empty($cron_array[$xagio_timestamp])) {
                    unset($cron_array[$xagio_timestamp]);
                }
            }

            if ($removed > 0) {
                _set_cron_array($cron_array);
            }

            return $removed;
        }

        /**
         * Schedule the next upload chunk. One chunk per cron run; the next one runs on the next
         * cron tick (or the admin-load fallback in processUploadQueues()).
         *
         * @param string $hook        Upload hook name.
         * @param array  $upload_data Arguments for the next chunk.
         */
        public static function continueUpload($hook, array $upload_data)
        {
            wp_schedule_single_event(time() + 10, $hook, $upload_data);
        }

        // Runs before every upload step: during it nothing is queued, and the fresh time tells abandonedUploads() it is alive
        public static function startUpload($path)
        {
            $path = self::currentPath($path);
            if (file_exists($path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
                @touch($path);
            }
        }

        /**
         * Runs after every upload step. When the step planned no next one, the upload is over: done, or failed for good.
         * A failed one must not leave the archive behind.
         */
        public static function finishUpload($path)
        {
            $path = self::currentPath($path);
            if (self::isBackupName(basename($path)) && !isset(self::queuedUploads()[basename($path)])) {
                self::removePath($path);
            }
        }

        public static function processUploadQueues()
        {
            // Drop upload events whose local file is gone before anything can fire them.
            self::purgeDeadUploadEvents();

            // List of upload action hooks to check.
            $upload_hooks = self::UPLOAD_HOOKS;

            // Retrieve the current cron array.
            $cron_array = _get_cron_array();
            if (empty($cron_array)) {
                return;
            }

            // Use the current time (in GMT) to compare with scheduled timestamps.
            $current_time    = time();
            $delay_threshold = 600; // 10 minutes in seconds

            // Loop through each scheduled timestamp.
            foreach ($cron_array as $xagio_timestamp => $cron_hooks) {
                // Only process events that are at least 10 minutes overdue.
                if ($xagio_timestamp > $current_time - $delay_threshold) {
                    continue;
                }

                // Loop through each of our defined hooks.
                foreach ($upload_hooks as $xagio_hook) {
                    if (!empty($cron_hooks[$xagio_hook])) {
                        foreach ($cron_hooks[$xagio_hook] as $xagio_unique_id => $xagio_event) {
                            // Retrieve the event's arguments, if any.
                            $xagio_args = isset($xagio_event['args']) ? $xagio_event['args'] : array();

                            // Unschedule the event so it doesn't run again.
                            wp_unschedule_event($xagio_timestamp, $xagio_hook, $xagio_args);

                            // Run the action immediately with its arguments.
                            do_action($xagio_hook, ...$xagio_args);
                        }
                    }
                }
            }
        }


        public static function initialize()
        {
            self::sweepTemp();

            self::serveDownloadToken();

            self::loadClasses();

            add_action('admin_enqueue_scripts', function () {
                if (isset($_GET['page'])) {
                    $current_screen = sanitize_text_field(wp_unslash($_GET['page']));
                    if ($current_screen === 'xagio-clone') {
                        // Disable the Heartbeat API
                        wp_deregister_script('heartbeat');
                    }
                }
            });

            add_action('admin_print_scripts', [
                'XAGIO_MODEL_BACKUPS',
                'scriptData'
            ]);

            XAGIO_MODEL_BACKUPS::defines();

            // Add cron schedules
            add_filter("cron_schedules", [
                "XAGIO_MODEL_BACKUPS",
                "customSchedules"
            ]);

            // Schedule backups, only while the site is connected to Xagio (doBackup pauses them otherwise)
            if (XAGIO_LICENSE::isLicenseSet()) {
                delete_option('XAGIO_BACKUPS_PAUSED_NOTICE');
                if (!wp_next_scheduled('xagio_doBackup')) {
                    $backup_date = get_option('XAGIO_BACKUP_DATE');
                    wp_schedule_event(time(), $backup_date, 'xagio_doBackup');
                }
            }

            add_action('admin_notices', [
                'XAGIO_MODEL_BACKUPS',
                'pausedNotice'
            ]);

            // Set Crons
            add_action("xagio_doBackup", [
                "XAGIO_MODEL_BACKUPS",
                "doBackup"
            ]);

            add_action('XAGIO_OnedriveClient_Process_Upload', [
                'XAGIO_OnedriveClient',
                'processUploadQueue'
            ], 10, 5);

            add_action('XAGIO_GoogleDrive_Process_Upload', array(
                'XAGIO_GoogleDrive',
                'processUploadQueue'
            ), 10, 5);

            add_action('XAGIO_Dropbox_Process_Upload', array(
                'XAGIO_DropboxClient',
                'processUploadQueue'
            ), 10, 6);

            add_action('XAGIO_S3_Process_Upload', array(
                'XAGIO_S3',
                'processUploadQueue'
            ), 10, 7);

            foreach (self::UPLOAD_HOOKS as $xagio_hook) {
                add_action($xagio_hook, ['XAGIO_MODEL_BACKUPS', 'startUpload'], 5, 1);
                add_action($xagio_hook, ['XAGIO_MODEL_BACKUPS', 'finishUpload'], 20, 1);
            }

            // check if action is scheduled
            if (!wp_next_scheduled('xagio_calculate_backup_size')) {
                wp_schedule_event(time(), 'daily', 'xagio_calculate_backup_size');
            }

            // Load Backup Keys
            self::loadKeys();

            self::processUploadQueues();

            if (!XAGIO_HAS_ADMIN_PERMISSIONS)
                return;

            add_action("admin_post_xagio_create_backup", [
                "XAGIO_MODEL_BACKUPS",
                "createBackup"
            ]);
            add_action("admin_post_xagio_download_local_backup", [
                "XAGIO_MODEL_BACKUPS",
                "downloadLocalBackup"
            ]);
            add_action("admin_post_xagio_remove_backup", [
                "XAGIO_MODEL_BACKUPS",
                "removeBackup"
            ]);

            // Restore
            add_action("wp_ajax_xagio_restore_full_backup", [
                "XAGIO_MODEL_BACKUPS",
                "restoreFullBackup"
            ]);
            add_action("wp_ajax_xagio_restore_file_backup", [
                "XAGIO_MODEL_BACKUPS",
                "restoreFileBackup"
            ]);
            add_action("wp_ajax_xagio_restore_mysql_backup", [
                "XAGIO_MODEL_BACKUPS",
                "restoreMySQLBackup"
            ]);
            add_action("admin_post_xagio_restore_backup", [
                "XAGIO_MODEL_BACKUPS",
                "restoreBackup"
            ]);
            add_action("admin_post_xagio_save_backup_settings", [
                "XAGIO_MODEL_BACKUPS",
                "saveSettings"
            ]);

            add_action("admin_post_xagio_save_backup_amazons3_settings", [
                "XAGIO_MODEL_BACKUPS",
                "saveAmazonS3Settings"
            ]);

            add_action("admin_post_xagio_get_backups", [
                "XAGIO_MODEL_BACKUPS",
                "getBackups"
            ]);
            add_action("admin_post_xagio_download_backup", [
                "XAGIO_MODEL_BACKUPS",
                "downloadBackup"
            ]);
            add_action("admin_post_xagio_delete_backup", [
                "XAGIO_MODEL_BACKUPS",
                "deleteBackup"
            ]);

            add_action("admin_post_xagio_check_backup_speed", [
                "XAGIO_MODEL_BACKUPS",
                "checkSpeed"
            ]);
            add_action("admin_post_xagio_check_backup_size", [
                "XAGIO_MODEL_BACKUPS",
                "calculateBackupSize"
            ]);

            add_action('xagio_calculate_backup_size', [
                'XAGIO_MODEL_BACKUPS',
                'calculateBackupSize'
            ]);
        }

        public static function checkSpeed()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            update_option('XAGIO_BACKUP_SPEED', xagio_backup_speed());
        }

        public static function calculateBackupSize()
        {
            update_option("XAGIO_BACKUP_SIZE", xagio_calculate_backup_size());
        }

        public static function getBackups()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['storage'], $_SERVER['HTTP_HOST'])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $storage = sanitize_text_field(wp_unslash($_POST["storage"]));

            // Get domain of current website
            $domain = self::getName(site_url());

            try {

                switch ($storage) {

                    case 'dropbox':
                        xagio_jsonc(self::getBackups_Dropbox($domain));
                        break;

                    case 'onedrive':
                        xagio_jsonc(self::getBackups_Onedrive($domain));
                        break;

                    case 'googledrive':
                        xagio_jsonc(self::getBackups_GoogleDrive($domain));
                        break;

                    case 'amazons3':
                        xagio_jsonc(self::getBackups_AmazonS3($domain));
                        break;

                    default:
                        xagio_json('error', 'Unknown storage method.');
                        break;
                }

            } catch (Exception $ex) {

                xagio_json('error', $ex->getMessage());

            }

        }

        public static function downloadBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['storage'], $_POST['backup'], $_POST['id'], $_SERVER['HTTP_HOST'])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $storage = sanitize_text_field(wp_unslash($_POST['storage']));
            $xagio_backup  = sanitize_text_field(wp_unslash($_POST['backup']));
            $id      = sanitize_text_field(wp_unslash($_POST['id']));

            if (empty($storage) || $xagio_backup == NULL || $id == NULL) {
                xagio_json('error', 'Fields are empty. Bye.');
                exit;
            }

            // Get domain of current website
            $domain = sanitize_url(sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])));

            try {

                switch ($storage) {

                    case 'dropbox':
                        xagio_jsonc(self::downloadBackup_Dropbox($domain, $xagio_backup));
                        break;

                    case 'onedrive':
                        xagio_jsonc(self::downloadBackup_Onedrive($domain, $xagio_backup));
                        break;

                    case 'googledrive':
                        xagio_jsonc(self::downloadBackup_GoogleDrive($xagio_backup));
                        break;

                    case 'amazons3':
                        xagio_jsonc(self::downloadBackup_AmazonS3($id));
                        break;

                    default:
                        xagio_json('error', 'Unknown storage method.');
                        break;
                }

            } catch (Exception $ex) {

                xagio_json('error', $ex->getMessage());

            }

        }

        public static function deleteBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['storage'], $_POST['backup'], $_POST['id'], $_SERVER['HTTP_HOST'])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $storage = sanitize_text_field(wp_unslash($_POST['storage']));
            $xagio_backup  = sanitize_text_field(wp_unslash($_POST['backup']));
            $id      = sanitize_text_field(wp_unslash($_POST['id']));

            if (empty($storage) || $xagio_backup == NULL) {
                xagio_json('error', 'Fields are empty. Bye.');
                exit;
            }

            // Get domain of current website
            $domain = self::getName(site_url());

            try {

                switch ($storage) {

                    case 'dropbox':
                        xagio_jsonc(self::deleteBackup_Dropbox($domain, $xagio_backup));
                        break;

                    case 'onedrive':
                        xagio_jsonc(self::deleteBackup_Onedrive($domain, $xagio_backup));
                        break;

                    case 'googledrive':
                        xagio_jsonc(self::deleteBackup_GoogleDrive($id));
                        break;

                    case 'amazons3':
                        xagio_jsonc(self::deleteBackup_AmazonS3($id));
                        break;

                    default:
                        xagio_json('error', 'Unknown storage method.');
                        break;
                }

            } catch (Exception $ex) {

                xagio_json('error', $ex->getMessage());

            }

        }

        /*
         *  Downloading Backups
         */
        private static function downloadBackup_Dropbox($domain, $xagio_backup)
        {
            $xagio_tokens = self::loadTokens('XAGIO_DropboxClient');

            // check the token
            $backup_DropboxAccessToken = isset($xagio_tokens["dropbox"]) ? $xagio_tokens["dropbox"] : "";

            // check if empty
            if (empty($backup_DropboxAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Dropbox credentials. Please fill your Dropbox credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_DropboxClient = new XAGIO_DropboxClient(
                $backup_DropboxAccessToken
            );

            $folder = self::getName(site_url());

            $xagio_result = $XAGIO_DropboxClient->GetLink('/' . $folder . '/' . $xagio_backup);

            if (isset($xagio_result['link'])) {
                return array(
                    'status'  => 'success',
                    'message' => 'Successfully retrieved backup temporary URL!',
                    'data'    => $xagio_result['link']
                );
            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'There was a problem while requesting temporary download URL from Dropbox, you will have to download this backup manually.'
                );
            }

        }

        private static function downloadBackup_Onedrive($domain, $xagio_backup)
        {
            $xagio_tokens = self::loadTokens('XAGIO_OnedriveClient');

            // check the token
            $backup_OnedriveAccessToken = isset($xagio_tokens["onedrive"]) ? $xagio_tokens["onedrive"] : "";

            // check if empty
            if (empty($backup_OnedriveAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing OneDrive credentials. Please fill your OneDrive credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_OnedriveClient = new XAGIO_OnedriveClient();

            $XAGIO_OnedriveClient->SetAccessToken(
                $backup_OnedriveAccessToken
            );

            $XAGIO_OnedriveClient->renewAccessToken();

            $xagio_result = $XAGIO_OnedriveClient->GetFileFolder('/drive/root:/xagio/' . $xagio_backup);

            if (isset($xagio_result["@microsoft.graph.downloadUrl"])) {
                return array(
                    'status'  => 'success',
                    'message' => 'Successfully retrieved backup temporary URL!',
                    'data'    => $xagio_result["@microsoft.graph.downloadUrl"]
                );
            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'There was a problem while requesting temporary download URL from OneDrive, you will have to download this backup manually.'
                );
            }


        }

        private static function downloadBackup_GoogleDrive($xagio_backup)
        {
            $xagio_tokens = self::loadTokens('XAGIO_GoogleDrive');

            // check the token
            $backup_XAGIO_GoogleDriveAccessToken = isset($xagio_tokens["googledrive"]) ? $xagio_tokens["googledrive"] : "";

            // check if empty
            if (empty($backup_XAGIO_GoogleDriveAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Google Drive credentials. Please fill your Google Drive credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_GoogleDriveClient = new XAGIO_GoogleDrive(
                $backup_XAGIO_GoogleDriveAccessToken
            );

            $xagio_result = $XAGIO_GoogleDriveClient->FindFiles($xagio_backup);

            if (isset($xagio_result['items'][0])) {
                return array(
                    'status'  => 'redirect',
                    'message' => 'Successfully retrieved backup temporary URL!',
                    'data'    => $xagio_result['items'][0]['webContentLink']
                );
            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'There was a problem while requesting temporary download URL from Google Drive, you will have to download this backup manually.'
                );
            }

        }

        private static function downloadBackup_AmazonS3($id)
        {
            $xagio_tokens = self::loadTokens('XAGIO_S3');

            $backup_AmazonAccessKey = isset($xagio_tokens["amazon"]["access_key"]) ? $xagio_tokens["amazon"]["access_key"] : "";
            $backup_AmazonSecretKey = isset($xagio_tokens["amazon"]["secret_key"]) ? $xagio_tokens["amazon"]["secret_key"] : "";
            $backup_AmazonBucket    = isset($xagio_tokens["amazon"]["bucket"]) ? $xagio_tokens["amazon"]["bucket"] : "";
            $backup_AmazonRegion    = isset($xagio_tokens["amazon"]["region"]) ? $xagio_tokens["amazon"]["region"] : "";

            // if any of these is empty, return error
            if (empty($backup_AmazonAccessKey) || empty($backup_AmazonSecretKey) || empty($backup_AmazonBucket) || empty($backup_AmazonRegion)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Amazon S3 credentials. Please fill your Amazon S3 credentials on the Settings page.'
                );
            }

            $S3 = new XAGIO_S3(
                $backup_AmazonAccessKey, $backup_AmazonSecretKey, $backup_AmazonRegion, $backup_AmazonBucket
            );

            return array(
                'status'  => 'redirect',
                'message' => 'Successfully retrieved backup temporary URL!',
                'data'    => $S3->get_download_link($id)
            );


        }


        /*
         *  Deleting Backups
         */
        private static function deleteBackup_Dropbox($domain, $xagio_backup)
        {
            $xagio_tokens = self::loadTokens('XAGIO_DropboxClient');

            // check the token
            $backup_DropboxAccessToken = isset($xagio_tokens["dropbox"]) ? $xagio_tokens["dropbox"] : "";

            // check if empty
            if (empty($backup_DropboxAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Dropbox credentials. Please fill your Dropbox credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_DropboxClient = new XAGIO_DropboxClient(
                $backup_DropboxAccessToken
            );

            $folder = self::getName(site_url());
            $xagio_result = $XAGIO_DropboxClient->Delete('/' . $folder . '/' . $xagio_backup);

            if (isset($xagio_result['name'])) {
                return array(
                    'status'  => 'success',
                    'message' => 'Successfully deleted backup!'
                );
            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'There was a problem while deleting this backup! You will have to manually delete it from your specified storage.'
                );
            }

        }

        private static function deleteBackup_Onedrive($domain, $xagio_backup)
        {
            $xagio_tokens = self::loadTokens('XAGIO_OnedriveClient');

            // check the token
            $backup_OnedriveAccessToken = isset($xagio_tokens["onedrive"]) ? $xagio_tokens["onedrive"] : "";

            // check if empty
            if (empty($backup_OnedriveAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing OneDrive credentials. Please fill your OneDrive credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_OnedriveClient = new XAGIO_OnedriveClient();

            $XAGIO_OnedriveClient->SetAccessToken(
                $backup_OnedriveAccessToken
            );
            $XAGIO_OnedriveClient->renewAccessToken();

            $xagio_result = $XAGIO_OnedriveClient->deleteCall('/drive/root:/xagio/' . $xagio_backup);

            if ($xagio_result === 204) {
                return array(
                    'status'  => 'success',
                    'message' => 'Successfully deleted backup!'
                );
            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'There was a problem while deleting this backup! You will have to manually delete it from your specified storage.'
                );
            }


        }

        private static function deleteBackup_GoogleDrive($id)
        {
            $xagio_tokens = self::loadTokens('XAGIO_GoogleDrive');

            // check the token
            $backup_XAGIO_GoogleDriveAccessToken = isset($xagio_tokens["googledrive"]) ? $xagio_tokens["googledrive"] : "";

            // check if empty
            if (empty($backup_XAGIO_GoogleDriveAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Google Drive credentials. Please fill your Google Drive credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_GoogleDriveClient = new XAGIO_GoogleDrive(
                $backup_XAGIO_GoogleDriveAccessToken
            );

            $out = $XAGIO_GoogleDriveClient->Delete($id);
            if (isset($out['error'])) {
                return array(
                    'status'  => 'error',
                    'message' => $out['error']['message']
                );
            }

            return array(
                'status'  => 'success',
                'message' => 'Successfully deleted backup!'
            );

        }

        private static function deleteBackup_AmazonS3($id)
        {
            $xagio_tokens = self::loadTokens('XAGIO_S3');

            $backup_AmazonAccessKey = isset($xagio_tokens["amazon"]["access_key"]) ? $xagio_tokens["amazon"]["access_key"] : "";
            $backup_AmazonSecretKey = isset($xagio_tokens["amazon"]["secret_key"]) ? $xagio_tokens["amazon"]["secret_key"] : "";
            $backup_AmazonBucket    = isset($xagio_tokens["amazon"]["bucket"]) ? $xagio_tokens["amazon"]["bucket"] : "";
            $backup_AmazonRegion    = isset($xagio_tokens["amazon"]["region"]) ? $xagio_tokens["amazon"]["region"] : "";

            // if any of these is empty, return error
            if (empty($backup_AmazonAccessKey) || empty($backup_AmazonSecretKey) || empty($backup_AmazonBucket) || empty($backup_AmazonRegion)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Amazon S3 credentials. Please fill your Amazon S3 credentials on the Settings page.'
                );
            }

            $S3 = new XAGIO_S3(
                $backup_AmazonAccessKey, $backup_AmazonSecretKey, $backup_AmazonRegion, $backup_AmazonBucket
            );

            if ($S3->remove_file($id)) {
                return array(
                    'status'  => 'success',
                    'message' => 'Successfully deleted selected backup!'
                );
            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'Failed to delete selected backup! Please remove it manually!'
                );
            }


        }

        /*
         *  Listing Backups
         */
        private static function getBackups_Dropbox($domain)
        {
            $xagio_tokens = self::loadTokens('XAGIO_DropboxClient');

            // check the token
            $backup_DropboxAccessToken = isset($xagio_tokens["dropbox"]) ? $xagio_tokens["dropbox"] : "";

            // check if empty
            if (empty($backup_DropboxAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Dropbox credentials. Please fill your Dropbox credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_DropboxClient = new XAGIO_DropboxClient(
                $backup_DropboxAccessToken
            );

            $folder = self::getName(site_url());

            $xagio_files = $XAGIO_DropboxClient->ListFolder($folder);

            if ($xagio_files == false) {
                return array(
                    'status'  => 'info',
                    'message' => 'There are still no backups for this website. Please try again later.'
                );
            } else {
                $xagio_output = array();
                foreach ($xagio_files['entries'] as $xagio_file) {
                    if ($xagio_file['.tag'] == 'file' && strpos($xagio_file['name'], $folder) !== false) {
                        $xagio_output[] = array(
                            'file' => $xagio_file['name'],
                            'size' => $xagio_file['size'],
                            'date' => $xagio_file['client_modified'],
                            'id'   => $xagio_file['id']
                        );
                    }
                }
                usort($xagio_output, function ($a, $b) {
                    if ($a['date'] == $b['date']) {
                        return 0;
                    }
                    return ($a['date'] > $b['date']) ? -1 : 1;
                });
                return array(
                    'status'  => 'success',
                    'message' => 'Retrieved backups from Dropbox.',
                    'files'   => $xagio_output
                );
            }
        }

        private static function getBackups_Onedrive($domain)
        {
            $xagio_tokens = self::loadTokens('XAGIO_OnedriveClient');

            // check the token
            $backup_OnedriveAccessToken = isset($xagio_tokens["onedrive"]) ? $xagio_tokens["onedrive"] : "";

            // check if empty
            if (empty($backup_OnedriveAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing OneDrive credentials. Please fill your OneDrive credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_OnedriveClient = new XAGIO_OnedriveClient();

            $XAGIO_OnedriveClient->SetAccessToken(
                $backup_OnedriveAccessToken
            );
            $XAGIO_OnedriveClient->renewAccessToken();

            $folder = self::getName(site_url());
            $xagio_files  = $XAGIO_OnedriveClient->GetFileFolder("/drive/root:/xagio:/children?\$filter=startswith(name, '$folder')");

            if (isset($xagio_files['error']) || sizeof(@$xagio_files["value"]) == 0) {
                return array(
                    'status'  => 'info',
                    'message' => 'There are still no backups for this website. Please try again later.'
                );
            } else {
                $xagio_backups = $xagio_files["value"];
                $xagio_output  = array();
                foreach ($xagio_backups as $xagio_backup) {
                    $mystring = $xagio_backup["name"];
                    $pos      = strpos($mystring, $folder);
                    if ($pos === false) {
                        continue;
                    } else {
                        if ($pos == 0) {
                            $xagio_output[] = array(
                                'file' => $xagio_backup["name"],
                                'size' => $xagio_backup['size'],
                                'date' => gmdate('Y-m-d H:i:s', strtotime($xagio_backup["lastModifiedDateTime"])),
                                'id'   => $xagio_backup['id']
                            );
                        } else {
                            continue;
                        }
                    }
                }
                if (sizeof($xagio_output) == 0) {
                    return array(
                        'status'  => 'info',
                        'message' => 'There are still no backups for this website. Please try again later.'
                    );
                } else {
                    usort($xagio_output, function ($a, $b) {
                        if ($a['date'] == $b['date']) {
                            return 0;
                        }
                        return ($a['date'] > $b['date']) ? -1 : 1;
                    });
                    return array(
                        'status'  => 'success',
                        'message' => 'Retrieved backups from OneDrive.',
                        'files'   => $xagio_output
                    );
                }
            }

        }

        private static function getBackups_GoogleDrive($domain)
        {
            $xagio_tokens = self::loadTokens('XAGIO_GoogleDrive');

            // check the token
            $backup_GoogleDriveAccessToken = isset($xagio_tokens["googledrive"]) ? $xagio_tokens["googledrive"] : "";

            // check if empty
            if (empty($backup_GoogleDriveAccessToken)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Google Drive credentials. Please fill your Google Drive credentials on the Settings page.'
                );
            }

            // Initialize the class
            $XAGIO_GoogleDriveClient = new XAGIO_GoogleDrive(
                $backup_GoogleDriveAccessToken
            );

            $folder = self::getName(site_url());
            $xagio_files  = $XAGIO_GoogleDriveClient->ListFiles($folder);

            if (isset($xagio_files['error']) || $xagio_files == false) {
                return array(
                    'status'  => 'info',
                    'message' => 'There are still no backups for this website. Please try again later.'
                );
            } else {
                $xagio_output = array();

                foreach ($xagio_files['items'] as $xagio_file) {
                    $xagio_output[] = array(
                        'file' => $xagio_file['title'],
                        'size' => $xagio_file['fileSize'],
                        'date' => $xagio_file['createdDate'],
                        'id'   => $xagio_file['id']
                    );
                }
                usort($xagio_output, function ($a, $b) {
                    if ($a['date'] == $b['date']) {
                        return 0;
                    }
                    return ($a['date'] > $b['date']) ? -1 : 1;
                });
                return array(
                    'status'  => 'success',
                    'message' => 'Retrieved backups from Google Drive.',
                    'files'   => $xagio_output
                );
            }


        }

        private static function getBackups_AmazonS3($domain)
        {
            $xagio_tokens = self::loadTokens('XAGIO_S3');

            $backup_AmazonAccessKey = isset($xagio_tokens["amazon"]["access_key"]) ? $xagio_tokens["amazon"]["access_key"] : "";
            $backup_AmazonSecretKey = isset($xagio_tokens["amazon"]["secret_key"]) ? $xagio_tokens["amazon"]["secret_key"] : "";
            $backup_AmazonBucket    = isset($xagio_tokens["amazon"]["bucket"]) ? $xagio_tokens["amazon"]["bucket"] : "";
            $backup_AmazonRegion    = isset($xagio_tokens["amazon"]["region"]) ? $xagio_tokens["amazon"]["region"] : "";

            // if any of these is empty, return error
            if (empty($backup_AmazonAccessKey) || empty($backup_AmazonSecretKey) || empty($backup_AmazonBucket) || empty($backup_AmazonRegion)) {
                return array(
                    'status'  => 'error',
                    'message' => 'Missing Amazon S3 credentials. Please fill your Amazon S3 credentials on the Settings page.'
                );
            }

            $S3 = new XAGIO_S3(
                $backup_AmazonAccessKey, $backup_AmazonSecretKey, $backup_AmazonRegion, $backup_AmazonBucket
            );

            $folder   = self::getFolderName($domain);
            $contents = $S3->list_files($folder);

            if (!is_wp_error($contents)) {

                $xagio_output = array();

                foreach ($contents as $xagio_file) {

                    $xagio_name = str_replace($domain . '/', '', $xagio_file['Key']);
                    if (empty($xagio_name))
                        continue;

                    $xagio_output[] = array(
                        'file' => str_replace($domain . '/', '', $xagio_file['Key']),
                        'size' => $xagio_file['Size'],
                        'date' => gmdate('Y-m-d H:i:s', strtotime($xagio_file['LastModified'])),
                        'id'   => $xagio_file['Key']
                    );
                }

                usort($xagio_output, function ($a, $b) {
                    if ($a['date'] == $b['date']) {
                        return 0;
                    }
                    return ($a['date'] > $b['date']) ? -1 : 1;
                });

                return array(
                    'status'  => 'success',
                    'message' => 'Retrieved backups from Amazon S3.',
                    'files'   => $xagio_output
                );

            } else {
                return array(
                    'status'  => 'error',
                    'message' => 'Failed to list files from ' . $bucket[0] . ' Amazon S3 bucket. Please verify that your bucket exists!'
                );
            }


        }


        /*
         *  Utilities
         */
        private static function getFolderName($domain)
        {
            return str_replace(".", "_", $domain);
        }

        public static function loadTokens($class)
        {
            return get_option("XAGIO_BACKUP_SETTINGS");
        }

        public static function loadClasses()
        {
            $class_dir = dirname(__FILE__) . "/../ext/";

            require_once $class_dir . 'XAGIO_DropboxClient.php';
            require_once $class_dir . 'XAGIO_GoogleDrive.php';
            require_once $class_dir . 'XAGIO_OnedriveClient.php';
            require_once $class_dir . 'XAGIO_S3.php';
        }

        private static function checkIfBackupLocationIsSet($xagio_location)
        {

            $xagio_tokens = get_option("XAGIO_BACKUP_SETTINGS");

            if ($xagio_location === "dropbox") {
                if (empty($xagio_tokens["dropbox"]["access_token"])) {
                    return false;
                }
            } else if ($xagio_location === "onedrive") {
                if (empty($xagio_tokens["onedrive"]["access_token"])) {
                    return false;
                }
            } else if ($xagio_location === "googledrive") {
                if (empty($xagio_tokens["googledrive"]['access_token'])) {
                    return false;
                }
            }

            return true;
        }

        public static function saveAmazonS3Settings()
        {
            // amazon_s3_key
            // amazon_s3_secret
            // amazon_s3_bucket
            // amazon_s3_region

            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            // check if AmazonS3 configuration is valid by trying to connect to the bucket
            $backup_AmazonAccessKey = sanitize_text_field(wp_unslash($_POST["amazon_s3_key"]));
            $backup_AmazonSecretKey = sanitize_text_field(wp_unslash($_POST["amazon_s3_secret"]));
            $backup_AmazonBucket    = sanitize_text_field(wp_unslash($_POST["amazon_s3_bucket"]));
            $backup_AmazonRegion    = sanitize_text_field(wp_unslash($_POST["amazon_s3_region"]));

            if (empty($backup_AmazonAccessKey) || empty($backup_AmazonSecretKey) || empty($backup_AmazonBucket) || empty($backup_AmazonRegion)) {
                xagio_json('error', 'Please fill in all the fields.');
            }

            $S3 = new XAGIO_S3(
                $backup_AmazonAccessKey, $backup_AmazonSecretKey, $backup_AmazonRegion, $backup_AmazonBucket
            );

            $domain = wp_parse_url(get_site_url(), PHP_URL_HOST);

            $folder   = self::getFolderName($domain);
            $contents = $S3->list_files($folder);

            if (is_wp_error($contents)) {
                xagio_json('error', 'Failed to connect to Amazon S3. Please check your credentials and try again.');
            }

            $xagio_tokens = get_option("XAGIO_BACKUP_SETTINGS");

            // Update the settings
            $xagio_tokens["amazon"] = [
                "access_key" => $backup_AmazonAccessKey,
                "secret_key" => $backup_AmazonSecretKey,
                "bucket"     => $backup_AmazonBucket,
                "region"     => $backup_AmazonRegion
            ];

            update_option("XAGIO_BACKUP_SETTINGS", $xagio_tokens);

            XAGIO_SYNC::updateBackupSettings();

            xagio_json('success', 'Amazon S3 settings have been saved.');

        }

        public static function saveSettings()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['location'], $_POST["copies"], $_POST["frequency"])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $xagio_location  = sanitize_text_field(wp_unslash($_POST["location"]));
            $xagio_copies    = sanitize_text_field(wp_unslash($_POST["copies"]));
            $xagio_frequency = sanitize_text_field(wp_unslash($_POST["frequency"]));

            if (empty($xagio_location) || empty($xagio_copies) || empty($xagio_frequency)) {
                return;
            }

            if (!self::checkIfBackupLocationIsSet($xagio_location)) {
                xagio_json('error', 'This location is not set up yet. Please set it up first.');
            }

            update_option("XAGIO_BACKUP_LOCATION", $xagio_location);
            update_option("XAGIO_BACKUP_LIMIT", $xagio_copies);
            update_option("XAGIO_BACKUP_DATE", $xagio_frequency);


            if ($xagio_frequency == 'never') {
                $next_timestamp = wp_next_scheduled('xagio_doBackup');
                if ($next_timestamp !== false) {
                    wp_unschedule_event($next_timestamp, 'xagio_doBackup');
                }
            } else {
                if (!wp_next_scheduled('xagio_doBackup')) {
                    wp_schedule_event(time(), $xagio_frequency, 'xagio_doBackup');
                }
            }

            XAGIO_SYNC::updateBackupSettings();

            xagio_json('success', 'Backup settings have been saved.');
        }

        public static function customSchedules($schedules)
        {
            if (!isset($schedules["biweekly"])) {
                $schedules["biweekly"] = [
                    "interval" => 1209600,
                    "display"  => "Once every two weeks",
                ];
            }
            if (!isset($schedules["monthly"])) {
                $schedules["monthly"] = [
                    "interval" => 2419200,
                    "display"  => "Once every month",
                ];
            }
            return $schedules;
        }

        /**
         * Restores a backup from the cloud storage, on request of the panel: XAGIO_API::restPermissionCheck() has made
         * sure of that. There is no browser and so no nonce here.
         *
         * @param string $storage      dropbox, onedrive, googledrive or amazons3.
         * @param string $xagio_backup File name.
         * @param string $backup_id    The storage's own id: Google Drive's file id, Amazon's object key.
         */
        public static function restoreBackupHandler($storage, $xagio_backup, $backup_id)
        {
            if (!current_user_can('manage_options')) {
                return [
                    "status"  => "error",
                    "message" => "Permission denied.",
                ];
            }

            $xagio_backup = basename($xagio_backup);

            if (!self::makeBackupDir()) {
                return [
                    "status"  => "error",
                    "message" => self::NO_FOLDER,
                ];
            }
            $started = XAGIO_MODEL_RESTORE::begin($xagio_backup);
            if ($started !== true) {
                return [
                    "status"  => "error",
                    "message" => $started,
                ];
            }
            $localFile = self::tempPath('.zip');

            try {
                $problem = self::downloadFromStorage($storage, $xagio_backup, $backup_id, $localFile);
            } catch (Throwable $ex) {
                $problem = $ex->getMessage();
            }
            if ($problem !== null) {
                return XAGIO_MODEL_RESTORE::fail("Could not download the backup to " . self::getName(site_url(), true) . ". " . $problem);
            }

            return XAGIO_MODEL_RESTORE::run($localFile, $xagio_backup);
        }

        public static function restoredMessage($xagio_backup)
        {
            return "Successfully restored " . $xagio_backup . " on " . self::getName(site_url(), true) . "!";
        }

        // Returns null, or why it failed
        private static function downloadFromStorage($storage, $xagio_backup, $backup_id, $localFile)
        {
            $xagio_tokens = get_option("XAGIO_BACKUP_SETTINGS");
            $not_set      = "Please synchronize your Backup Settings on Xagio Cloud, the connection to this storage is missing on the website.";

            switch ($storage) {
                case "dropbox":
                    if (empty($xagio_tokens["dropbox"]["access_token"]) || !XAGIO_DROPBOX_KEY || !XAGIO_DROPBOX_SECRET) {
                        return $not_set;
                    }
                    $client = new XAGIO_DropboxClient($xagio_tokens["dropbox"]);
                    $result = $client->Download("/" . self::getName(site_url()) . "/" . $xagio_backup, $localFile);
                    break;

                case "onedrive":
                    if (empty($xagio_tokens["onedrive"]["access_token"]) || !XAGIO_ONEDRIVE_KEY || !XAGIO_ONEDRIVE_SECRET) {
                        return $not_set;
                    }
                    $client = new XAGIO_OnedriveClient();
                    $client->SetAccessToken($xagio_tokens["onedrive"]);
                    $client->renewAccessToken();
                    $result = $client->downloadCall("/drive/root:/xagio/" . $xagio_backup . ":/content", $localFile);
                    break;

                case "googledrive":
                    if (empty($xagio_tokens["googledrive"]) || !XAGIO_GOOGLEDRIVE_KEY || !XAGIO_GOOGLEDRIVE_SECRET) {
                        return $not_set;
                    }
                    $client = new XAGIO_GoogleDrive($xagio_tokens["googledrive"]);
                    $result = $client->Download(rawurlencode($backup_id), $localFile);
                    break;

                case "amazons3":
                    $amazon = isset($xagio_tokens["amazon"]) ? $xagio_tokens["amazon"] : [];
                    if (empty($amazon["access_key"]) || empty($amazon["secret_key"]) || empty($amazon["bucket"]) || empty($amazon["region"])) {
                        return $not_set;
                    }
                    $client = new XAGIO_S3($amazon["access_key"], $amazon["secret_key"], $amazon["region"], $amazon["bucket"]);
                    $result = XAGIO_MODEL_RESTORE::download($client->get_download_link($backup_id), [], $localFile);
                    break;

                default:
                    return "Unsupported backup location.";
            }

            return isset($result["error"]) ? (is_string($result["error"]) ? $result["error"] : wp_json_encode($result["error"])) : null;
        }

        public static function parseSQLStatements($sql)
        {
            $queries    = [];
            $buffer     = '';
            $inString   = false;
            $stringChar = '';
            $escapeNext = false;

            $length = strlen($sql);

            for ($xagio_i = 0; $xagio_i < $length; $xagio_i++) {
                $char     = $sql[$xagio_i];
                $nextChar = ($xagio_i + 1 < $length) ? $sql[$xagio_i + 1] : null;

                // Handle string literals
                if ($inString) {
                    if ($escapeNext) {
                        $escapeNext = false;
                    } elseif ($char === '\\') {
                        $escapeNext = true;
                    } elseif ($char === $stringChar) {
                        $inString = false;
                    }
                    $buffer .= $char;
                    continue;
                }

                // Start of a string literal
                if ($char === '\'' || $char === '"' || $char === '`') {
                    $inString   = true;
                    $stringChar = $char;
                    $buffer     .= $char;
                    continue;
                }

                // Handle comments (single-line and multi-line)
                if ($char === '-' && $nextChar === '-') {
                    // Single-line comment
                    while ($char !== "\n" && $xagio_i < $length) {
                        $char = $sql[++$xagio_i];
                    }
                    $buffer .= "\n";
                    continue;
                } elseif ($char === '/' && $nextChar === '*') {
                    // Multi-line comment
                    $xagio_i += 2; // Skip '/*'
                    while (!($sql[$xagio_i] === '*' && $sql[$xagio_i + 1] === '/') && $xagio_i < $length) {
                        $xagio_i++;
                    }
                    $xagio_i++; // Skip '*/'
                    continue;
                }

                // Statement delimiter
                if ($char === ';') {
                    $queries[] = trim($buffer) . ';';
                    $buffer    = '';
                } else {
                    $buffer .= $char;
                }
            }

            // Add any remaining SQL
            if (trim($buffer) !== '') {
                $queries[] = trim($buffer);
            }

            return $queries;
        }

        // Function that restores MySQL backup
        public static function restoreMySQL($xagio_location, &$log = [])
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!current_user_can('manage_options')) {
                wp_send_json_error(['message' => 'Permission denied'], 403);
            }

            global $wpdb;
            $log["performance"] = [];
            $log["queries"]     = [];

            if (!function_exists('WP_Filesystem')) {
                require_once(ABSPATH . 'wp-admin/includes/file.php');
            }
            WP_Filesystem();
            global $wp_filesystem;

            // The extracted dump is plain SQL, so its folder gets a random name too
            $restoreFolder = self::tempPath();
            $wp_filesystem->mkdir($restoreFolder);

            // Determine if the backup is a zip file
            $isZip = pathinfo($xagio_location, PATHINFO_EXTENSION) === "zip";

            // If necessary, verify file type
            if (!$isZip && !empty($_FILES["file"]["type"][0])) {
                if ($_FILES["file"]["type"][0] === "application/zip") {
                    $isZip = true;
                }
            }

            if ($isZip) {
                if (!class_exists("ZipArchive")) {
                    return [
                        "status"  => "error",
                        "message" => "ZipArchive is not installed.",
                    ];
                } else {
                    $zip = new xagio_ZipArchiveX();
                    $res = $zip->open($xagio_location);
                    if ($res === true) {
                        $zip->extractTo($restoreFolder);
                        $zip->close();
                    } else {
                        return [
                            "status"  => "error",
                            "message" => "ZipArchive failed to unzip the backup zip file.",
                        ];
                    }
                }
            } else {
                return [
                    "status"  => "error",
                    "message" => "File is not in ZipArchive format.",
                ];
            }

            $errors = [];

            // Improve query performance
            $wpdb->query("SET unique_checks = 0");
            $wpdb->query("SET foreign_key_checks = 0");
            $wpdb->query("SET sql_log_bin = 0");

            $wpdb->last_error = false;

            $listOfFilesAndFolders = glob($restoreFolder . "/*");
            $tables                = [];

            foreach ($listOfFilesAndFolders as $listOfFilesAndFolder) {
                $listOfFilesAndFolder = str_replace(
                    [
                        ".sql"
                    ], "", $listOfFilesAndFolder
                );
                $tables[]             = basename($listOfFilesAndFolder);
            }

            $tables = array_unique($tables);

            sort($tables);

            $log["total_tables"] = sizeof($tables);
            $log["path"]         = $restoreFolder;

            // Restore each table
            foreach ($tables as $table) {
                $start_time = new DateTime();

                $SQL_file = $restoreFolder . "/" . $table . ".sql";

                // Run the SQL file first
                $sql_contents = $wp_filesystem->get_contents($SQL_file);

                if ($sql_contents) {

                    $queries = self::parseSQLStatements($sql_contents);

                    foreach ($queries as $query) {

                        $query = trim($query); // Remove extra whitespace
                        // $wpdb->prepare() treats % as placeholders; this SQL comes from our own backup format.
                        $query = str_replace('%', '%%', $query);
                        if (!empty($query)) { // Ensure the query isn't empty

                            // Send Query
                            /*
                                * Executing SQL statements from a plugin-generated backup file.
                                * These statements are not user input and are required to restore the database dump.
                                * $wpdb->prepare() is intentionally used only to neutralize % placeholders, not to inject values.
                                */
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                            $wpdb->query($wpdb->prepare("$query"));

                            if ($wpdb->last_error) {
                                $errors[]         = $query . '... Error: ' . $wpdb->last_error;
                                $wpdb->last_error = false;
                            }
                        }
                    }

                    $end_time = new DateTime();

                    $total_time = $start_time->diff($end_time);
                    $total_time = $total_time->format("%i minutes %s seconds");

                    $log["performance"][$table] = [
                        "time"    => $total_time,
                        "queries" => $wpdb->num_rows,
                        "size"    => $wp_filesystem->exists($SQL_file) ? xagio_filesize($SQL_file) : 0,
                    ];

                }

            }

            // Enable foreign checks
            $wpdb->query("SET unique_checks = 1");
            $wpdb->query("SET foreign_key_checks = 1");
            $wpdb->query("SET sql_log_bin = 1");

            $wpdb->last_error = false;

            $log["errors"] = $errors;

            self::deleteTemp($restoreFolder);

            if (!empty($errors)) {
                return [
                    "status"  => "error",
                    "message" => "MySQL errors occurred.",
                    "errors"  => $errors
                ];
            }

            return true;
        }

        public static function restoreBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['url'])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $xagio_url = sanitize_url(wp_unslash($_POST["url"]));
            if (empty($xagio_url)) {
                xagio_jsonc([
                    "status"  => "error",
                    "message" => "Please provide a valid backup.",
                ]);
            }

            $file_name = basename($xagio_url);
            // check if file exists
            $xagio_file = self::findBackup($file_name);
            if (!$xagio_file) {
                xagio_jsonc([
                    "status"  => "error",
                    "message" => "Backup file does not exist.",
                ]);
            }

            foreach (['full', 'files', 'mysql'] as $type) {
                if (strpos(basename($xagio_file), '_' . $type . '_') !== false) {
                    self::restoreFromPage($type, $xagio_file);
                }
            }
        }

        // An uploaded backup goes straight to the backup folder: in the normal uploads folder it would have a public URL
        private static function receiveUpload($file, $overrides)
        {
            $folder = self::makeBackupDir();
            if (!$folder) {
                return ['error' => self::NO_FOLDER];
            }
            self::beginTempWork();

            $toBackups = function ($uploads) use ($folder) {
                return array_merge($uploads, ['path' => $folder, 'subdir' => '', 'basedir' => $folder, 'error' => false]);
            };
            $overrides['unique_filename_callback'] = function ($dir, $name, $extension) {
                return 'tmp_' . bin2hex(random_bytes(32)) . $extension;
            };

            add_filter('upload_dir', $toBackups);
            $uploaded = wp_handle_upload($file, $overrides);
            remove_filter('upload_dir', $toBackups);

            return $uploaded;
        }

        public static function restoreFileBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');
            self::restoreFromPage('files');
        }

        public static function restoreMySQLBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');
            self::restoreFromPage('mysql');
        }

        public static function restoreFullBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');
            self::restoreFromPage('full');
        }

        /**
         * Restores a backup from this website's own list, or an uploaded one. A backup that may be of another website is
         * first only answered with a question; its upload waits in the backup folder for the answer.
         *
         * @param string      $type 'full', 'files' or 'mysql'.
         * @param string|null $file Null for an upload.
         */
        private static function restoreFromPage($type, $file = null)
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!current_user_can('manage_options')) {
                wp_send_json_error(['message' => 'Permission denied'], 403);
            }

            $answer = function ($status, $message, $more = []) {
                xagio_jsonc(array_merge(['status' => $status, 'message' => $message], $more));
            };

            $confirmed = isset($_POST['confirmed']) ? sanitize_text_field(wp_unslash($_POST['confirmed'])) === '1' : null;
            $name      = $file ? basename($file) : '';
            if (!$file && isset($_POST['uploaded'])) {
                $uploaded = sanitize_text_field(wp_unslash($_POST['uploaded']));
                $waiting  = self::backupDir() . '/upload_' . $uploaded . '.zip';
                $file     = self::tempPath('.zip');
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                if (!preg_match('/^[0-9a-f]{64}$/', $uploaded) || !@rename($waiting, $file)) {
                    $answer('error', 'The uploaded backup is no longer there. The website was not changed. Please upload it again.');
                }
                $name = isset($_POST['name']) ? sanitize_file_name(wp_unslash($_POST['name'])) : '';
            } else if (!$file) {
                if (!isset($_FILES['file'])) {
                    $answer('error', 'Failed to upload the backup! Make sure that PHP uploads are allowed on your server and maximum upload size is enough to support backup size.');
                }
                if (!function_exists('wp_handle_upload')) {
                    require_once(ABSPATH . 'wp-admin/includes/file.php');
                }
                $name = isset($_FILES['file']['name']) ? sanitize_file_name(wp_unslash($_FILES['file']['name'])) : '';
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $upload = self::receiveUpload($_FILES['file'], ['test_form' => false]);
                if (!$upload || isset($upload['error'])) {
                    $answer('error', 'Failed to upload the file: ' . ($upload ? $upload['error'] : ''));
                }
                $file = $upload['file'];
                self::guardTemp($file);
            }

            if ($confirmed === false) {
                $answer('cancelled', 'The website was not changed.');
            }

            if ($confirmed === null) {
                try {
                    $other = XAGIO_MODEL_RESTORE::otherWebsite($file, $name, $type);
                } catch (Throwable $ex) {
                    $answer('error', $ex->getMessage() . ' The website was not changed.');
                }
                if ($other !== null) {
                    $question = ['site' => $other, 'here' => home_url(), 'name' => $name, 'type' => $type];
                    if (isset(self::$tempPaths[$file])) {
                        $question['uploaded'] = bin2hex(random_bytes(32));
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                        if (!@rename($file, self::backupDir() . '/upload_' . $question['uploaded'] . '.zip')) {
                            $answer('error', 'The uploaded backup could not be kept. The website was not changed.');
                        }
                    }
                    $answer('confirm', $other !== '' ? 'This is a backup of another website.' : 'It is not certain that this is a backup of this website.', $question);
                }
            }

            $started = XAGIO_MODEL_RESTORE::begin($name);
            if ($started !== true) {
                $answer('error', $started . ' The website was not changed.');
            }
            $result = XAGIO_MODEL_RESTORE::run($file, $name, $type);

            // The users are those of the backup now
            if ($result['status'] === 'success' && $type !== 'files') {
                wp_logout();
            }
            xagio_jsonc($result);
        }

        // Function that truncates backups based on a set limit
        public static function trimBackups()
        {
            try {
                $limit = get_option("XAGIO_BACKUP_LIMIT");
                if (!$limit || empty($limit)) {
                    $limit = 5;
                    update_option("XAGIO_BACKUP_LIMIT", $limit);
                }

                // Get the preferred backup location
                $backupLocation = get_option("XAGIO_BACKUP_LOCATION");

                // Get the needed AccessTokens
                $xagio_tokens = get_option("XAGIO_BACKUP_SETTINGS");

                // Domain folder name
                $folder = self::getName(site_url());

                /* DROPBOX */
                if ($backupLocation === "dropbox") {

                    // check the token
                    $backup_DropboxAccessToken = isset(
                        $xagio_tokens["dropbox"]["access_token"]
                    ) ? $xagio_tokens["dropbox"]["access_token"] : "";

                    if (!empty($backup_DropboxAccessToken)) {
                        if (!XAGIO_DROPBOX_KEY || !XAGIO_DROPBOX_SECRET) {
                            return false;
                        }

                        // Initialize the class
                        $XAGIO_DropboxClient = new XAGIO_DropboxClient(
                            $xagio_tokens["dropbox"]
                        );

                        $xagio_files = $XAGIO_DropboxClient->ListFolder($folder);
                        if ($xagio_files !== false) {
                            $xagio_output = [];
                            foreach ($xagio_files["entries"] as $xagio_file) {
                                if ($xagio_file[".tag"] == "file" && strpos($xagio_file["name"], $folder) !== false) {
                                    $xagio_output[] = [
                                        "file" => $xagio_file["name"],
                                        "size" => $xagio_file["size"],
                                        "date" => $xagio_file["client_modified"],
                                        "id"   => $xagio_file["id"],
                                    ];
                                }
                            }
                            usort($xagio_output, function ($a, $b) {
                                if ($a["date"] == $b["date"]) {
                                    return false;
                                }
                                return $a["date"] > $b["date"] ? -1 : 1;
                            });

                            if (sizeof($xagio_output) > $limit) {
                                $trimBy            = sizeof($xagio_output) - $limit;
                                $backupsForRemoval = array_slice(
                                    $xagio_output, -$trimBy, $trimBy, true
                                );

                                // Remove backups
                                foreach ($backupsForRemoval as $xagio_backup) {
                                    $XAGIO_DropboxClient->Delete(
                                        "/" . $folder . "/" . $xagio_backup["file"]
                                    );
                                }
                            }
                            return true;
                        }
                    }
                }
                /* DROPBOX */

                /* ONEDRIVE */
                if ($backupLocation === "onedrive") {

                    // check the token
                    $backup_OnedriveAccessToken = isset(
                        $xagio_tokens["onedrive"]["access_token"]
                    ) ? $xagio_tokens["onedrive"]["access_token"] : "";

                    if (!empty($backup_OnedriveAccessToken)) {
                        if (!XAGIO_ONEDRIVE_KEY || !XAGIO_ONEDRIVE_SECRET) {
                            return false;
                        }

                        // Initialize the class
                        $XAGIO_OnedriveClient = new XAGIO_OnedriveClient();

                        $XAGIO_OnedriveClient->SetAccessToken($xagio_tokens["onedrive"]);
                        $XAGIO_OnedriveClient->renewAccessToken();

                        $xagio_files = $XAGIO_OnedriveClient->GetFileFolder(
                            "/drive/root:/xagio:/children"
                        );

                        // Find all backups
                        if (sizeof($xagio_files["value"]) !== 0) {
                            $xagio_backups = $xagio_files["value"];
                            $xagio_output  = [];
                            foreach ($xagio_backups as $xagio_backup) {
                                $mystring = $xagio_backup["name"];
                                $pos      = strpos($mystring, $folder);
                                if ($pos === false) {
                                    continue;
                                } else {
                                    if ($pos == 0) {
                                        $xagio_output[] = [
                                            "file" => $xagio_backup["name"],
                                            "size" => $xagio_backup["size"],
                                            "date" => gmdate(
                                                "Y-m-d H:i:s", strtotime(
                                                    $xagio_backup["lastModifiedDateTime"]
                                                )
                                            ),
                                            "id"   => $xagio_backup["id"],
                                        ];
                                    } else {
                                        continue;
                                    }
                                }
                            }
                            if (sizeof($xagio_output) !== 0) {
                                usort($xagio_output, function ($a, $b) {
                                    if ($a["date"] == $b["date"]) {
                                        return 0;
                                    }
                                    return $a["date"] > $b["date"] ? -1 : 1;
                                });

                                if (sizeof($xagio_output) > $limit) {
                                    $trimBy            = sizeof($xagio_output) - $limit;
                                    $backupsForRemoval = array_slice(
                                        $xagio_output, -$trimBy, $trimBy, true
                                    );

                                    // Remove backups
                                    foreach ($backupsForRemoval as $xagio_backup) {
                                        $XAGIO_OnedriveClient->deleteCall(
                                            "/drive/root:/xagio/" . $xagio_backup["file"]
                                        );
                                    }
                                }
                                return true;
                            }
                        }
                    }
                }
                /* ONEDRIVE */

                /* XAGIO_GoogleDrive */
                if ($backupLocation === "googledrive") {

                    // check the token
                    $backup_XAGIO_GoogleDriveAccessToken = isset($xagio_tokens["googledrive"]) ? $xagio_tokens["googledrive"] : "";

                    if (!empty($backup_XAGIO_GoogleDriveAccessToken)) {
                        if (!XAGIO_GOOGLEDRIVE_KEY || !XAGIO_GOOGLEDRIVE_SECRET) {
                            return false;
                        }

                        // Initialize the class
                        $XAGIO_GoogleDriveClient = new XAGIO_GoogleDrive(
                            $backup_XAGIO_GoogleDriveAccessToken
                        );

                        $xagio_files = $XAGIO_GoogleDriveClient->ListFiles($folder);

                        if ($xagio_files !== false) {
                            $xagio_output = [];

                            foreach ($xagio_files["items"] as $xagio_file) {
                                $xagio_output[] = [
                                    "file" => $xagio_file["title"],
                                    "size" => $xagio_file["fileSize"],
                                    "date" => $xagio_file["createdDate"],
                                    "id"   => $xagio_file["id"],
                                ];
                            }
                            usort($xagio_output, function ($a, $b) {
                                if ($a["date"] == $b["date"]) {
                                    return 0;
                                }
                                return $a["date"] > $b["date"] ? -1 : 1;
                            });


                            if (sizeof($xagio_output) > $limit) {
                                $trimBy            = sizeof($xagio_output) - $limit;
                                $backupsForRemoval = array_slice(
                                    $xagio_output, -$trimBy, $trimBy, true
                                );

                                // Remove backups
                                foreach ($backupsForRemoval as $xagio_backup) {
                                    $XAGIO_GoogleDriveClient->Delete($xagio_backup["id"]);
                                }
                            }
                            return true;
                        }
                    }
                }
                /* XAGIO_GoogleDrive */

                /* AMAZON S3 */
                if ($backupLocation === "amazons3") {

                    $backup_AmazonAccessKey = isset($xagio_tokens["amazon"]["access_key"]) ? $xagio_tokens["amazon"]["access_key"] : "";
                    $backup_AmazonSecretKey = isset($xagio_tokens["amazon"]["secret_key"]) ? $xagio_tokens["amazon"]["secret_key"] : "";
                    $backup_AmazonBucket    = isset($xagio_tokens["amazon"]["bucket"]) ? $xagio_tokens["amazon"]["bucket"] : "";
                    $backup_AmazonRegion    = isset($xagio_tokens["amazon"]["region"]) ? $xagio_tokens["amazon"]["region"] : "";

                    if (!empty($backup_AmazonAccessKey) && !empty($backup_AmazonSecretKey) && !empty($backup_AmazonRegion) && !empty($backup_AmazonBucket)) {

                        $S3 = new XAGIO_S3(
                            $backup_AmazonAccessKey, $backup_AmazonSecretKey, $backup_AmazonRegion, $backup_AmazonBucket
                        );

                        $domain   = wp_parse_url(get_site_url(), PHP_URL_HOST);
                        $folder   = self::getFolderName($domain);
                        $contents = $S3->list_files($folder);

                        if (!is_wp_error($contents)) {
                            $xagio_output = [];

                            foreach ($contents as $xagio_file) {
                                $xagio_name = str_replace(
                                    $folder . "/", "", $xagio_file["Key"]
                                );
                                if (empty($xagio_name))
                                    continue;
                                if (strpos($xagio_file["Key"], $folder) !== false) {
                                    $xagio_output[] = [
                                        "file" => $xagio_name,
                                        "size" => $xagio_file["Size"],
                                        "date" => gmdate(
                                            "Y-m-d H:i:s", strtotime($xagio_file['LastModified'])
                                        ),
                                        "id"   => $xagio_file["Key"],
                                    ];
                                }
                            }

                            usort($xagio_output, function ($a, $b) {
                                if ($a["date"] == $b["date"]) {
                                    return 0;
                                }
                                return $a["date"] > $b["date"] ? -1 : 1;
                            });

                            if (sizeof($xagio_output) > $limit) {
                                $trimBy            = sizeof($xagio_output) - $limit;
                                $backupsForRemoval = array_slice(
                                    $xagio_output, -$trimBy, $trimBy, true
                                );

                                // Remove backups
                                foreach ($backupsForRemoval as $xagio_backup) {
                                    $S3->remove_file($xagio_backup["id"]);
                                }
                            }
                        }
                    }
                }
                /* AMAZON S3 */

                return false;
            } catch (Exception $ex) {
                return false;
            }

        }

        private static function excludeFromFiles($listOfFiles)
        {
            if (XAGIO_BACKUPS_IGNORE_DOMAINS == true) {
                $domains  = [];
                $new_list = [];
                foreach ($listOfFiles as $xagio_file) {
                    if (is_dir($xagio_file)) {
                        $test = str_replace(ABSPATH, "", $xagio_file);
                        if (preg_match(
                            "/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]/", $test
                        )) {
                            $domains[] = $test;
                        } else {
                            $new_list[] = $xagio_file;
                        }
                    } else {
                        foreach ($domains as $domain) {
                            if (strpos($xagio_file, $domain) !== false) {
                                continue 2;
                            }
                        }

                        $new_list[] = $xagio_file;
                    }
                }

                return $new_list;
            } else {
                return $listOfFiles;
            }
        }

        public static function createBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['type']) || !isset($_POST["destination"])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $backup_type        = sanitize_text_field(wp_unslash($_POST["type"]));
            $backup_destination = sanitize_text_field(wp_unslash($_POST["destination"]));

            $xagio_output = null;

            if ($backup_destination == "local") {
                $xagio_output = self::doCloneBackup($backup_type);
            } else {
                if (!self::checkIfBackupLocationIsSet($backup_destination)) {
                    xagio_json('error', 'This location is not set up yet. Please set it up first.');
                }

                // Change backup location temporarily
                $backupLocation = get_option("XAGIO_BACKUP_LOCATION");
                update_option("XAGIO_BACKUP_LOCATION", $backup_destination);
                $_POST['create_id'] = 0;
                $xagio_output             = self::doBackup($backup_type);
                update_option("XAGIO_BACKUP_LOCATION", $backupLocation);
            }

            xagio_jsonc($xagio_output);
        }

        public static function removeBackup()
        {
            check_ajax_referer('xagio_nonce', '_xagio_nonce');

            if (!isset($_POST['name'])) {
                wp_die('Required parameters are missing.', 'Missing Parameters', ['response' => 400]);
            }

            $xagio_name         = basename(sanitize_text_field(wp_unslash($_POST["name"])));
            $path       = self::findBackup($xagio_name);
            if ($path) {
                wp_delete_file($path);
            }
        }

        public static function doCloneBackup($type = "full", $deleteAfterDownload = false)
        {
            try {
                return self::runCloneBackup($type, $deleteAfterDownload);
            } finally {
                self::cleanupTemp();
            }
        }

        private static function runCloneBackup($type, $deleteAfterDownload)
        {
            $claimed = self::claimCreating($type);
            if ($claimed !== true) {
                return [
                    "status"  => "error",
                    "message" => $claimed
                ];
            }

            self::noLimits();

            // Check whether the folders exist (if not, make them)
            $backupFolder = self::makeBackupDir();
            if (!$backupFolder) {
                return [
                    "status"  => "error",
                    "message" => self::NO_FOLDER
                ];
            }

            // WordPress Directory
            $wordPressHomeDir = ABSPATH;

            $backupName = wp_parse_url(get_site_url());
            $backupName = strtolower($backupName["host"]);
            $backupName = str_replace(".", "_", $backupName) . "_" . $type . "_" . gmdate("H_i_s__Y_m_d");

            // In the uploads folder on nginx this secret may be all that protects the archive
            $backupName .= "_" . bin2hex(random_bytes(32));

            // Backup ZIP File
            $backupFile = $backupFolder . DIRECTORY_SEPARATOR . $backupName . ".zip";

            // A backup that doesn't finish must not leave anything behind
            self::guardTemp($backupFile);

            // Start the MySQL backup process
            if ($type == "mysql") {

                $xagio_output = self::doBackupMySQL($backupFile);
                if (!$xagio_output) {
                    return [
                        "status"  => "error",
                        "message" => "Failed to create backup. Make sure you have enough space on the disk, or write permissions."
                    ];
                }

                unset(self::$tempPaths[$backupFile]);

                return [
                    "status"  => "success",
                    "message" => "Successfully created database backup.",
                    "data"    => self::createDownloadUrl($backupFile, $deleteAfterDownload),
                ];
            } elseif ($type == "full") {

                $backupSQL = self::tempPath(".zip");

                $xagio_output = self::doBackupMySQL($backupSQL);
                if (!$xagio_output) {
                    return [
                        "status"  => "error",
                        "message" => "Failed to create backup. Make sure you have enough space on the disk, or write permissions."
                    ];
                }

            }

            if ($type == "full" || $type == "files") {
                $listOfFilesAndFolders = self::excludeFromFiles(
                    glob($wordPressHomeDir . "*")
                );
            } else {
                $listOfFilesAndFolders = [];
            }

            if (!class_exists("ZipArchive")) {
                return [
                    "status"  => "error",
                    "message" => "ZipArchive is not installed.",
                ];
            } else {
                // Start the ZIP creation process
                $archive = new xagio_ZipArchiveX();
                if ($archive->open(
                        $backupFile, ZipArchive::CREATE | ZipArchive::OVERWRITE
                    ) !== true) {
                    return [
                        "status"  => "error",
                        "message" => "Cannot create zip archive! Make sure that you have write permissions!",
                    ];
                }

                // Zip the whole thing
                $archive->pack($listOfFilesAndFolders, $wordPressHomeDir);

                // Restore expects the dump at the top of the archive, under this exact name
                if ($type == "full" && !$archive->addFile($backupSQL, "mysql.zip")) {
                    $archive->close();
                    return [
                        "status"  => "error",
                        "message" => "Failed to add the database to the backup archive.",
                    ];
                }

                $archive->close();
            }

            // Check if the zipping has been successful
            if (!file_exists($backupFile)) {
                return [
                    "status"  => "error",
                    "message" => "Failed to create a backup. Could not zip the files.",
                ];
            }

            unset(self::$tempPaths[$backupFile]);

            return [
                "status"  => "success",
                "message" => "Successfully created backup.",
                "data"    => self::createDownloadUrl($backupFile, $deleteAfterDownload),
            ];
        }

        // Function that handles the overall backup process
        /**
         * One-time notice after scheduled backups were paused on a site that is not connected to Xagio
         */
        public static function pausedNotice()
        {
            if (get_option('XAGIO_BACKUPS_PAUSED_NOTICE') !== 'pending' || !current_user_can('manage_options')) {
                return;
            }
            update_option('XAGIO_BACKUPS_PAUSED_NOTICE', 'shown', false);

            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Xagio backups are paused because this site is not connected to Xagio.', 'xagio-seo') . '</p></div>';
        }

        public static function doBackup($type = "full")
        {
            $createID   = isset($_POST['create_id']) ? intval($_POST["create_id"]) : 0;
            $backupFile = null;

            // A disconnected site has no backup keys and nobody to report to: stop the schedule instead of failing every run
            if (!XAGIO_LICENSE::isLicenseSet()) {
                wp_clear_scheduled_hook('xagio_doBackup');
                if (get_option('XAGIO_BACKUPS_PAUSED_NOTICE') !== 'shown') {
                    update_option('XAGIO_BACKUPS_PAUSED_NOTICE', 'pending', false);
                }
                return [
                    'status'  => 'error',
                    'message' => 'Xagio backups are paused because this site is not connected to Xagio.'
                ];
            }

            try {
                $claimed = self::claimCreating($type);
                if ($claimed !== true) {
                    return self::handleOutput($createID, 'error', $claimed);
                }

                self::noLimits();

                // Update keys first
                XAGIO_SYNC::getBackupSettings();

                $backupLocation = get_option("XAGIO_BACKUP_LOCATION");
                $xagio_tokens         = get_option("XAGIO_BACKUP_SETTINGS");

                // Check if tokens and location are set
                if (empty($xagio_tokens) || empty($backupLocation) || $backupLocation == "none") {
                    $message = "Please set your Storage Method and credentials for the preferred method.";
                    return self::handleOutput($createID, 'error', $message);
                }

                // Check and create backup folder if necessary
                $backupFolder = self::makeBackupDir();
                if (!$backupFolder) {
                    return self::handleOutput($createID, 'error', self::NO_FOLDER);
                }

                // WordPress Directory and Backup Names
                $wordPressHomeDir = ABSPATH;
                $backupSQL        = null;
                $siteName         = self::getName(site_url());
                $backupName       = $siteName . "_backup_{$type}_" . gmdate("m-d-Y_H-i");

                // In the uploads folder on nginx this secret may be all that protects the archive
                $backupName .= "_" . bin2hex(random_bytes(32));

                $backupFile = $backupFolder . DIRECTORY_SEPARATOR . $backupName . ".zip";

                // A backup that doesn't finish must not leave anything behind
                self::guardTemp($backupFile);

                if ($type == "full" || $type == "mysql") {

                    // A database-only backup is the dump itself, a full one carries it inside the archive
                    $backupSQL = $type == "mysql" ? $backupFile : self::tempPath(".zip");

                    // Start the MySQL backup process
                    $xagio_output = self::doBackupMySQL($backupSQL);
                    if (!$xagio_output) {
                        return self::handleOutput($createID, "error", "Failed to create database backup. Make sure you have enough space on the disk, or write permissions.");
                    }

                }

                if ($type == "full" || $type == "files") {
                    $listOfFilesAndFolders = self::excludeFromFiles(glob($wordPressHomeDir . "*"));

                    if (!class_exists("xagio_ZipArchiveX")) {
                        return self::handleOutput($createID, "error", "ZipArchive is not installed.");
                    }

                    $archive = new xagio_ZipArchiveX();
                    if ($archive->open($backupFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                        return self::handleOutput($createID, "error", "Cannot create zip archive! Make sure that you have write permissions!");
                    }

                    $archive->pack($listOfFilesAndFolders, $wordPressHomeDir);

                    // Restore expects the dump at the top of the archive, under this exact name
                    if ($type == "full" && !$archive->addFile($backupSQL, "mysql.zip")) {
                        $archive->close();
                        return self::handleOutput($createID, "error", "Failed to add the database to the backup archive.");
                    }

                    $archive->close();

                }


                if (!file_exists($backupFile)) {
                    return self::handleOutput($createID, "error", "Failed to create a backup. Could not zip the files (archive was not finalized, usually a PHP time or memory limit).");
                }

                if (filesize($backupFile) === 0) {
                    wp_delete_file($backupFile);
                    return self::handleOutput($createID, "error", "Failed to create a backup. The zip archive is empty.");
                }

                // Done with the temp files, don't keep them around during a long upload. The backup itself goes on: keep its lock
                unset(self::$tempPaths[$backupFile]);
                self::cleanupTemp(false);

                // Start uploading the backup to the remote server
                $upload_status = self::uploadToRemoteServer($backupLocation, $xagio_tokens, $backupFile, $siteName, $createID);

                // Check if upload was successful
                if (is_string($upload_status)) {
                    return self::handleOutput($createID, 'error', $upload_status);
                }

                // Trim backups
                self::trimBackups();

                return $upload_status;

            } catch (Throwable $ex) {

                return self::handleOutput($createID, 'error', 'Backup failed. Error: ' . $ex->getMessage());

            } finally {

                self::cleanupTemp();

                // Unless an upload is waiting for it, nobody will come back for this archive
                if ($backupFile) {
                    self::finishUpload($backupFile);
                }

            }
        }

        /**
         * Zipping a whole site in one request takes minutes and a lot of memory. Lift the PHP defaults where the host
         * allows it; hard host caps still apply, and what such a kill leaves behind is removed by sweepTemp().
         * A proxy that stops waiting (nginx answers 504 after 60 s) must not stop the backup either.
         */
        public static function noLimits()
        {
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            if (function_exists('wp_raise_memory_limit')) {
                wp_raise_memory_limit('admin');
            }
        }

        public static function handleOutput($createID, $status, $message)
        {
            $domain = wp_parse_url(site_url(), PHP_URL_HOST);
            $data   = [
                "status"  => $status,
                "message" => $message,
                "domain"  => $domain
            ];

            if ($createID != "0") {
                $data["create_id"] = $createID;
            }

            // Only a connected site reports to the panel
            if (XAGIO_LICENSE::isLicenseSet()) {
                XAGIO_API::apiRequest("backups", "POST", $data);
            }

            return [
                "status"  => $status,
                "message" => $message
            ];
        }

        private static function uploadToRemoteServer($backupLocation, $xagio_tokens, $backupFile, $siteName, $createID)
        {
            switch ($backupLocation) {
                case "dropbox":
                    return self::uploadToDropbox($xagio_tokens, $backupFile, $siteName, $createID);
                case "onedrive":
                    return self::uploadToOnedrive($xagio_tokens, $backupFile, $siteName, $createID);
                case "googledrive":
                    return self::uploadToGoogleDrive($xagio_tokens, $backupFile, $siteName, $createID);
                case "amazons3":
                    return self::uploadToAmazonS3($xagio_tokens, $backupFile, $siteName, $createID);
                default:
                    return self::handleOutput($createID, "error", "Unsupported backup location.");
            }
        }

        private static function uploadToAmazonS3($xagio_tokens, $backupFile, $siteName, $createID)
        {
            $backup_AmazonAccessKey = $xagio_tokens["amazon"]["access_key"] ?? "";
            $backup_AmazonSecretKey = $xagio_tokens["amazon"]["secret_key"] ?? "";
            $backup_AmazonBucket    = $xagio_tokens["amazon"]["bucket"] ?? "";
            $backup_AmazonRegion    = $xagio_tokens["amazon"]["region"] ?? "";

            if (!empty($backup_AmazonAccessKey) && !empty($backup_AmazonSecretKey) && !empty($backup_AmazonBucket) && !empty($backup_AmazonRegion)) {

                $S3 = new XAGIO_S3(
                    $backup_AmazonAccessKey, $backup_AmazonSecretKey, $backup_AmazonRegion, $backup_AmazonBucket
                );

                $folder       = self::getFolderName($siteName);
                $amazonOutput = $S3->upload($backupFile, $folder . '/' . basename($backupFile), $createID);

                if (is_wp_error($amazonOutput)) {
                    return $amazonOutput->get_error_message();
                }

                return [
                    'status'  => 'success',
                    'message' => 'Local Backup is created and enqueued to be uploaded to Amazon S3, please check back later.'
                ];

            } else {
                return "Amazon S3 credentials are invalid. Make sure your website is synchronized, or try to reauthorize Amazon S3 on Xagio Cloud.";
            }
        }

        private static function uploadToDropbox($xagio_tokens, $backupFile, $siteName, $createID)
        {
            $backup_DropboxAccessToken = $xagio_tokens["dropbox"] ?? "";

            if (!empty($backup_DropboxAccessToken) && XAGIO_DROPBOX_KEY && XAGIO_DROPBOX_SECRET) {
                $XAGIO_DropboxClient = new XAGIO_DropboxClient($backup_DropboxAccessToken);

                $XAGIO_DropboxClient->CreateFolder($siteName);
                $dropboxOutput = $XAGIO_DropboxClient->upload($backupFile, "/" . $siteName, $createID);

                if (isset($dropboxOutput["error"])) {
                    // "error" is Dropbox's error object, which used to be printed as "Array" (T-138).
                    return "Failed to upload backup to Dropbox. Info: " . ($dropboxOutput["error_text"] ?? XAGIO_DropboxClient::describe($dropboxOutput));
                }

                return [
                    'status'  => 'success',
                    'message' => 'Local Backup is created and enqueued to be uploaded to DropBox, please check back later.'
                ];

            } else {
                return "Dropbox credentials are invalid. Make sure your website is synchronized, or try to reauthorize Dropbox on Xagio Cloud.";
            }
        }

        private static function uploadToOnedrive($xagio_tokens, $backupFile, $siteName, $createID)
        {
            $backup_OnedriveAccessToken = $xagio_tokens["onedrive"] ?? "";

            if (!empty($backup_OnedriveAccessToken) && XAGIO_ONEDRIVE_KEY && XAGIO_ONEDRIVE_SECRET) {
                $XAGIO_OnedriveClient = new XAGIO_OnedriveClient();

                $XAGIO_OnedriveClient->SetAccessToken($backup_OnedriveAccessToken);
                $XAGIO_OnedriveClient->renewAccessToken();

                $XAGIO_OnedriveClient->CreateFolder();
                $onedriveOutput = $XAGIO_OnedriveClient->upload($backupFile, $createID);

                if (isset($onedriveOutput["error"])) {
                    return "Failed to upload backup to OneDrive. Info: " . $onedriveOutput["error"];
                }

                return [
                    'status'  => 'success',
                    'message' => 'Local Backup is created and enqueued to be uploaded to OneDrive, please check back later.'
                ];

            } else {
                return "OneDrive credentials are invalid. Make sure your website is synchronized, or try to reauthorize OneDrive on Xagio Cloud.";
            }
        }

        private static function uploadToGoogleDrive($xagio_tokens, $backupFile, $siteName, $createID)
        {
            $backup_XAGIO_GoogleDriveAccessToken = $xagio_tokens["googledrive"] ?? "";

            if (!empty($backup_XAGIO_GoogleDriveAccessToken) && XAGIO_GOOGLEDRIVE_KEY && XAGIO_GOOGLEDRIVE_SECRET) {
                $XAGIO_GoogleDriveClient = new XAGIO_GoogleDrive($backup_XAGIO_GoogleDriveAccessToken);

                $XAGIO_GoogleDriveClient->CreateFolder("Xagio");
                $XAGIO_GoogleDriveClient->CreateFolder($siteName, "Xagio");
                $XAGIO_GoogleDriveOutput = $XAGIO_GoogleDriveClient->upload($backupFile, $siteName, $createID);

                if (isset($XAGIO_GoogleDriveOutput["error"])) {
                    return "Failed to upload backup to Google Drive. Info: " . $XAGIO_GoogleDriveOutput["error"];
                }

                return [
                    'status'  => 'success',
                    'message' => 'Local Backup is created and enqueued to be uploaded to GoogleDrive, please check back later.'
                ];

            } else {
                return "GoogleDrive credentials are invalid. Make sure your website is synchronized, or try to reauthorize GoogleDrive on Xagio Cloud.";
            }
        }

        // Function that handle MySQL backup
        public static function doBackupMySQL($xagio_location)
        {
            if (!xagio_is_writable(dirname($xagio_location))) {
                return false;
            }

            global $wpdb, $wp_filesystem;

            // Initialize WP_Filesystem if not already done
            if (empty($wp_filesystem)) {
                require_once ABSPATH . '/wp-admin/includes/file.php';
                WP_Filesystem();
            }

            // Create the folder for storing MySQL backup. It holds plain SQL, so its name has to be unguessable
            $backupFolder = self::tempPath();

            xagio_mkdir($backupFolder);

            // Get all tables in the current database
            $tables = $wpdb->get_results("SHOW TABLES", ARRAY_N);

            $xagio_i = 0;

            foreach ($tables as $table) {
                $table = $table[0];
                if (XAGIO_MODEL_RESTORE::isOwnTable($table)) {
                    continue; // Left behind by a restore that was killed
                }
                $i_file = str_pad($xagio_i, 6, "0", STR_PAD_LEFT);

                // Create table structure file
                $tableDump   = "DROP TABLE IF EXISTS `{$table}`;\n";
                $createTable = $wpdb->get_row("SHOW CREATE TABLE `$table`", ARRAY_N);
                $tableDump   .= $createTable[1] . ";\n\n";

                $wp_filesystem->put_contents(
                    $backupFolder . "/" . $i_file . "_" . $table . ".sql", $tableDump, 0777
                );

                // Create data file and handle rows in batches
                $sqlFilePath = $backupFolder . "/" . $i_file . "_" . $table . "_data.sql";
                $batchSize   = 1000;
                $offset      = 0;

                // With OFFSET every batch reads all rows before it again, which takes many minutes on a large table.
                // A table with a one-column primary key is read in order of that key, from where the last batch ended
                $key  = null;
                $last = null;
                $keys = $wpdb->get_results("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'", ARRAY_A);
                if (is_array($keys) && count($keys) === 1) {
                    $key = $keys[0]['Column_name'];
                }

                // Initialize the file using wp_filesystem
                $wp_filesystem->put_contents($sqlFilePath, '', 0777);

                // Open the file for appending using call_user_func_array
                $fileHandle = call_user_func_array('fopen', array(
                    $sqlFilePath,
                    'a'
                ));

                if (!$fileHandle) {
                    return false;
                }

                while (true) {
                    // Get a batch of rows
                    if ($key === null) {
                        $query = $wpdb->prepare("SELECT * FROM `$table` LIMIT %d OFFSET %d", $batchSize, $offset);
                    } else if ($last === null) {
                        $query = $wpdb->prepare("SELECT * FROM `$table` ORDER BY `$key` LIMIT %d", $batchSize);
                    } else {
                        $query = $wpdb->prepare("SELECT * FROM `$table` WHERE `$key` > %s ORDER BY `$key` LIMIT %d", $last, $batchSize);
                    }
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    $rows = $wpdb->get_results($query, ARRAY_A);

                    if (empty($rows) && $wpdb->last_error) {
                        // A half table in the backup would be restored as if it were whole
                        call_user_func_array('fclose', array($fileHandle));
                        return false;
                    }
                    if (empty($rows)) {
                        break;
                    }
                    if ($key !== null) {
                        $last = $rows[count($rows) - 1][$key];
                    }

                    $insertData = '';
                    foreach ($rows as $row) {
                        $values = array_map(function ($xagio_value) use ($wpdb) {
                            return isset($xagio_value) ? "'" . addslashes($xagio_value) . "'" : "NULL";
                        }, array_values($row));

                        $insertData .= "INSERT INTO `$table` VALUES (" . implode(", ", $values) . ");\n";

                        // Write to file when batch reaches 1MB to prevent memory buildup
                        if (strlen($insertData) > 1024 * 1024) {
                            call_user_func_array('fwrite', array(
                                $fileHandle,
                                $insertData
                            ));
                            $insertData = '';
                        }
                    }

                    // Write any remaining data
                    if (!empty($insertData)) {
                        call_user_func_array('fwrite', array(
                            $fileHandle,
                            $insertData
                        ));
                    }

                    $offset += $batchSize;
                }

                // Close the file handle
                call_user_func_array('fclose', array($fileHandle));
                $xagio_i++;
            }

            $listOfFilesAndFolders = glob($backupFolder . "/*");

            // Zip the SQL/CSV files
            if (!class_exists("ZipArchive")) {
                return false;
            } else {
                // Start the ZIP creation process
                $archive = new xagio_ZipArchiveX();
                if ($archive->open(
                        $xagio_location, ZipArchive::CREATE | ZipArchive::OVERWRITE
                    ) !== true) {
                    return false;
                }

                // Zip the whole thing
                $archive->pack($listOfFilesAndFolders, $backupFolder);
                if (!$archive->close()) {
                    return false;
                }
            }

            self::deleteTemp($backupFolder);

            return $xagio_location;
        }

        // Functions that handle SQL files
        public static function remove_comments(&$xagio_output)
        {
            $lines  = explode("\n", $xagio_output);
            $xagio_output = "";

            // try to keep mem. use down
            $linecount = count($lines);

            $in_comment = false;
            for ($xagio_i = 0; $xagio_i < $linecount; $xagio_i++) {
                if (preg_match("/^\/\*/", preg_quote($lines[$xagio_i]))) {
                    $in_comment = true;
                }

                if (!$in_comment) {
                    $xagio_output .= $lines[$xagio_i] . "\n";
                }

                if (preg_match("/\*\/$/", preg_quote($lines[$xagio_i]))) {
                    $in_comment = false;
                }
            }

            unset($lines);
            return $xagio_output;
        }

        public static function remove_remarks($sql)
        {
            $lines = explode("\n", $sql);

            // try to keep mem. use down
            $sql = "";

            $linecount = count($lines);
            $xagio_output    = "";

            for ($xagio_i = 0; $xagio_i < $linecount; $xagio_i++) {
                if ($xagio_i != $linecount - 1 || strlen($lines[$xagio_i]) > 0) {
                    if (isset($lines[$xagio_i][0]) && $lines[$xagio_i][0] != "#") {
                        $xagio_output .= $lines[$xagio_i] . "\n";
                    } else {
                        $xagio_output .= "\n";
                    }
                    // Trading a bit of speed for lower mem. use here.
                    $lines[$xagio_i] = "";
                }
            }

            return $xagio_output;
        }

        public static function split_sql_file($sql, $delimiter)
        {
            // Split up our string into "possible" SQL statements.
            $xagio_tokens = explode($delimiter, $sql);

            // try to save mem.
            $sql    = "";
            $xagio_output = [];

            // we don't actually care about the matches preg gives us.
            $matches = [];

            // this is faster than calling count($oktens) every time thru the loop.
            $token_count = count($xagio_tokens);
            for ($xagio_i = 0; $xagio_i < $token_count; $xagio_i++) {
                // Don't wanna add an empty string as the last thing in the array.
                if ($xagio_i != $token_count - 1 || strlen($xagio_tokens[$xagio_i] > 0)) {
                    // This is the total number of single quotes in the token.
                    $total_quotes = preg_match_all(
                        "/'/", $xagio_tokens[$xagio_i], $matches
                    );
                    // Counts single quotes that are preceded by an odd number of backslashes,
                    // which means they're escaped quotes.
                    $escaped_quotes = preg_match_all(
                        "/(?<!\\\\)(\\\\\\\\)*\\\\'/", $xagio_tokens[$xagio_i], $matches
                    );

                    $unescaped_quotes = $total_quotes - $escaped_quotes;

                    // If the number of unescaped quotes is even, then the delimiter did NOT occur inside a string literal.
                    if ($unescaped_quotes % 2 == 0) {
                        // It's a complete sql statement.
                        $xagio_output[] = $xagio_tokens[$xagio_i];
                        // save memory.
                        $xagio_tokens[$xagio_i] = "";
                    } else {
                        // incomplete sql statement. keep adding tokens until we have a complete one.
                        // $temp will hold what we have so far.
                        $temp = $xagio_tokens[$xagio_i] . $delimiter;
                        // save memory..
                        $xagio_tokens[$xagio_i] = "";

                        // Do we have a complete statement yet?
                        $complete_stmt = false;

                        for ($j = $xagio_i + 1; !$complete_stmt && $j < $token_count; $j++) {
                            // This is the total number of single quotes in the token.
                            $total_quotes = preg_match_all(
                                "/'/", $xagio_tokens[$j], $matches
                            );
                            // Counts single quotes that are preceded by an odd number of backslashes,
                            // which means they're escaped quotes.
                            $escaped_quotes = preg_match_all(
                                "/(?<!\\\\)(\\\\\\\\)*\\\\'/", $xagio_tokens[$j], $matches
                            );

                            $unescaped_quotes = $total_quotes - $escaped_quotes;

                            if ($unescaped_quotes % 2 == 1) {
                                // odd number of unescaped quotes. In combination with the previous incomplete
                                // statement(s), we now have a complete statement. (2 odds always make an even)
                                $xagio_output[] = $temp . $xagio_tokens[$j];

                                // save memory.
                                $xagio_tokens[$j] = "";
                                $temp       = "";

                                // exit the loop.
                                $complete_stmt = true;
                                // make sure the outer loop continues at the right point.
                                $xagio_i = $j;
                            } else {
                                // even number of unescaped quotes. We still don't have a complete statement.
                                // (1 odd and 1 even always make an odd)
                                $temp .= $xagio_tokens[$j] . $delimiter;
                                // save memory.
                                $xagio_tokens[$j] = "";
                            }
                        } // for..
                    } // else
                }
            }

            return $xagio_output;
        }

        public static function getName($xagio_url, $only_host = false)
        {
            $parts = wp_parse_url($xagio_url);
            if ($only_host) {
                $xagio_name = $parts["host"];
            } else {
                $xagio_name = str_replace(".", "_", $parts["host"]);
            }
            return $xagio_name;
        }

        private static function loadKeys()
        {
            $backup_settings = get_option("XAGIO_BACKUP_SETTINGS");
            $secret_keys     = $backup_settings["secret_keys"] ?? false;

            /** Backup Application Keys */
            if (!defined("XAGIO_DROPBOX_KEY")) {
                define(
                    "XAGIO_DROPBOX_KEY", isset($secret_keys["dropbox"]) ? $secret_keys["dropbox"]["public"] : false
                );
            }
            if (!defined("XAGIO_DROPBOX_SECRET")) {
                define(
                    "XAGIO_DROPBOX_SECRET", isset($secret_keys["dropbox"]) ? $secret_keys["dropbox"]["private"] : false
                );
            }
            if (!defined("XAGIO_ONEDRIVE_KEY")) {
                define(
                    "XAGIO_ONEDRIVE_KEY", isset($secret_keys["onedrive"]) ? $secret_keys["onedrive"]["public"] : false
                );
            }
            if (!defined("XAGIO_ONEDRIVE_SECRET")) {
                define(
                    "XAGIO_ONEDRIVE_SECRET", isset($secret_keys["onedrive"]) ? $secret_keys["onedrive"]["private"] : false
                );
            }
            if (!defined("XAGIO_GOOGLEDRIVE_KEY")) {
                define(
                    "XAGIO_GOOGLEDRIVE_KEY", isset($secret_keys["googledrive"]) ? $secret_keys["googledrive"]["public"] : false
                );
            }
            if (!defined("XAGIO_GOOGLEDRIVE_SECRET")) {
                define(
                    "XAGIO_GOOGLEDRIVE_SECRET", isset($secret_keys["googledrive"]) ? $secret_keys["googledrive"]["private"] : false
                );
            }
            /** Backup Application Keys */
        }
    }
}
