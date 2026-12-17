<?php
/**
 * Offloads media to the bucket and serves offloaded media from there.
 *
 * Two hidden meta fields record where an attachment lives: _cybs3_path (object key of the main file) and
 * _cybs3_bucket ("bucket:region"). Public addresses are worked out from those when a page is shown, so changing
 * the custom domain takes effect at once and nothing has to be rewritten in the database.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CYBS3_Media {

    const PATH   = '_cybs3_path';
    const BUCKET = '_cybs3_bucket';

    /** @var array relative upload path => public address, or false when it is not in the bucket */
    private static $lookup = array();

    public function hooks() {
        add_filter('wp_generate_attachment_metadata', array($this, 'on_generated'), 20, 3);
        add_filter('wp_update_attachment_metadata', array($this, 'on_updated'), 20, 2);
        add_action('delete_attachment', array($this, 'on_delete'));
        add_filter('wp_unique_filename', array($this, 'unique_filename'), 10, 3);

        add_filter('wp_get_attachment_url', array($this, 'attachment_url'), 10, 2);
        add_filter('wp_calculate_image_srcset', array($this, 'srcset'), 10, 5);
        foreach (array('the_content', 'widget_text', 'widget_block_content', 'get_custom_logo', 'get_header_image_tag') as $filter) {
            add_filter($filter, array($this, 'rewrite_html'), 99);
        }
        if (!is_admin()) {
            // WordPress 6.9+: the finished page, which also covers addresses hard-coded in a theme.
            add_filter('wp_template_enhancement_output_buffer', array($this, 'rewrite_html'));
        }
    }

    /* ==== hooks: new, changed and deleted media ========================== */

    public function on_generated($metadata, $id, $context = 'update') {
        // WordPress 7.1+ can let the browser send the thumbnails after the original. This filter then runs once
        // before they exist ('create') and again when all have arrived, which is the moment to offload.
        if ($context === 'create' && has_filter('intermediate_image_sizes_advanced', '__return_empty_array')) {
            return $metadata;
        }
        $this->offload_new($id, $metadata);
        return $metadata;
    }

    /** The image editor saves under a new file name without generating metadata again: offload the new version. */
    public function on_updated($metadata, $id) {
        $path = get_post_meta($id, self::PATH, true);
        if ($path && basename($path) !== basename((string) get_attached_file($id, true))) {
            $this->offload_new($id, $metadata);
        }
        return $metadata;
    }

    private function offload_new($id, $metadata) {
        if (!CYBS3_Settings::connection()) {
            return;
        }
        $r = self::offload($id, $metadata);
        if (is_wp_error($r)) {
            // The upload itself succeeded and the file is still on this server, so only tell the administrator.
            set_transient('cybs3_last_error', $r->get_error_message(), DAY_IN_SECONDS);
        } else {
            delete_transient('cybs3_last_error');
        }
    }

    public function on_delete($id) {
        $path = get_post_meta($id, self::PATH, true);
        $connection = $path ? CYBS3_Settings::connection() : null;
        if (!$connection || get_post_meta($id, self::BUCKET, true) !== $connection['bucket'] . ':' . $connection['region']) {
            return;
        }
        $names = self::file_names($id, wp_get_attachment_metadata($id, true));
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        foreach (is_array($backups) ? $backups : array() as $backup) {
            if (!empty($backup['file'])) {
                $names[] = basename($backup['file']);
            }
        }
        $storage = new CYBS3_Storage($connection);
        foreach (array_unique($names) as $name) {
            $r = $storage->delete(self::sibling($path, $name));
            if (is_wp_error($r) && $r->get_error_data() === 0) {
                return; // no connection: do not keep the administrator waiting for every thumbnail
            }
        }
    }

    /** With local copies removed, WordPress cannot see that a name is taken and would overwrite the file in the bucket. */
    public function unique_filename($filename, $ext, $dir) {
        $uploads = wp_get_upload_dir();
        $base    = wp_normalize_path($uploads['basedir']) . '/';
        $dir     = trailingslashit(wp_normalize_path($dir));
        if (strpos($dir, $base) !== 0) {
            return $filename;
        }
        $folder = substr($dir, strlen($base));
        $name   = $ext !== '' && substr($filename, -strlen($ext)) === $ext ? substr($filename, 0, -strlen($ext)) : $filename;
        $try    = $filename;
        for ($n = 1; $n < 1000; $n++) {
            $found = self::find(array($folder . $try));
            if (!$found[$folder . $try] && ($try === $filename || !file_exists($dir . $try))) {
                return $try;
            }
            $try = $name . '-' . $n . $ext;
        }
        return $name . '-' . wp_generate_password(8, false) . $ext;
    }

    /* ==== hooks: public addresses ======================================== */

    public function attachment_url($url, $id) {
        $base = self::base_for($id);
        return $base === '' ? $url : $base . rawurlencode(basename(get_post_meta($id, self::PATH, true)));
    }

    public function srcset($sources, $size_array, $image_src, $image_meta, $id) {
        $base = is_array($sources) ? self::base_for($id) : '';
        if ($base !== '') {
            foreach ($sources as $width => $source) {
                $sources[$width]['url'] = $base . rawurlencode(rawurldecode(basename($source['url'])));
            }
        }
        return $sources;
    }

    /** Replaces local upload addresses, but only of files that really are in the bucket. */
    public function rewrite_html($html) {
        if (!is_string($html) || $html === '') {
            return $html;
        }
        $uploads = wp_get_upload_dir();
        $base    = wp_parse_url($uploads['baseurl']);
        $path    = isset($base['path']) ? rtrim($base['path'], '/') : '';
        if (empty($base['host']) || strpos($html, $path . '/') === false) {
            return $html;
        }
        $host  = preg_quote($base['host'] . (isset($base['port']) ? ':' . $base['port'] : ''), '~');
        $start = '(?:https?:)?//' . $host . preg_quote($path, '~') . '/';
        if ($path !== '') {
            $start .= '|(?<=["\'(])' . preg_quote($path, '~') . '/';
        }
        $pattern = '~(?:' . $start . ')([^\s"\'<>()?#\\\\,&]+)~i';
        if (!preg_match_all($pattern, $html, $matches)) {
            return $html;
        }
        $found = self::find(array_map('rawurldecode', array_unique($matches[1])));
        $new   = preg_replace_callback($pattern, function ($m) use ($found) {
            $url = $found[rawurldecode($m[1])];
            return $url ? esc_url($url) : $m[0];
        }, $html);
        return $new === null ? $html : $new;
    }

    /** Public folder address of an offloaded attachment, or '' when it is served locally. */
    private static function base_for($id) {
        $path   = get_post_meta($id, self::PATH, true);
        $bucket = explode(':', (string) get_post_meta($id, self::BUCKET, true));
        if (!$path || count($bucket) !== 2) {
            return '';
        }
        // After an image edit that could not be uploaded the bucket still has the previous version.
        if (basename($path) !== basename((string) get_post_meta($id, '_wp_attached_file', true))) {
            return '';
        }
        $current = get_option('cybs3_connection', array());
        $prefs   = CYBS3_Settings::preferences();
        $same    = empty($current['bucket']) || ($current['bucket'] === $bucket[0] && $current['region'] === $bucket[1]);
        $origin  = ($prefs['cdn_url'] !== '' && $same) ? $prefs['cdn_url'] : CYBS3_Storage::origin($bucket[0], $bucket[1]);
        $folder  = dirname($path);
        return $origin . '/' . ($folder === '.' ? '' : CYBS3_Storage::encode_key($folder) . '/');
    }

    /**
     * Looks up files by their path below the uploads folder, in one query for all of them.
     *
     * @param string[] $relatives
     * @return array relative path => public address or false
     */
    private static function find($relatives) {
        global $wpdb;

        $candidates = array();
        foreach ($relatives as $relative) {
            if (isset(self::$lookup[$relative])) {
                continue;
            }
            self::$lookup[$relative] = false;
            // The main file that a thumbnail, or the untouched original of a scaled photo, belongs to.
            $main = array($relative);
            if (preg_match('/^(.+?)(-\d+x\d+)?(\.[^.\/]+)$/', $relative, $m)) {
                foreach (array('', '-scaled', '-rotated') as $suffix) {
                    $main[] = $m[1] . $suffix . $m[3];
                }
                if (substr($m[1], -4) === '-pdf') {
                    $main[] = substr($m[1], 0, -4) . '.pdf';
                }
            }
            foreach (array_unique($main) as $file) {
                $candidates[$file][] = $relative;
            }
        }

        foreach (array_chunk(array_map('strval', array_keys($candidates)), 300) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '%s'));
            // phpcs:disable WordPress.DB -- $marks only holds placeholders; results are cached for the request
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT f.post_id, f.meta_value AS file FROM {$wpdb->postmeta} f
                 JOIN {$wpdb->postmeta} p ON p.post_id = f.post_id AND p.meta_key = '" . self::PATH . "'
                 WHERE f.meta_key = '_wp_attached_file' AND f.meta_value IN ($marks)",
                $chunk
            ));
            // phpcs:enable
            if (!$rows) {
                continue;
            }
            update_meta_cache('post', wp_list_pluck($rows, 'post_id'));
            foreach ($rows as $row) {
                $base = self::base_for($row->post_id);
                if ($base === '' || !isset($candidates[$row->file])) {
                    continue;
                }
                $names = self::file_names($row->post_id, wp_get_attachment_metadata($row->post_id, true));
                foreach ($candidates[$row->file] as $relative) {
                    if (in_array(basename($relative), $names, true)) {
                        self::$lookup[$relative] = $base . rawurlencode(basename($relative));
                    }
                }
            }
        }

        $result = array();
        foreach ($relatives as $relative) {
            $result[$relative] = self::$lookup[$relative];
        }
        return $result;
    }

    /* ==== one attachment ================================================= */

    /** Main file first, then the untouched original of a scaled photo and every thumbnail. */
    private static function file_names($id, $metadata) {
        $names = array(basename((string) get_post_meta($id, '_wp_attached_file', true)));
        if (is_array($metadata)) {
            if (!empty($metadata['original_image'])) {
                $names[] = basename($metadata['original_image']);
            }
            foreach (isset($metadata['sizes']) && is_array($metadata['sizes']) ? $metadata['sizes'] : array() as $size) {
                if (!empty($size['file'])) {
                    $names[] = basename($size['file']);
                }
            }
        }
        // Never move program or server files in either direction, whatever the database says.
        return array_values(array_unique(array_filter($names, function ($name) {
            return $name !== '' && $name[0] !== '.' && !preg_match('/\.(php\d*|phtml|phar|phps|pht|cgi|pl|py|sh|asp|aspx|jsp)(\.|$)/i', $name);
        })));
    }

    /** Full path of the main file, which must be below the uploads folder. @return string|WP_Error */
    private static function local_file($id) {
        $file = wp_normalize_path((string) get_attached_file($id, true));
        $base = wp_normalize_path(wp_get_upload_dir()['basedir']) . '/';
        if ($file === '') {
            return self::missing();
        }
        if (strpos($file, $base) !== 0 || in_array('..', explode('/', substr($file, strlen($base))), true)) {
            return new WP_Error('cybs3_outside', __('The file is outside the uploads folder.', 'cyberin-s3-block-storage'));
        }
        return $file;
    }

    /**
     * True for files that a shop or download plugin protects from direct access. Files in the bucket are public, so
     * these have to stay on this server.
     */
    private static function is_protected($file) {
        $base = wp_normalize_path(wp_get_upload_dir()['basedir']);
        /** Folders below uploads that are never offloaded. */
        $private = (array) apply_filters('cybs3_private_folders', array('woocommerce_uploads', 'edd', 'dlm_uploads'));
        if (in_array(explode('/', substr($file, strlen($base) + 1))[0], $private, true)) {
            return true;
        }
        for ($dir = dirname($file); strlen($dir) > strlen($base); $dir = dirname($dir)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- a small local file
            if (is_file($dir . '/.htaccess') && preg_match('/^\s*(deny\s+from\s+all|require\s+all\s+denied)/im', (string) file_get_contents($dir . '/.htaccess'))) {
                return true;
            }
        }
        return false;
    }

    private static function sibling($path, $name) {
        $folder = dirname($path);
        return ($folder === '.' ? '' : $folder . '/') . $name;
    }

    /**
     * Uploads an attachment. It only counts as offloaded, and local copies are only removed, when every file of it
     * has arrived, so a failure half way never breaks an image.
     *
     * @return bool|WP_Error true = offloaded, false = a protected file that stays on this server
     */
    public static function offload($id, $metadata = null) {
        $connection = CYBS3_Settings::connection();
        if (!$connection) {
            return new WP_Error('cybs3_off', __('Connect a bucket first.', 'cyberin-s3-block-storage'));
        }
        $file = self::local_file($id);
        if (is_wp_error($file)) {
            return $file;
        }
        if (!is_file($file)) {
            return self::missing();
        }
        if (self::is_protected($file)) {
            return false;
        }
        if ($metadata === null) {
            $metadata = wp_get_attachment_metadata($id, true);
        }
        $names = self::file_names($id, $metadata);
        if (!in_array(basename($file), $names, true)) {
            return new WP_Error('cybs3_type', __('This type of file is not stored in the bucket.', 'cyberin-s3-block-storage'));
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(600); // phpcs:ignore
        }

        $prefs   = CYBS3_Settings::preferences();
        $base    = wp_normalize_path(wp_get_upload_dir()['basedir']) . '/';
        $path    = ltrim($prefs['path_prefix'] . '/' . substr($file, strlen($base)), '/');
        $storage = new CYBS3_Storage($connection);
        $sent    = array();
        foreach ($names as $name) {
            $local = dirname($file) . '/' . $name;
            if (!is_file($local)) {
                continue; // listed by WordPress but never created
            }
            $r = $storage->upload($local, self::sibling($path, $name), $prefs['cache_control']);
            if (is_wp_error($r)) {
                return $r;
            }
            $sent[] = $local;
        }

        update_post_meta($id, self::PATH, wp_slash($path));
        update_post_meta($id, self::BUCKET, $connection['bucket'] . ':' . $connection['region']);
        self::$lookup = array();

        if ($prefs['remove_local_files']) {
            array_map('wp_delete_file', $sent);
            delete_transient('cybs3_cloud_only');
        }
        return true;
    }

    /** Downloads whatever is missing on this server. @return bool|WP_Error true = downloaded, false = nothing to do */
    public static function restore($id) {
        $file = self::local_file($id);
        if (is_wp_error($file)) {
            return $file;
        }
        $path    = get_post_meta($id, self::PATH, true);
        $missing = array();
        foreach (self::file_names($id, wp_get_attachment_metadata($id, true)) as $name) {
            if (!is_file(dirname($file) . '/' . $name)) {
                $missing[] = $name;
            }
        }
        if (!$missing) {
            return false;
        }
        $storage = self::storage_of($id);
        if (is_wp_error($storage)) {
            return $storage;
        }
        wp_mkdir_p(dirname($file));
        $restored = false;
        foreach ($missing as $name) {
            $r = $storage->download(self::sibling($path, $name), dirname($file) . '/' . $name);
            if (!is_wp_error($r)) {
                $restored = true;
            } elseif ($r->get_error_data() !== 404 || $name === basename($file)) {
                return $r; // a thumbnail that was never created is fine, anything else is not
            }
        }
        return $restored;
    }

    /** Uploads files missing from the bucket and makes all of them public. @return bool|WP_Error true = something was fixed */
    public static function repair($id) {
        $file = self::local_file($id);
        if (is_wp_error($file)) {
            return $file;
        }
        if (self::is_protected($file)) {
            return false;
        }
        $storage = self::storage_of($id);
        $path    = get_post_meta($id, self::PATH, true);
        if (is_wp_error($storage) || basename($path) !== basename($file)) {
            // Another bucket is connected now, or an edited version was never uploaded: send it again.
            if (is_file($file)) {
                return self::offload($id);
            }
            return is_wp_error($storage) ? $storage : self::missing();
        }
        $prefs  = CYBS3_Settings::preferences();
        $bucket = explode(':', get_post_meta($id, self::BUCKET, true));
        $origin = CYBS3_Storage::origin($bucket[0], $bucket[1]) . '/';
        $fixed  = false;
        foreach (self::file_names($id, wp_get_attachment_metadata($id, true)) as $name) {
            $key  = self::sibling($path, $name);
            $head = wp_remote_head($origin . CYBS3_Storage::encode_key($key), array('timeout' => 15));
            if (wp_remote_retrieve_response_code($head) === 200) {
                continue;
            }
            $exists = $storage->exists($key);
            if (is_wp_error($exists)) {
                return $exists;
            }
            $local = dirname($file) . '/' . $name;
            if (!$exists && !is_file($local)) {
                if ($name === basename($file)) {
                    return new WP_Error('cybs3_gone', __('The file is neither in the bucket nor on this server.', 'cyberin-s3-block-storage'));
                }
                continue;
            }
            $r = $exists ? $storage->make_public($key) : $storage->upload($local, $key, $prefs['cache_control']);
            if (is_wp_error($r)) {
                return $r;
            }
            $fixed = true;
        }
        return $fixed;
    }

    private static function missing() {
        return new WP_Error('cybs3_missing', __('The file is missing on this server.', 'cyberin-s3-block-storage'));
    }

    private static function storage_of($id) {
        $c = CYBS3_Settings::connection();
        if (!$c || get_post_meta($id, self::BUCKET, true) !== $c['bucket'] . ':' . $c['region']) {
            return new WP_Error('cybs3_other', __('This file is in a bucket that is not connected.', 'cyberin-s3-block-storage'));
        }
        return new CYBS3_Storage($c);
    }

    /* ==== library ======================================================== */

    /** Attachment ids above $after: offloaded ones, or those still to be offloaded. */
    public static function next_ids($offloaded, $after, $limit) {
        global $wpdb;
        $null = $offloaded ? 'IS NOT NULL' : 'IS NULL';
        // phpcs:disable WordPress.DB -- $null is fixed text, values are prepared
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND m.meta_id $null AND p.ID > %d ORDER BY p.ID LIMIT %d",
            self::PATH,
            $after,
            $limit
        )));
        // phpcs:enable
    }

    public static function counts() {
        global $wpdb;
        // phpcs:disable WordPress.DB
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) total, COUNT(m.meta_id) offloaded FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'trash'",
            self::PATH
        ));
        // phpcs:enable
        return array('total' => (int) $row->total, 'offloaded' => (int) $row->offloaded);
    }

    /** True when at least one offloaded file has no local copy (checked on a sample, cached for an hour). */
    public static function cloud_only() {
        $cached = get_transient('cybs3_cloud_only');
        if ($cached === false) {
            $cached = 'no';
            foreach (self::next_ids(true, 0, 100) as $id) {
                if (!is_file(get_attached_file($id, true))) {
                    $cached = 'yes';
                    break;
                }
            }
            set_transient('cybs3_cloud_only', $cached, HOUR_IN_SECONDS);
        }
        return $cached === 'yes';
    }
}
