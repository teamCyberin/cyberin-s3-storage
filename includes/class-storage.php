<?php
/**
 * Minimal S3 client for one bucket (AWS Signature V4, no SDK).
 */

if (!defined('ABSPATH')) {
    exit;
}

class CYBS3_Storage {

    private $bucket;
    private $region;
    private $access_key;
    private $secret_key;

    public function __construct($connection) {
        $this->bucket     = $connection['bucket'];
        $this->region     = $connection['region'];
        $this->access_key = $connection['access_key'];
        $this->secret_key = $connection['secret_key'];
    }

    /** Storage for the saved connection, or null. */
    public static function current() {
        $c = CYBS3_Settings::connection();
        return $c ? new self($c) : null;
    }

    public static function origin($bucket, $region) {
        return strtr(CYBS3_ENDPOINT, array('{bucket}' => $bucket, '{region}' => $region));
    }

    public static function encode_key($key) {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    /* ---- operations: true or WP_Error ---------------------------------- */

    public function upload($file, $key, $cache_control = '', $acl = 'public-read') {
        if ($acl !== 'private' && self::is_backup($key)) {
            return self::never_public();
        }
        $headers = array('content-type' => self::mime_type($file), 'x-amz-acl' => $acl);
        if ($cache_control !== '') {
            $headers['cache-control'] = $cache_control;
        }
        return $this->send('PUT', $key, $headers, array('file' => $file));
    }

    public function put_text($key, $text) {
        return $this->send('PUT', $key, array('content-type' => 'text/plain', 'x-amz-acl' => 'public-read'), array('body' => $text));
    }

    public function delete($key) {
        return $this->send('DELETE', $key, array(), array('ok' => array(404)));
    }

    public function make_public($key) {
        if (self::is_backup($key)) {
            return self::never_public();
        }
        return $this->send('PUT', $key, array('x-amz-acl' => 'public-read'), array('query' => 'acl='));
    }

    private static function is_backup($key) {
        return strpos($key, CYBS3_Backup::FOLDER . '/') === 0;
    }

    private static function never_public() {
        return new WP_Error('cybs3_private', __('Backups are never made public.', 'cyberin-s3-block-storage'));
    }

    /** @return bool|WP_Error */
    public function exists($key) {
        $r = $this->send('HEAD', $key);
        if (is_wp_error($r)) {
            return $r->get_error_data() === 404 ? false : $r;
        }
        return true;
    }

    /** Whether anyone can read the object without a key. @return bool|WP_Error an error when it could not be checked */
    public function is_public($key) {
        $r = wp_remote_head(self::origin($this->bucket, $this->region) . '/' . self::encode_key($key), array('timeout' => 15));
        $code = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
        if ($code === 0 || $code >= 500) {
            return new WP_Error('cybs3_storage', self::describe($code), $code);
        }
        return $code < 400;
    }

    /** Sizes of all objects whose key starts with $prefix. @return array|WP_Error key => bytes */
    public function list_all($prefix) {
        $found = array();
        $token = '';
        do {
            $page = $this->list_page($token, $prefix);
            if (is_wp_error($page)) {
                return $page;
            }
            $found += $page['files'];
            $token  = $page['next'];
        } while ($token !== '');
        return $found;
    }

    /** A link that downloads one private object, for a limited time. */
    public function temporary_url($key, $file_name, $seconds) {
        $url   = wp_parse_url(self::origin($this->bucket, $this->region) . '/' . self::encode_key($key));
        $host  = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        $time  = gmdate('Ymd\THis\Z');
        $scope = substr($time, 0, 8) . '/' . $this->region . '/s3/aws4_request';
        $query = http_build_query(array( // sorted by name, as the signature requires
            'X-Amz-Algorithm'              => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'             => $this->access_key . '/' . $scope,
            'X-Amz-Date'                   => $time,
            'X-Amz-Expires'                => $seconds,
            'X-Amz-SignedHeaders'          => 'host',
            'response-content-disposition' => 'attachment; filename="' . $file_name . '"',
        ), '', '&', PHP_QUERY_RFC3986);
        $request = implode("\n", array('GET', $url['path'], $query, 'host:' . $host . "\n", 'host', 'UNSIGNED-PAYLOAD'));
        return $url['scheme'] . '://' . $host . $url['path'] . '?' . $query . '&X-Amz-Signature=' . $this->signature($time, $scope, $request);
    }

    /**
     * Size and number of up to 1000 objects. With a prefix, also the objects themselves.
     *
     * @return array|WP_Error array(bytes, objects, files, next), next = '' on the last page
     */
    public function list_page($token = '', $prefix = '') {
        // Sorted by name, as the signature requires.
        $query = ($token === '' ? '' : 'continuation-token=' . rawurlencode($token) . '&') . 'list-type=2' . ($prefix === '' ? '' : '&prefix=' . rawurlencode($prefix));
        $xml   = $this->send('GET', '', array(), array('query' => $query, 'return_body' => true));
        if (is_wp_error($xml)) {
            return $xml;
        }
        if (strpos($xml, '<ListBucketResult') === false) {
            return new WP_Error('cybs3_storage', __('Cyberin storage sent an unexpected answer.', 'cyberin-s3-block-storage'));
        }
        // File names are escaped in the answer, so these tags can only be the real ones.
        preg_match_all('#<Size>(\d+)</Size>#', $xml, $sizes);
        $more = preg_match('#<IsTruncated>true</IsTruncated>#i', $xml) && preg_match('#<NextContinuationToken>([^<]+)</NextContinuationToken>#', $xml, $m);
        $next = $more ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
        if ($next !== '' && $next === $token) {
            return new WP_Error('cybs3_storage', __('Cyberin storage sent an unexpected answer.', 'cyberin-s3-block-storage')); // would never end
        }
        $files = array();
        if ($prefix !== '' && preg_match_all('#<Contents>(.*?)</Contents>#s', $xml, $rows)) {
            foreach ($rows[1] as $row) {
                if (preg_match('#<Key>([^<]+)</Key>#', $row, $k) && preg_match('#<Size>(\d+)</Size>#', $row, $s)) {
                    $files[html_entity_decode($k[1], ENT_QUOTES | ENT_XML1, 'UTF-8')] = (int) $s[1];
                }
            }
        }
        return array(
            'files'   => $files,
            'bytes'   => array_sum($sizes[1]),
            'objects' => count($sizes[1]),
            'next'    => $next,
        );
    }

    /** Downloads to a temporary name first, so a broken transfer never leaves a half-written media file. */
    public function download($key, $to) {
        $part = $to . '.cybs3-part';
        $r = $this->send('GET', $key, array(), array('save_to' => $part));
        if (!is_wp_error($r) && !@rename($part, $to)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
            $r = new WP_Error('cybs3_write', __('Could not write the file to the uploads folder.', 'cyberin-s3-block-storage'));
        }
        if (is_wp_error($r) && file_exists($part)) {
            wp_delete_file($part);
        }
        return $r;
    }

    /** Writes and removes a tiny file. A key that was just created can take a few seconds to become active. */
    public function test($prefix, $attempts = 1) {
        $key = ltrim($prefix . '/cyberin-connection-test-' . bin2hex(random_bytes(6)) . '.txt', '/');
        do {
            $r = $this->put_text($key, 'Cyberin S3 connection test');
            if (!is_wp_error($r)) {
                return $this->delete($key);
            }
        } while (--$attempts > 0 && sleep(2) === 0);
        return $r;
    }

    /* ---- internals ----------------------------------------------------- */

    private static function mime_type($file) {
        $type = wp_check_filetype(basename($file));
        if (!empty($type['type'])) {
            return $type['type'];
        }
        $found = function_exists('mime_content_type') ? mime_content_type($file) : '';
        return $found ? $found : 'application/octet-stream';
    }

    /** @return true|string|WP_Error the answer itself only with the return_body option */
    private function send($method, $key, $headers = array(), $opt = array()) {
        $file  = isset($opt['file']) ? $opt['file'] : null;
        $body  = isset($opt['body']) ? $opt['body'] : '';
        $query = isset($opt['query']) ? $opt['query'] : '';

        $hash = $file !== null ? @hash_file('sha256', $file) : hash('sha256', $body); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        if ($hash === false) {
            return new WP_Error('cybs3_read', __('Could not read the local file.', 'cyberin-s3-block-storage'));
        }

        $url     = self::origin($this->bucket, $this->region) . '/' . self::encode_key($key);
        $parts   = wp_parse_url($url);
        $headers = $this->sign($method, $parts, $query, $headers, $hash);
        $url    .= $query === '' ? '' : '?' . $query;

        if ($file !== null && function_exists('curl_init')) {
            $code = self::stream_file($url, $headers, $file);
        } else {
            $timeout = $file !== null || isset($opt['save_to']) ? 300 : 30;
            $args    = array('method' => $method, 'headers' => $headers, 'timeout' => $timeout, 'redirection' => 0);
            if ($file !== null) {
                $args['body'] = file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions
            } elseif ($body !== '') {
                $args['body'] = $body;
            }
            if (isset($opt['save_to'])) {
                $args['stream']   = true;
                $args['filename'] = $opt['save_to'];
            }
            $response = wp_remote_request($url, $args);
            $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        }

        if (($code >= 200 && $code < 300) || (isset($opt['ok']) && in_array($code, $opt['ok'], true))) {
            return empty($opt['return_body']) ? true : wp_remote_retrieve_body($response);
        }
        return new WP_Error('cybs3_storage', self::describe($code), $code);
    }

    /** PUT from disk, so that large videos do not have to fit in PHP memory. Returns the HTTP status, 0 = no answer. */
    private static function stream_file($url, $headers, $file) {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the WordPress HTTP API cannot stream an upload
        $fh = @fopen($file, 'rb');
        if (!$fh) {
            return 0;
        }
        $lines = array('Expect:');
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_UPLOAD         => true,
            CURLOPT_INFILE         => $fh,
            CURLOPT_INFILESIZE     => filesize($file),
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_LOW_SPEED_LIMIT => 1024, // give up on a stalled transfer, not on a slow one
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_CAINFO         => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
        ));
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        fclose($fh);
        // phpcs:enable
        return $code;
    }

    private function sign($method, $url, $query, $headers, $payload_hash) {
        $time  = gmdate('Ymd\THis\Z');
        $date  = substr($time, 0, 8);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';

        $headers['x-amz-date']           = $time;
        $headers['x-amz-content-sha256'] = $payload_hash;

        $signed = $headers;
        $signed['host'] = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        ksort($signed);
        $canonical = '';
        foreach ($signed as $name => $value) {
            $canonical .= $name . ':' . trim($value) . "\n";
        }
        $names = implode(';', array_keys($signed));

        $request = implode("\n", array($method, $url['path'], $query, $canonical, $names, $payload_hash));
        $headers['authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->access_key,
            $scope,
            $names,
            $this->signature($time, $scope, $request)
        );
        return $headers;
    }

    private function signature($time, $scope, $request) {
        $k = 'AWS4' . $this->secret_key;
        foreach (explode('/', $scope) as $part) {
            $k = hash_hmac('sha256', $part, $k, true);
        }
        return hash_hmac('sha256', implode("\n", array('AWS4-HMAC-SHA256', $time, $scope, hash('sha256', $request))), $k);
    }

    private static function describe($code) {
        if ($code === 0) {
            return __('Could not reach your Cyberin storage from this server.', 'cyberin-s3-block-storage');
        }
        if ($code === 403) {
            return __('Your Cyberin storage refused access. The access key may have been deleted, or the bucket may be suspended.', 'cyberin-s3-block-storage');
        }
        if ($code === 404) {
            return __('The file or bucket was not found in your Cyberin storage.', 'cyberin-s3-block-storage');
        }
        /* translators: %d: HTTP status code */
        return sprintf(__('Cyberin storage answered with error %d.', 'cyberin-s3-block-storage'), $code);
    }
}
