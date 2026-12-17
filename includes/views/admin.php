<?php
/**
 * Admin page.
 *
 * @var array|null   $connection
 * @var bool         $unreadable
 * @var array        $prefs
 * @var array        $counts
 * @var string|false $last_error
 * @var array|null   $usage
 * @var bool         $insecure
 * @var array        $backup
 * @var string       $no_backup
 */

if (!defined('ABSPATH')) {
    exit;
}
$cybs3_percent = $counts['total'] ? (int) floor($counts['offloaded'] * 100 / $counts['total']) : 0;
?>
<div class="wrap cybs3">
    <header class="cybs3-head">
        <img src="<?php echo esc_url(CYBS3_URL . 'assets/images/cyberin-logo.png'); ?>" width="112" height="44" alt="Cyberin">
        <h1><?php esc_html_e('S3 Block Storage', 'cyberin-s3-block-storage'); ?></h1>
        <?php if ($connection) : ?>
            <span class="cybs3-badge"><?php esc_html_e('Connected', 'cyberin-s3-block-storage'); ?></span>
        <?php endif; ?>
    </header>
    <hr class="wp-header-end">

<?php if (!$connection) : ?>

    <?php if ($unreadable) : ?>
        <div class="notice notice-warning inline"><p><?php esc_html_e('The saved access key can no longer be read, usually because the security keys in wp-config.php were changed. Please connect again.', 'cyberin-s3-block-storage'); ?></p></div>
    <?php endif; ?>

    <div class="cybs3-card cybs3-narrow" id="cybs3-connect">
        <section data-step="login">
            <h2><?php esc_html_e('Sign in to Cyberin', 'cyberin-s3-block-storage'); ?></h2>
            <p class="description"><?php esc_html_e('Use the email address and password of your Cyberin account. Your password is sent securely to Cyberin and is not saved on this site.', 'cyberin-s3-block-storage'); ?></p>
            <?php if ($insecure) : ?>
                <p class="cybs3-message is-warn"><?php esc_html_e('This site does not use https, so your password could be read on the way from your browser to this server. Open the admin area with https before you sign in.', 'cyberin-s3-block-storage'); ?></p>
            <?php endif; ?>
            <form id="cybs3-login">
                <label for="cybs3-email"><?php esc_html_e('Email address', 'cyberin-s3-block-storage'); ?></label>
                <input type="email" id="cybs3-email" required autocomplete="off">
                <label for="cybs3-password"><?php esc_html_e('Password', 'cyberin-s3-block-storage'); ?></label>
                <input type="password" id="cybs3-password" required autocomplete="off">
                <p class="cybs3-actions">
                    <button type="submit" class="button button-primary"><?php esc_html_e('Sign in', 'cyberin-s3-block-storage'); ?></button>
                    <a href="<?php echo esc_url(CYBS3_PASSWORD_RESET_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Forgot your password, or sign in with Google or GitHub? Set a password', 'cyberin-s3-block-storage'); ?></a>
                </p>
            </form>
        </section>

        <section data-step="bucket" hidden>
            <h2><?php esc_html_e('Choose a bucket', 'cyberin-s3-block-storage'); ?></h2>
            <p class="description"><?php esc_html_e('Signed in as', 'cyberin-s3-block-storage'); ?> <strong id="cybs3-account"></strong>. <button type="button" class="button-link" id="cybs3-logout"><?php esc_html_e('Use another account', 'cyberin-s3-block-storage'); ?></button></p>
            <div id="cybs3-has-buckets">
                <label for="cybs3-bucket"><?php esc_html_e('Bucket', 'cyberin-s3-block-storage'); ?></label>
                <select id="cybs3-bucket"></select>
            </div>
            <p id="cybs3-no-buckets" hidden><?php esc_html_e('There is no S3 storage in this account yet. Order a bucket, then come back and refresh the list.', 'cyberin-s3-block-storage'); ?></p>
            <div id="cybs3-key-box" hidden>
                <p id="cybs3-key-text"></p>
                <div id="cybs3-key-choice">
                    <label for="cybs3-key"><?php esc_html_e('Access key', 'cyberin-s3-block-storage'); ?></label>
                    <select id="cybs3-key"></select>
                </div>
                <p class="cybs3-actions">
                    <button type="button" class="button button-primary" id="cybs3-use-key"><?php esc_html_e('Connect', 'cyberin-s3-block-storage'); ?></button>
                    <button type="button" class="button" id="cybs3-create-key"><?php esc_html_e('Create access key and connect', 'cyberin-s3-block-storage'); ?></button>
                </p>
            </div>
            <p class="cybs3-foot">
                <a href="<?php echo esc_url(CYBS3_ORDER_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Create a new bucket at Cyberin', 'cyberin-s3-block-storage'); ?></a>
                <button type="button" class="button-link" id="cybs3-refresh"><?php esc_html_e('Refresh list', 'cyberin-s3-block-storage'); ?></button>
            </p>
        </section>
        <p class="cybs3-message" id="cybs3-connect-message" role="status" hidden></p>
    </div>

