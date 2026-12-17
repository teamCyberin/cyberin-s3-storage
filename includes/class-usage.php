<?php
/**
 * How much of the plan is used. The size of the bucket is counted by listing it with the bucket's own key, so no
 * Cyberin sign-in is needed. A large bucket is counted in several short requests.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CYBS3_Usage {

    const SAVED = 'cybs3_usage';     // option: the last complete count
    const RUN   = 'cybs3_usage_run'; // transient: a count in progress

    private static function bucket_id($connection) {
        return $connection['bucket'] . ':' . $connection['region'];
    }

    /** The last complete count of the connected bucket, or null. */
    private static function saved($connection) {
        $u = get_option(self::SAVED);
        return is_array($u) && isset($u['bucket'], $u['bytes'], $u['objects'], $u['time']) && $u['bucket'] === self::bucket_id($connection) ? $u : null;
    }

    public static function forget() {
        delete_option(self::SAVED);
        delete_transient(self::RUN);
    }

    /**
     * Counts for up to ten seconds.
     *
     * @param bool $restart true = begin again, false = go on where the last request stopped
     * @return int|true|WP_Error files counted so far, or true when the count is complete
     */
    public static function count($connection, $restart) {
        $id  = self::bucket_id($connection);
        $run = $restart ? false : get_transient(self::RUN);
        if (!is_array($run) || $run['bucket'] !== $id) {
            $run = array('bucket' => $id, 'bytes' => 0, 'objects' => 0, 'next' => '');
        }
        $storage = new CYBS3_Storage($connection);
        $started = microtime(true);
        do {
            $page = $storage->list_page($run['next']);
            if (is_wp_error($page)) {
                delete_transient(self::RUN);
                return $page;
            }
            $run['bytes']   += $page['bytes'];
            $run['objects'] += $page['objects'];
            $run['next']     = $page['next'];
        } while ($run['next'] !== '' && microtime(true) - $started < 10);

        if ($run['next'] !== '') {
            set_transient(self::RUN, $run, HOUR_IN_SECONDS);
            return $run['objects'];
        }
        delete_transient(self::RUN);
        update_option(self::SAVED, array('bucket' => $id, 'bytes' => $run['bytes'], 'objects' => $run['objects'], 'time' => time()), false);
        return true;
    }

    /** Texts and numbers for the storage card. */
    public static function summary($connection) {
        $saved = self::saved($connection);
        $quota = $connection['quota'];
        $out   = array(
            'known'     => $saved !== null,
            'stale'     => $saved === null || time() - $saved['time'] > HOUR_IN_SECONDS,
            'used'      => '',
            'plan'      => $quota ? self::size($quota) : '',
            'available' => '',
            'detail'    => '',
            'percent'   => 0,
            'level'     => '',
        );
        if (!$saved) {
            return $out;
        }
        $out['used'] = self::size($saved['bytes']);
        /* translators: %s: number of files */
        $out['detail'] = sprintf(_n('%s file', '%s files', $saved['objects'], 'cyberin-s3-block-storage'), number_format_i18n($saved['objects']))
            /* translators: %s: a length of time, for example "5 minutes" */
            . ' · ' . sprintf(__('Counted %s ago', 'cyberin-s3-block-storage'), human_time_diff($saved['time']));
        if ($quota) {
            $share            = $saved['bytes'] * 100 / $quota;
            $out['percent']   = $saved['bytes'] ? max(0.5, min(100, round($share, 2))) : 0;
            $out['level']     = $share >= 100 ? 'full' : ($share >= 85 ? 'high' : '');
            $out['available'] = self::size(max(0, $quota - $saved['bytes']));
        }
        return $out;
    }

    private static function size($bytes) {
        return $bytes ? size_format($bytes, $bytes >= GB_IN_BYTES && fmod($bytes, GB_IN_BYTES) ? 2 : 0) : size_format(0);
    }
}
