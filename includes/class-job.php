<?php
/**
 * Runs a backup or a restore in the background.
 *
 * The work is cut into small units. A step does units for a few seconds, saves where it is and starts the next step
 * with a request to this same site. Should that request be blocked, WP-Cron or the open plugin page carries on.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** A problem to show to the administrator. With $retry the same unit is tried a few more times first. */
class CYBS3_Job_Error extends Exception {

    public $retry;

    public function __construct($message, $retry = false) {
        parent::__construct($message);
        $this->retry = $retry;
    }

    /** Passes a storage result on, or throws. No answer and server errors are worth another try. */
    public static function check($result) {
        if (is_wp_error($result)) {
            $code = (int) $result->get_error_data();
            throw new self($result->get_error_message(), $code === 0 || $code >= 500 || $code === 429);
        }
        return $result;
    }
}

class CYBS3_Job {

    const JOB    = 'cybs3_backup_job';    // option: the running job
    const LAST   = 'cybs3_backup_last';   // option: how the last one ended
    const CANCEL = 'cybs3_backup_cancel'; // option: id of the job to stop
    const TICK   = 'cybs3_backup_tick';

    const STEP_SECONDS = 15;

    public static function hooks() {
        add_action(self::TICK, array(__CLASS__, 'step'));
        add_action('wp_ajax_' . self::TICK, array(__CLASS__, 'background_request'));
        add_action('wp_ajax_nopriv_' . self::TICK, array(__CLASS__, 'background_request'));
    }

    /** The running job, or null. Read from the database, because another request may be working on it. */
    public static function current() {
        wp_cache_delete(self::JOB, 'options');
        wp_cache_delete('notoptions', 'options');
        $job = get_option(self::JOB);
        return is_array($job) ? $job : null;
    }

