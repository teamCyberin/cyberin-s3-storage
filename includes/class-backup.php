<?php
/**
 * Backups of the site (database and wp-content) in the connected bucket.
 *
 * A backup is a folder cyberin-backups/{site}/{id}/ with database-*.sql.gz, files-*.zip and, when everything has
 * arrived, manifest.json. All of it is private: never readable by a web address without a signature.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- large local files are streamed, which WP_Filesystem cannot do

class CYBS3_Backup {

    const SETTINGS = 'cybs3_backup_settings';
    const EVENT    = 'cybs3_backup_scheduled';

    const FOLDER    = 'cyberin-backups';
    const ID        = '/^\d{8}-\d{6}-[0-9a-f]{12}$/D';
    const PART_NAME = '/^(database-\d{4}\.sql\.gz|files-\d{4}\.zip)$/D';

    const FILES_PER_PART = 2000;
    const PART_BYTES     = 67108864;   // files in one zip, unpacked
    const SQL_PART_BYTES = 16777216;   // one database file, packed
    const MAX_FILE_BYTES = 4294967296; // the storage accepts up to 5 GB in one upload

    public static function hooks() {
        CYBS3_Job::hooks();
        add_action(self::EVENT, array(__CLASS__, 'scheduled'));
        add_action('admin_init', array(__CLASS__, 'update_schedule'));
        add_action('admin_notices', array(__CLASS__, 'failure_notice'));
        add_filter('cron_schedules', function ($schedules) { // phpcs:ignore WordPress.WP.CronInterval
            return $schedules + array('weekly' => array('interval' => WEEK_IN_SECONDS, 'display' => 'Once Weekly')); // WordPress 5.3
        });
    }

    /** Why this site cannot be backed up, or ''. */
    public static function unavailable() {
        if (is_multisite()) {
            return __('Backups are not available on a WordPress network yet.', 'cyberin-s3-block-storage');
        }
        if (!class_exists('ZipArchive') || !function_exists('gzopen')) {
            return __('Backups need the zip and zlib extensions of PHP. Please ask your hosting provider to turn them on.', 'cyberin-s3-block-storage');
        }
        return '';
    }

    /* ==== settings and schedule ========================================== */

    public static function settings() {
        $saved = get_option(self::SETTINGS, array());
        return array_merge(array('schedule' => 'off', 'keep' => 5, 'uploads' => true), is_array($saved) ? $saved : array());
    }

    public static function save_settings($schedule, $keep, $uploads) {
        update_option(self::SETTINGS, array(
            'schedule' => in_array($schedule, array('daily', 'weekly'), true) ? $schedule : 'off',
            'keep'     => max(1, min(60, (int) $keep)),
            'uploads'  => (bool) $uploads,
        ), false);
        self::update_schedule();
    }

    /** Makes WP-Cron match the settings. Also needed after the plugin was switched off and on again, or a restore. */
    public static function update_schedule() {
        $settings = self::settings();
        $wanted   = self::unavailable() === '' && $settings['schedule'] !== 'off' ? $settings['schedule'] : false;
        if (wp_get_schedule(self::EVENT) === $wanted) {
            return;
        }
        wp_clear_scheduled_hook(self::EVENT);
        if ($wanted) {
            // Some time between 2 and 3 at night, so that not all sites begin at once.
            $first = new DateTime('tomorrow 02:00', wp_timezone());
            wp_schedule_event($first->getTimestamp() + wp_rand(0, HOUR_IN_SECONDS), $wanted, self::EVENT);
        }
    }

    public static function scheduled() {
        if (CYBS3_Settings::connection() && !is_wp_error(self::start('schedule'))) {
            CYBS3_Job::step();
        }
    }

    public static function failure_notice() {
        $last = get_option(CYBS3_Job::LAST);
        if (is_array($last) && !$last['ok'] && $last['by'] === 'schedule' && current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('The last scheduled backup to your Cyberin storage failed:', 'cyberin-s3-block-storage') . ' ' . esc_html($last['message'])
                . ' <a href="' . esc_url(CYBS3_Admin::url()) . '">' . esc_html__('Open backups', 'cyberin-s3-block-storage') . '</a></p></div>';
        }
    }

    /* ==== stored backups ================================================= */

    /** Folder of this site in the bucket, with a slash at the end. */
    public static function folder() {
        return self::FOLDER . '/' . CYBS3_Settings::default_prefix() . '/';
    }

    /** @return array|WP_Error id => array(complete, bytes, parts: name => bytes), newest first */
    public static function all($storage) {
        $folder = self::folder();
        $found  = $storage->list_all($folder);
        if (is_wp_error($found)) {
            return $found;
        }
        $backups = array();
        foreach ($found as $key => $bytes) {
            $path = explode('/', substr($key, strlen($folder)));
            if (count($path) !== 2 || !preg_match(self::ID, $path[0])) {
                continue; // for example the backups of another site in a subfolder
            }
            $backups += array($path[0] => array('complete' => false, 'bytes' => 0, 'parts' => array()));
            $backups[$path[0]]['bytes'] += $bytes;
            if ($path[1] === 'manifest.json') {
                $backups[$path[0]]['complete'] = true;
            } elseif (preg_match(self::PART_NAME, $path[1])) {
                $backups[$path[0]]['parts'][$path[1]] = $bytes;
            }
        }
        krsort($backups);
        return $backups;
    }

    /** Removes one backup. The manifest goes first, so that half a backup is never offered. @return true|WP_Error */
    public static function delete($storage, $id) {
        if (!preg_match(self::ID, $id)) {
            return self::not_found();
        }
        $folder = self::folder() . $id . '/';
        $keys   = $storage->list_all($folder);
        if (is_wp_error($keys)) {
            return $keys;
        }
        foreach (array_unique(array_merge(array($folder . 'manifest.json'), array_keys($keys))) as $key) {
            $r = $storage->delete($key);
            if (is_wp_error($r)) {
                return $r;
            }
        }
        return true;
    }

    public static function not_found() {
        return new WP_Error('cybs3_backup', __('This backup does not exist.', 'cyberin-s3-block-storage'));
    }

    /* ==== making a backup ================================================ */

    /** @return true|WP_Error */
    public static function start($by) {
        $settings = self::settings();
        return CYBS3_Job::start(array(
            'type'     => 'backup',
            'id'       => gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)),
            'by'       => $by,
            'phase'    => 'scan',
            'uploads'  => $settings['uploads'],
            'scan'     => array('read' => 0, 'folders' => 0, 'files' => 0), // positions in the two list files
            'count'    => 0, // files found
            'bytes'    => 0, // their size
            'packed'   => 0, // size of those that are in a part already
            'position' => 0, // in the list of files
            'skipped'  => 0,
            'db'       => array('tables' => CYBS3_Database::tables(), 'table' => 0, 'cursor' => null, 'limit' => 10, 'length' => 0),
            'parts'    => array(),
        ));
    }

    /** Local folders that are backed up: name in the backup => path. */
    public static function roots() {
        $content = wp_normalize_path(WP_CONTENT_DIR);
        $roots   = array('wp-content' => $content);
        $uploads = wp_get_upload_dir();
        foreach (array('plugins' => WP_PLUGIN_DIR, 'uploads' => $uploads['basedir']) as $name => $dir) {
            $dir = wp_normalize_path($dir);
            if (strpos($dir . '/', $content . '/') !== 0) {
                $roots[$name] = $dir;
            }
        }
        return $roots;
    }

    /** Full path of a name in the backup. */
    public static function local($name) {
        $roots = self::roots();
        $parts = explode('/', $name, 2);
        return isset($roots[$parts[0]]) ? $roots[$parts[0]] . (isset($parts[1]) ? '/' . $parts[1] : '') : '';
    }

    /** Name in the backup of a full path, or ''. */
    public static function name_of($path) {
        $path = wp_normalize_path($path);
        foreach (self::roots() as $name => $dir) {
            if ($path === $dir || strpos($path, $dir . '/') === 0) {
                return $name . substr($path, strlen($dir));
            }
        }
        return '';
    }

    private static function excluded($with_uploads) {
        $names = array(
            'wp-content/cache', 'wp-content/upgrade', 'wp-content/upgrade-temp-backup', 'wp-content/debug.log',
            // other backup plugins
            'wp-content/updraft', 'wp-content/ai1wm-backups', 'wp-content/backups-dup-lite', 'wp-content/backups-dup-pro', 'wp-content/wpvividbackups',
        );
        if (!$with_uploads) {
            $uploads = wp_get_upload_dir();
            $names[] = self::name_of($uploads['basedir']);
        }
        /** Files and folders that are not backed up, for example "wp-content/large-folder". */
        return array_flip((array) apply_filters('cybs3_backup_exclude', $names));
    }

    /**
     * One small piece of work. It begins by cutting off or replacing whatever an interrupted one left behind.
     *
     * @return string|false a closing message when the backup is finished
     */
    public static function unit(&$job) {
        switch ($job['phase']) {
            case 'scan':
                self::scan($job);
                return false;
            case 'database':
                self::dump_database($job);
                return false;
            case 'files':
                self::pack_files($job);
                return false;
        }
        return self::complete($job);
    }

    public static function clean_up_failed($job) {
        $storage = CYBS3_Storage::current();
        if ($storage) {
            self::delete($storage, $job['id']);
        }
    }

    /** 0 to 100, for the progress bar. */
    public static function percent($job) {
        if ($job['phase'] === 'scan') {
            return 2;
        }
        if ($job['phase'] === 'database') {
            return 5 + (int) (20 * $job['db']['table'] / max(1, count($job['db']['tables'])));
        }
        return $job['phase'] === 'files' ? 25 + (int) (73 * min(1, $job['packed'] / max(1, $job['bytes']))) : 99;
    }

    /** Lists files for two seconds. Folders still to be visited are kept in a file too, so memory stays small. */
    private static function scan(&$job) {
        $at      = $job['scan'];
        $folders = fopen($job['dir'] . '/folders.txt', 'c+b');
        $files   = fopen($job['dir'] . '/files.txt', 'c+b');
        if (!$folders || !$files) {
            throw new CYBS3_Job_Error(__('Could not write to the temporary folder on this server.', 'cyberin-s3-block-storage'));
        }
        ftruncate($folders, $at['folders']);
        ftruncate($files, $at['files']);
        fseek($files, 0, SEEK_END);
        if ($at['folders'] === 0) {
            fwrite($folders, implode("\n", array_keys(self::roots())) . "\n");
        }
        $excluded = self::excluded($job['uploads']);
        $end      = microtime(true) + 2;
        $done     = false;
        while (microtime(true) < $end) {
            fseek($folders, $at['read']);
            $line = fgets($folders);
            if ($line === false) {
                $done = true;
                break;
            }
            $at['read'] = ftell($folders);
            $folder     = rtrim($line, "\n");
            $path       = self::local($folder);
            $entries    = @scandir($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
            if ($entries === false) {
                $job['skipped']++;
                continue;
            }
            $found = '';
            fseek($folders, 0, SEEK_END);
            foreach ($entries as $entry) {
                $name = $folder . '/' . $entry;
                $full = $path . '/' . $entry;
                if ($entry === '.' || $entry === '..' || isset($excluded[$name]) || strpos($name, 'wp-content/cybs3-backup-') === 0) {
                    continue;
                }
                $usable = strpbrk($entry, "\n\\") === false;
                if ($usable && is_dir($full) && !is_link($full)) { // a link could lead round in circles or out of the site
                    fwrite($folders, $name . "\n");
                } elseif ($usable && is_file($full) && is_readable($full)) {
                    $found .= $name . "\n";
                    $job['count']++;
                    $job['bytes'] += filesize($full);
                } else {
                    $job['skipped']++;
                }
            }
            if (fwrite($files, $found) !== strlen($found)) {
                throw new CYBS3_Job_Error(__('The disk of this server is full.', 'cyberin-s3-block-storage'));
            }
        }
        fflush($folders);
        fflush($files);
        $at['folders'] = fstat($folders)['size'];
        $at['files']   = fstat($files)['size'];
        fclose($folders);
        fclose($files);
        $job['scan'] = $at;
        if ($done) {
            $job['phase'] = 'database';
        }
    }

    private static function dump_database(&$job) {
        $file = $job['dir'] . '/database.sql.gz';
        $done = CYBS3_Database::dump($job['db'], $file, 3, 4 * self::SQL_PART_BYTES);
        if ($done || $job['db']['length'] >= self::SQL_PART_BYTES) {
            self::send_part($job, 'database', '.sql.gz', $file);
            $job['db']['length'] = 0;
        }
        if ($done) {
            $job['phase'] = 'files';
        }
    }

    /** Packs the next files into one zip and sends it. */
    private static function pack_files(&$job) {
        $file = $job['dir'] . '/files.zip';
        $list = fopen($job['dir'] . '/files.txt', 'rb');
        $zip  = new ZipArchive();
        if (!$list || $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new CYBS3_Job_Error(__('Could not write to the temporary folder on this server.', 'cyberin-s3-block-storage'));
        }
        fseek($list, $job['position']);
        $count = 0;
        $bytes = 0;
        $done  = false;
        while ($count < self::FILES_PER_PART) {
            $line = fgets($list);
            if ($line === false) {
                $done = true;
                break;
            }
            $name = rtrim($line, "\n");
            $path = self::local($name);
            $size = is_file($path) && is_readable($path) ? filesize($path) : false;
            if ($size === false || $size > self::MAX_FILE_BYTES) {
                $job['skipped']++; // removed since the list was made, or too large for one upload
                $job['position'] = ftell($list);
                continue;
            }
            if ($count > 0 && $bytes + $size > self::PART_BYTES) {
                break; // begins the next part
            }
            $zip->addFile($path, $name);
            if (preg_match('/\.(jpe?g|png|gif|webp|avif|mp4|m4v|mov|webm|mp3|m4a|ogg|zip|gz|rar|7z|woff2?|pdf)$/i', $name)) {
                $zip->setCompressionName($name, ZipArchive::CM_STORE); // packed already
            }
            $count++;
            $bytes          += $size;
            $job['position'] = ftell($list);
        }
        fclose($list);
        $closed = @$zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        if ($count > 0) {
            if (!$closed) {
                // A file changed or vanished at this moment, or the disk is full.
                throw new CYBS3_Job_Error(__('The files could not be packed. Check the free disk space of this server.', 'cyberin-s3-block-storage'), true);
            }
            self::send_part($job, 'files', '.zip', $file, $bytes);
            $job['packed'] += $bytes;
        }
        if ($done) {
            $job['phase'] = 'finish';
        }
    }

    private static function send_part(&$job, $kind, $extension, $file, $unpacked = 0) {
        $storage = self::storage($job);
        $number  = 1;
        foreach ($job['parts'] as $part) {
            $number += strpos($part['name'], $kind) === 0 ? 1 : 0;
        }
        $name = sprintf('%s-%04d%s', $kind, $number, $extension);
        $key  = self::folder() . $job['id'] . '/' . $name;
        clearstatcache();
        CYBS3_Job_Error::check($storage->upload($file, $key, '', 'private'));
        if (!$job['parts'] && CYBS3_Job_Error::check($storage->is_public($key))) {
            throw new CYBS3_Job_Error(__('This bucket makes every file public, so a backup in it could be read by anyone. Remove the public rule from the bucket, or connect another one.', 'cyberin-s3-block-storage'));
        }
        $job['parts'][] = array('name' => $name, 'bytes' => filesize($file), 'unpacked' => $unpacked, 'sha256' => hash_file('sha256', $file));
        wp_delete_file($file);
    }

    /** The storage this job began with. */
    public static function storage($job) {
        $connection = CYBS3_Settings::connection();
        if (!$connection || $connection['bucket'] !== $job['bucket']) {
            throw new CYBS3_Job_Error(__('The bucket was disconnected.', 'cyberin-s3-block-storage'));
        }
        return new CYBS3_Storage($connection);
    }

    private static function complete(&$job) {
        global $wpdb;
        $storage = self::storage($job);
        $file    = $job['dir'] . '/manifest.json';
        $manifest = array(
            'format'    => 1,
            'site'      => home_url(),
            'created'   => $job['started'],
            'wordpress' => get_bloginfo('version'),
            'php'       => PHP_VERSION,
            'prefix'    => $wpdb->prefix,
            'tables'    => $job['db']['tables'],
            'uploads'   => $job['uploads'],
            'files'     => $job['count'],
            'skipped'   => $job['skipped'],
            'parts'     => $job['parts'],
        );
        $manifest['signature'] = self::signature($job['id'], $manifest);
        file_put_contents($file, wp_json_encode($manifest));
        CYBS3_Job_Error::check($storage->upload($file, self::folder() . $job['id'] . '/manifest.json', '', 'private'));
        self::remove_old($storage, $job['id']);
        return $job['skipped']
            /* translators: %s: number of files */
            ? sprintf(__('The backup is complete. Left out: %s files or folders that could not be read, were removed in the meantime, or are links.', 'cyberin-s3-block-storage'), number_format_i18n($job['skipped']))
            : __('The backup is complete.', 'cyberin-s3-block-storage');
    }

    /** Covers the checksums of all parts, and the id, so that an old backup cannot be passed off as a newer one. */
    public static function signature($id, $manifest) {
        unset($manifest['signature']);
        return CYBS3_Settings::signature($id . wp_json_encode($manifest));
    }

    /** Keeps the newest backups and removes unfinished ones of earlier days. A problem here is no reason to fail. */
    private static function remove_old($storage, $current) {
        $all      = self::all($storage);
        $settings = self::settings();
        $kept     = 0;
        foreach (is_wp_error($all) ? array() : $all as $id => $backup) {
            if ($backup['complete'] ? ++$kept > $settings['keep'] : ($id !== $current && substr($id, 0, 8) < gmdate('Ymd', time() - DAY_IN_SECONDS))) {
                self::delete($storage, $id);
            }
        }
    }
}
