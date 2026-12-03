=== PhoneixGuard – Website Security and Monitoring ===
Contributors: phoneixriseinteractive
Tags: security, monitoring, vulnerability, integrity, uptime
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Website security and protection for WordPress: security checks, vulnerability alerts, file integrity and uptime monitoring via SiteWatcher.

== Description ==

PhoneixGuard, by PhoneixRise Plugins, connects your WordPress website to the SiteWatcher monitoring platform (https://sitewatcher.app). The plugin itself is free, contains no locked features, and works fully once connected. It requires a SiteWatcher subscription, because the analysis, alerts and history are provided by the SiteWatcher cloud service (see "Pricing" below).

PhoneixGuard:

* Pairs your site with SiteWatcher using a one-time, 15-minute pairing code.
* Sends a signed heartbeat every 15 minutes (HMAC-SHA256 per installation).
* Sends a technical inventory: WordPress, PHP, plugin and theme versions and update availability. SiteWatcher matches it against vulnerability intelligence in the cloud.
* Runs 13 read-only security configuration checks (debug display, XML-RPC, file editor, forced HTTPS admin, keys and salts, registration role, admin accounts and 2FA, auto-updates, PHP support, inactive plugins, core updates).
* Records administrative events (plugin/theme/core changes, administrator accounts and roles, key settings).
* Optional, separately consented file integrity monitoring using SHA-256 checksums of core, plugin and theme files.

PhoneixGuard does NOT provide a firewall, clean malware, modify or delete files, change settings, run commands, or execute anything received from the cloud. It adds nothing to your public pages, except an ownership-verification meta tag if you explicitly paste one (see FAQ).

= Pricing =

PhoneixGuard needs a paid SiteWatcher subscription (billed by SiteWatcher, not inside WordPress):

* Single website plan: $19.99 per year for 1 website.
* Multi-site plan: $14.99 per website per year, for 2 to 10 separate WordPress websites (one plugin installation per site). For example, 5 websites cost $74.95 a year.
* More than 10 websites: contact us at https://sitewatcher.app/ for volume pricing.

Every plan starts with a 14-day free trial; no credit card is required. Subscriptions never renew automatically: you choose whether to renew when your 12 months end.

Launch offer: the first 100 WordPress websites that install PhoneixGuard and connect it to SiteWatcher get 12 months of paid features free, from the day activation is confirmed (one free year per website or domain). Nothing is charged when the free year ends. Full eligibility rules are in the SiteWatcher Terms (section 4). See the SiteWatcher Refund Policy for refunds and cancellations.

= Limitations =

* WordPress Multisite networks are not supported in this release (standalone WordPress installations only).
* Event coverage is best-effort; changes made directly in the database or while the plugin is inactive are not observed.
* Integrity results are a monitoring signal, not proof that a server is clean.
* WP-Cron depends on site traffic; configure a real cron job on low-traffic sites.

== External services ==

This plugin connects to the SiteWatcher API, a service operated by PhoneixRise Interactive Pvt. Ltd., at https://sitewatcher.app. The connection is required: it is how your site's monitoring data reaches your SiteWatcher dashboard, where findings, alerts and history are shown.

Nothing is sent until an administrator enters a pairing code on the PhoneixGuard → Connection screen. After pairing, data is sent over HTTPS only to sitewatcher.app:

* When pairing: the site URL, the one-time pairing code, and WordPress, PHP and plugin versions.
* Every 15 minutes (heartbeat): WordPress, PHP and plugin versions, which monitoring features you enabled, and health counters (queue size, last scan time, last error code).
* Periodically and after changes: the inventory (WordPress and PHP versions, locale, web-server family, plugin and theme slugs, versions, active state and update availability), the results of the security checks, and administrative events with pseudonymous user references.
* Only if you enable file integrity monitoring: relative file paths, SHA-256 checksums, sizes and modification times, and for changed text files the line numbers that changed. File contents are never sent; to find changed lines the plugin keeps a short fingerprint of each line on your site only.
* Only if you enable file integrity monitoring (and keep the database check on): where script-like code appears in posts, pages, widgets or settings (item ID, field and line number, not the content), the names of auto-loaded options, scheduled tasks and database tables, and these settings: site address, home address, whether anyone can register, the default role, active plugins and the active theme. The admin email address is sent only as a one-way hash.
* About once an hour: a request for messages to show on the PhoneixGuard dashboard (announcements, and plan information while your SiteWatcher workspace has no paid plan).
* Only when you select "Send report": a diagnostic report (configuration and error codes, with secrets removed).
* When you disconnect or delete the plugin: a disconnect notice so SiteWatcher can revoke the credential.

Never collected: passwords, cookies, tokens, wp-config.php contents, database contents or credentials, post/page content, media, file contents, customer/order/patient/payment data, user names or emails, login IP addresses or failed logins. No third-party analytics or tracking are used.

SiteWatcher Terms of Service: https://sitewatcher.app/terms
SiteWatcher Privacy Policy: https://sitewatcher.app/privacy
SiteWatcher Refund Policy: https://sitewatcher.app/refund-policy

Disconnect at any time from PhoneixGuard → Connection. Monitoring history is held by SiteWatcher according to your account's retention policy.

== Installation ==

1. Install PhoneixGuard from Plugins → Add New (search for "PhoneixGuard"), or upload the `phoneixguard` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. In SiteWatcher, add the website and copy its pairing code.
4. In WordPress go to PhoneixGuard → Connection (or Settings → PhoneixGuard), paste the code and select Connect.

The site must be ownership-verified in SiteWatcher first, and the URL registered there must match this site's address exactly. If you use the HTML meta tag method, the plugin can publish the tag for you (Connection screen).

== Frequently Asked Questions ==

= Do I need a SiteWatcher account? =

Yes. PhoneixGuard is the WordPress connector for SiteWatcher; the dashboard, alerts and history are provided by the SiteWatcher service at https://sitewatcher.app. A paid subscription is required after the free period (see Pricing). The plugin never restricts its own features: if your subscription ends, SiteWatcher stops accepting data and the plugin simply shows the connection status.

= Does the plugin add anything to my public site? =

Only if you paste an ownership-verification token on the Connection screen: the plugin then adds a `<meta name="sitewatch-verify">` tag to your home page. Clear the field to remove it. No links, credits or scripts are added to the front end.

= Will this slow down my site? =

No work is done while rendering public pages. All network traffic and scans run in background WP-Cron tasks limited to 5 seconds and 256 files per run.

= What happens if SiteWatcher is unreachable? =

Your site keeps working. Data is queued locally (bounded to 500 items / 10 MiB / 72 hours) and retried with exponential backoff.

= What is removed when I delete the plugin? =

The plugin's schedules, locks and local credential are always removed. If "Delete all PhoneixGuard settings and local data" is enabled under Settings, all other plugin options and scan data are removed too. Your posts, users and files are never touched.

== Changelog ==

= 1.3.3 =
* Fix: turning off file integrity monitoring or disconnecting from SiteWatcher now also deletes the line-fingerprint index and its metadata and the database-check status, so no local scan data is left behind.

= 1.3.2 =
* Changed: the SiteWatcher plans panel shows the current prices: $29 a year for 1 website, $25 per website a year for 2 to 10 websites, $350 a year for unlimited websites, and custom plans on request.

= 1.3.1 =
* New: when scheduled tasks on your site run late (WP-Cron isn't running on its own, common with page caching or few visitors), a notice at the top of the PhoneixGuard screens, the Dashboard and the Plugins screen says so, with step-by-step instructions in a popup for setting up a real cron job (cPanel, hPanel, Plesk, DirectAdmin, SSH or an online cron service) and the exact command for your site.

= 1.3.0 =
* New: Performance screen in the plugin. See what each plugin and the theme cost your home page (server time, load time, hooks, database queries, calls to other servers, scripts and styles), with the ones that stand out flagged and why, and run the self-test on demand.
* New: known vulnerabilities on the Security screen (severity, CVE, reason and how to fix), a Security column on the Inventory screen and a "Known vulnerabilities" count on the Overview. Fetched from SiteWatcher.
* Fix: the performance self-test now follows a redirect on the home page within your site (for example a theme's "?v=" redirect) and measures the page visitors actually get.

= 1.2.0 =
* New: performance self-test. Every six hours the connector measures what each plugin, the theme and must-use plugins cost your home page (load time, time in hooks, database queries, calls to other servers, scripts and styles, scheduled tasks), and SiteWatcher shows which ones slow the site and why. Only SiteWatcher's own test request is measured, never your visitors. Turn it off under Settings.
* New: SiteWatcher matches your plugin and theme versions against its vulnerability database (built from the public CVE list) and WordPress.org, and reports known vulnerabilities, closed plugins and abandoned plugins with the reason and the fix. No plugin change needed; listed here for completeness.

= 1.1.1 =
* New: translations for French, German, Italian, Japanese, Korean, Portuguese (Brazil), Portuguese (Portugal), Russian and Spanish (Spain).
* New: privacy tools for GDPR. Suggested privacy-policy text, plus WordPress personal-data export and erasure for PhoneixGuard's administrator event references.
* New: plans panel on PhoneixGuard screens while your SiteWatcher workspace has no paid plan.
* New: "Check for messages now" on the Overview screen, and SiteWatcher announcements on the WordPress Dashboard (dismissible).
* Fix: plan prices and the launch offer now match sitewatcher.app ($14.99 per website per year for 2 to 10 websites, 14-day free trial).

= 1.1.0 =
* New: messages from SiteWatcher on the Overview screen (announcements and plan upgrade information), dismissible per user.
* New: file integrity reports which line numbers changed in text files (line numbers only, never content).
* New: read-only database check for injected scripts, changed key settings and new auto-loaded options, scheduled tasks and tables.
* Fix: admin actions (connect, scan, settings and others) did nothing after the PhoneixGuard rename.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.3.3 =
Deletes all local scan data when integrity monitoring is turned off or the site disconnects.

= 1.3.2 =
Shows the current SiteWatcher prices.

= 1.3.1 =
Tells you when scheduled tasks run late and shows how to set up a cron job.

= 1.3.0 =
Shows plugin impact and known vulnerabilities inside WordPress, and measures the right page when the home page redirects.

= 1.2.0 =
Adds a performance self-test that shows which plugins slow your home page.

= 1.1.1 =
Adds nine languages and GDPR privacy tools, and corrects the plan prices shown in the plugin.

= 1.1.0 =
Fixes admin buttons that stopped working after the rename, and adds line-level integrity reports, a database check and SiteWatcher dashboard messages.

= 1.0.0 =
Initial release.
