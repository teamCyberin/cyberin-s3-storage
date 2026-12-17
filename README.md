# Cyberin S3 Block Storage

**Store your WordPress media library and website backups in your Cyberin S3 storage.** Sign in, choose a bucket, and you're ready to go.

## Plugin Information

| Field | Details |
|---|---|
| Contributors | cyberin |
| Version | 1.2.1 |
| Requires WordPress | 5.3+ |
| Tested up to | 7.2 |
| Requires PHP | 7.4+ |
| License | GPL-2.0-or-later |
| License URL | https://www.gnu.org/licenses/gpl-2.0.html |
| Tags | Backup, Media, S3, Offload, CDN |

## Description

Connects your WordPress site to the S3 storage available in your Cyberin account.

### Features

- **Easy account connection:** Sign in using your Cyberin email address and password. No need to manually copy API keys.
- **Automatic access key detection:** Your existing access key is detected automatically. If none exists, the plugin can create one for your selected bucket.
- **Automatic media offloading:** New uploads and all their generated thumbnails are automatically stored in your S3 bucket.
- **One-click media migration:** Move your existing media library to S3 and copy everything back to your server whenever needed.
- **Local storage management:** Optionally remove local copies to save server disk space.
- **File integrity checks:** Identify and repair missing or private files.
- **Custom domain support:** Serve your media files through your own domain.
- **Automated backups:** Back up your database, plugins, themes, and uploads manually or on a daily or weekly schedule.
- **One-click restoration:** Restore your website backups directly from your S3 bucket.
- **Storage monitoring:** View your storage plan usage and remaining capacity.

### Requirements

You need an active Cyberin account with S3 storage.

- **Account Login:** https://cloud.cyberin.in/
- **Documentation & Help:** https://help.cyberin.in/

## Installation

1. Navigate to **Plugins → Add New → Upload Plugin** in your WordPress dashboard.
2. Upload the Cyberin S3 plugin ZIP file and activate it.
3. Open **Cyberin S3** from the WordPress admin menu.
4. Sign in using your Cyberin account credentials.
5. Select your preferred S3 bucket and click **Connect**.
6. Click **Start Offload** to migrate your existing media library.

Once connected, new media uploads will automatically be stored in your selected bucket.

## External Services

This plugin communicates with Cyberin's account API to authenticate your account and manage S3 storage connections.

### During Account Connection

The plugin sends the email address and password you enter to Cyberin's API. It then retrieves:

- Your available S3 buckets.
- Storage plan capacity for each bucket.
- Existing access keys.

If no access key exists for the selected bucket, the plugin can request creation of a new one.

Your account password is never saved. The authentication session is encrypted and retained for up to 30 minutes, then removed as soon as a bucket is successfully connected.

### During Normal Operation

After connecting your bucket:

- Media files and generated thumbnails are uploaded to your selected S3 bucket.
- Website visitors retrieve media files directly from the bucket.
- The plugin lists bucket files to calculate storage usage.
- Scheduled or manually initiated backups are uploaded to the same bucket.

**Privacy notice:** Website backups include your complete WordPress database, which may contain personal information belonging to your website users.

## Frequently Asked Questions

### I sign in to Cyberin using Google or GitHub. What should I do?

Set a password for your Cyberin account using the password setup link on the sign-in form. You can then authenticate using your email address and password.

### Are my access keys safe?

Yes. The access key is restricted to the bucket you selected.

It is stored encrypted in your WordPress database and is never exposed to the browser.

### What happens if I change the security keys in `wp-config.php`?

You will need to reconnect your Cyberin account.

To prevent encryption issues when WordPress security keys change, define `CYBS3_ENCRYPTION_KEY` in your `wp-config.php` file before connecting.

Use a long, randomly generated string as the encryption key.

### Are protected downloads offloaded?

No. Files stored in the S3 bucket are public.

Therefore, files protected by plugins such as WooCommerce, Easy Digital Downloads, or Download Monitor remain on your web server.

Similarly, folders protected using a `deny from all` rule are not offloaded.

Developers can register additional private folders using the `cybs3_private_folders` filter.

### What is included in a website backup?

A backup includes:

- All database tables belonging to your WordPress installation.
- The `wp-content` directory, including:
  - Plugins
  - Themes
  - Uploads

The following are excluded:

- WordPress core files.
- `wp-config.php` (which contains your database credentials).
- Media files that already exist exclusively in your S3 bucket (these are not copied again).
- Cache directories.
- Directories belonging to other backup plugins.

Developers can exclude additional files and directories using the `cybs3_backup_exclude` filter.

### Who can access my backups?

Only you.

Backup files are stored privately in your S3 bucket. The plugin verifies the privacy permissions using the first file of every backup.

Temporary download links remain valid for 10 minutes.

### How can I restore a website that is no longer working?

Follow these steps:

1. Install a fresh WordPress installation at the same website address.
2. Install and activate the Cyberin S3 plugin.
3. Sign in using your Cyberin account.
4. Connect to the same S3 bucket containing your backups.
5. Open the Backups section to view available backups.
6. Select the backup you want to restore.
7. Tick **I trust this backup** before starting the restoration.

The trust confirmation is required because a fresh WordPress installation cannot automatically recognise backups created by your previous installation.

Alternatively, you can download backup files manually:

- Database files can be imported using any compatible MySQL database management tool.
- ZIP archives contain your website's `wp-content` directory.

### Do automatic backups require website visitors?

WordPress uses WP-Cron to trigger scheduled tasks when someone visits your website.

If your website receives very little traffic, scheduled backups might not run exactly on time.

For reliable scheduling, ask your hosting provider to configure a regular server-side cron job that calls `wp-cron.php`.

### My storage plan size is missing or has changed. What should I do?

The storage plan capacity is retrieved when you connect your bucket.

To refresh the information:

1. Disconnect your current bucket.
2. Connect the same bucket again.

Your existing media files will remain untouched during this process.

### What happens when I deactivate the plugin?

Your website will revert to using the media files stored on your local server.

If you previously removed local copies to save disk space, use **Copy Back to This Server** before deactivating the plugin.

This ensures your website's media remains accessible after deactivation.

## Developer Documentation

The plugin provides filters for developers who need to customise file handling and backup behaviour.

| Filter | Purpose |
|---|---|
| `cybs3_private_folders` | Register additional folders that should not be offloaded. |
| `cybs3_backup_exclude` | Exclude additional files or directories from website backups. |

## Credits & Acknowledgements

This plugin is based on **OffloadForge - Cloud Media Offload 1.5.3** by Gunjan Jaswal, licensed under GPL v2 or later.

### Third-Party Assets

- **Parkinsans Font:** Licensed under the SIL Open Font License 1.1. See [`assets/fonts/OFL.txt`](assets/fonts/OFL.txt).

### Trademark & Branding

The Cyberin name and logo are the property of Cyberin.

## License

Cyberin S3 Block Storage is licensed under the **GNU General Public License v2.0 or later**.

See https://www.gnu.org/licenses/gpl-2.0.html for the full license text.
