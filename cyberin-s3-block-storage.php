<?php
/**
 * Plugin Name: Cyberin S3 Block Storage
 * Plugin URI: https://cyberin.in/
 * Description: Store your WordPress media library and backups of your site in your Cyberin S3 storage. Sign in with your Cyberin account and choose a bucket.
 * Version: 1.2.1
 * Author: Cyberin
 * Author URI: https://cyberin.in/
 * Requires at least: 5.3
 * Requires PHP: 7.4
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cyberin-s3-block-storage
 *
 * Based on OffloadForge - Cloud Media Offload 1.5.3, (C) Gunjan Jaswal, GPL v2 or later.
 * Modified by Cyberin, December 2026.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CYBS3_VERSION', '1.2.1');
define('CYBS3_DIR', plugin_dir_path(__FILE__));
define('CYBS3_URL', plugin_dir_url(__FILE__));
define('CYBS3_BASENAME', plugin_basename(__FILE__));

// Each of these can be defined in wp-config.php first, e.g. for a staging backend.
if (!defined('CYBS3_API_URL')) {
    define('CYBS3_API_URL', 'https://cloud-api.cyberin.in/api');
}
if (!defined('CYBS3_ORDER_URL')) {
    define('CYBS3_ORDER_URL', 'https://cloud.cyberin.in/spaces/order');
}
if (!defined('CYBS3_PASSWORD_RESET_URL')) {
    define('CYBS3_PASSWORD_RESET_URL', 'https://cyberin.in/manage/password/reset');
}
if (!defined('CYBS3_HELP_URL')) {
    define('CYBS3_HELP_URL', 'https://help.cyberin.in/');
}
if (!defined('CYBS3_ACCOUNT_URL')) {
    define('CYBS3_ACCOUNT_URL', 'https://cloud.cyberin.in/');
}
// Address of a bucket. {bucket} and {region} are filled in from the customer's account.
if (!defined('CYBS3_ENDPOINT')) {
    define('CYBS3_ENDPOINT', 'https://{bucket}.{region}.digitaloceanspaces.com');
}

require_once CYBS3_DIR . 'includes/class-settings.php';
require_once CYBS3_DIR . 'includes/class-api.php';
require_once CYBS3_DIR . 'includes/class-storage.php';
require_once CYBS3_DIR . 'includes/class-usage.php';
require_once CYBS3_DIR . 'includes/class-media.php';
require_once CYBS3_DIR . 'includes/class-job.php';
require_once CYBS3_DIR . 'includes/class-database.php';
require_once CYBS3_DIR . 'includes/class-backup.php';
require_once CYBS3_DIR . 'includes/class-restore.php';
require_once CYBS3_DIR . 'includes/class-admin.php';

add_action('plugins_loaded', function () {
    (new CYBS3_Media())->hooks();
    CYBS3_Backup::hooks();
    if (is_admin()) {
        (new CYBS3_Admin())->hooks();
    }
});

// The schedule is set again when the plugin is back on.
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook(CYBS3_Backup::EVENT);
    wp_clear_scheduled_hook(CYBS3_Job::TICK);
});