    /** @return true|WP_Error */
    public static function start($job) {
        $connection = CYBS3_Settings::connection();
        $problem    = CYBS3_Backup::unavailable();
        if ($problem !== '' || !$connection) {
            return new WP_Error('cybs3_backup', $problem !== '' ? $problem : __('Connect a bucket first.', 'cyberin-s3-block-storage'));
        }
        self::remove_leftovers();
        // Below wp-content, so that restored files can be moved into place. The name cannot be guessed and
        // direct access is closed, because the folder holds a copy of the database for a short time.
        $dir = wp_normalize_path(WP_CONTENT_DIR) . '/cybs3-backup-' . bin2hex(random_bytes(12));
        if (!wp_mkdir_p($dir)) {
            return new WP_Error('cybs3_backup', __('The wp-content folder of this server is not writable.', 'cyberin-s3-block-storage'));
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions
        @chmod($dir, 0700); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- other accounts on a shared server
        file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        file_put_contents($dir . '/web.config', '<configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>');
        file_put_contents($dir . '/index.php', "<?php\n");
        // phpcs:enable
        delete_option(self::CANCEL);
        $job += array(
            'token'   => bin2hex(random_bytes(20)),
            'dir'     => $dir,
            'bucket'  => $connection['bucket'],
            'started' => time(),
            'saved'   => time(),
            'busy'    => false,
            'crashes' => 0,
            'retries' => 0,
        );
        // add_option fails when the option exists, so two clicks cannot start two jobs.
        if (!add_option(self::JOB, $job, '', false)) {
            self::remove_folder($dir);
            return new WP_Error('cybs3_backup', __('A backup or restore is already running.', 'cyberin-s3-block-storage'));
        }
        self::continue_in_background($job);
        return true;
    }

    /** Saves the position. Stops the job here when the administrator has asked for it. */
    private static function save(&$job) {
        global $wpdb;
        $job['saved'] = time();
        update_option(self::JOB, $job, false);
        // phpcs:ignore WordPress.DB -- must not come from the cache of this request
        $cancel = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::CANCEL));
        if ($cancel === $job['id'] && self::can_cancel($job)) {
            throw new CYBS3_Job_Error(__('Cancelled.', 'cyberin-s3-block-storage'));
        }
    }

    /** A restore cannot be stopped any more once it has begun to change the site. */
    public static function can_cancel($job) {
        return !in_array($job['phase'], array('apply', 'switch', 'finish'), true);
    }

    public static function cancel() {
        $job = self::current();
        if ($job) {
            update_option(self::CANCEL, $job['id'], false);
            self::step();
        }
    }

    /** One step. Does nothing when another request is already at work. */
    public static function step() {
        global $wpdb;
        if (!self::current()) {
            return;
        }
        // Released by the database itself if this request dies.
        $lock = 'cybs3_' . md5(DB_NAME . $wpdb->prefix);
        // phpcs:ignore WordPress.DB
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
            return;
        }
        $job = self::current();
        if ($job) {
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(900); // phpcs:ignore
            }
            wp_raise_memory_limit('admin');
            wp_clear_scheduled_hook(self::TICK);
            wp_schedule_single_event(time() + 2 * MINUTE_IN_SECONDS, self::TICK); // in case the next step is never started
            $job = self::work($job);
        }
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); // phpcs:ignore WordPress.DB
        if ($job) {
            self::continue_in_background($job);
        } else {
            wp_clear_scheduled_hook(self::TICK);
        }
    }

    /** @return array|null the job when there is more to do */
    private static function work($job) {
        $handler = $job['type'] === 'restore' ? 'CYBS3_Restore' : 'CYBS3_Backup';
        try {
            if ($job['busy']) { // the step before this one was killed
                if (++$job['crashes'] > 4) {
                    throw new CYBS3_Job_Error(__('This server stopped the work several times. Its time or memory limit may be too low.', 'cyberin-s3-block-storage'));
                }
                if ($job['type'] === 'restore') {
                    CYBS3_Restore::after_crash($job);
                }
            }
            $job['busy'] = true;
            self::save($job);
            $end = microtime(true) + self::STEP_SECONDS;
            do {
                $finished = $handler::unit($job);
                if ($finished) {
                    self::finish($job, true, $finished);
                    return null;
                }
                $job['retries'] = 0;
                self::save($job);
            } while (microtime(true) < $end);
        } catch (CYBS3_Job_Error $e) {
            if (!$e->retry || ++$job['retries'] > 5) {
                $handler::clean_up_failed($job);
                self::finish($job, false, $e->getMessage());
                return null;
            }
            // Back to the last saved position, after a pause.
            $retries        = $job['retries'];
            $job            = self::current();
            $job['retries'] = $retries;
            sleep(2 * $retries);
        }
        $job['busy'] = false;
        update_option(self::JOB, $job, false);
        return $job;
    }

    private static function finish($job, $ok, $message) {
        self::remove_folder($job['dir']);
        update_option(self::LAST, array(
            'type'    => $job['type'],
            'ok'      => $ok,
            'message' => $message,
            'by'      => $job['by'],
            'time'    => time(),
        ), false);
        delete_option(self::JOB);
        delete_option(self::CANCEL);
    }

    /** Starts the next step without waiting for it. */
    private static function continue_in_background($job) {
        wp_remote_post(admin_url('admin-ajax.php'), array(
            'timeout'   => 0.01,
            'blocking'  => false,
            // WordPress's own filter for requests to itself, used the same way by WP-Cron.
            'sslverify' => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions
            'body'      => array('action' => self::TICK, 'token' => $job['token']),
        ));
    }

    /** Anyone can reach this address, so it needs the job's secret token, and all it can do is the next step. */
    public static function background_request() {
        // phpcs:ignore WordPress.Security -- compared with a secret instead of a nonce
        $token = isset($_POST['token']) && is_string($_POST['token']) ? wp_unslash($_POST['token']) : '';
        $job   = self::current();
        if ($job && hash_equals($job['token'], $token)) {
            self::step();
        }
        wp_die('', '', array('response' => 204));
    }

    /* ==== temporary folder =============================================== */

    public static function remove_folder($dir) {
        $base = wp_normalize_path(WP_CONTENT_DIR) . '/cybs3-backup-';
        if (strpos($dir, $base) !== 0 || strpos($dir, '..') !== false || is_link($dir) || !is_dir($dir)) {
            return;
        }
        // phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        unset($items, $item);
        @rmdir($dir);
        // phpcs:enable
    }

    /** Folders of jobs that ended without tidying up. Does nothing while a job is running. */
    public static function remove_leftovers() {
        if (!self::current()) {
            foreach ((array) glob(wp_normalize_path(WP_CONTENT_DIR) . '/cybs3-backup-*', GLOB_ONLYDIR) as $dir) {
                self::remove_folder(wp_normalize_path($dir));
            }
        }
    }
}
