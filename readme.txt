=== WP Supra - Maintenance & Support Utilities ===
Contributors: pr24ch
Requires at least: 6.2
Tested up to: 7.1
Stable tag: 158
Requires PHP: 8.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

WP Supra is a powerful WordPress management and maintenance tool providing centralized administration, advanced maintenance utilities and smart insights for professional workflows.

== Description ==

[WP Supra](https://wpsupra.com) is a modern WordPress management and maintenance tool designed for agencies, freelancers and advanced site owners.

The plugin serves two purposes:

1. Connector to the WP Supra Management Panel for centralized multi-site administration  
2. Standalone maintenance toolkit with powerful utilities and optimizations

With WP Supra, you can manage multiple WordPress installations efficiently and maintain individual sites with advanced control.

== WP Supra Management Platform ==

- Centralized inventory of connected websites
- Manage updates across multiple sites
- Monitoring integrations
- Cron job integrations
- Free for up to 20 websites
- Aforable price per additional site/month

== Get Started ==

Take your WordPress maintenance to the next level with WP Supra.

🔍 **Book an Audit or Consultation**
Get expert insights into your WordPress setup and identify optimization potential:
[https://wpsupra.com/get-started/](https://wpsupra.com/get-started/)

🧑‍💻 **Create a WP Supra Account**
Start managing multiple websites centrally:
[https://wpsupra.com/sign-up/](https://wpsupra.com/sign-up/)

==Standalone Maintenance Features==

🗒 **Admin Notes**
- Store important maintenance notes and instructions
- Example: "Do not install this plugin"
- Improve team collaboration and documentation

✅ **Best Practices**
- Built-in maintenance guidelines and recommendations
- Helps identify common configuration issues
- Encourages a consistent and professional maintenance workflow

✏️ **Text Overrides**
- Modify or replace text strings globally
- Not limited to translations
- No coding required

🔌 **Integrations**
- Matomo (self-hosted analytics, set up by WP Supra)
- Pulsetic (uptime monitoring, set up by WP Supra)
- Cloudflare (traffic and threat analytics, connected in WP Supra)
- Emailit (email delivery, read by WP Supra)
- All connected services on one statistics page (Dashboard → Analytics & Reports)

🔄 **Update Management**
- Control automatic updates
- Disable WordPress core updates
- Disable individual plugin/theme updates
- Clear overview of update status

📧 **Email Enhancements**
- Change admin email without 2FA confirmation
- Forward selected support emails
- Disable password change notifications
- Pause outgoing emails

⚡ **Cache & Performance Overview**
- Quick cache insights for troubleshooting
- Identify unused performance optimization potential
- Detect areas where caching can be improved

🖼 **Media Management**
- Overview of registered thumbnail sizes
- Manage media trash

🗄 **Database Tools**
- Manage revisions
- Clean up transients
- Table overview with storage usage and entry counts
- Identify unused tables and optimization potential

🔍 **Advanced Database Analysis**
- Meta data analysis with index suggestions
- Autoload optimization recommendations
- Slow query detection

🚧 **Maintenance & Staging**
- Maintenance mode
- Staging actions
- Website mode Live, Dev or Staging, shared with WP Supra

📊 **System Status**
- Maintenance-focused site health insights
- Simplified overview of critical system information
- Highlights relevant issues affecting maintenance and stability

🐞 **Logging & Debugging**
- Enable or disable WordPress debug mode
- Prevent excessive log file growth

If you are looking for regular WordPress maintenance, contact the team at [WP Supra](https://wpsupra.com), [WP Support](https://wp-support.ch) or [WP Support Schweiz](https://wp-support-schweiz.ch). If you are looking for individual support, please contact the team at [Support for WordPress and WooCommerce](https://supportwp.ch).

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/support-wp` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Use the Settings > WP Supra screen to configure the plugin

== Frequently Asked Questions ==

= Is the Matomo API used? =

Not by the plugin itself: WP Supra sets up the Matomo instance and delivers the core metrics shown in the dashboard. The plugin only prints the tracking code.

= Is the Pulsetic API used? =

Not by the plugin itself: WP Supra sets up the Pulsetic monitor and delivers the monitoring data shown in the dashboard.

= Is the Cloudflare API used? =

Not by the plugin itself: the Cloudflare API token is stored in WP Supra, which delivers the traffic figures shown in the dashboard. The plugin only knows the zone.

= Does the plugin send data to external sources? =

Only when the website is connected to WP Supra: the plugin then reads the monitoring and analytics figures from WP Supra and no longer calls the APIs of Matomo, Pulsetic, Cloudflare or Emailit itself. Once a day it sends the names, sizes and row counts of the database tables (no content) and gets back the descriptions of these tables. If Matomo is connected, the tracking code loads from the Matomo instance in the visitors' browser. No data is transmitted without configuration by the administrator.

== Screenshots ==
1. Plugin Settings, Tab Query Analytics

== Changelog ==
* Version 158
	* Novamira: also on multisite (Novamira 2 or newer): activated for the whole network and set up on the main site, Ghost Mode for the whole network; the connected user must be a super admin
	* Novamira: the status shows whether Novamira is network-activated; on multisite the access can be revoked when disconnecting and Novamira can be removed by the panel
	* Cache: the object cache prefers a miss to a stale value: when a change does not reach the server, the cache of the website is discarded (at once if the server still answers, otherwise on the next connect), also for requests that run without the cache
	* Cache: collective entries such as alloptions and notoptions are never overwritten with an outdated copy by concurrent requests (e.g. a just activated plugin shown as inactive)
	* Cache: a value the server refuses (too large, memory full, no permission) only removes that value instead of discarding the whole cache; Redis error replies (NOPERM, OOM, READONLY ...) are detected after every command
	* Cache: a copy of the website with the same wp-config.php (staging) never shares the cache of the original
	* Cache: the stub in wp-content only loads complete plugin files (no broken requests during a plugin update) and is written atomically; it is kept current in the admin as well, e.g. after files were replaced by FTP or a deployment
	* Cache: the connection test also checks add and delete, which some Redis ACL users may not run
	* Hints: no FluentSMTP recommendation any more when no SMTP plugin is active (another SMTP plugin still gets it); the FlyWP plugin is not reported on FlyWP hosting
	* Text changes: much faster when discovery is off (no locale and option lookup for every translated string)
* Version 157
	* Cache: the connection of the object cache is set up in the Object cache tab (button Connection): backend, server, port, user, password, database, TLS and key prefix are tested with a real write and read and only then written to wp-config.php as SUPPORT_WP_CACHE_* constants; an empty password keeps the saved one, the settings can be removed again
	* Cache: works with password protected servers, Redis ACL users and servers that only allow keys with a prefix per website (e.g. FlyWP), Memcached with SASL, unix sockets and Redis over TLS
	* Cache: the object cache only uses its own settings in wp-config.php, without them the local server (localhost, 127.0.0.1, unix socket); the stub in wp-content never contains secrets
	* Cache: the page cache check only reports Cloudflare when it really caches the pages (cf-cache-status HIT, MISS, EXPIRED ...), not when Cloudflare only passes them through (DYNAMIC)
	* Cache: Redis statistics are optional, a restricted Redis user that may not run INFO is still shown as reachable
* Version 156
	* Cache: own lean object cache for Redis or Memcached, switched on and off in the Cache tab: detects the available server with a real write/read test and measures its latency (warning when a busy shared server is slower than the database), writes a small wp-content/object-cache.php (no change to wp-config.php), never overwrites another drop-in, removed when the plugin is deactivated
	* Cache: values are encrypted with AES-256-GCM and key names are HMACs (key derived from AUTH_KEY), so other customers on a shared cache server can neither read nor forge them; if the server fails the site keeps running without persistent cache, flushing only changes the namespace of this website
	* Cache: the Cache page is a tab bar: Check (first, checks OPcache, object cache, page cache and caching plugins right away and suggests a measure for each, with a button where one helps), PHP, Object cache, Page cache
	* Cache: the connection test of Memcached and Redis uses localhost instead of 127.0.0.1 (some hosts only answer on localhost)
	* Statistics: the uptime chart and the uptime events of Pulsetic each use the full width
	* Statistics: the tab bar of the services no longer shrinks to small links while a tab reloads
* Version 155
	* WP Supra: connecting Novamira also turns off the approvals and the held emails of Novamira 2 (Skip approvals): with Ghost Mode nobody sees the AI Activity page, and write access is controlled by the MCP rights in WP Supra
	* Hints: the FlyWP plugin is reported as unwanted (remote management by a third-party service), like MainWP Child or ManageWP Worker
	* Settings: menu rearranged by task: "Notes & Hints" and "Statistics" on top, then Maintenance (updates, plugins, mail, cron job), Performance (cache, database, media, tweaks), Tools and Analysis; the analytics are two entries ("Database analysis", "Request analysis") with their pages as a tab bar, Diagnostics is merged into Analysis; the network settings of a multisite use the same groups
	* Settings: lighter look: icons for the main entries (WordPress dashicons, no extra stylesheet), a slimmer header, a fine line between the sections of a page
	* Settings: Log, Database and Statistics have their pages as a tab bar: Log (Settings, debug.log, PHP & JavaScript errors), Database (Overview, Cleanup, Tables), Statistics (one tab per connected service: Visitors, Availability, Cloudflare, Emails); also in the network settings of a multisite
	* Statistics: the boxes of a row line up with the full-width box above them, the uptime in the circles is rounded to one decimal so it fits
	* Updates installed over the old version (from WP Supra, "Replace current with uploaded", FTP) now also run the update actions: new default settings such as "Disable 404 guessing" (154) were only added after an update through the WordPress updater
	* Storage Usage is now "Files" (under Tools): the file browser comes first, the disk space is shown in one line above it
	* Rewrite repair removed: the webhook for uptime monitors (support-wp/v1/monitoring-rewrite-repair) and its settings are gone, its options are deleted on update; permalinks are rewritten from WP Supra (maintenance flow step "Rewrite permalinks", and after every update run)
* Version 154
	* System Info: new section "Maintenance audit export" downloads everything for a maintenance audit as JSON (software and its sources, signs of modified plugins and themes by file dates, custom code, content and editing activity, WooCommerce, security, performance, storage; load time, SEO and privacy come from the Website Check of WP Supra); "Export with deep checks" also compares core and wordpress.org plugins with their checksums, asks wordpress.org for the plugin status and measures the folder sizes
	* WP Supra: the maintenance audit of the panel is removed (audits are made before a site is taken over, from the export and the Website Check); site/audit only returns the server address for the domain check. The export runs without the rest of the plugin, so it also works through Novamira on sites with an older Support WP
	* Tweaks: new option "Disable 404 guessing" (active by default): WordPress no longer redirects URLs that do not exist to a post or page with a similar slug, a normal 404 is returned instead
	* Option Analytics: always on and lightweight: a small sample of the page loads records which options are read (one database write per sampled page load, the sampling rate adapts to the traffic) instead of logging every option of every page load while switched on; the switch "Enable Option Analytics" and the former data are removed
	* Option Analytics: option priming (active by default): options that are read often but not autoloaded and options that are queried but do not exist are loaded with a single query at the start of each page load instead of one query each; skipped with a persistent object cache; one in ten sampled page loads runs without priming to measure the benefit
	* Option Analytics: weekly analysis with usage rates per context (frontend, admin, AJAX, REST API, cron) and recommendations (missing, rarely used but autoloaded, large autoload, autoloaded transients, total autoload size); autoload values are never changed; new actions "Change mode", "Analyze now" and "Delete collected data"; single sites with WordPress 6.6 or newer, can be switched off with the constant SUPPORT_WP_OPTIONS_OFF
	* Early loader: one mu-plugin (mu-plugins/000-support-wp.php) loads the PHP fatal error capture and the option priming before all other plugins and replaces mu-plugins/000-support-wp-errors.php
	* WP Supra: inventory section "options" (mode, samples, priming lists, benefit, recommendations); the panel can switch the mode, run the analysis and delete the collected data (site/options/settings, site/options/clear)
* Version 153
	* WP Supra: connecting the UpdraftPlus licence works again with UpdraftPlus 2.26.16 and newer (Licence not granted BADAUTH, email address not recognised): the account is handed over and connected like the UpdraftPlus login form does before the add-ons are claimed
* Version 152
	* WP Supra: packages from WP Supra download again on sites with YITH premium plugins (Download failed. Method Not Allowed): Support WP takes over the download after the other download filters, as the YITH updater discards it for packages that are not its own
* Version 151
	* Database: the Action Scheduler cleanup keeps finished actions and log entries 7 days instead of 90 (also for the cleanup of the Action Scheduler itself, default 31 days), counts canceled actions that never ran from their scheduled date and uses GMT for the cut-off
	* WP Supra: maintenance flows can start the Bulk Smush of Smush (Pro) and follow it: an outdated media library scan runs first and starts the bulk smush when it is done
	* WP Supra: the maintenance flow status names the comments of the site (approved, waiting) and whether comments are switched off in the Support WP tweaks, so the panel can switch them off where there are none
	* WP Supra: the admin loopback for premium updates no longer recurses until PHP crashes (HTTP 500) when a plugin asks for the current user while the loopback token is read
	* WP Supra: safe updates recognise WooCommerce.com extensions with an expired subscription in the preflight (license_expired) and skip them instead of failing at the download
	* WP Supra: a failed safe update sends the error code of WordPress or the vendor (e.g. woocommerce_subscription_expired, incompatible_php_required_version), also from the admin loopback, so the panel can tell a missing license or a too old PHP from a real error
* Version 150
	* WP Supra: the panel no longer reads the admin notices on demand (site/admin-notices/refresh removed); they come with the inventory sync, captured by the site itself
	* WP Supra: maintenance flows can install a theme (from the panel or wordpress.org, optionally activated), delete a theme (never the active one or its parent) and remove our access: temporary logins, application passwords named after WP Supra, Novamira or pr24, and email addresses as recipients of Defender reports and notifications
	* WP Supra: the preflight of maintenance flows lists what steps would delete, so the panel lets the person choose: temporary logins, own application passwords, Defender recipients, folders in wp-content and the number of contents per administrator; removing our access only removes the temporary logins, application passwords and Defender recipients the panel names
	* WP Supra: deleting a user in a maintenance flow gives the content to the chosen user; on a multisite the content of every site is reassigned first instead of being deleted with the user
	* WP Supra: options of a maintenance flow can be checked without writing (dry run), the panel shows which options would change
* Version 149
	* WP Supra: maintenance audit of the panel (site/audit, read only): active theme and parent theme with version and author, page builders, number of contents per post type (published and all), multilingual plugin and languages, WooCommerce revenue of the last month and of the last 4 years, IP address and name of the web server
	* System Info: page builders also found when a child theme of Avada, Bricks or Divi is active
* Version 148
	* WP Supra: premium plugins WP Supra holds packages of (WPML, MailPoet Premium, Eventin Pro, WP Rocket) are offered as updates when the panel has a newer version, also where their own update check does not run (e.g. active on one site of a multisite only); the update downloads the package from WP Supra and checks its checksum
	* WP Supra: options of maintenance flows can name WordPress users as placeholders (e.g. the SSO user): {{name}}, {{name.id}}, {{name.email}}, {{name.name}}, {{name.role}} and {{name.defender_recipient}} (recipient of a Defender report)
* Version 147
	* WP Supra: maintenance flows of the panel ("Set up maintenance" / "End maintenance"): preflight (site/blueprint) and steps (site/blueprint/action) for options, memory limits, time zone, comments, permalinks, admin email, the agency admin user, inactive themes, wp-content folders, an UpdraftPlus backup, licences and the WPMU DEV Dashboard login and projects
	* Plugin uninstall: Wordfence is switched to delete its tables and data before it is removed
* Version 146
	* Hints: file managers (e.g. WP File Manager), SMTP plugins other than FluentSMTP (e.g. WP Mail SMTP), SEO plugins other than SmartCrawl Pro (e.g. SEOPress, The SEO Framework) and the Hostinger plugins Preview Domain and Smart Auto Updates (slug with a random suffix) are reported as unwanted; new recommendations for SmartCrawl Pro and FluentSMTP
	* Hints: while another plugin of the group is active (e.g. Breeze or LiteSpeed Cache instead of WP Rocket), its hint says which plugin would be recommended and the recommendation hint stays quiet, so one suppression is enough
	* Hints: new hint when WooCommerce High-Performance Order Storage (HPOS) is not enabled
	* Query Analytics (meta): no longer recommends an index on meta_key alone (WordPress creates it), and the meta_key + meta_value index only once
	* Tweaks: new option (on by default) hides the Jetpack Scan threat notice in the admin bar and the threat count in the menu for all users; scans and alert emails are not affected
* Version 145
	* WP Defender: works around Defender's scan timer, which treats seconds as milliseconds so a scan step never pauses and the host kills it; a scan that stops making progress is resumed from its checkpoint and only cancelled after three resumes without progress or after 24 hours
* Version 144
	* Matomo without WP Supra: on multisite host and access token are set once in the network settings (Tools > Matomo), each website keeps its Matomo ID under Maintenance > Tweaks; on a single site host, token and ID are set there. The token is stored encrypted, the statistics are read from Matomo directly and only when the URL of the ID in Matomo matches the website
* Version 143
	* Multisite: the WP Supra connection belongs to the network and is stored on the main site, so the network admin shows it under every domain of the network; only a super admin can connect a network
* Version 142
	* Defender scans that hang for more than 12 hours are cancelled, so Defender starts its scheduled scan again; the running scan and the cancelled ones are sent to WP Supra
* Version 141
	* The database backup of safe updates leaves out the tables WP Supra names (skip_tables in site/backup/db/export-start, e.g. search indexes and logs); a restore keeps them as they are
	* The database tables are sent to WP Supra once a day, signed with the site secret, and only the definitions of these tables come back; the public table directory is no longer used
* Version 140
	* Safe updates swap the files of a plugin like the update in the admin does and leave it active; a theme or plugin that needs it no longer breaks the site during the update
	* site/updates/reactivate is removed
	* Safe updates ask the update servers only once (preflight): the items of a run keep the offered updates, and WP-Cron asks again after the run
	* The random content page of the safe update checks is a post or a page only
* Version 139
	* Safe updates with a check token put the site into maintenance mode (.maintenance) from the first item until finalize; the page checks and requests of the panel still get through
	* PHP and JavaScript errors caused by the page checks of a safe update run are counted separately (check_count in site/errors)
	* Maintenance mode answers with status 503 and Retry-After, so page caches and search engines do not keep the maintenance page
* Version 138
	* Premium plugins and themes (e.g. Elementor Pro, MailPoet Premium, Media Cleaner Pro, YayMail Pro) are checked and updated in the admin of the site, where they register their updaters (loopback to admin-ajax.php as the user who connected WP Supra)
	* Their offered updates are remembered and no longer dropped by update checks outside the admin (WP-Cron, REST), so the inventory and safe updates see them
	* New preflight check: whether the admin of the site can be reached
	* New site/updraftplus/schedule: sets the start times of the scheduled UpdraftPlus backups (database daily, files monthly on a given day), so the panel can spread the backups of all websites; site/updraftplus reports the start times and the next scheduled runs
* Version 137
	* Safe updates install the newest version WordPress offers; the preflight asks the update servers first and lists all offered updates
	* WP Supra is told about installed plugins and themes, deleted themes and newly offered updates
	* No inventory pushes while a safe update run holds the lock; the changed items are pushed once after the run
	* WP Supra is told about changed administrators, the FluentSMTP settings and sender addresses, and the hints (after plugin, note, Defender, mode and setting changes) without waiting for the next sync
	* A successful safe update run no longer replaces the plugin snapshot taken in the admin
	* Hints: unwanted caching, image optimization and security plugins are reported, each in its own hint that can be suppressed on its own; remote management tools too (BlogVault, InstaWP Connect and Watchful added)
	* Hints: unwanted plugins are reported as soon as they are installed, not only when active (temporary plugins, SEO, migration); Rank Math Pro and Yoast Premium are included
	* Hints: FluentSMTP warns when the fallback connection has the sender of WooCommerce, the admin email or the WordPress default sender (their emails would always go through the fallback)
* Version 136
	* UpdraftPlus Premium can be set up from WP Supra on multisite networks too (network-wide, by a super admin)
	* Plugins installed from WP Supra can be activated for the whole network
* Version 135
	* The database backup of safe updates pages fast through tables without a primary key that have a unique index (e.g. large event tables)
* Version 134
	* Matomo and Pulsetic are connected with the website address without the language directory of WPML & co. (e.g. /de)
	* New hints for unwanted plugins (WP phpMyAdmin, remote management, Simple History, Better Search Replace and others)
	* HappyFiles is recommended instead of other media folder plugins (FileBird, Folders and others)
	* New hints for the WP Defender firewall alert and a website address without https
	* UpdraftPlus Premium can be set up from WP Supra with the WP Supra backup storage
	* The error reporting script is printed minified
* Version 133
	* Hints are no longer hidden in the modes "Development" and "Staging"
	* UpdraftPlus is recommended again on multisite networks
	* New hints for the plugins WP Crontrol, PHP Version and Jetpack Protect
* Version 132
	* Changes to the error reporting feature
	* Changes to the change environment feature
* Version 131
	* The plugin remembers the URL it was connected under: a moved website or a copy (e.g. staging) sends nothing to WP Supra until the new URL is taken over there
	* The Connect tab shows when the website runs under another URL than in WP Supra; disconnecting a copy leaves the original website connected
* Version 130
	* Website mode Live, Dev or Staging on the tab "Staging & Development", shared with WP Supra (the newer change wins)
	* Switching the mode can discourage search engines, simulate emails, set WP_ENVIRONMENT_TYPE, the admin color scheme and activate UpdraftPlus again
	* DEV and STAGING badge in the admin bar; no Matomo tracking on dev and staging websites
	* New hints: search engines blocked on a live website, visible on a dev or staging website, WP_ENVIRONMENT_TYPE not production on a live website
	* Hints that are normal while building a website are hidden on the tab in dev and staging mode
	* The staging tasks set the mode to Staging
* Version 129
	* Safe updates from WP Supra: lock, preflight, database export and restore, item backups and rollback
	* WordPress auto-updates pause while WP Supra updates the site; a rescue plugin keeps the update routes working
	* Pages for the checks before and after an update: home, a random content page, WooCommerce product, cart and checkout
	* Clearing caches of common cache plugins and re-saving permalinks after updates
* Version 128
	* New hint when debug mode displays errors to visitors or writes them to the log
	* Hints for WordPress.com and Pressable: Jetpack instead of VaultPress, Jetpack Boost on Pressable only
	* Fixed links to WP Defender settings after the new Defender version
	* The folder duplicator-backups is detected as a leftover folder
	* Removed the Development tag from the WP Supra connection
	* Fixed the Unknown tag in the system info
* Version 127
	* Added a hint showing XML RPC is needed by certain plugins
	* Made the hint regarding incorrect URLs for Matomo or Pulsetic more robust
	* Allow installation via API from selected sources
* Version 126
	* Matomo, Pulsetic and Cloudflare are connected in WP Supra only, the plugin no longer stores any API token (existing tokens are removed)
	* New Emailit integration: email delivery and DNS state of the sending domains on the statistics page
	* New statistics page with the figures of all connected services (Dashboard → Analytics & Reports and the Statistics tab)
	* Removed the Cron-Job.org and Hexowatch integrations including their hints, stored data is deleted once
	* Removed the Cloudflare attack check and its email notification
	* The cron job settings have their own tab and refer to the WP Supra cron
	* The JWT encryption key is added to wp-config.php automatically when connecting to WP Supra
	* New API endpoints for the hosting provider (Pressable, WordPress.com) and the FluentSMTP mail setup
* Version 125
	* Fixed redirect issues in API requests from www to non-www and vice versa
* Version 124
	* Taking into account different hosting environments and providing appropriate hints
* Version 123
	* Release the remaining routes from our namespace in case the rest have been completely disabled
* Version 122
	* Fixed an error message in the hints for WP-Rocket
    * Fixed an error message in the hints for users
    * The Novamira connector was not fully activated
* Version 121
	* The inventory reports whether the site is a multisite network
* Version 120
	* The WP Supra panel can run the cron job and sets DISABLE_WP_CRON in wp-config.php
* Version 119
	* Hints has been redesigned and now provides information to the inventory as an API endpoint
* Version 118
	* Requests to a site without connection return the error code not_connected
* Version 117
	* Send Defender findings and diagnostic data to the Supra Panel
	Allow disconnecting and deleting Novamira connections directly from the Supra Panel
	Display constants that need to be added to wp-config.php when the file is read-only, allowing manual configuration by the user
* Version 116
	* Data minimization practices are applied
* Version 115
	* Removed memory limit warnings for Pressable and WordPress.com sites.
	* Fallback SMTP connection warnings are now displayed only when WooCommerce is installed.
	* Improved the robustness and reliability of SSO authentication.
* Version 114
	* Prevent 2FA from blocking SSO
* Version 113
	* Novamira Endpoint for the remote installation of Novamira Pro
* Version 112
	* Inventory API endpoint and dedicated endpoints for specific information
* Version 111
	* New hint regarding WP Defender
	* Language files updated
* Version 110
	* Added file management functionality, including upload, edit, and delete capabilities
	* Implemented security hardening and general security improvements
* Version 109
	* Added support for creating, updating, and deleting database entries.
	* Added a helpful hint when no email address is configured.
	* Automatically generates FluentSMTP API keys upon plugin activation.
* Version 108
	* Fixed Matomo.js data logging issues
	* Enhanced batch cleanup for orphaned metadata with a progress bar
	* Fixed KPI display issues in the Cloudflare widget
	* Fixed Notice Hider to properly hide notices on WooCommerce pages
	* Improved tab section ordering for better usability
	* Added new translations and updated existing language files
* Version 107
	* Added Temporary Login: create a dedicated, temporary administrator account with its own auto-login link (3/5/7/14 days validity, extendable, revocable, cleaned up automatically after expiry)
	* Extended compact notes to additional areas and improved note display
	* Improved update-related entries with direct note display and slug on hover
	* Added API Analytics for tracking outgoing HTTP requests
	* Added API Analytics for tracking internal REST API requests, including WooCommerce's REST API
	* Added detection of users hidden from the WordPress admin user list
	* Added option to bulk delete cronjobs and database tables
	* Added option to view content of database tables
	* Added option to redirect attachment pages to their media files
	* Added option to hide admin notices by matching their text (contains, begins with, or equals), optionally restricted to a specific admin page, with an additional network-wide option for Multisite
	* Added option to disable author pages
	* Added "Resolve" and "Hide" buttons to every hint, right-aligned like the Notes & Hints list; Hide opens the Add note modal with the matching suppress option pre-selected so any hint can now be muted
	* Added tweak relevant search
	* Added clean orphan data from database
	* Added configurable Action Scheduler queue tuning (batch size, concurrent batches, time limit)
	* Added a hint warning when the server lacks the PHP extensions needed for UpdraftPlus remote (S)FTP backups
	* Added a debug.log analysis table that groups errors by type, file and message, with search, filter and sorting
	* Added detection of edge/HTTP caches (Cloudflare, Kinsta, LiteSpeed Cache, SiteGround, Varnish, WP Engine, and a generic reverse-proxy fallback)
	* Added CPU (model, core count, load average) and disk space information to the Info tab
	* Added an automatic plugin file integrity check every 6 hours, with an optional email notification when a plugin is deactivated as a result
	* Added an option to reassign a Temporary Login account's content to its creator or another admin during cleanup
	* Added Cloudflare integration: link a zone via API token, view traffic/threat analytics, and auto-calibrate the attack-detection threshold
	* Added support for a comma-separated list of allowed IP addresses in Maintenance mode
	* Added a "Plugins with unknown update status" overview flagging plugins that use their own update mechanism instead of WordPress.org
	* Added detection of WordPress.com and Pressable hosting
	* Added plugin snapshot: remembers the active/inactive state of all plugins so the plugins overview can flag anything that changed since it was taken
	* Added option to disable all plugin updates or all theme updates at once
	* Added option to reinstall a plugin: re-downloads the currently installed version from WordPress.org and overwrites its files (e.g. to fix missing or corrupted files)
	* Reorganized the Cache overview into PHP-, shared-, WordPress-, HTTP- and plugin-level sections, with options to flush the object cache and reset OPcache
	* Reorganized the settings menu: Maintenance Mode, Rewrite Rules Repair and Staging Detection moved from Tweaks into their own dedicated sections; added explanatory info texts to several settings tabs
	* Fixed a conflict when the Matomo tracking code was integrated multiple times
* Version 106
	* Display notes on the dashboard in a more compact, single-line format with hover icons for details
* Version 105
	* Improved user experience by replacing full page reloads with inline AJAX modals for all settings dialogs and confirmation actions
	* Added a new storage usage diagnostic
	* Reorganized menu items and introduced dropdown navigation
	* Fixed two potential SQL injection vulnerabilities.
	* Added developer notes regarding a low-risk IP spoofing scenario
	* Introduced the Major Plugins feature
	* Added new hints in the "Notes & Hints" section for major plugins, disabled plugin updates, and disabled theme updates.
	* Added new api endpoints
* Version 104
	* Monitoring system rewritten to centralize all connections through the WordPress plugin, preventing multiple instances and improving stability.
* Version 103
	* update endpoints and remove unused code
* Version 102
	* More robust connection handling for the WP Supra Panel, improving overall stability and reliability.
	* Enhanced error handling and automatic reconnection mechanisms to better recover from temporary connection issues.
* Version 101
	* Added a notice when WP Defender Audit Log is disabled.
* Version 100
	* Fixed incorrect WooCommerce memory limit recommendations being displayed
	* Added support for Multisite notes and hint suppression
* Version 99
	* Fixed WPMU DEV Hub SSO status detection for installations storing the setting as a boolean instead of an integer.
	* Added a notice when WP Defender Login Protection is disabled.
	* Added a notice when WP Defender 404 Lockout is disabled.
* Version 1-98
	* Corrections and Enhancements

== Upgrade Notice ==

1. Upload the plugin files to the `/wp-content/plugins/support-wp` directory, or install the latest release of the plugin through the WordPress plugins screen directly.