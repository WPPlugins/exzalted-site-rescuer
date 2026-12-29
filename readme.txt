=== ExZalted Site Rescuer ===
Contributors: johnpmandawe
Tags: malware, security, scanner, hack repair, cleanup
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find and remove malware for free. Verifies core, plugins and themes against wordpress.org and cleans hacked sites with one click and full undo.

== Description ==

**ExZalted Site Rescuer** finds malware, backdoors and tampered files on your WordPress site and repairs them with one click. Every repair can be undone.

When it finds a problem, it can also fix it, without you editing code or using FTP:

* Tampered WordPress core files are **replaced with official copies**: WordPress is reinstalled with its own built-in updater.
* Hacked plugins and themes from wordpress.org are **reinstalled from clean copies** with WordPress's own installer, and your settings are kept.
* Code injected into otherwise good files is **cut out**, and the rest of the file is kept. Every repair is checked to still be valid PHP before it is saved.
* **Fake plugins are removed completely** and deactivated.
* Backdoors, web shells and PHP hidden in your uploads are **moved to a locked quarantine**.
* Spam scripts and hidden iframes are **removed from your database**.
* Malicious code snippets and PHP scheduled tasks are **switched off**.
* Attackers are **locked out**: hidden admin accounts lose their access, security keys are rotated and the code editor is disabled.

Nothing is ever deleted outright. Every file and database value the plugin changes is saved first, and you can put it back with one click.

= What it scans =

**WordPress core.** Each core file is compared with the official checksums published by wordpress.org for your version. Site Rescuer finds modified files, missing files and extra files hidden in `wp-admin`, `wp-includes` and your site root.

**Plugins and themes.** Plugins and themes from wordpress.org are compared file by file with the official release. Changed files and extra PHP files are flagged. Premium and custom code is checked with malware signatures instead.

**Everything else.** This covers uploads, must-use plugins, drop-ins, `.htaccess` and `.user.ini` files, and any other folder in your installation. Site Rescuer looks for:

* web shells and remote-access backdoors
* code that runs visitor input (eval, assert, system, preg_replace /e and similar)
* obfuscated loaders: base64, gzinflate, hex and chr() encoding, GLOBALS tricks
* PHP hidden inside images, icons and text files
* any PHP file in the uploads folder
* `.htaccess` hijacks: auto_prepend_file, search-engine spam redirects, images turned into executable PHP
* malicious JavaScript loaders and redirects
* files your host has already flagged as `.suspected`
* PHP hidden in dot-files, extensionless files and `.bak`/`.tmp` files, including base64-encoded PHP
* backdoor loaders that decode a payload, drop it into `/dev/shm` or another temp folder, run it and delete it
* code pushed off-screen behind long runs of whitespace, hex-fragment and ROT13 function-name tricks, and obfuscator junk code
* fake plugins that hide themselves from the Plugins screen, hide admin accounts, or reinstall themselves when deleted
* tools that crawl other sites on the same server, and backdoor status checkers

**The database.** Posts, post meta and settings are checked for injected scripts, hidden iframes, links to known malware traffic networks, PHP stored in content and hidden spam link blocks. Serialized data, including objects, is cleaned as text without creating any object, and its lengths are recalculated so it never breaks. A change is only marked as fixed after the database confirms it.

**PHP stored in the database.** Attackers like to hide backdoors where no file scanner looks. Site Rescuer checks:

* **Code Snippets** snippets (including Multisite network snippets)
* **WPCode** snippets
* scheduled tasks that carry PHP code, such as **WP Crontrol** "PHP Cron" events

Malicious ones are switched off or unscheduled, not deleted, so you can review them and restore them if needed. Inactive or harmless-looking PHP is listed for you to review and is never changed.

**Self-repairing malware.** Some malware hides settings that hold an encoded copy of itself, plus scheduled tasks that reinstall it. When a file is found to be malicious, Site Rescuer also finds the settings and scheduled tasks it uses. During cleanup it removes the malware first, all in one step, then removes those settings and tasks. Finally, it checks that nothing came back.

**Accounts and configuration.**

* Administrator accounts are read directly from the database. This catches admins that malicious code hides from the Users screen, as well as admins created recently or with suspicious usernames.
* Open registration with the Administrator role is detected.
* Site address hijacks are flagged.
* Suspicious scheduled tasks are listed.
* An enabled code editor and an "admin" username are pointed out.

= Built to be easy =

* **Dashboard** with a health score, plain-language status and one clear next step.
* **Quick scan** (about a minute) and **Full scan**. Both run in small steps from your browser, so large sites and short PHP time limits are not a problem. An interrupted scan can be resumed.
* **Results** you can filter by severity and area, search, act on in bulk and export to CSV.
* **File preview** shows the suspicious line highlighted. Code is shown as text and never runs. Security keys, salts and passwords are always masked, and `wp-config.php` is never shown.
* **Quarantine and backups**: restore or permanently delete any item, and preview quarantined files.
* **Automatic daily or weekly scans** with email reports.
* **Activity log** of every scan, repair and restore.
* **Site Health integration** and a **Dashboard widget**.
* Built-in **Help** with a step-by-step cleanup guide and an after-cleanup checklist.

