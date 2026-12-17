<?php
/**
 * Removes the saved connection and settings, on every site of a network.
 *
 * The record of which media files are in the bucket is kept on purpose, so that installing the plugin again
 * picks up where it left off. Nothing in the bucket is deleted, so backups stay there too.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function cybs3_uninstall_site() {
    global $wpdb;
    foreach (array('cybs3_connection', 'cybs3_settings', 'cybs3_usage', 'cybs3_backup_settings', 'cybs3_backup_job', 'cybs3_backup_last', 'cybs3_backup_cancel') as $option) {
        delete_option($option);
    }
    foreach (array('cybs3_last_error', 'cybs3_cloud_only', 'cybs3_usage_run') as $transient) {
        delete_transient($transient);
    }
    // Tables of an interrupted restore. The name is that of CYBS3_Database::temporary().
    foreach (array('n', 'o') as $kind) {
        $like = $wpdb->esc_like('cybs3' . $kind . '_' . substr(md5($wpdb->prefix), 0, 8) . '_') . '%';
        // phpcs:disable WordPress.DB -- names come from the database itself
        $wpdb->query('SET SESSION foreign_key_checks = 0');
        foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like)) as $table) {
            $wpdb->query("DROP TABLE IF EXISTS `$table`");
        }
        // phpcs:enable
    }
    // Sign-ins are stored per administrator.
    // phpcs:ignore WordPress.DB -- runs once, when the plugin is deleted
    $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_cybs3_session_') . '%'));
    foreach ($names as $name) {
        delete_transient(substr($name, strlen('_transient_')));
    }
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $cybs3_site) {
        switch_to_blog($cybs3_site);
        cybs3_uninstall_site();
        restore_current_blog();
    }
} else {
    cybs3_uninstall_site();
}

// A temporary folder is only left when a backup was interrupted. It can hold a copy of the database.
require_once __DIR__ . '/includes/class-job.php';
CYBS3_Job::remove_leftovers();
