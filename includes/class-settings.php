<?php
/**
 * Saved connection (bucket + encrypted keys) and preferences.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CYBS3_Settings {

    const DEFAULT_CACHE_CONTROL = 'public, max-age=31536000, immutable';

    /* ---- encryption ---------------------------------------------------- */

    private static function secret_box_key($purpose = 'cybs3|') {
        $material = defined('CYBS3_ENCRYPTION_KEY') ? CYBS3_ENCRYPTION_KEY : wp_salt('secure_auth');
        return hash('sha256', $purpose . $material, true);
    }

    /** Proof that a text was written by this site. Only this site can make or check it. */
    public static function signature($text) {
        return hash_hmac('sha256', $text, self::secret_box_key('cybs3-backup|'));
    }

    public static function encrypt(
        #[\SensitiveParameter]
        $plain
    ) {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary to text for the options table
        return base64_encode($nonce . sodium_crypto_secretbox((string) $plain, $nonce, self::secret_box_key()));
    }

    /** The plain text, or '' when it cannot be read (for example after the WordPress salts were changed). */
    public static function decrypt($stored) {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see encrypt()
        $raw = base64_decode((string) $stored, true);
        $min = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if ($raw === false || strlen($raw) < $min) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::secret_box_key()
        );
        return $plain === false ? '' : $plain;
    }

    /* ---- connection ---------------------------------------------------- */

    /** Bucket, region, account, plan size in bytes (0 = not known) and readable keys, or null when not connected. */
    public static function connection() {
        $c = get_option('cybs3_connection', array());
        if (!is_array($c) || empty($c['bucket']) || empty($c['region']) || empty($c['access_key']) || empty($c['secret_key'])) {
            return null;
        }
        $c['access_key'] = self::decrypt($c['access_key']);
        $c['secret_key'] = self::decrypt($c['secret_key']);
        $c['quota']      = isset($c['quota']) ? (int) $c['quota'] : 0;
        return ($c['access_key'] === '' || $c['secret_key'] === '') ? null : $c;
    }

    /** True when keys are stored but cannot be decrypted any more. */
    public static function connection_unreadable() {
        $c = get_option('cybs3_connection', array());
        return is_array($c) && !empty($c['secret_key']) && self::connection() === null;
    }

    public static function save_connection(
        $bucket,
        $region,
        $access_key,
        #[\SensitiveParameter]
        $secret_key,
        $account,
        $quota
    ) {
        update_option('cybs3_connection', array(
            'bucket'     => $bucket,
            'region'     => $region,
            'account'    => $account,
            'quota'      => $quota,
            'access_key' => self::encrypt($access_key),
            'secret_key' => self::encrypt($secret_key),
        ), false);
    }

    public static function disconnect() {
        delete_option('cybs3_connection');
        CYBS3_Usage::forget();
        delete_transient('cybs3_last_error');
    }

    /* ---- preferences --------------------------------------------------- */

    public static function preferences() {
        $saved = get_option('cybs3_settings', array());
        return array_merge(array(
            'cdn_url'            => '',
            // A folder per site, so two sites can share one bucket without overwriting each other.
            'path_prefix'        => self::default_prefix(),
            'cache_control'      => self::DEFAULT_CACHE_CONTROL,
            'remove_local_files' => false,
        ), is_array($saved) ? $saved : array());
    }

    public static function default_prefix() {
        $url = wp_parse_url(home_url());
        return self::clean_prefix((isset($url['host']) ? $url['host'] : 'wordpress') . (isset($url['path']) ? $url['path'] : ''));
    }

    private static function clean_prefix($prefix) {
        $parts = preg_split('#[/\\\\]+#', strtolower((string) $prefix));
        $clean = array();
        foreach ($parts as $part) {
            $part = trim(preg_replace('/[^a-z0-9._-]+/', '-', $part), '-.');
            if ($part !== '') {
                $clean[] = $part;
            }
        }
        return implode('/', $clean);
    }

    /** @return string|WP_Error */
    public static function save_preferences($input) {
        $cdn = isset($input['cdn_url']) ? trim((string) $input['cdn_url']) : '';
        if ($cdn !== '') {
            $cdn = untrailingslashit($cdn);
            if (!preg_match('#^https?://[a-z0-9-]+(\.[a-z0-9-]+)+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $cdn)) {
                return new WP_Error('cybs3_cdn', __('Enter the full address of your domain, for example https://media.example.com.', 'cyberin-s3-block-storage'));
            }
        }
        $prefix = self::clean_prefix(isset($input['path_prefix']) ? $input['path_prefix'] : '');
        if (strpos($prefix . '/', CYBS3_Backup::FOLDER . '/') === 0) {
            return new WP_Error('cybs3_prefix', __('This folder is reserved for private backups. Please choose another one.', 'cyberin-s3-block-storage'));
        }
        // Printable ASCII, single spaces: the request signature depends on it.
        $cache = preg_replace('/[^\x20-\x7E]/', '', isset($input['cache_control']) ? (string) $input['cache_control'] : '');
        update_option('cybs3_settings', array(
            'cdn_url'            => $cdn,
            'path_prefix'        => $prefix,
            'cache_control'      => trim(preg_replace('/\s+/', ' ', $cache)),
            'remove_local_files' => !empty($input['remove_local_files']),
        ));
        return 'ok';
    }
}