= Works even when the dashboard doesn't =

If wp-admin is broken, redirects to spam or you are locked out, but your host offers SSH, you can run Site Rescuer with WP-CLI from your WordPress folder. Every other plugin and the theme stay switched off, so most malware never loads:

1. Activate Site Rescuer without loading anything else: `wp --skip-plugins --skip-themes plugin activate exzalted-site-rescuer`
2. List the other active plugins: `OTHERS=$(wp --skip-plugins --skip-themes plugin list --status=active --field=name | grep -vx exzalted-site-rescuer | paste -sd, -)`
3. Scan: `wp --skip-themes ${OTHERS:+--skip-plugins=$OTHERS} site-rescuer scan`
4. Clean: `wp --skip-themes ${OTHERS:+--skip-plugins=$OTHERS} site-rescuer clean`

Must-use plugins always load, but they are still scanned and cleaned. The other commands are `site-rescuer results`, `site-rescuer status` and `site-rescuer quarantine list|restore|delete`. `scan --fail-on=critical` returns an error code, which makes it easy to use in monitoring scripts.

= Lightweight =

Site Rescuer loads nothing on the front end of your site. Its scripts and styles load only on its own admin screen. It has no external libraries and no tracking. Scans run only when you start one or when you schedule them.

= Honest limits =

A scanner that runs inside a hacked WordPress site can be fooled by sophisticated malware. Site Rescuer reduces this risk by reading the database directly and comparing files with wordpress.org instead of trusting the site. Even so, always change your passwords after a hack, reinstall premium plugins from their vendors, and work through the after-cleanup checklist in the Help tab.

== Installation ==

1. In your dashboard, go to **Plugins → Add New**, search for **Site Rescuer**, then click **Install Now** and **Activate**.
   *If your dashboard is broken:* download the zip, unzip it into `wp-content/plugins/` with SFTP or your host's file manager, then activate the plugin.
2. Open **Site Rescuer** in the admin menu and click **Full scan**.
3. Review the results. If critical items were found, click **Fix everything**, confirm that you have a backup, and click **Start cleanup**.
4. Log in again (the security keys were rotated) and run another scan to confirm the site is clean.
5. Optional: turn on automatic scans under **Site Rescuer → Settings**.

== Frequently Asked Questions ==

= Does scanning change my site? =

No. A scan only reads files and the database. Changes happen only when you click **Fix everything**, **Quarantine** or **Restore**.

= What exactly does "Fix everything" change? =

It changes only items marked **Critical** with the **Auto-fix** label, plus the hardening options you leave ticked:

* reinstall tampered plugins and themes
* clean the database
* disable hidden admins
* disable the code editor
* rotate the security keys

Items marked **Review** or **Info** are never changed automatically.

= My site broke after cleanup. What do I do? =

Open **Site Rescuer → Quarantine** and click **Restore** on the newest item. Everything in that item goes back exactly as it was. Then scan again and quarantine files one at a time to find the one your site needs.

= Why are some plugins or themes "not verified"? =

Premium and custom plugins and themes are not hosted on wordpress.org, so there is no official copy to compare them with. They are still scanned with malware signatures. If your site was hacked, reinstall them from the vendor.

= Will it slow down my site? =

No. Nothing loads on the front end. Scans run only in your admin area, or in the background if you schedule them, and each step is short.

= Does it work on large sites and cheap hosting? =

Yes. Scans run in short steps, typically 12–20 seconds each, so PHP time limits are not a problem. You can exclude large cache or backup folders in **Settings**.

= Why are repairs unavailable on my server? =

Repairs need PHP to write files directly. If your host uses FTP-only file access, Site Rescuer explains this on screen. Scanning still works. Ask your host to fix file ownership, or add `define( 'FS_METHOD', 'direct' );` to `wp-config.php`.

= Does it change wp-config.php? =

Only if you leave the security-key rotation or code-editor options ticked during cleanup. The edited file is checked to be valid PHP before it is saved. No copy of `wp-config.php` is stored anywhere, because it contains your database password and security keys. Site Rescuer never removes code from `wp-config.php`. If something suspicious is found there, it tells you so you can edit the file yourself. Its contents are never displayed, and keys, salts and passwords are masked in every snippet, export and backup.

= Where is the quarantine stored? Is it safe? =

It is stored in a folder with a random name inside your uploads directory. Web access to the folder is blocked, and files are stored under neutral `.bin` names, so they can never run.

= I can't get into my dashboard. Can Site Rescuer still help? =

Yes, in either of two ways.

1. **With SSH:** upload Site Rescuer to your plugins folder and follow the WP-CLI steps under "Works even when the dashboard doesn't" above. They run with every other plugin and the theme switched off.
2. **Without SSH:** using SFTP or your host's file manager, rename your plugins folder (for example to `plugins-off`) so plugins stop loading. Log in, rename the folder back, activate Site Rescuer and run a full scan straight away. If you can't log in because your password was changed, reset it from your hosting panel or ask your host.

