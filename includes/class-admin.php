<?php
/**
 * The plugin's admin page and its AJAX actions.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CYBS3_Admin {

    const PAGE = 'cyberin-s3-block-storage';

    public function hooks() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_filter('plugin_action_links_' . CYBS3_BASENAME, array($this, 'action_links'));
        add_action('after_plugin_row_' . CYBS3_BASENAME, array($this, 'plugin_row_warning'));
        foreach (array('login', 'logout', 'buckets', 'keys', 'connect', 'test', 'disconnect', 'save', 'batch', 'usage',
            'backup_list', 'backup_start', 'backup_status', 'backup_cancel', 'backup_restore', 'backup_delete', 'backup_link', 'backup_save') as $action) {
            add_action('wp_ajax_cybs3_' . $action, function () use ($action) {
                $this->guard();
                // A backup holds all user accounts.
                if (strpos($action, 'backup_') === 0 && !current_user_can('edit_users')) {
                    $this->fail(__('You are not allowed to do this.', 'cyberin-s3-block-storage'));
                }
                $this->{'ajax_' . $action}();
            });
        }
    }

    public function menu() {
        add_menu_page('Cyberin S3 Block Storage', 'Cyberin S3', 'manage_options', self::PAGE, array($this, 'render'), CYBS3_URL . 'assets/images/menu-icon.svg', 80);
    }

    public static function url() {
        return admin_url('admin.php?page=' . self::PAGE);
    }

    public function assets($hook) {
        if ($hook !== 'toplevel_page_' . self::PAGE) {
            return;
        }
        wp_enqueue_style('cybs3-admin', CYBS3_URL . 'assets/css/admin.css', array(), CYBS3_VERSION . '.' . filemtime(CYBS3_DIR . 'assets/css/admin.css'));
        wp_enqueue_script('cybs3-admin', CYBS3_URL . 'assets/js/admin.js', array('jquery'), CYBS3_VERSION . '.' . filemtime(CYBS3_DIR . 'assets/js/admin.js'), true);
        wp_localize_script('cybs3-admin', 'cybs3', array(
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('cybs3'),
            'backup'   => CYBS3_Settings::connection() ? $this->backup_state() : null,
            'signedIn' => CYBS3_Api::session() !== null ? '1' : '',
            'i18n'     => array(
                'failed'    => __('This server did not answer. Please try again.', 'cyberin-s3-block-storage'),
                'suspended' => __('suspended', 'cyberin-s3-block-storage'),
                'noKey'     => __('This bucket has no access key that can upload files yet. Create one to continue.', 'cyberin-s3-block-storage'),
                'hasKey'    => __('We found an access key for this bucket, so you can connect now.', 'cyberin-s3-block-storage'),
                /* translators: 1: files done, 2: total files */
                'progress'  => __('%1$s of %2$s checked', 'cyberin-s3-block-storage'),
                /* translators: %s: number of files */
                'counting'  => __('Counting your files... %s so far', 'cyberin-s3-block-storage'),
                'download'  => __('Download', 'cyberin-s3-block-storage'),
                'restore'   => __('Restore', 'cyberin-s3-block-storage'),
                'delete'    => __('Delete', 'cyberin-s3-block-storage'),
                'noBackups' => __('There are no backups yet.', 'cyberin-s3-block-storage'),
                'reload'    => __('The connection to this page was lost. If a restore has just finished, you may have to sign in to WordPress again. Please reload this page.', 'cyberin-s3-block-storage'),
                'retry'     => __('Connection lost. Trying again...', 'cyberin-s3-block-storage'),
                'stopped'   => __('Stopped. Press the button to continue.', 'cyberin-s3-block-storage'),
                /* translators: 1: files checked, 2: files copied or repaired, 3: files with a problem */
                'finished'  => __('Finished. Checked: %1$s, copied or repaired: %2$s, problems: %3$s.', 'cyberin-s3-block-storage'),
            ),
        ));
    }

    public function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Settings', 'cyberin-s3-block-storage') . '</a>');
        return $links;
    }

    /** Shown under the plugin on the Plugins screen, where it would be deactivated. */
    public function plugin_row_warning() {
        if (!current_user_can('manage_options') || !CYBS3_Media::cloud_only()) {
            return;
        }
        echo '<tr class="plugin-update-tr active"><td colspan="5" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>';
        esc_html_e('Some media files are only in your Cyberin storage. If you deactivate this plugin they will no longer show on your site.', 'cyberin-s3-block-storage');
        echo ' <a href="' . esc_url(self::url()) . '">' . esc_html__('Copy them back to this server first', 'cyberin-s3-block-storage') . '</a></p></div></td></tr>';
    }

    public function render() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $connection = CYBS3_Settings::connection();
        $unreadable = CYBS3_Settings::connection_unreadable();
        $prefs      = CYBS3_Settings::preferences();
        $counts     = CYBS3_Media::counts();
        $last_error = get_transient('cybs3_last_error');
        $usage      = $connection ? CYBS3_Usage::summary($connection) : null;
        $backup     = CYBS3_Backup::settings();
        $no_backup  = current_user_can('edit_users') ? CYBS3_Backup::unavailable() : __('Only administrators who can manage users can use backups.', 'cyberin-s3-block-storage');
        $insecure   = !is_ssl() && !self::is_local();
        require CYBS3_DIR . 'includes/views/admin.php';
    }

    /** A test site on the administrator's own computer. */
    private static function is_local() {
        $host = strtolower((string) wp_parse_url(admin_url(), PHP_URL_HOST));
        return in_array($host, array('localhost', '127.0.0.1'), true) || (bool) preg_match('/\.(test|local|localhost)$/', $host);
    }

    /* ==== AJAX =========================================================== */

    private function guard() {
        if (!check_ajax_referer('cybs3', 'nonce', false)) {
            $this->fail(__('This page has expired. Please reload it.', 'cyberin-s3-block-storage'));
        }
        if (!current_user_can('manage_options')) {
            $this->fail(__('You are not allowed to do this.', 'cyberin-s3-block-storage'));
        }
    }

    private function fail($message, $sign_in = false) {
        wp_send_json_error(array('message' => $message, 'signIn' => $sign_in));
    }

    /** Passes a result on, or ends the request when it is an error. */
    private function check($result) {
        if (is_wp_error($result)) {
            $this->fail($result->get_error_message(), $result->get_error_code() === 'cybs3_session');
        }
        return $result;
    }

    // phpcs:disable WordPress.Security.NonceVerification -- guard() has checked the nonce for every action below
    private function post($name) {
        return isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_text_field(wp_unslash($_POST[$name])) : '';
    }

    private function ajax_login() {
        $email = sanitize_email($this->post('email'));
        // A password must reach Cyberin exactly as typed, so it is not sanitized. It is neither stored nor shown.
        $password = isset($_POST['password']) && is_string($_POST['password']) ? wp_unslash($_POST['password']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if (!is_email($email) || $password === '') {
            $this->fail(__('Enter your email address and password.', 'cyberin-s3-block-storage'));
        }
        $this->check(CYBS3_Api::login($email, $password));
        $this->ajax_buckets();
    }

    private function ajax_logout() {
        CYBS3_Api::end_session();
        wp_send_json_success();
    }

    private function ajax_buckets() {
        $buckets = $this->check(CYBS3_Api::buckets());
        $session = CYBS3_Api::session();
        wp_send_json_success(array('buckets' => $buckets, 'account' => $session['email']));
    }

    /** The bucket the customer picked, taken from their own account and not from the browser. */
    private function chosen_bucket() {
        $id = absint($this->post('bucket'));
        foreach ($this->check(CYBS3_Api::buckets()) as $bucket) {
            if ($bucket['id'] === $id) {
                if ($bucket['suspended']) {
                    $this->fail(__('This bucket is suspended. Please check your Cyberin invoices.', 'cyberin-s3-block-storage'));
                }
                return $bucket;
            }
        }
        $this->fail(__('Please choose one of your buckets.', 'cyberin-s3-block-storage'));
    }

    private function ajax_keys() {
        $bucket = $this->chosen_bucket();
        $keys   = array();
        foreach ($this->check(CYBS3_Api::usable_keys($bucket['id'])) as $key) {
            $keys[] = array('id' => $key['id'], 'name' => $key['name'], 'hint' => '...' . substr($key['access_key'], -4));
        }
        wp_send_json_success(array('keys' => $keys));
    }

    private function ajax_connect() {
        $session = CYBS3_Api::session();
        $bucket = $this->chosen_bucket();
        $key_id = absint($this->post('key')); // 0 = the customer asked for a new key
        $key    = null;
        if ($key_id) {
            foreach ($this->check(CYBS3_Api::usable_keys($bucket['id'])) as $candidate) {
                if ($candidate['id'] === $key_id) {
                    $key = $candidate;
                }
            }
            if (!$key) {
                $this->fail(__('That access key no longer exists. Choose another one or create a new one.', 'cyberin-s3-block-storage'));
            }
        } else {
            $key = $this->check(CYBS3_Api::create_key($bucket['id']));
        }

        $storage = new CYBS3_Storage(array(
            'bucket'     => $bucket['bucket'],
            'region'     => $bucket['region'],
            'access_key' => $key['access_key'],
            'secret_key' => $key['secret_key'],
        ));
        $prefs = CYBS3_Settings::preferences();
        $this->check($storage->test($prefs['path_prefix'], $key_id ? 1 : 8));

        CYBS3_Settings::save_connection($bucket['bucket'], $bucket['region'], $key['access_key'], $key['secret_key'], $session['email'], $bucket['quota']);
        CYBS3_Api::end_session();
        delete_transient('cybs3_last_error');
        wp_send_json_success();
    }

    private function ajax_test() {
        $storage = CYBS3_Storage::current();
        if (!$storage) {
            $this->fail(__('Connect a bucket first.', 'cyberin-s3-block-storage'));
        }
        $prefs = CYBS3_Settings::preferences();
        $this->check($storage->test($prefs['path_prefix']));
        delete_transient('cybs3_last_error');
        wp_send_json_success(array('message' => __('The connection works.', 'cyberin-s3-block-storage')));
    }

    private function ajax_disconnect() {
        if (CYBS3_Job::current()) {
            $this->fail(__('A backup or restore is running. Wait until it is finished, or cancel it first.', 'cyberin-s3-block-storage'));
        }
        CYBS3_Settings::disconnect();
        CYBS3_Api::end_session();
        wp_send_json_success();
    }

    /** One step of counting the bucket; the page asks again until it is done. */
    private function ajax_usage() {
        $connection = CYBS3_Settings::connection();
        if (!$connection) {
            $this->fail(__('Connect a bucket first.', 'cyberin-s3-block-storage'));
        }
        $r = $this->check(CYBS3_Usage::count($connection, $this->post('restart') === '1'));
        wp_send_json_success($r === true
            ? array('done' => true, 'usage' => CYBS3_Usage::summary($connection))
            : array('done' => false, 'counted' => number_format_i18n($r)));
    }

    /* ---- backups -------------------------------------------------------- */

    private function storage() {
        $storage = CYBS3_Storage::current();
        if (!$storage) {
            $this->fail(__('Connect a bucket first.', 'cyberin-s3-block-storage'));
        }
        return $storage;
    }

    /** What the page shows about the running job and the one before it. */
    private function backup_state() {
        $job   = CYBS3_Job::current();
        $last  = get_option(CYBS3_Job::LAST);
        $state = array('running' => null, 'last' => null);
        if ($job) {
            $texts = array(
                'scan'     => __('Looking for files...', 'cyberin-s3-block-storage'),
                'database' => __('Saving the database...', 'cyberin-s3-block-storage'),
                'files'    => __('Saving files...', 'cyberin-s3-block-storage'),
                'prepare'  => __('Reading the backup...', 'cyberin-s3-block-storage'),
                'parts'    => __('Downloading and checking the backup. Your site is not changed yet.', 'cyberin-s3-block-storage'),
                'apply'    => __('Putting files into place...', 'cyberin-s3-block-storage'),
                'switch'   => __('Changing over to the backup...', 'cyberin-s3-block-storage'),
            );
            $state['running'] = array(
                'text'    => isset($texts[$job['phase']]) ? $texts[$job['phase']] : __('Finishing...', 'cyberin-s3-block-storage'),
                'percent' => $job['type'] === 'restore' ? CYBS3_Restore::percent($job) : CYBS3_Backup::percent($job),
                'cancel'  => CYBS3_Job::can_cancel($job),
            );
        }
        if (is_array($last)) {
            $state['last'] = array(
                'ok'   => $last['ok'],
                'text' => wp_date(get_option('date_format') . ' ' . get_option('time_format'), $last['time']) . ': ' . $last['message'],
            );
        }
        return $state;
    }

    private function ajax_backup_list() {
        $list = array();
        foreach ($this->check(CYBS3_Backup::all($this->storage())) as $id => $backup) {
            if (!$backup['complete']) {
                continue;
            }
            $parts = array();
            foreach ($backup['parts'] as $name => $bytes) {
                $parts[] = array('name' => $name, 'size' => size_format($bytes));
            }
            $made   = DateTime::createFromFormat('Ymd-His', substr($id, 0, 15), new DateTimeZone('UTC'));
            $list[] = array(
                'id'    => $id,
                'date'  => wp_date(get_option('date_format') . ' ' . get_option('time_format'), $made->getTimestamp()),
                'size'  => size_format($backup['bytes'], 1),
                'parts' => $parts,
            );
        }
        wp_send_json_success(array('backups' => $list));
    }

    private function ajax_backup_start() {
        $this->check(CYBS3_Backup::start('manual'));
        wp_send_json_success($this->backup_state());
    }

    private function ajax_backup_status() {
        $job = CYBS3_Job::current();
        if ($job && time() - $job['saved'] > 8) {
            CYBS3_Job::step(); // this site cannot send requests to itself, so the open page does the work
        }
        wp_send_json_success($this->backup_state());
    }

    private function ajax_backup_cancel() {
        CYBS3_Job::cancel();
        wp_send_json_success($this->backup_state());
    }

    private function ajax_backup_restore() {
        // A restore replaces plugins and themes, so it follows the same switch as installing them.
        if (!wp_is_file_mod_allowed('cybs3_restore')) {
            $this->fail(__('Changing plugins and themes is turned off on this site (DISALLOW_FILE_MODS), so a backup cannot be restored here.', 'cyberin-s3-block-storage'));
        }
        $what = $this->post('what');
        $this->check(CYBS3_Restore::start($this->post('id'), in_array($what, array('database', 'files'), true) ? $what : 'all', $this->post('trust') === '1'));
        wp_send_json_success($this->backup_state());
    }

    private function ajax_backup_delete() {
        $id  = $this->post('id');
        $job = CYBS3_Job::current();
        if ($job && $job['id'] === $id) {
            $this->fail(__('This backup is in use at the moment.', 'cyberin-s3-block-storage'));
        }
        $this->check(CYBS3_Backup::delete($this->storage(), $id));
        wp_send_json_success();
    }

    /** A private link to one file of a backup. It works for ten minutes. */
    private function ajax_backup_link() {
        $id   = $this->post('id');
        $part = $this->post('part');
        if (!preg_match(CYBS3_Backup::ID, $id) || !preg_match(CYBS3_Backup::PART_NAME, $part)) {
            $this->check(CYBS3_Backup::not_found());
        }
        $site = preg_replace('/[^a-z0-9.-]+/', '-', CYBS3_Settings::default_prefix());
        wp_send_json_success(array('url' => $this->storage()->temporary_url(
            CYBS3_Backup::folder() . $id . '/' . $part,
            $site . '-' . substr($id, 0, 15) . '-' . $part,
            10 * MINUTE_IN_SECONDS
        )));
    }

    private function ajax_backup_save() {
        CYBS3_Backup::save_settings($this->post('schedule'), absint($this->post('keep')), $this->post('uploads') === '1');
        wp_send_json_success(array('message' => __('Settings saved.', 'cyberin-s3-block-storage')));
    }

    private function ajax_save() {
        $this->check(CYBS3_Settings::save_preferences(array(
            'cdn_url'            => $this->post('cdn_url'),
            'path_prefix'        => $this->post('path_prefix'),
            'cache_control'      => $this->post('cache_control'),
            'remove_local_files' => $this->post('remove_local_files') === '1',
        )));
        wp_send_json_success(array('message' => __('Settings saved.', 'cyberin-s3-block-storage')));
    }

    /**
     * One step of a job over the library. Attachments are visited in id order from a cursor, so a file that keeps
     * failing is reported once and can never hold up the rest.
     */
    private function ajax_batch() {
        $jobs = array('offload' => false, 'restore' => true, 'repair' => true); // job => works on offloaded files?
        $job  = $this->post('job');
        if (!isset($jobs[$job])) {
            $this->fail(__('Unknown job.', 'cyberin-s3-block-storage'));
        }
        if (!CYBS3_Settings::connection()) {
            $this->fail(__('Connect a bucket first.', 'cyberin-s3-block-storage'));
        }
        $limit   = 20;
        $cursor  = absint($this->post('cursor'));
        $started = microtime(true);
        $ids     = CYBS3_Media::next_ids($jobs[$job], $cursor, $limit);
        $visited = 0;
        $changed = 0;
        $errors  = array();
        foreach ($ids as $id) {
            $r = call_user_func(array('CYBS3_Media', $job), $id);
            $cursor = $id;
            $visited++;
            if (is_wp_error($r)) {
                $errors[] = array('title' => get_the_title($id) . ' (#' . $id . ')', 'error' => $r->get_error_message());
            } elseif ($r) {
                $changed++;
            }
            if (microtime(true) - $started > 10) {
                break; // stay well below proxy time limits
            }
        }
        delete_transient('cybs3_cloud_only');
        wp_send_json_success(array(
            'cursor'  => $cursor,
            'visited' => $visited,
            'changed' => $changed,
            'errors'  => $errors,
            'done'    => $visited === count($ids) && count($ids) < $limit,
            'counts'  => CYBS3_Media::counts(),
        ));
    }
    // phpcs:enable
}
