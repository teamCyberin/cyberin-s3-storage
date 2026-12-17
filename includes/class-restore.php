<?php
/**
 * Restores a backup.
 *
 * Everything is downloaded, checked and unpacked next to the running site first. Only then are uploads moved into
 * place and plugins, themes and database tables exchanged, so a broken download never touches the site.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- local files are moved, failures are handled

class CYBS3_Restore {

    /**
     * @param string $what  all, database or files
     * @param bool   $trust also when the backup does not carry the signature of this site
     * @return true|WP_Error
     */
    public static function start($id, $what, $trust = false) {
        if (!preg_match(CYBS3_Backup::ID, $id)) {
            return CYBS3_Backup::not_found();
        }
        return CYBS3_Job::start(array(
            'type'     => 'restore',
            'id'       => $id,
            'by'       => 'manual',
            'phase'    => 'prepare',
            'database' => $what !== 'files',
            'files'    => $what !== 'database',
            'trust'    => $trust,
            'manifest' => array(),
            'part'     => 0, // number of finished parts
            'offset'   => 0, // position in the database file being imported
        ));
    }

    /** @return string|false a closing message when the restore is finished */
    public static function unit(&$job) {
        switch ($job['phase']) {
            case 'prepare':
                self::prepare($job);
                return false;
            case 'parts':
                self::next_part($job);
                return false;
            case 'apply':
                if (self::move_data($job)) {
                    $job['phase'] = 'switch';
                }
                return false;
            case 'switch':
                self::switch_over($job);
                $job['phase'] = 'finish';
                return false;
        }
        CYBS3_Database::drop_temporary();
        CYBS3_Backup::update_schedule();
        return __('The backup was restored.', 'cyberin-s3-block-storage');
    }

    /** A half-imported table cannot be continued, so the import begins again. Nothing is in use yet at that point. */
    public static function after_crash(&$job) {
        if ($job['phase'] === 'parts') {
            $job['offset'] = 0;
            $job['part']   = 0;
        }
    }

    public static function clean_up_failed($job) {
        CYBS3_Database::drop_temporary();
    }

    /** 0 to 100, for the progress bar. */
    public static function percent($job) {
        if ($job['phase'] === 'prepare') {
            return 2;
        }
        return $job['phase'] === 'parts' ? 5 + (int) (80 * $job['part'] / max(1, count($job['manifest']['parts']))) : 90;
    }

    private static function fail($message) {
        throw new CYBS3_Job_Error($message);
    }

    private static function unexpected() {
        self::fail(__('The backup contains something unexpected, so it was not restored.', 'cyberin-s3-block-storage'));
    }

    private static function prepare(&$job) {
        $storage = CYBS3_Backup::storage($job);
        $file    = $job['dir'] . '/manifest.json';
        CYBS3_Job_Error::check($storage->download(CYBS3_Backup::folder() . $job['id'] . '/manifest.json', $file));
        $m = json_decode(file_get_contents($file), true);
        if (!is_array($m) || !isset($m['format'], $m['prefix'], $m['tables'], $m['parts']) || $m['format'] !== 1
            || !is_string($m['prefix']) || !preg_match('/^\w+$/D', $m['prefix']) || !is_array($m['tables']) || !is_array($m['parts'])) {
            self::unexpected();
        }
        if (!$job['trust'] && !(isset($m['signature']) && is_string($m['signature']) && hash_equals(CYBS3_Backup::signature($job['id'], $m), $m['signature']))) {
            self::fail(__('This backup was not made by this WordPress installation in its present form, or somebody has changed it. If you are sure that it is yours, tick "I trust this backup" and restore it again.', 'cyberin-s3-block-storage'));
        }
        foreach ($m['tables'] as $table) {
            if (!is_string($table) || strpos($table, $m['prefix']) !== 0 || strpos($table, '`') !== false) {
                self::unexpected();
            }
        }
        foreach (array('options', 'users', 'usermeta', 'posts') as $table) {
            if (!in_array($m['prefix'] . $table, $m['tables'], true)) {
                self::unexpected();
            }
        }
        $space = 0;
        $parts = array();
        foreach ($m['parts'] as $part) {
            if (!isset($part['name'], $part['bytes'], $part['unpacked'], $part['sha256']) || !preg_match(CYBS3_Backup::PART_NAME, $part['name'])) {
                self::unexpected();
            }
            if ($job[strpos($part['name'], 'database') === 0 ? 'database' : 'files']) {
                $parts[] = $part;
                $space  += (int) $part['unpacked'];
            }
        }
        $needed = $space * 1.1 + 2 * CYBS3_Backup::PART_BYTES;
        $free   = function_exists('disk_free_space') ? @disk_free_space($job['dir']) : false;
        if ($free && $free < $needed) {
            /* translators: %s: a size, for example "2 GB" */
            self::fail(sprintf(__('This server needs %s of free disk space to restore the backup.', 'cyberin-s3-block-storage'), size_format($needed)));
        }
        CYBS3_Database::drop_temporary();
        $job['manifest'] = array('prefix' => $m['prefix'], 'tables' => array_values($m['tables']), 'parts' => $parts);
        $job['phase']    = 'parts';
    }

    /** Downloads, checks and unpacks (or imports) the next part. */
    private static function next_part(&$job) {
        if (!isset($job['manifest']['parts'][$job['part']])) {
            $job['phase'] = 'apply';
            return;
        }
        $part = $job['manifest']['parts'][$job['part']];
        $file = $job['dir'] . '/' . $part['name'];
        if (!is_file($file)) {
            CYBS3_Job_Error::check(CYBS3_Backup::storage($job)->download(CYBS3_Backup::folder() . $job['id'] . '/' . $part['name'], $file));
            if (!hash_equals((string) $part['sha256'], hash_file('sha256', $file))) {
                wp_delete_file($file);
                throw new CYBS3_Job_Error(__('A part of the backup is damaged, so it was not restored.', 'cyberin-s3-block-storage'), true);
            }
        }
        if (substr($part['name'], -4) === '.zip') {
            self::unpack($file, $job['dir'] . '/site');
        } else {
            $position = CYBS3_Database::import($file, $job['manifest']['tables'], $job['offset'], 5);
            if ($position !== true) {
                $job['offset'] = $position;
                return;
            }
            $job['offset'] = 0;
        }
        wp_delete_file($file);
        $job['part']++;
    }

    private static function unpack($file, $to) {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            self::fail(__('The backup file could not be read.', 'cyberin-s3-block-storage'));
        }
        $roots = CYBS3_Backup::roots();
        $names = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name  = (string) $zip->getNameIndex($i);
            $parts = explode('/', $name);
            // Windows ignores dots and spaces at the end of a name and gives a colon a special meaning.
            $unsafe = preg_grep('/^[. ]*$/D', $parts) || strpos($name, '\\') !== false || (DIRECTORY_SEPARATOR === '\\' && strpos($name, ':') !== false);
            if ($unsafe || !in_array($parts[0], array('wp-content', 'plugins', 'uploads'), true)) {
                $zip->close();
                self::unexpected();
            }
            if (isset($roots[$parts[0]])) {
                $names[] = $name;
            }
        }
        $ok = wp_mkdir_p($to) && (!$names || @$zip->extractTo($to, $names));
        $zip->close();
        if (!$ok) {
            self::fail(__('The backup could not be unpacked. Check the free disk space of this server.', 'cyberin-s3-block-storage'));
        }
    }

    /** Folders that hold program code: these are exchanged as a whole. */
    private static function code_folders() {
        return array_filter(array_map(array('CYBS3_Backup', 'name_of'), array(WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, WP_CONTENT_DIR . '/themes')));
    }

    /** Moves uploads and other files into place for five seconds. Files that are not in the backup stay. @return bool done */
    private static function move_data($job) {
        $base = $job['dir'] . '/site';
        if (!is_dir($base)) {
            return true;
        }
        $code = self::code_folders();
        // Caching layers belong to the server; the ones in use now are kept.
        $skip  = array('wp-content/object-cache.php', 'wp-content/advanced-cache.php', 'wp-content/db.php');
        $end   = microtime(true) + 5;
        $items = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), function ($item) use ($base, $code) {
                return !in_array(substr(wp_normalize_path($item->getPathname()), strlen($base) + 1), $code, true);
            }),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $from = wp_normalize_path($item->getPathname());
            $name = substr($from, strlen($base) + 1);
            if ($item->isDir()) {
                @rmdir($from); // stays when it still holds code folders
                continue;
            }
            $to = CYBS3_Backup::local($name);
            if (in_array($name, $skip, true)) {
                wp_delete_file($from);
            } elseif (!wp_mkdir_p(dirname($to)) || !@rename($from, $to)) {
                /* translators: %s: file name */
                self::fail(sprintf(__('This file could not be replaced: %s. Uploads restored before it stay in place. Plugins, themes and database were not changed.', 'cyberin-s3-block-storage'), $name));
            }
            if (microtime(true) > $end) {
                return false;
            }
        }
        return true;
    }

    /** Exchanges plugins and themes, then the database. If anything fails, the old ones are put back. */
    private static function switch_over($job) {
        $undo = array();
        wp_mkdir_p($job['dir'] . '/old');
        try {
            foreach (self::code_folders() as $folder) {
                $from = $job['dir'] . '/site/' . $folder;
                foreach (is_dir($from) ? array_diff(scandir($from), array('.', '..')) : array() as $entry) {
                    $live = CYBS3_Backup::local($folder) . '/' . $entry;
                    if ($live === untrailingslashit(wp_normalize_path(CYBS3_DIR))) {
                        continue; // this plugin is at work and stays as it is
                    }
                    wp_mkdir_p(dirname($live));
                    if (file_exists($live)) {
                        self::move($live, $job['dir'] . '/old/' . bin2hex(random_bytes(8)), $undo);
                    }
                    self::move($from . '/' . $entry, $live, $undo);
                }
            }
            if ($job['database']) {
                CYBS3_Database::switch_tables($job['manifest']['tables'], $job['manifest']['prefix']);
            }
        } catch (CYBS3_Job_Error $e) {
            foreach (array_reverse($undo) as $move) {
                @rename($move[1], $move[0]);
            }
            throw $e;
        }
        wp_cache_flush();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    private static function move($from, $to, &$undo) {
        if (!@rename($from, $to)) {
            /* translators: %s: file name */
            self::fail(sprintf(__('This could not be replaced: %s. Plugins, themes and database were left as they were.', 'cyberin-s3-block-storage'), basename($from)));
        }
        $undo[] = array($from, $to);
    }
}