= Does it work on Multisite? =

Yes. On a network, Site Rescuer runs on the main site for super admins and scans the whole installation.

= Does it send my data anywhere? =

Nothing is sent to ExZalted. The plugin only contacts wordpress.org, as described under "External services" below.

== External services ==

The plugin connects only to official wordpress.org services, and only during a scan or cleanup that you start or schedule:

* **WordPress core checksums** (`https://api.wordpress.org/core/checksums/1.0/`): sends your WordPress version and locale, and receives the official file checksums. Used during every scan.
* **Plugin checksums** (`https://downloads.wordpress.org/plugin-checksums/`): sends the slug and version of each installed plugin, and receives the official file checksums. Used during full scans.
* **Plugin information** (`https://api.wordpress.org/plugins/info/1.2/`): sends the slug of a plugin whose header claims a wordpress.org address, to check that it really is listed there. Used during full scans.
* **Official packages** (`https://downloads.wordpress.org/`): downloads clean copies of themes during full scans, to verify them, and of plugins, themes and WordPress core during cleanup, to repair tampered files.

For these requests the plugin sends only your WordPress version as the user-agent. It leaves out the site address that WordPress normally includes, and it sends no personal data or site content.

One exception: when cleanup reinstalls WordPress core, a plugin or a theme, it uses WordPress's own updater. WordPress then makes its usual update checks (`https://api.wordpress.org/core/version-check/` and the plugin and theme update-check services), exactly as it does on its own several times a day. Those requests send the same information WordPress always sends when it checks for updates. That includes your site address, your WordPress, PHP and database versions, your locale, and the versions of your installed plugins and themes.

See the WordPress.org [Terms of Service](https://wordpress.org/about/terms-of-service/) and [Privacy Policy](https://wordpress.org/about/privacy/).

The only other outgoing request is a check that your own homepage still loads after a cleanup.

== Screenshots ==

1. Dashboard with health score and one-click "Fix everything".
2. Scan results with filters, bulk actions and matched code.
3. Cleanup options, all reversible.
4. File preview with the suspicious line highlighted.
5. Quarantine and backups with one-click restore.
6. Settings: automatic scans, email reports, exclusions.

== For developers ==

Site Rescuer is built to be extended. Add-ons should check `SITE_RESCUER_VERSION` and register their hooks on `site_rescuer_loaded`.

Lifecycle and reporting:

* `site_rescuer_loaded( $version )`: action, fires once Site Rescuer is ready.
* `site_rescuer_scan_finished( $results )` and `site_rescuer_clean_finished( $report )`: actions.
* `site_rescuer_scheduled_report( $results, $counts )`: action, fires after every scheduled scan. Use it for Slack, webhooks or SMS.
* `site_rescuer_report_email( $mail, $results )`: filter. Change the email, or return false to skip it.

Scanning:

* `site_rescuer_signatures( $signatures, $set )`: filter. Add or change detection rules; `$set` is one of php, js, htaccess, ini or db. Each rule is `array( severity, title, regex|regex[], optional-folder )`. A list of regexes must all match, and the optional folder limits the rule to paths containing that folder.
* `site_rescuer_scan_types( $types )`, `site_rescuer_scan_queue( $queue, $type )` and `site_rescuer_scan_step_handlers( $handlers )`: add scan types and steps.
* `site_rescuer_issue( $issue )`: filter each finding, or return false to drop it.
* `site_rescuer_excluded_paths( $paths )`: filter. Exclude folders from scanning. Security add-ons should exclude their own signature files.
* `site_rescuer_scan_frequencies( $frequencies )`: filter. Add automatic-scan frequencies; keys must be WP-Cron schedule names.
* `site_rescuer_score( $score, $results )`: filter the health score.

Cleanup:

* `site_rescuer_cleanup_options( $options )`: filter. Add options to the Fix everything dialog as `key => array( 'label' => ..., 'default' => bool )`.
* `site_rescuer_clean_queue( $queue, $options )` and `site_rescuer_clean_step_handlers( $handlers )`: add cleanup steps. A handler returns `array( 'ok'|'warn'|'err', message )`.
* `site_rescuer_restorable_tables( $tables )`: filter. Allow restoring backed-up values in extra tables.

Admin screen:

* `site_rescuer_admin_tabs( $tabs )` and `site_rescuer_render_tab_{$slug}( $results )`: add tabs.
* `site_rescuer_header_actions`, `site_rescuer_dashboard_after( $results )`, `site_rescuer_settings_after( $settings )` and `site_rescuer_issue_actions( $issue )`: actions. Add buttons and panels.
* `site_rescuer_enqueue_assets`: action. Enqueue add-on assets that depend on the `site-rescuer` handles.
* `site_rescuer_settings_defaults( $defaults )` and `site_rescuer_sanitize_settings( $clean, $input )`: filters.
* JavaScript: `SiteRescuer.api.post( action, data )` calls `wp_ajax_site_rescuer_{action}`. The `site-rescuer:scan-finished` and `site-rescuer:clean-finished` events fire on `document`.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
