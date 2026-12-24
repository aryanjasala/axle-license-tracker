# Reference

## Classifying a component

Every installed plugin and theme is a component, with an id such as `plugin:folder/file.php` or `theme:folder`. Detection goes from the cheapest signal to the most expensive:

1. A plugin the active theme registers with TGM Plugin Activation from a local zip: **bundled**. It only gets updates when the theme ships a new zip.
2. WordPress.org answers for it in the `update_plugins` or `update_themes` site transient: **directory**. No license needed, no row in the premium list.
3. A license reader (adapter) recognises it: **premium**.
4. An `Update URI` header that is not WordPress.org: **premium**, with that host as the source.
5. An entry in the update transient that did not come from WordPress.org, so a vendor updater answers for it: **premium**.
6. An updater or licensing SDK in its code: **premium**. The scan reads PHP files only, never runs them, up to 3 folders deep and 512 KB per file. Signatures live in `data/signatures.json`: Freemius, EDD Software Licensing, Plugin Update Checker, WooCommerce API Manager, StellarWP Uplink, SureCart Licensing, Appsero, Brainstorm Force, and TGM Plugin Activation (which marks a component that bundles others).
7. A known vendor by folder name or author URL, from `data/vendors.json`: **premium**.
8. None of these after WordPress checked for updates and the scan ran: **custom** code, probably bespoke. Before that: **unknown**.

The scan runs in the background, 5 components per cron run, and is cached per component version, so a plugin is scanned again only after it changes. "Check again" and `wp axle-license-tracker scan` run it for up to 20 seconds first.

## License state

A built-in adapter reads what each vendor already stores. No vendor code runs and no request goes out.

| Adapter | Reads | Gives |
| --- | --- | --- |
| Freemius | `fs_accounts`: the install's `license_id`, licenses in `all_licenses`, `file_slug_map` | state, expiry or lifetime, seats, fingerprint of `secret_key` |
| EDD Software Licensing | `{prefix}_license_key` and `{prefix}_license_status` (a word or the whole response), the updater's `edd_sl_` version cache | state, expiry, newest version, seats |
| WooCommerce.com | the `Woo` header, `woocommerce_helper_data` (connection) and the `_woocommerce_helper_subscriptions` transient | state, expiry or lifetime, auto-renew, seats |
| Elementor Pro | `elementor_pro_license_key`, `_elementor_pro_license_v2_data` and its fallback | state, expiry, when it was checked, stale cache |
| ACF PRO | `acf_pro_license` (read with a pattern, never unserialized) or `ACF_PRO_LICENSE`, `acf_pro_license_status` | state, expiry or lifetime |
| Gravity Forms | `rg_gforms_key` (an md5) or `GF_LICENSE_KEY`, `gform_version_info` | state, expiry, newest version, when it was checked |
| Envato Market | `envato_market` token | whether a token is there; Envato purchases do not expire |
| Yoast SEO add-ons | the `wpseo_site_information` transient, matched by the add-on's main file | state, expiry, newest version, renewal link |
| WPForms | `wpforms_license` (`type` and the error flags) or `WPFORMS_LICENSE_KEY` | state, plan, key fingerprint. No date is stored |
| WP Rocket | the `wp_rocket_customer_data` and `wp_rocket_licence_rejected` transients, `consumer_key` in `wp_rocket_settings` or `WP_ROCKET_KEY` | state, expiry, renews by itself, key fingerprint |
| Brainstorm Force (Astra Pro and others) | `brainstrom_products`, matched by plugin file or theme folder | state, key fingerprint. No date is stored |

The Yoast SEO, WPForms, WP Rocket and Brainstorm Force formats were read from each vendor's public source (Yoast SEO 29.2, WPForms Lite 2.0.6, WP Rocket 3.24.5, bsf-core 1.29.11) and tested with stored values in those shapes, not with paid copies.

- A value in a shape the reader does not know reads as unknown with "Could not read: this version stores its license in a new way", and `axle_license_tracker_reading_unreadable` fires. No date is guessed.
- Yoast SEO and WP Rocket keep their answer for one day. The plugin saves the last good reading in the license record. When the answer is gone, that reading shows with its age. It never counts as expired just because the answer is gone, and a date that has passed since reads as unknown.
- A vendor's own expired or invalid flag wins over a date, including one entered by hand, and the row says that they disagree.
- Yoast rows with the same renewal link and expiry belong to one subscription. A cost entered on one counts once in the totals and the forecast, unless a different cost is entered on another.
- On multisite, Brainstorm Force licenses activated in network admin are read from the main site.

The list shows "Read from Yoast SEO" under a license read this way, and "Typed by Mia" next to a renewal date a person entered.

The EDD prefix is the folder name with underscores (`my-addon` reads `my_addon_license_key`), then the folder name as is, then the main file's name.

States: `valid`, `expiring` (a valid or unknown license whose renewal date is within the largest reminder day, 30 by default), `expired`, `invalid` (deactivated, wrong site, refunded, cancelled), `missing` (wants a key, none stored), `unknown` (no reader, or nothing readable) and `not-applicable` (directory, custom and bundled components). A stored "valid" whose expiry date has passed counts as expired.

Each row says how old its state is: "as of 3 days ago" when the vendor stored when it checked, "first read 3 days ago" when it did not, and "vendor cache expired" when the vendor's own cache ran out.

## Update risk

For premium and bundled components, whatever the license says:

| Risk | When |
| --- | --- |
| `blocked` | WordPress offers a newer version, but the update entry has no package to download |
| `at-risk` | The vendor's own cached data knows a newer version WordPress is not offering; the updater has not answered for 30 days (`axle_license_tracker_silent_days`); or a vulnerability flag came in through `axle_license_tracker_vulnerability_flags` |
| `watch` | The installed version has not changed for 180 days (`axle_license_tracker_stale_version_days`), a weak signal; or a bundled plugin |
| `ok` | None of these |

"Has not answered" is measured: every time WordPress saves the update transient, the plugin notes which components a vendor updater answered for.

## Details entered by hand

