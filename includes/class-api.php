<?php
/**
 * Client for the customer's Cyberin account (sign in, buckets, access keys).
 *
 * All calls are made by the web server, never by the browser. The password is passed on once and not stored.
 * The sign-in token opens the whole account, so it is kept encrypted for at most 30 minutes and dropped as soon
 * as a bucket is connected. After that the plugin only holds an access key for that one bucket.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CYBS3_Api {

    const SESSION_SECONDS = 1800;

    private static function session_key() {
        return 'cybs3_session_' . get_current_user_id();
    }

    public static function session() {
        $s = json_decode(CYBS3_Settings::decrypt(get_transient(self::session_key())), true);
        return is_array($s) && !empty($s['token']) ? $s : null;
    }

    public static function end_session() {
        delete_transient(self::session_key());
    }

    /** @return true|WP_Error */
    public static function login(
        $email,
        #[\SensitiveParameter]
        $password
    ) {
        $r = self::request('POST', '/whmcs-auth/login', array('email' => $email, 'password' => $password), '');
        if (is_wp_error($r)) {
            return $r;
        }
        if (empty($r['token']) || !is_string($r['token'])) {
            return self::unexpected();
        }
        set_transient(
            self::session_key(),
            CYBS3_Settings::encrypt(wp_json_encode(array('token' => $r['token'], 'email' => $email))),
            self::SESSION_SECONDS
        );
        return true;
    }

    /** @return array|WP_Error list of array(id, bucket, region, suspended, quota) */
    public static function buckets() {
        $r = self::request('GET', '/spaces');
        if (is_wp_error($r)) {
            return $r;
        }
        $buckets = array();
        foreach ($r as $row) {
            // "bucket:region" is the one field that is always present and always the real bucket name.
            $parts = explode(':', isset($row['resource_identifier']) ? (string) $row['resource_identifier'] : '');
            $id    = isset($row['db_id']) ? $row['db_id'] : (isset($row['id']) ? $row['id'] : 0);
            if (count($parts) !== 2 || !ctype_digit((string) $id)) {
                continue;
            }
            if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $parts[0]) || !preg_match('/^[a-z0-9-]{2,20}$/', $parts[1])) {
                continue;
            }
            $config = isset($row['config']) && is_array($row['config']) ? $row['config'] : array();
            $tier   = isset($config['storage_tier']) ? $config['storage_tier'] : (isset($row['storage_tier']) ? $row['storage_tier'] : '');
            $buckets[] = array(
                'id'        => (int) $id,
                'bucket'    => $parts[0],
                'region'    => $parts[1],
                'suspended' => !empty($row['suspended']) || (isset($row['status']) && $row['status'] === 'suspended'),
                'quota'     => self::tier_bytes($tier),
            );
        }
        return $buckets;
    }

    /** Keys of one bucket that can upload. Includes the secrets: for use on the server only. @return array|WP_Error */
    public static function usable_keys($space_id) {
        $r = self::request('GET', '/spaces/' . (int) $space_id . '/access-keys');
        if (is_wp_error($r)) {
            return $r;
        }
        $keys = array();
        foreach ($r as $k) {
            if (isset($k['id'], $k['name'], $k['accessLevel']) && $k['accessLevel'] === 'read-write-delete' && !empty($k['accessKey']) && !empty($k['secretKey'])) {
                $keys[] = array(
                    'id'         => (int) $k['id'],
                    'name'       => (string) $k['name'],
                    'access_key' => (string) $k['accessKey'],
                    'secret_key' => (string) $k['secretKey'],
                );
            }
        }
        return $keys;
    }

    /** @return array|WP_Error array(access_key, secret_key) */
    public static function create_key($space_id) {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $name = 'WordPress ' . substr(preg_replace('/[^A-Za-z0-9.-]/', '', $host), 0, 60) . ' ' . bin2hex(random_bytes(2));
        $r = self::request('POST', '/spaces/' . (int) $space_id . '/access-keys', array('name' => $name, 'accessLevel' => 'read-write-delete'));
        if (is_wp_error($r)) {
            return $r;
        }
        if (empty($r['accessKey']) || empty($r['secretKey'])) {
            return self::unexpected();
        }
        return array('access_key' => (string) $r['accessKey'], 'secret_key' => (string) $r['secretKey']);
    }

    /* ---- internals ----------------------------------------------------- */

    /** "250GB", "1 TB" or 250 (gigabytes) in bytes; 0 when it is not understood. */
    private static function tier_bytes($tier) {
        if (!is_scalar($tier) || !preg_match('/^\s*(\d{1,7}(?:\.\d+)?)\s*(GB|TB)?\s*$/i', (string) $tier, $m)) {
            return 0;
        }
        return (int) ($m[1] * (isset($m[2]) && strtoupper($m[2]) === 'TB' ? TB_IN_BYTES : GB_IN_BYTES));
    }

    private static function unexpected() {
        return new WP_Error('cybs3_api', __('Cyberin sent an unexpected answer. Please try again in a few minutes.', 'cyberin-s3-block-storage'));
    }

    /** @param string|null $token null = use the current session */
    private static function request(
        $method,
        $path,
        #[\SensitiveParameter]
        $body = null,
        #[\SensitiveParameter]
        $token = null
    ) {
        if ($token === null) {
            $session = self::session();
            if (!$session) {
                return new WP_Error('cybs3_session', __('Your sign-in has expired. Please sign in again.', 'cyberin-s3-block-storage'));
            }
            $token = $session['token'];
        }

        $base = untrailingslashit(CYBS3_API_URL);
        $host = (string) wp_parse_url($base, PHP_URL_HOST);
        if (strpos($base, 'https://') !== 0 && !in_array($host, array('localhost', '127.0.0.1'), true)) {
            return new WP_Error('cybs3_https', __('The Cyberin address must use https.', 'cyberin-s3-block-storage'));
        }

        $args = array(
            'method'      => $method,
            'timeout'     => 45,
            'redirection' => 0, // never replay a password or token to another address
            'user-agent'  => 'CyberinS3-WordPress/' . CYBS3_VERSION,
            'headers'     => array('Accept' => 'application/json'),
        );
        if ($token !== '') {
            $args['headers']['Authorization'] = 'Bearer ' . $token;
        }
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($base . $path, $args);
        if (is_wp_error($response)) {
            return new WP_Error('cybs3_network', __('Could not reach Cyberin from this server. Please try again in a moment.', 'cyberin-s3-block-storage'));
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code >= 200 && $code < 300 && is_array($data)) {
            return $data;
        }

        // Own wording for every failure, so that nothing internal from the backend is shown.
        $signing_in = ($path === '/whmcs-auth/login');
        if ($code === 401 && !$signing_in) {
            self::end_session();
            return new WP_Error('cybs3_session', __('Your sign-in has expired. Please sign in again.', 'cyberin-s3-block-storage'));
        }
        if ($signing_in && ($code === 400 || $code === 401)) {
            return new WP_Error('cybs3_login', __('The email address or password is not correct.', 'cyberin-s3-block-storage'));
        }
        if ($code === 403) {
            return new WP_Error('cybs3_suspended', __('This Cyberin account is suspended. Please contact Cyberin support.', 'cyberin-s3-block-storage'));
        }
        if ($code === 429) {
            return new WP_Error('cybs3_limit', __('Too many attempts. Please wait a few minutes and try again.', 'cyberin-s3-block-storage'));
        }
        return self::unexpected();
    }
}