<?php else : ?>

    <?php if ($last_error) : ?>
        <div class="notice notice-error inline"><p><?php echo esc_html(__('The last upload could not be offloaded:', 'cyberin-s3-block-storage') . ' ' . $last_error); ?></p></div>
    <?php endif; ?>

    <div class="cybs3-card" id="cybs3-usage" data-stale="<?php echo $usage['stale'] ? '1' : ''; ?>" data-level="<?php echo esc_attr($usage['level']); ?>">
        <div class="cybs3-row">
            <h2><?php esc_html_e('Storage', 'cyberin-s3-block-storage'); ?></h2>
            <button type="button" class="button-link" id="cybs3-recount"><?php esc_html_e('Refresh', 'cyberin-s3-block-storage'); ?></button>
        </div>
        <div id="cybs3-usage-known" <?php echo $usage['known'] ? '' : 'hidden'; ?>>
            <p class="cybs3-figure">
                <strong data-usage="used"><?php echo esc_html($usage['used']); ?></strong>
                <?php if ($usage['plan']) : ?>
                    <?php
                    /* translators: %s: size of the plan, for example "250 GB" */
                    echo esc_html(sprintf(__('used of %s', 'cyberin-s3-block-storage'), $usage['plan']));
                    ?>
                    <span class="cybs3-free"><strong data-usage="available"><?php echo esc_html($usage['available']); ?></strong> <?php esc_html_e('available', 'cyberin-s3-block-storage'); ?></span>
                <?php else : ?>
                    <?php esc_html_e('used', 'cyberin-s3-block-storage'); ?>
                <?php endif; ?>
            </p>
            <?php if ($usage['plan']) : ?>
                <div class="cybs3-bar"><span id="cybs3-usage-bar" style="width:<?php echo esc_attr((string) $usage['percent']); ?>%"></span></div>
            <?php endif; ?>
            <p class="description" data-usage="detail"><?php echo esc_html($usage['detail']); ?></p>
        </div>
        <?php if (!$usage['plan']) : ?>
            <p class="description"><?php esc_html_e('To also see your plan size and free space, disconnect and connect this bucket again. Your media stays where it is.', 'cyberin-s3-block-storage'); ?></p>
        <?php endif; ?>
        <p class="cybs3-level cybs3-level-high"><?php esc_html_e('Your storage is almost full.', 'cyberin-s3-block-storage'); ?></p>
        <p class="cybs3-level cybs3-level-full"><?php esc_html_e('You have used all the storage in your plan.', 'cyberin-s3-block-storage'); ?></p>
        <p id="cybs3-usage-progress" class="description" role="status" hidden></p>
        <p class="cybs3-message" id="cybs3-usage-message" role="status" hidden></p>
    </div>

    <div class="cybs3-card">
        <h2><?php esc_html_e('Connection', 'cyberin-s3-block-storage'); ?></h2>
        <dl>
            <dt><?php esc_html_e('Bucket', 'cyberin-s3-block-storage'); ?></dt><dd><?php echo esc_html($connection['bucket']); ?></dd>
            <dt><?php esc_html_e('Region', 'cyberin-s3-block-storage'); ?></dt><dd><?php echo esc_html(strtoupper($connection['region'])); ?></dd>
            <dt><?php esc_html_e('Account', 'cyberin-s3-block-storage'); ?></dt><dd><?php echo esc_html($connection['account']); ?></dd>
            <dt><?php esc_html_e('Access key', 'cyberin-s3-block-storage'); ?></dt><dd>...<?php echo esc_html(substr($connection['access_key'], -4)); ?></dd>
        </dl>
        <p class="cybs3-actions">
            <button type="button" class="button" id="cybs3-test"><?php esc_html_e('Test connection', 'cyberin-s3-block-storage'); ?></button>
            <button type="button" class="button-link cybs3-danger" id="cybs3-disconnect"><?php esc_html_e('Disconnect', 'cyberin-s3-block-storage'); ?></button>
        </p>
        <div id="cybs3-disconnect-ask" class="cybs3-ask" hidden>
            <p><?php esc_html_e('Media already in the bucket stays there and keeps showing on your site. New uploads will stay on this server only.', 'cyberin-s3-block-storage'); ?></p>
            <button type="button" class="button" id="cybs3-disconnect-yes"><?php esc_html_e('Yes, disconnect', 'cyberin-s3-block-storage'); ?></button>
            <button type="button" class="button-link" id="cybs3-disconnect-no"><?php esc_html_e('Cancel', 'cyberin-s3-block-storage'); ?></button>
        </div>
        <p class="cybs3-message" id="cybs3-connection-message" role="status" hidden></p>
    </div>

    <div class="cybs3-card">
        <h2><?php esc_html_e('Media library', 'cyberin-s3-block-storage'); ?></h2>
        <p><strong id="cybs3-offloaded"><?php echo esc_html((string) $counts['offloaded']); ?></strong> <?php esc_html_e('of', 'cyberin-s3-block-storage'); ?> <strong id="cybs3-total"><?php echo esc_html((string) $counts['total']); ?></strong> <?php esc_html_e('media files are in your bucket. New uploads are added automatically.', 'cyberin-s3-block-storage'); ?></p>
        <div class="cybs3-bar"><span id="cybs3-bar" style="width:<?php echo esc_attr((string) $cybs3_percent); ?>%"></span></div>

        <div class="cybs3-job">
            <div><strong><?php esc_html_e('Offload existing media', 'cyberin-s3-block-storage'); ?></strong><p class="description"><?php esc_html_e('Copies everything that is not in the bucket yet. Protected shop downloads stay on this server.', 'cyberin-s3-block-storage'); ?></p></div>
            <button type="button" class="button button-primary" data-job="offload"><?php esc_html_e('Start offload', 'cyberin-s3-block-storage'); ?></button>
        </div>
        <div class="cybs3-job">
            <div><strong><?php esc_html_e('Copy back to this server', 'cyberin-s3-block-storage'); ?></strong><p class="description"><?php esc_html_e('Downloads files that are only in the bucket. Do this before you deactivate the plugin.', 'cyberin-s3-block-storage'); ?></p></div>
            <button type="button" class="button" data-job="restore"><?php esc_html_e('Start copy', 'cyberin-s3-block-storage'); ?></button>
        </div>
        <div class="cybs3-job">
            <div><strong><?php esc_html_e('Check and repair', 'cyberin-s3-block-storage'); ?></strong><p class="description"><?php esc_html_e('Use this if images are missing. It uploads missing files again and makes private ones public.', 'cyberin-s3-block-storage'); ?></p></div>
            <button type="button" class="button" data-job="repair"><?php esc_html_e('Start check', 'cyberin-s3-block-storage'); ?></button>
        </div>
        <div id="cybs3-run" hidden>
            <div class="cybs3-bar"><span id="cybs3-run-bar"></span></div>
            <p id="cybs3-run-text" role="status"></p>
            <ul id="cybs3-run-errors"></ul>
        </div>
    </div>

    <div class="cybs3-card">
        <div class="cybs3-row">
            <h2><?php esc_html_e('Backups', 'cyberin-s3-block-storage'); ?></h2>
            <?php if ($no_backup === '') : ?>
                <button type="button" class="button button-primary" id="cybs3-backup-start"><?php esc_html_e('Back up now', 'cyberin-s3-block-storage'); ?></button>
            <?php endif; ?>
        </div>
        <?php if ($no_backup !== '') : ?>
            <p class="cybs3-message is-warn"><?php echo esc_html($no_backup); ?></p>
        <?php else : ?>
            <p class="description"><?php esc_html_e('Saves your database, plugins, themes and uploads as private files in your bucket. Nobody can open them without your Cyberin or WordPress login. WordPress itself and wp-config.php are not included.', 'cyberin-s3-block-storage'); ?></p>

            <div id="cybs3-backup-run" hidden>
                <div class="cybs3-bar"><span id="cybs3-backup-bar"></span></div>
                <p><span id="cybs3-backup-text" role="status"></span> <button type="button" class="button-link" id="cybs3-backup-cancel"><?php esc_html_e('Cancel', 'cyberin-s3-block-storage'); ?></button></p>
                <p class="description"><?php esc_html_e('You can leave this page. The work goes on in the background.', 'cyberin-s3-block-storage'); ?></p>
            </div>
            <p class="cybs3-message" id="cybs3-backup-message" role="status" hidden></p>

            <ul id="cybs3-backups" class="cybs3-backups"></ul>
            <div id="cybs3-restore-ask" class="cybs3-ask" hidden>
                <p><strong data-backup-date></strong></p>
                <p><?php esc_html_e('This replaces the current content of your site with the backup. Posts, orders, comments and users added since then are lost. Uploads added since then stay. If you want to keep the current state, make a new backup first.', 'cyberin-s3-block-storage'); ?></p>
                <label for="cybs3-restore-what"><?php esc_html_e('What to restore', 'cyberin-s3-block-storage'); ?></label>
                <select id="cybs3-restore-what">
                    <option value="all"><?php esc_html_e('Database and files', 'cyberin-s3-block-storage'); ?></option>
                    <option value="database"><?php esc_html_e('Only the database', 'cyberin-s3-block-storage'); ?></option>
                    <option value="files"><?php esc_html_e('Only the files', 'cyberin-s3-block-storage'); ?></option>
                </select>
                <label class="cybs3-check"><input type="checkbox" id="cybs3-trust"> <?php esc_html_e('I trust this backup', 'cyberin-s3-block-storage'); ?></label>
                <p class="description"><?php esc_html_e('Only needed for a backup that was made before WordPress was installed again, or with another version of this plugin. Without it, a backup that somebody has changed is refused.', 'cyberin-s3-block-storage'); ?></p>
                <p class="cybs3-actions">
                    <button type="button" class="button" id="cybs3-restore-yes"><?php esc_html_e('Yes, restore this backup', 'cyberin-s3-block-storage'); ?></button>
                    <button type="button" class="button-link" data-close><?php esc_html_e('Cancel', 'cyberin-s3-block-storage'); ?></button>
                </p>
            </div>
            <div id="cybs3-delete-ask" class="cybs3-ask" hidden>
                <p><strong data-backup-date></strong></p>
                <p><?php esc_html_e('This backup is removed from your bucket for good.', 'cyberin-s3-block-storage'); ?></p>
                <p class="cybs3-actions">
                    <button type="button" class="button" id="cybs3-delete-yes"><?php esc_html_e('Yes, delete this backup', 'cyberin-s3-block-storage'); ?></button>
                    <button type="button" class="button-link" data-close><?php esc_html_e('Cancel', 'cyberin-s3-block-storage'); ?></button>
                </p>
            </div>

            <form id="cybs3-backup-settings" class="cybs3-split">
                <div>
                    <label for="cybs3-schedule"><?php esc_html_e('Automatic backup', 'cyberin-s3-block-storage'); ?></label>
                    <select id="cybs3-schedule">
                        <option value="off" <?php selected($backup['schedule'], 'off'); ?>><?php esc_html_e('Off', 'cyberin-s3-block-storage'); ?></option>
                        <option value="daily" <?php selected($backup['schedule'], 'daily'); ?>><?php esc_html_e('Every day', 'cyberin-s3-block-storage'); ?></option>
                        <option value="weekly" <?php selected($backup['schedule'], 'weekly'); ?>><?php esc_html_e('Every week', 'cyberin-s3-block-storage'); ?></option>
                    </select>
                </div>
                <div>
                    <label for="cybs3-keep"><?php esc_html_e('Backups to keep', 'cyberin-s3-block-storage'); ?></label>
                    <input type="number" id="cybs3-keep" min="1" max="60" required value="<?php echo esc_attr((string) $backup['keep']); ?>">
                </div>
                <label class="cybs3-check"><input type="checkbox" id="cybs3-backup-uploads" <?php checked($backup['uploads']); ?>> <?php esc_html_e('Include the uploads folder of this server', 'cyberin-s3-block-storage'); ?></label>
                <p class="description"><?php esc_html_e('Automatic backups begin between 2 and 3 at night, or with the next visit after that. When a new backup is complete, the oldest ones above this number are removed. Media that is only in your bucket is not copied again.', 'cyberin-s3-block-storage'); ?></p>
                <p class="cybs3-actions"><button type="submit" class="button"><?php esc_html_e('Save backup settings', 'cyberin-s3-block-storage'); ?></button></p>
                <p class="cybs3-message" id="cybs3-backup-settings-message" role="status" hidden></p>
            </form>
        <?php endif; ?>
    </div>

    <div class="cybs3-card">
        <h2><?php esc_html_e('Settings', 'cyberin-s3-block-storage'); ?></h2>
        <form id="cybs3-settings">
            <label for="cybs3-cdn"><?php esc_html_e('Custom domain (optional)', 'cyberin-s3-block-storage'); ?></label>
            <input type="url" id="cybs3-cdn" value="<?php echo esc_attr($prefs['cdn_url']); ?>" placeholder="https://media.example.com">
            <p class="description"><?php esc_html_e('If you have a domain or CDN that points to your bucket, your media is shown from that address.', 'cyberin-s3-block-storage'); ?></p>

            <label for="cybs3-prefix"><?php esc_html_e('Folder in the bucket', 'cyberin-s3-block-storage'); ?></label>
            <input type="text" id="cybs3-prefix" value="<?php echo esc_attr($prefs['path_prefix']); ?>">
            <p class="description"><?php esc_html_e('Use a different folder for each site that shares this bucket. Applies to new uploads.', 'cyberin-s3-block-storage'); ?></p>

            <label for="cybs3-cache"><?php esc_html_e('Cache-Control header', 'cyberin-s3-block-storage'); ?></label>
            <input type="text" id="cybs3-cache" value="<?php echo esc_attr($prefs['cache_control']); ?>">
            <p class="description"><?php esc_html_e('How long browsers may keep a file. Leave it as it is if you are not sure. Applies to new uploads.', 'cyberin-s3-block-storage'); ?></p>

            <label class="cybs3-check"><input type="checkbox" id="cybs3-remove" <?php checked($prefs['remove_local_files']); ?>> <?php esc_html_e('Remove files from this server after they are safely in the bucket', 'cyberin-s3-block-storage'); ?></label>
            <p class="description"><?php esc_html_e('Saves disk space. The bucket then holds the only copy, so keep a backup of it.', 'cyberin-s3-block-storage'); ?></p>

            <p class="cybs3-actions"><button type="submit" class="button button-primary"><?php esc_html_e('Save settings', 'cyberin-s3-block-storage'); ?></button></p>
            <p class="cybs3-message" id="cybs3-settings-message" role="status" hidden></p>
        </form>
    </div>

<?php endif; ?>

    <footer class="cybs3-footer">
        <a href="<?php echo esc_url(CYBS3_HELP_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Help articles', 'cyberin-s3-block-storage'); ?></a>
        <a href="<?php echo esc_url(CYBS3_ACCOUNT_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Cyberin account login', 'cyberin-s3-block-storage'); ?></a>
    </footer>
</div>