Vendor, plan, bought from, owner, owner email, renewal date, billing cycle (yearly, monthly, lifetime, one-off), cost and currency, auto-renew, seats bought, where the license is managed, account email, invoice link and notes. "Bought from" is vendor, Envato, reseller or GPL club. The last two get a warning, since those builds usually have no official updates.

What you enter wins over what was detected, and the list marks it "set by hand", or "Typed by" and the person's name for a renewal date. Costs are stored as whole numbers in minor units (19900 for 199.00 USD), never as floats. The yearly cost tile adds monthly costs times 12 and yearly costs per currency; lifetime and one-off costs are left out. Currencies are never converted.

## Reminders

A daily cron event (`axle_license_tracker_daily`) checks every tracked component again, then sends:

- a reminder before a renewal date, at 30, 14, 7 and 1 days by default (Plugins > Licenses > Settings, or `axle_license_tracker_reminder_days`). A date 7 days out gets the 7-day reminder only, not the 30 and 14 ones as well. Monthly licenses use only the days under 28 (`axle_license_tracker_cycle_reminder_days`). An empty list sends no renewal reminders.
- an alert when a license is expired, or its updates are blocked or at risk (on by default). Each problem alerts once while it lasts; when it ends and later comes back, that is a new alert. A new vulnerability flag on a license that is already at risk gets its own alert.
- an email when a license goes from expired to valid and the site is behind a newer version (with the alerts)
- a monthly digest of every license (off by default)

Each person gets their own email: the site admin (unless "Send to the site admin" is off), the extra addresses in the settings and the license's owner email, so nobody sees the other addresses.

A renewal date entered by hand that has passed moves on by a cycle (a year, or a month) when the license renews by itself, so the reminders follow the next date. When it does not renew by itself and no reader knows the vendor, the license counts as expired. When a reader says the license is valid, the vendor wins and the screen asks for a new date.

Dates in emails and notices use the site's date format (Settings > General), and "today" is the site's time zone, so a renewal near midnight lands in the same month in the reminders and the forecast.

## Updates around a renewal

Two moments where a license and an update meet. Neither asks a vendor anything: it reads the update data WordPress already holds and the stored license state.

- **Before the date.** The 14, 7 and 1 day reminders add "Gravity Forms 2.9.4 is available now and will not be after 23 November 2026: rehearse it, then update." when the update has a download link and the stored license state is not expired, invalid or missing. The 30 day reminder does not, because the date is still far away (`axle_license_tracker_last_chance_days`).
- **After a renewal.** When a license changes from expired to valid and the installed version is behind the newest one the update data or the vendor's cache names, a notice on Plugins > Licenses and one email say "Renewed. Rehearse the jump from 2.6.1 to 2.9.4 first." The email goes out once per newest version (with the alerts setting). The notice shows on the plugin's own screen only. It can be dismissed (the close button and the Dismiss link both remember it) and goes away when the site is up to date.

### Mark as renewed

A row action on Plugins > Licenses, a button on Edit details, and `wp axle-license-tracker renewed <component> [--undo]`. It is offered for a yearly or monthly license whose renewal date entered by hand is within the reminder window or has passed, and for a license the site sees as expired, invalid or with an update blocked.

- A renewal date entered by hand moves on by one cycle, counted from the date as entered (a monthly date on the 31st stays on the last day of shorter months). A detected date does not move.
- The notice that follows has an Undo link. Undo puts the date back, unless it was changed since, and an Undo link from an earlier mark does nothing.
- The mark is kept as `_axle_license_marked_renewed`: when, who, the date before and after, and the state at the time.

### Renewed, but the site did not notice

When a license was marked as renewed more than two days ago (`axle_license_tracker_unnoticed_days`) and the site still sees it as expired or invalid, or its update as blocked, the Licenses screen shows a warning notice (only there), the row says "Renewed, but the site has not noticed", the Plugins screen adds a link under the blocked update, and one alert email goes out. The notice can be dismissed; when the site shows the renewal, the mark is closed.

It says why, from what the site already holds, without asking the vendor:

- The vendor stored the license status before the renewal and has not checked it since.
- The vendor checked after the renewal and still says expired: the renewal may be on another key or account, with the last four characters of the key on the site.
- The vendor does not store when it checked, so the status may be old.
- For a blocked update: WordPress last checked for updates before the renewal (use Check again), or it checked since and the vendor still offers the update without a download.

The fix names the vendor's own screen that reads the license again (Elementor's License screen, Gravity Forms settings, ACF Updates, the Freemius Account screen, WooCommerce My subscriptions, an EDD plugin's license screen), and the notice links to it.

The link follows the person: with Update Rehearsal active, on the main site, and the person allowed to use it (its `update_rehearsal_capability`), it opens `tools.php?page=update-rehearsal&kind=update&plugin=<file>`. Otherwise people who can update plugins get a plain update link, and everyone else gets none. Emails are sent one per person for this reason; a recipient with no account gets the text and no link. Themes always get the plain link.

On Plugins, the update row of a plugin with no download link says why: "Blocked: the Elementor Pro license expired on 3 October." People who manage licenses also see a Renew link (the account link, else the vendor's license page) and the owner. The Themes screen and the network themes screen say the same.

Each reminder goes out once per component, date and reminder day, and each alert once until the state changes. That is kept in the component's record, so a second cron run or a cron hiccup sends nothing twice. Reminders go to the site admin email, the extra recipients in the settings and the license's owner email. Ignored components get none.

## The hub: every site's licenses on one screen

Any site with the plugin can be a hub. It is off by default: turn it on under Plugins > Licenses > Settings, on the Sites tab, or with `wp axle-license-tracker hub enable`. Then add each site you look after:

1. On the other site, install Axle License Tracker and create a user with the **License reporter** role.
2. Create an application password for that user (Users > Profile).
3. On the hub, open Plugins > Licenses > Sites > Add a site, or run `echo "<password>" | wp axle-license-tracker hub add https://client.example.com --username=reporter --password-stdin`.

The hub fetches `axle-license-tracker/v1/report` of each site: one `GET` per site, nothing else, so it never changes anything on a remote site. A cron event (`axle_license_tracker_hub_sync`) runs every hour and syncs the sites that are due, 5 at a time. A good site is fetched again after a day plus a delay of its own (up to 6 hours, from its id) so sites are not all fetched in the same minute. A site that fails is tried again after 1 hour, then 2, 4, 8 and at most 24 hours. "Sync all sites now" and `hub sync --all` fetch on demand.

The Sites tab shows: sites and whether each could be reached (with the reason and what to do), every license across all sites with filters and search, "expired or renewing in 30 days", yearly and monthly cost per vendor and per currency (never converted), and the same key on several sites. This site is included next to the others.

**Duplicate keys.** Keys are compared by fingerprint, never by the key. A key on more than one site is listed with its sites. When a reader knows how many sites the plan allows (the `seats` it reports or you entered), a key on more sites than that is marked over its limit. When it does not, the screen only says "On 6 sites".

**Credentials.** The application password is encrypted with AES-256-GCM using a key derived from the site's salts (and, when defined, the `AXLE_LICENSE_TRACKER_HUB_KEY` constant in wp-config.php). It is never shown again, never printed back into the form, never in the report, an export, WP-CLI output or the REST API, and it is deleted with the site. If the salts change, the saved password cannot be read any more: remove the site and add it again.

**What a request can reach.** Only https addresses, with no user name or password in them, and no loopback, private or reserved addresses (checked when you add a site and again when the request is made, with core's own safe request). Every request goes through `wp_safe_remote_get()`, waits 15 seconds, follows no redirects and reads at most 1 MB. Use the `axle_license_tracker_hub_allow_private` filter to allow http and private addresses for local testing only; it lets core's safe request accept that one address while the hub fetches it.

**What is kept from a report.** Only known fields, each cleaned and cut to length: product, version, vendor, license state, update risk, renewal date, billing cycle, cost, currency, seats and key fingerprint, up to 500 components per site. Owner names and emails are not kept.

## Costs for the next 12 months

Plugins > Licenses > Costs adds up the renewals of the next 12 months from the renewal dates, costs and currencies you entered (or that a reader found), per month, per vendor and per currency. A yearly license counts in the month it renews. A monthly one counts every month from its date. A date in the past is rolled forward only for a license that renews by itself and has not expired; otherwise the license is listed under "Needs a renewal date". One-off and lifetime costs, and licenses with no cost, are listed apart and are not in the totals, so nothing is hidden. With the hub on, "All sites in the hub" adds the other sites. **Download CSV** (or `wp axle-license-tracker costs --format=csv`) has one line per charge, then the items left out, with a `kind` column.

## The calendar feed

Off by default. On the Costs tab, "Turn on the calendar feed" makes a private link such as `https://example.com/?axle-license-tracker-ics=<40 random characters>` that Google Calendar, Apple Calendar or Outlook can subscribe to. Each renewal is an all-day event with the product, vendor, cost and site, and a reminder 7 days before (`axle_license_tracker_feed_alarm_days`). An event never carries a license key, a fingerprint, an email address or a link into wp-admin. With the hub on, the feed can include the other sites' renewals. The link is a secret: anyone who has it can read your renewal dates and costs. "Make a new link" stops the old one at once, and turning the feed off forgets it. A wrong or old token gets a plain 404. From the command line: `wp axle-license-tracker feed status|enable|disable|regenerate`.

## Copies of the site

The first time a key is seen, the site's address (host and path, without `www.`) is stored with the key's fingerprint. When the same fingerprint is read on another address, the license is flagged as a copy: the row on Plugins > Licenses says "Copy of example.com", the edit screen shows a card with the steps that suit the vendor, and a dismissible notice appears on the plugin's own screen. A site that says it is `staging`, `development` or `local` (through `AxleUi::environment_type()`, so Axle Staging Guard's answer counts) is flagged too, with no origin. A new key on a new address is not a copy: the record starts again there.

**This is the real address** (or `wp axle-license-tracker copies --accept`) moves every record to the current address, for a site whose domain really changed. A check at the start of every wp-admin request, before a vendor's own checks, fires `axle_license_tracker_copy_detected` when the address differs from the recorded one.

The steps cover Elementor Pro, WP Rocket, ACF PRO and Gravity Forms, and one general set. They are plain advice: nothing is changed, and no vendor is asked. With Axle Staging Guard active the card links to it, where the HTTP guard and its Undo live.

## Key history

The options where vendors store a key are watched (`elementor_pro_license_key` and `acf_pro_license` are built in; add more with `axle_license_tracker_key_options`). Each add, update or delete is recorded as one entry: when, who (a user, WP-CLI, a scheduled task or not known), and the fingerprint before and after. A key set by a constant has no option to watch, so a different fingerprint on a detection run is recorded as "detected", with no person. Only fingerprints are stored. The edit screen shows the newest entries first, with the vendor account email saved with the details, so it is clear whose key it is. The newest 20 entries are kept per license. On the hub, a key that only one site uses, while at least two other sites of the same product share one key, is listed under "A key on one site only".

## Still worth renewing?

The edit screen and every renewal reminder say whether the product is still used:

- Active or not, and since when. The date is recorded as the plugin is activated or deactivated. A date first seen by a check says "first seen so".
- How many published, scheduled and private posts hold one of its shortcodes or blocks. These are the ones registered by code inside the plugin's own folder, read while it is active and kept with the record, so they are known after it is switched off. It is one counted query. A shortcode matches only when a space, `]` or `/` follows its name and a block only when a space follows, so `[form` does not match `[formidable`. The daily run counts in the background and keeps the number for 36 hours, so the edit screen and the reminder find it ready. It is cached for 12 hours per version.
- The renewal cost.

A plugin with no shortcode or block, such as a caching plugin, says its use cannot be seen in the content. So does a plugin that keeps its data in fields, forms or settings (ACF PRO, Elementor Pro, Gravity Forms and similar; the list has a filter): it is never called unused for lack of a shortcode in a post, and its reminder does not suggest letting it lapse. Shortcodes seen in one version stay in the saved map until the plugin is updated, so a plugin that registers them on the front end only does not flip the verdict between screens. Settings changes are not tracked. **Let it lapse** (or `wp axle-license-tracker usage <component> --lapse`) ignores the license with a note, so no more reminders come and it leaves the totals. The notice has Undo. A license that is ignored already is left alone, and Undo (or `--undo`) only reverses a "Let it lapse", so an ignore you set on purpose keeps its note and stays.

## Before an upgrade

**Plugins > Licenses > Upgrade** (or `wp axle-license-tracker upgrade --php=8.4 --wp=7.2 --format=csv`) answers one question before you raise PHP or WordPress: which premium plugins cannot be updated because their license lapsed, and which of those look unable to run on the new version. Nothing is run and nothing is sent anywhere.

A premium plugin is **stuck** when its license is expired or not valid, or when WordPress offers a newer version but this site cannot download it. For each one the check reads:

- what the plugin declares: `Requires PHP`, `Requires at least` and `Tested up to`, from the vendor's update data when it has them and else from the plugin header;
- a token scan of its PHP files (up to 3 folders deep, 512 KB a file, the same limits as the fingerprint scan, 15 seconds in all) for functions and syntax the target PHP removed or deprecated, such as `create_function()`, `each()`, `mysql_*` and string offsets with curly braces. A plugin not read in time shows as not read yet and is read when you reload. Results are cached for a day per plugin version and target.

The verdict is **Can be updated** (a valid license), **Stuck, nothing found**, or **Stuck and not ready** (stuck, with a declared requirement the target does not meet or removed code). That last list is the one to act on first. The code check finds signs, not proof: it cannot see problems that only show at run time. The CSV holds the plugin, version, license state, what it declares, the verdict, the problems and the kept version if there is one. The tab needs the same capability as the rest of the screen.

## Ask the owner

An agency emails a client "renew this for 59 dollars?", the answer takes three weeks, and the renewal passes. This sends the question itself and keeps the answer.

Turn it on per license on its edit screen (or `wp axle-license-tracker ask <component> --on`). It needs the owner email of the license. In the last 30 days before the renewal, the daily run emails the owner once for that renewal date. The email names the product, the date and the cost, and holds a private link.

The link opens a page with the product name, the renewal date and the cost, and two buttons: **Renew it** and **Let it lapse**. Opening the link changes nothing. The answer needs a button press, which is a POST, so a mail scanner that fetches every link cannot answer for the client.

- The link holds the record id and 32 random characters. Only a hash of them is stored, with an expiry (the renewal date plus 3 days).
- It works once. After the answer, or after it expires, the page says the link does not work, the same words for every failure.
- **Renew it** records the answer and nothing else. **Let it lapse** records it and ignores the license with a note, the same as the button on the edit screen, so a person can undo it there.
- The edit screen shows the answer and when it came, with a button to clear it. Renewal reminders for that renewal date stop once it is answered.
- The page and the endpoint (`admin-post.php?action=axle_license_tracker_answer`, open to people who are not signed in) never touch a license key, the vendor or any other record.

## Keeping the update the license paid for

Opt in per plugin on its edit screen (or `wp axle-license-tracker keep <component> --on`). During the daily run, and only from cron or WP-CLI, a plugin that is opted in, not ignored, has a newer version the stored license can download, and renews or expires within 30 days gets its package saved:

1. The package address is the one the vendor's updater already put in the update data, downloaded with core's `download_url()`.
2. The zip must open, hold no unsafe paths, be under the size limit, and its main file's `Version` header must be the version the vendor offered.
3. It is stored in `uploads/axle-license-tracker/<random>/<random>.zip` with deny files for Apache and IIS and an index file. The random names are what protects it on a server that ignores those files. It is only served through admin-post, for people with `update_plugins`, with a nonce.
4. A new version replaces the old one. All kept packages together stay under a disk budget.

**Install the kept version** runs core's plugin upgrader on a copy of the zip, after checking its checksum and header again. Rehearse the update first if you can. Only plugins are kept, not themes. Nothing is kept without the opt-in, and turning it off deletes the file. So does deleting the plugin, and the daily run removes the packages of plugins that are no longer installed, so they stop counting against the disk budget. The daily run does not download anything itself: it queues one single event (`axle_license_tracker_keep_job`) for each package that is due, at most 3 per run, so a slow vendor cannot hold up the reminder emails. A failed try is remembered with the plugin's record (`_axle_license_keep_tried`), and the next try waits 1 day, then 3, then 7.

## Hooks

### Filters

| Filter | Arguments | What it changes |
| --- | --- | --- |
| `axle_license_tracker_capability` | `( string $capability )` | Who sees Plugins > Licenses and changes details. Default `manage_options` |
| `axle_license_tracker_report_capability` | `( string $capability )` | Who may read `axle-license-tracker/v1/report`. Default `axle_license_tracker_read_report` |
| `axle_license_tracker_adapters` | `( Adapter[] $adapters )` | License readers, most specific first. Add your own (example below) |
| `axle_license_tracker_signatures` | `( array $signatures )` | Code signatures for the scan: `id`, `label`, and `path` or `pattern` (a regular expression) |
| `axle_license_tracker_vendors` | `( array $vendors )` | Known vendors: `id`, `name`, `slugs`, `authors`, `license_url` |
| `axle_license_tracker_component_type` | `( string $type, array $component, array $detection )` | A component's type: directory, premium, bundled, custom or unknown |
| `axle_license_tracker_license_state` | `( string $state, array $component, array $license )` | A component's license state, before renewal dates make it expiring |
| `axle_license_tracker_reading` | `( array $state, array $component, string $adapter_id )` | What an adapter read, after the last good reading is filled in. The answer is checked again: an unknown state reads as unknown and a fingerprint that is not one is dropped |
| `axle_license_tracker_update_risk` | `( string $risk, array $component, string[] $signals )` | A component's update risk: ok, watch, at-risk or blocked |
| `axle_license_tracker_silent_days` | `( int $days )` | Days an updater may stay silent. Default 30, 1 to 365 |
| `axle_license_tracker_stale_version_days` | `( int $days )` | Days on one version before "watch". Default 180, 1 to 3650 |
| `axle_license_tracker_scan_max_depth` | `( int $depth )` | Folders deep the scan reads. Default 3, 0 to 10 |
| `axle_license_tracker_scan_max_file_bytes` | `( int $bytes )` | Largest file the scan reads. Default 524288, 1 KB to 5 MB |
| `axle_license_tracker_scan_batch_size` | `( int $size )` | Components scanned per cron run. Default 5, 1 to 50 |
| `axle_license_tracker_reminder_days` | `( int[] $days )` | Days before a renewal date for reminders. Default the setting, 30, 14, 7 and 1. Empty sends none |
| `axle_license_tracker_cycle_reminder_days` | `( int[] $days, string $cycle )` | Reminder days for one billing cycle. Default every day, but only those under 28 for monthly licenses |
| `axle_license_tracker_reminder_recipients` | `( string[] $recipients, ?array $row, string $kind )` | Who gets a reminder, alert or digest. Kind is `renewal`, `alert` or `digest` |
| `axle_license_tracker_reminder_email` | `( array $email, array $row, int\|string $threshold, string $kind )` | Subject and body of a reminder or alert. An alert's threshold is `expired`, `blocked`, `at-risk` or `flagged` |
| `axle_license_tracker_last_chance_days` | `( int $days )` | Reminder days that carry the "available now, not after the date" line. Default 14 |
| `axle_license_tracker_update_downloadable` | `( bool $downloadable, array $row, string $to )` | Whether the newer version can be downloaded now. Default: the update has a package and the license is not expired, invalid or missing |
| `axle_license_tracker_update_link` | `( array $link, array $row, int $user_id )` | The link a person gets: `url`, `label`, `kind` (`rehearse` or `update`) |
| `axle_license_tracker_rehearsal_active` | `( bool $active )` | Whether Update Rehearsal counts as active. Default true when its plugin file is loaded |
| `axle_license_tracker_renewed_email` | `( array $email, array $row, string $from, string $to )` | Subject and body of the "renewed, rehearse the jump" email |
| `axle_license_tracker_blocked_update_message` | `( string $text, array $row )` | The sentence under a blocked update on Plugins and Themes |
| `axle_license_tracker_edit_first_fields` | `( string[] $fields )` | The fields shown before "More details" on Edit details. Default renewal, cost, currency, cycle, owner, owner_email |
| `axle_license_tracker_digest_enabled` | `( bool $enabled )` | Whether the monthly digest goes out. Default the setting, off |
| `axle_license_tracker_vendor_license_url` | `( string $url, array $row )` | Where the "Open license page" row action goes |
| `axle_license_tracker_purchase_sources` | `( array $sources )` | The "Bought from" choices: key => `label`, `flag` |
| `axle_license_tracker_report` | `( array $report, bool $full )` | The report before it is served or exported. `$full` is true for the admin's own export, with emails and notes |
| `axle_license_tracker_vulnerability_flags` | `( string[] $flags, array $component )` | Vulnerability notes from a scanner you use. Any flag makes the component at risk |
| `axle_license_tracker_messages` | `( array $messages )` | Labels and notices on the screens |
| `axle_license_tracker_unnoticed_days` | `( int $days )` | Days after "Mark as renewed" before a site that still sees the license as lapsed counts as not noticed. Default 2, 0 to 30 |
| `axle_license_tracker_unnoticed_help` | `( array $help, array $row, string $reason )` | Why the site did not notice a renewal and what to do: `why` and `fix`. Reason is `license` or `updates` |
| `axle_license_tracker_hub_enabled` | `( bool $enabled )` | Whether this site is a hub. Default the setting, off |
| `axle_license_tracker_hub_allow_private` | `( bool $allow, string $url )` | Allow http and loopback or private addresses for hub sites. Default false. For local testing only |
| `axle_license_tracker_hub_max_sites` | `( int $limit )` | Sites a hub can hold. Default 100, 1 to 500 |
| `axle_license_tracker_hub_interval` | `( int $seconds )` | Seconds between two syncs of a site. Default one day, one hour to a week |
| `axle_license_tracker_hub_backoff` | `( int $seconds, int $fails, string $site )` | Seconds to wait after a failed sync. Default 1 hour doubled for each failure in a row, at most a day |
| `axle_license_tracker_hub_batch` | `( int $batch )` | Sites per sync run. Default 5, 1 to 25 |
| `axle_license_tracker_hub_timeout` | `( int $seconds )` | How long to wait for a site. Default 15, 3 to 60 |
| `axle_license_tracker_hub_request_seconds` | `( int $seconds )` | How long "Sync all sites now" runs in the request before the other sites sync in the background. Default 40, 10 to 300 |
| `axle_license_tracker_hub_max_bytes` | `( int $bytes )` | Largest report the hub reads. Default 1 MB, 10 KB to 10 MB |
| `axle_license_tracker_hub_max_components` | `( int $max )` | Components kept from one site. Default 500, 10 to 2000 |
| `axle_license_tracker_hub_health_fails` | `( int $fails )` | Failed syncs in a row before Site Health complains about a site. Default 3 |
| `axle_license_tracker_forecast` | `( array $forecast, string $today )` | The 12-month cost forecast: `months`, `totals`, `vendors`, `one_off`, `unknown_cost`, `no_date` |
| `axle_license_tracker_feed_events` | `( array[] $events )` | The calendar feed's events: `uid`, `date`, `summary`, `description`. Keep keys and emails out of what you add |
| `axle_license_tracker_feed_alarm_days` | `( int $days )` | Days before a renewal the calendar app reminds you. Default 7, 0 to 60, 0 for none |
| `axle_license_tracker_copy` | `( ?array $copy, array $row )` | Whether a license is on a copy: `kind` (`moved` or `environment`), `origin` and `steps`, or null for not a copy |
| `axle_license_tracker_copy_steps` | `( string[] $steps, array $row )` | The steps shown for a copy of the site |
| `axle_license_tracker_environment` | `( string $type )` | What this site says it is, for finding a copy. Default the answer of the Axle family |
| `axle_license_tracker_key_options` | `( array $map )` | The options that hold a license key: option name to `component` id and `decode` (`plain` or `acf`) |
| `axle_license_tracker_key_history_limit` | `( int $limit )` | Key changes kept per license. Default 20, 1 to 100 |
| `axle_license_tracker_odd_key_sites` | `( int $sites )` | Sites that must share a key before a different one counts as odd on the hub. Default 2, at least 2 |
| `axle_license_tracker_renewal_lines` | `( string[] $lines, array $row, int $threshold )` | The lines of a renewal reminder |
| `axle_license_tracker_usage_terms` | `( int $limit )` | Most search terms used to count a product's content. Default 20, 1 to 100 |
| `axle_license_tracker_usage_statuses` | `( string[] $statuses )` | Post statuses searched. Default publish, future, private |
| `axle_license_tracker_usage_data_driven` | `( string[] $folders )` | Plugin folders whose use content cannot show. Their verdict is never "no post uses it". Default ACF PRO, Elementor Pro, Gravity Forms and other field, form and builder plugins |
| `axle_license_tracker_usage_cache` | `( int $seconds )` | How long a content count is kept. Default 12 hours |
| `axle_license_tracker_upgrade_php` | `( string $version )` | The PHP version the Upgrade tab looks ahead to when none is chosen. Default 8.4 |
| `axle_license_tracker_upgrade_wp` | `( string $version )` | The WordPress version it looks ahead to. Default the installed one |
| `axle_license_tracker_upgrade_rules` | `( array $rules )` | What the code check looks for: name (a trailing `*` matches a prefix) => `since` PHP version and `kind`, `removed` or `deprecated` |
| `axle_license_tracker_upgrade_scan_seconds` | `( int $seconds )` | Seconds one check may spend reading plugin files. Default 15, 1 to 120 |
| `axle_license_tracker_upgrade_rows` | `( array[] $rows, string $php, string $wp )` | The rows of the check, before they are shown |
| `axle_license_tracker_ask_days` | `( int $days )` | Days before the renewal when the owner is asked. Default 30, 1 to 120 |
| `axle_license_tracker_ask_grace_days` | `( int $days )` | Days after the renewal date the link still works. Default 3, 0 to 30 |
| `axle_license_tracker_ask_email` | `( array $email, array $row )` | The email to the owner: `subject` and `body`, which holds the private link |
| `axle_license_tracker_skip_reminder` | `( bool $skip, array $row )` | Whether the renewal reminders of a license stop for now. Default false; true once the owner answered |
| `axle_license_tracker_keep_capability` | `( string $capability )` | Who may download or install a kept version. Default `update_plugins` |
| `axle_license_tracker_keep_window_days` | `( int $days )` | Days before a renewal or expiry when the package is kept. Default 30, 1 to 120 |
| `axle_license_tracker_keep_max_bytes` | `( int $bytes )` | Largest package kept. Default 50 MB, at least 1 MB |
| `axle_license_tracker_keep_budget_bytes` | `( int $bytes )` | Disk space all kept packages may use. Default 250 MB, at least 1 MB |
| `axle_license_tracker_keep_backoff_days` | `( int[] $days )` | Days to wait after the first, second and later failed tries. Default 1, 3, 7 |
| `axle_license_tracker_keep_unpacked_bytes` | `( int $bytes )` | Most a kept package may unpack to. Default ten times the size limit |
| `axle_license_tracker_works_with` | `( array $pair )` | The "Works well with Update Rehearsal" line above the footer: `name`, `url` and `text`, where `%s` becomes the linked name. It is hidden once that plugin is active. Return an empty array to hide it always |

Every filtered value is checked again afterwards: numbers are clamped, unknown states and types fall back to the detected one, and an empty capability falls back to the default.

### Actions

| Action | Arguments | When |
| --- | --- | --- |
| `axle_license_tracker_reading_unreadable` | `( string $adapter_id, array $component )` | A vendor stores its license data in a shape the reader does not know |
| `axle_license_tracker_detected` | `( array $rows )` | After each detection run, with every component row |
| `axle_license_tracker_state_changed` | `( array $row, string $old, string $new )` | A license state changed. `$old` is `''` the first time |
| `axle_license_tracker_risk_changed` | `( array $row, string $old, string $new )` | An update risk changed |
| `axle_license_tracker_license_expired` | `( array $row )` | A license was found expired |
| `axle_license_tracker_license_expiring` | `( array $row, int $days )` | A renewal reminder went out |
| `axle_license_tracker_reminder_sent` | `( ?array $row, int\|string $threshold, string[] $recipients )` | Any email went out: the reminder day, `expired`, `blocked`, `at-risk` or `digest` |
| `axle_license_tracker_renewed` | `( array $row, string $from, string $to )` | A renewed license left the site behind a newer version. The email listens to this once per newest version |
| `axle_license_tracker_details_saved` | `( array $component, array $fields, int $user_id )` | Details were saved by hand |
| `axle_license_tracker_ignored` | `( string $id, bool $ignored, string $note, int $user_id )` | A component was ignored or tracked again |
| `axle_license_tracker_hub_toggled` | `( bool $enabled )` | The hub was turned on or off |
| `axle_license_tracker_hub_site_added` | `( array $site )` | A site was added to the hub (without its password) |
| `axle_license_tracker_hub_site_removed` | `( string $id, array $site )` | A site, its password and its data were removed |
| `axle_license_tracker_hub_synced` | `( string $id, array $report )` | A site was fetched: name, plugin, generated, fetched, components |
| `axle_license_tracker_hub_sync_failed` | `( string $id, WP_Error $error, int $fails )` | A site could not be fetched. `$fails` counts failures in a row |
| `axle_license_tracker_feed_enabled` | none | The calendar feed was turned on |
| `axle_license_tracker_feed_regenerated` | none | The calendar feed got a new link |
| `axle_license_tracker_feed_disabled` | none | The calendar feed was turned off |
| `axle_license_tracker_copy_detected` | `( string $current, string $known )` | In wp-admin, the site runs on another address than the one recorded |
| `axle_license_tracker_site_address` | `( string $address )` | The address that stands for this site when a copy is looked for. Default the home address from Settings > General |
| `axle_license_tracker_home_accepted` | `( string $address, int $moved, int $user_id )` | A person said this address is the real one |
| `axle_license_tracker_key_seen` | `( string $id, string $old, string $new )` | A detection run saw another key fingerprint than the one on record |
| `axle_license_tracker_key_changed` | `( string $id, array $entry )` | A key change was recorded: `at`, `by`, `via` (user, cli, cron, request, detected), `from`, `to` (fingerprints) |
| `axle_license_tracker_let_lapse` | `( array $row, int $user_id )` | A person let a license lapse on purpose |
| `axle_license_tracker_upgrade_checked` | `( array[] $rows, string $php, string $wp )` | The upgrade check ran |
| `axle_license_tracker_ask_sent` | `( array $row, bool $ok )` | The owner was emailed |
| `axle_license_tracker_answered` | `( array $row, string $answer )` | The owner answered, `renew` or `lapse` |
| `axle_license_tracker_answer_cleared` | `( array $row )` | A person cleared the owner's answer |
| `axle_license_tracker_package_kept` | `( array $row, string $version, int $size )` | A package was kept |
| `axle_license_tracker_package_removed` | `( string $id, array $kept )` | A kept package was deleted |
| `axle_license_tracker_kept_installed` | `( array $row, string $version )` | A kept version was installed |
| `axle_license_tracker_before_footer` | none | Fires above the footer of the plugin's own screens |

### JavaScript (`wp.hooks`, on Plugins > Licenses)

Read when the page has loaded, so scripts that load later can still hook in.

| Hook | Kind | Arguments |
| --- | --- | --- |
| `axleLicenseTracker.rowActions` | filter | `( actions, row )`: actions is an array of `{ key, label, url }`, row is `{ id, state, risk, vendor }` |
| `axleLicenseTracker.costFormat` | filter | `( text, minor, currency )`: how a cost is shown. Default `Intl.NumberFormat` in the user's locale |
| `axleLicenseTracker.detailsSaved` | action | `( component, fields )` after details were saved |
| `axleLicenseTracker.announce` | filter | `( text, kind )`: the sentence read to screen readers after an action. Kind is `notice`, `busy` or `copied` |
| `axleLicenseTracker.confirmOpened` | action | `( id )` when an in-place confirm step opens |
| `axleLicenseTracker.confirmClosed` | action | `( id )` when it is cancelled |

```js
wp.hooks.addFilter( 'axleLicenseTracker.rowActions', 'my-crm', ( actions, row ) =>
	'expired' === row.state ? [ ...actions, { key: 'crm', label: 'Open in CRM', url: 'https://crm.example.com/?q=' + encodeURIComponent( row.id ) } ] : actions
);
```

## Adding a reader for your own plugin

A vendor can teach the tracker its license storage. The adapter only reads; it must never call your servers or change anything.

```php
use AryanX\Axle\LicenseTracker\Adapters\Adapter;
use AryanX\Axle\LicenseTracker\Adapters\LicenseState;

add_filter( 'axle_license_tracker_adapters', function ( array $adapters ) {
	array_unshift( $adapters, new class() implements Adapter {
		public function id(): string { return 'acme-forms'; }
		public function label(): string { return 'Acme Forms'; }
		public function detect( array $component, array $signals ): bool {
			return 'acme-forms-pro/acme-forms-pro.php' === $component['file'];
		}
		public function read( array $component ): LicenseState {
			$data = (array) get_option( 'acme_forms_license', array() );
			return new LicenseState( array(
				'state'   => $data['status'] ?? 'missing', // valid, expired, invalid, missing or unknown.
				'expires' => $data['expires'] ?? '',        // Y-m-d, a Unix time or "lifetime".
				'key'     => $data['key'] ?? '',            // Only its fingerprint is kept.
				'checked' => (int) ( $data['checked_at'] ?? 0 ),
			) );
		}
		public function license_url( array $component ): string {
			return admin_url( 'admin.php?page=acme-forms-license' );
		}
	} );
	return $adapters;
} );
```

## REST report and the License reporter role

`GET /wp-json/axle-license-tracker/v1/report` returns `site`, `name`, `generated`, `plugin`, `totals` and `components`. Each component has only what a hub needs: `id`, `kind`, `name`, `version`, `type`, `vendor`, `state`, `risk`, `expires`, `renewal`, `days_left`, `cycle`, `cost`, `currency`, `auto_renew`, `seats`, `seats_used`, `fingerprint` and `ignored`. No license key, owner, email, account link, note or server path is ever in it, and the fields are cut after the `axle_license_tracker_report` filter runs, so a filter cannot add more. The route only reads. It needs the `axle_license_tracker_read_report` capability (or the manage capability). Activation adds a **License reporter** role with only `read` and that capability, so an agency can create one user with an application password that reads the report and nothing else. Use HTTPS.

## WP-CLI

| Command | What it does |
| --- | --- |
| `wp axle-license-tracker list [--state=] [--risk=] [--vendor=] [--all] [--fields=] [--format=]` | Premium components, or every component with `--all`. The `read_from` column says "Read from Yoast SEO" or "Typed by" a person |
| `wp axle-license-tracker show <component> [--format=]` | Everything about one component |
| `wp axle-license-tracker scan` | Checks again; exits with 1 when a license is expired or an update is blocked or at risk |
| `wp axle-license-tracker expiring [--days=30] [--format=]` | What renews soon, and what expired |
| `wp axle-license-tracker set <component> [--renewal=] [--cost=] [--currency=] [--cycle=] [--owner=] [--owner-email=] [--seats=] [--auto-renew=] [--vendor=] [--plan=] [--purchase-source=] [--account-url=] [--account-email=] [--invoice-url=] [--notes=]` | Saves details |
| `wp axle-license-tracker ignore <component> [--note=] [--undo]` | Ignores a component, or tracks it again |
| `wp axle-license-tracker export [--format=csv\|json]` | The table, with fingerprints and no keys |
| `wp axle-license-tracker remind [--dry-run] [--format=]` | Sends what is due, or shows what the daily run would send |
| `wp axle-license-tracker costs [--months=12] [--sites] [--format=table\|csv\|json\|yaml]` | What the next months cost, per month and currency, and what is left out |
| `wp axle-license-tracker hub add <url> --username= [--password=\|--password-stdin] [--label=] [--skip-sync]` | Adds a remote site and fetches it |
| `wp axle-license-tracker hub list [--format=]` | The remote sites and whether each was reached |
| `wp axle-license-tracker hub remove <id> [--yes]` | Removes a site, its password and its data |
| `wp axle-license-tracker hub sync [<id>] [--all]` | Fetches a site, the sites that are due, or all |
| `wp axle-license-tracker hub licenses [--duplicates] [--days=] [--format=]` | Every license across sites, or only keys on several sites |
| `wp axle-license-tracker hub enable\|disable` | Turns the hub on or off. Sites and data are kept |
| `wp axle-license-tracker feed status\|enable [--hub]\|disable\|regenerate [--yes]` | The calendar feed and its secret link |
| `wp axle-license-tracker copies [--accept] [--format=]` | Licenses that look like they are on a copy, with each vendor's fix. `--accept` says this address is the real one |
| `wp axle-license-tracker keys <component> [--format=]` | Who changed the license key, and when, as fingerprints |
| `wp axle-license-tracker upgrade [--php=<version>] [--wp=<version>] [--format=<format>]` | Premium plugins that are stuck on their version and whether they can follow the upgrade |
| `wp axle-license-tracker ask <component> [--on\|--off] [--send] [--clear]` | Asks the owner whether to renew, or shows the answer |
| `wp axle-license-tracker usage <component> [--lapse\|--undo]` | Whether the product is still used, or let the license lapse |
| `wp axle-license-tracker keep <component> [--on\|--off] [--now] [--install]` | Keeps the newest version the license can download, or installs the kept one |

## Data

| Where | What |
| --- | --- |
| `axle_license_tracker_settings` option | Reminder days, extra recipients, alerts, digest, hub on or off |
| `axle_license_tracker_hub_sites` option (not autoloaded) | The remote sites: address, user name, label, the encrypted application password and when each was last fetched |
| `axle_license_tracker_hub_data_<id>` options (not autoloaded) | What each remote site last reported, cleaned |
| `axle_license_tracker_feed` option (not autoloaded) | The calendar feed's secret token, whether the hub's renewals are included, when the link was made |
| `axle_license_tracker_steps_dismissed` user meta | Whether a person hid the Get started card |
| `AXLE_LICENSE_TRACKER_HUB_KEY` constant (optional) | Extra secret mixed into the key that encrypts hub passwords. Define it in wp-config.php |
| `axle_license_tracker_detection` option (not autoloaded) | Scan results per component version, when each updater last answered, installed versions and since when, the last digest month |
| `axle_license_record` posts (not public, not in REST) | One per tracked component. The component id is the title and `_axle_license_component`. Meta: the manual fields (`_axle_license_renewal`, `_axle_license_cost`, ...), `_axle_license_key_fp`, `_axle_license_ignored`, `_axle_license_reminders_sent`, `_axle_license_alerts_sent`, `_axle_license_state`, `_axle_license_risk`, `_axle_license_state_since`, `_axle_license_renewed`, `_axle_license_saved_by`, `_axle_license_saved_at` |
| `axle_license_tracker_db_version` option | The version of the stored data. Version 1 moved the records from the earlier `alc_license` post type and `_alc_` meta keys, once, on the first load after the update |
| `axle_license_reporter` role, `axle_license_tracker_read_report` capability | Added on activation |
| `axle_license_tracker_daily`, `axle_license_tracker_scan` and `axle_license_tracker_hub_sync` cron events | The daily check, the background scan and the hourly hub run (only while the hub is on) |

Uninstalling deletes the options (hub sites, their data and the feed token included), the `axle_license_record` posts (and any left under the earlier `alc_license` name) and their meta, the user meta, the cron events, the role and the capability, on every site of a network.
| `axle_license_tracker_home` option (not autoloaded) | The address this site was last recorded on |
| `axle_license_tracker_copy_dismissed` user meta | The address whose copy notice a person dismissed |
| Record meta `_axle_license_home` | The key fingerprint and the address it was first seen on |
| Record meta `_axle_license_key_history` | Key changes: when, who, fingerprints before and after |
| Record meta `_axle_license_activity`, `_axle_license_usage_map` | When the plugin was switched on or off, and the shortcodes and blocks it owns |
| Record meta `_axle_license_ask`, `_axle_license_ask_token`, `_axle_license_answer` | Whether asking is on, the hash and expiry of the link, and the owner's answer with its date |
| Record meta `_axle_license_keep`, `_axle_license_kept`, `_axle_license_keep_tried` | Whether keeping is on, what is kept (version, file, size, checksum), and the last failed try |
| `uploads/axle-license-tracker/` | Kept plugin packages, in random folders. Deleted on uninstall |

## Privacy

Owner and account emails in license details are personal data, as are the user who saved them, the user who marked a renewal and the user who changed a license key. **Tools > Export Personal Data** lists the records that hold an email or were saved by its user; **Tools > Erase Personal Data** blanks those emails and forgets who saved, marked or changed a key (the key history stays, without the person). Settings > Privacy gets suggested text, including a paragraph on the owner email and the answer saved by Ask the owner (the answer, its date and no address). License keys are never stored, only fingerprints. The hub stores no personal data of its own: what it keeps from a remote report has no email addresses and no owner names, and the user name saved for a site is a login on that other site. Settings > Privacy text mentions the hub and the calendar feed.

## Limits

- No vendor is contacted, so a stored state can be out of date. Each row says how old it is.
- Only the active theme's TGMPA list is known, so bundled plugins of an inactive theme show as custom. TGMPA builds its list on wp-admin pages only; the list read there is kept with the theme and its version for cron, REST and WP-CLI, until the theme changes.
- On multisite each site has its own list of the same network-wide plugins, its own hub and its own calendar feed. A Network Admin screen is not part of this version.
- The hub shows what each site last reported, up to a day old. A site you cannot reach keeps showing its last good report, with the failure and its reason beside it.
- A copy is told by the address a key was first seen on and by the environment, so a site whose domain really changed shows as a copy until "This is the real address" is used.
- Key changes are recorded for the options in `axle_license_tracker_key_options`. A change anywhere else shows up on the next check, with no person.
- A product's use is read from shortcodes and blocks in content. A plugin that works without either cannot be seen that way.
- A kept package needs the update data to carry a package address while the license is good, and the PHP zip extension. Themes are not kept.
- Adapters read storage formats checked against each vendor's public code or documented behaviour. A vendor can change its format; an unreadable state shows as unknown, never as valid.
