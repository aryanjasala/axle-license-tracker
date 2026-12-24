=== Axle License Tracker ===
Contributors: aryanjasala
Tags: license, renewals, plugin updates, premium plugins, agency
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Which premium plugin license lapsed? See blocked updates, renewal dates and your costs in one list, with email reminders.

== Description ==

A typical client site runs 5 to 15 paid plugins and a paid theme. Each vendor has its own license screen and sends its renewal email to whoever bought it. When a license lapses, updates stop, and WordPress mostly says nothing. Security scanners that compare versions with WordPress.org skip premium plugins too. You find out when the plugin has a public CVE.

Axle License Tracker puts every premium plugin and theme in one list under **Plugins > Licenses**: the license state, how old that information is, whether updates still arrive, the renewal date, the cost and who owns it.

Part of Axle by AryanX, a family of plugins for running WordPress sites safely.

**Finds the premium ones:**

* WordPress.org plugins and themes are recognised from the update data WordPress already has, so they get no row.
* Premium ones are found from an `Update URI` header, a vendor updater answering in the update data, an updater or licensing SDK in their code (Freemius, EDD Software Licensing, Plugin Update Checker, WooCommerce API Manager, StellarWP Uplink, SureCart, Appsero, Brainstorm Force), or a known vendor.
* Plugins a theme ships as a zip through TGM Plugin Activation are marked bundled: they only update when the theme does.

**Reads the license state, never changes it:**

* Built-in readers for Freemius, EDD Software Licensing, WooCommerce.com, Elementor Pro, ACF PRO, Gravity Forms, Envato Market, the paid Yoast SEO add-ons, WPForms, WP Rocket and Brainstorm Force (Astra Pro) read what the vendor already stores on the site. No vendor code runs and no request goes out, so reading can never use up a seat.
* WPForms and Brainstorm Force store no renewal date, so you add it once. A stored value in a shape a reader does not know says it could not be read, and no date is guessed.
* The list says which licenses it read and which dates a person typed, and counts how many of your premium plugins were read by themselves.
* States: valid, expiring, expired, invalid, no key, unknown. Each one says how old it is, such as "as of 3 days ago", because stored status is what the vendor said last time, not now.

**Tells you when updates stop arriving:**

* **Update blocked**: a newer version is out, but the site cannot download it. The clearest sign of a lapsed license, for any vendor.
* **At risk**: the vendor's own data knows a newer version this site is not offered, or the updater has not answered for 30 days.
* **Watch**: same version for 180 days, or a bundled plugin.

**Renewals and costs:**

* Add what detection cannot know: renewal date, cost and currency, billing cycle, owner, seats, where the key is managed, invoice link, notes. What you enter wins over what was detected, and the list shows which is which.
* Yearly cost per currency, never converted.
* A **Costs** tab adds up what the next 12 months of renewals will cost, per month, vendor and currency, lists what it could not add up (no cost, no date, one-off), and downloads as CSV.
* Reminder emails 30, 14, 7 and 1 days before a renewal date, each sent once, in your site's date format, to the site admin, the people you add and the license's owner. Each person gets their own email. On a client's site, stop the site admin copy so the client does not see every cost. An email when a license expires or updates get blocked. A monthly digest if you want one.
* A renewal date you enter moves on by a cycle once it passes when the license renews by itself, so the reminders come back every year (or month). When it does not renew by itself, the license counts as expired and you get an email.

**Updates around a renewal:**

* The 14, 7 and 1 day reminders say when an update can be downloaded now and will not be after the renewal date: "rehearse it, then update".
* When a license goes from expired to valid and the site is behind, a notice on Plugins > Licenses and an email say "Renewed. Rehearse the jump from 2.6 to 2.9 first". The link opens Update Rehearsal when it is active and you can use it, and a plain update link otherwise. People who cannot update plugins get no link.
* On Plugins and Themes, an update with no download says why: "Blocked: the Elementor Pro license expired on 3 October." People who manage licenses also see a Renew link and the owner.
* After you renew, **Mark as renewed** moves a renewal date you entered on by one cycle, with Undo. Two days later, if the site still sees the license as expired or the update as blocked, Plugins > Licenses and one email say so, say why (the vendor's stored status is from before the renewal, WordPress has not checked for updates since, or the key on the site is not the one you renewed) and link to the vendor screen that checks it again.
* Nothing here asks a vendor anything. It reads the update data WordPress already has and the stored license state.

**Copies, keys and use:**

* **Copies never take a seat.** The address each key was first seen on is recorded. When the same key shows up on another address, or the site says it is staging, Plugins > Licenses says "Copy of example.com" and gives each vendor's own fix (Elementor Pro, WP Rocket, ACF PRO, Gravity Forms, any other). One click says the new address is the real one. A key is never touched.
* **Whose key is this?** A change to a license key is recorded with who made it, when, and the fingerprints before and after. On the hub, a key that one site alone uses, while the sites around it share another, is listed.
* **Still worth renewing?** Each renewal reminder and the edit screen say whether the product is active and since when, how many posts use its shortcodes or blocks, and what it costs. "Let it lapse" ignores the license with a note and can be undone.
* **Keep the update the license paid for.** Turn it on for a plugin and, in the last days before its license ends, the newest version the vendor offers is saved privately on the site. If the license lapses, that version can still be downloaded or installed.
* **Ask the owner.** Turn it on for a license with an owner email and, in the last days before the renewal, the owner gets one email with a private link. The page has two buttons, Renew it and Let it lapse. The answer is saved on the license, Let it lapse ignores it with a note you can undo, and reminders stop for that renewal. The link works once, opening it changes nothing, and it never touches the license itself.
* **Before an upgrade.** Plugins > Licenses > Upgrade: choose the PHP and WordPress version you are moving to. Premium plugins whose license lapsed cannot get a fix, so the list shows which of them declare a newer requirement or use code the new PHP removed, and downloads as CSV for a client. It only reads files. It never runs a plugin and sends nothing.

**Subscribe your calendar:**

* Turn on the calendar feed to get a private link that Google Calendar, Apple Calendar or Outlook can subscribe to. Each renewal is an all-day event with the product, vendor and cost, and a reminder a week before.
* The link is long and random, off by default, and you can replace it at any time. Events never hold a license key, a fingerprint or an email address.

**Look after many sites from one:**

* Turn on the hub under Plugins > Licenses > Settings, then add each client site with its address and an application password of a user with the License reporter role there.
* One screen shows every license of every site: state, renewal date and cost, with filters and search, what expires in 30 days, cost per month and vendor in each currency, and which sites could not be reached and why.
* It spots the same license key on more sites than its plan allows, or on 6 sites when the vendor's reader does not know the limit.
* The hub only reads. Passwords are stored encrypted, only https addresses are allowed, private and loopback addresses are refused, and removing a site deletes its password and data.

**Also:**

* A License column on the Plugins screen and a dashboard widget with the next renewals.
* A Site Health check: critical when an update is blocked.
* CSV and JSON export.
* A read-only REST report and a License reporter role, for an agency site that collects reports from client sites. The report holds license states, renewal dates, costs and key fingerprints: never a key, an email, a path or a note.
* WP-CLI for everything, and privacy export and erase.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= Keys stay on the site =

The plugin never stores, shows or logs a license key, and never puts one in a request of its own making. If you turn on "Keep the newest version", it downloads from the address the vendor's updater gave WordPress, and some vendors put the key in that address. It reads a vendor's key option only to know a key exists and to make a fingerprint: the first 12 characters of its SHA-256 hash plus the last 4 characters. The fingerprint is enough to spot the same license used on several sites, and not enough to rebuild the key.

= WP-CLI =

* `wp axle-license-tracker list [--state=] [--risk=] [--vendor=] [--all] [--format=]` lists licenses.
* `wp axle-license-tracker scan` checks again and exits with 1 when a license is expired or an update is blocked or at risk, for monitoring.
* `wp axle-license-tracker expiring [--days=30]`, `show <component>`, `export [--format=csv|json]`.
* `wp axle-license-tracker set <component> --renewal=2027-03-01 --cost=59 --currency=USD --cycle=yearly --owner="Client"` adds details.
* `wp axle-license-tracker ignore <component> [--note=] [--undo]`, `renewed <component> [--undo]` and `remind [--dry-run]`.
* `wp axle-license-tracker costs [--months=12] [--sites] [--format=csv]` for what the next months cost.
* `wp axle-license-tracker ask <component> [--on|--off] [--send] [--clear]` asks the owner whether to renew.
* `wp axle-license-tracker upgrade [--php=8.4] [--wp=7.2] [--format=csv]` lists premium plugins that cannot be updated and whether they can follow an upgrade.
* `wp axle-license-tracker copies [--accept]`, `keys <component>`, `usage <component> [--lapse|--undo]` and `keep <component> [--on|--off] [--now] [--install]`.
* `wp axle-license-tracker hub add|list|remove|sync|licenses|enable|disable` for the hub, and `feed status|enable|disable|regenerate` for the calendar feed.

= For developers =

Every default, limit, list and message has a filter, and every change fires an action. Vendors can add their own reader through `axle_license_tracker_adapters`: an object with `detect()` and `read()`. The full list is in [the reference](https://github.com/aryanjasala/axle-license-tracker/blob/main/docs/REFERENCE.md).

== External services ==

Only when you turn the hub on and add a site. Then, about once a day for each site you added, this site sends one read-only request to that site's `/wp-json/axle-license-tracker/v1/report` (or `?rest_route=`) address, with the user name and application password you gave it, over https, following no redirects. The answer lists product names, license states, renewal dates, costs and key fingerprints, never license keys. Nothing is sent to anyone else, and you choose every address. There is no third-party service: each address is a WordPress site you run or look after, with this plugin installed.

Only when you turn on "Keep the newest version" for a plugin. Then, in the last days before its license ends, this site downloads that plugin's newest package from the address the plugin's own updater already put in WordPress's update data, with WordPress's own download function. That is the same request WordPress would make to update the plugin, to the vendor's own server. Nothing else is sent. The file is kept in a private folder under uploads. The plugin never installs or updates anything on its own. A person who can update plugins can choose to install the kept file on this same site from Plugins > Licenses, which runs WordPress's own plugin upgrader on that local file, with its usual backup of the old folder. No code is loaded from anywhere but the vendor's package that this site already holds.

With the hub off and keeping off, the plugin makes no requests of its own. "Check again" asks WordPress to check for plugin and theme updates, which WordPress does twice a day anyway; that request goes to WordPress.org and to any vendor updater already installed on the site.

== Frequently Asked Questions ==

= If my license ends, do the premium features keep working? =

That is up to the vendor. This plugin does not change or check anything with them. It shows the state the vendor stored on your site, where it can read it, and flags a newer version that is out but cannot be downloaded.

= Why did premium features stop after my license expired? =

Vendors differ. Some only stop updates, some switch features off. The list shows which licenses are expired or blocked, so you can tell if that is the likely cause, and links to where the key is managed.

= I never got a renewal email. How do I keep track of renewals? =

Add the renewal date, or use the one detected, and by default the plugin emails 30, 14, 7 and 1 days before it (a monthly license skips the 30 day one). It goes to the site admin, the people you add and the license's owner. You can also turn on a private calendar feed.

= Will a staging copy use up one of my license activations? =

Reading a license here never activates it, so this plugin takes no seat. When it sees the same key on a new address or on a staging site, it flags the copy and shows what to do, with specific steps for some vendors. Whether a staging site counts is the vendor's rule.

= Does an expired license break the plugin's links or output? =

The tracker cannot know that; ask the vendor. Before you let a license lapse, it shows whether the product is active and, where it can tell, how many posts use its shortcodes or blocks. It cannot see use through settings, fields or forms.

= Does it activate or check licenses with the vendor? =

No. It only reads what each vendor already stored on the site. Activating can use up a paid seat and every vendor does it differently, so the plugin leaves that to the vendor's own screen and links to it.

= My premium plugin shows "Unknown". Why? =

There is no shared license API in WordPress. When no built-in reader knows the vendor, the plugin still finds out whether updates arrive, and you can add the renewal date by hand. Vendors can ship their own reader through the `axle_license_tracker_adapters` filter.

= How do I stop the reminder emails, or keep them away from the client? =

Under Plugins > Licenses > Settings, clear "Remind before renewal" to send no renewal reminders, and untick "Email when a license expires" to stop the alerts. To keep them away from a client whose address is the site admin email, untick "Send to the site admin" and add your own addresses. Each person gets their own email, so nobody sees the other addresses.

= What happens when a renewal date I entered passes? =

When the license renews by itself (auto-renew set to Yes), the date moves on by a year, or a month for a monthly license, and the reminders start again for the next date. When it does not, the license shows as Expired, counts in the totals and in Site Health, and you get one email. When the vendor's own reader still says the license is valid, the vendor wins and the screen asks you to move the date on.

= Why does a bundled plugin need a visit to wp-admin? =

Themes list their bundled plugins through TGM Plugin Activation only on wp-admin pages. The plugin keeps the list it reads there, with the theme and its version, so the daily check, WP-CLI and the hub see the same thing. After a theme update, open any wp-admin page once.

= What does "first read 3 days ago" mean? =

The vendor did not store when it last checked the license, so the age is counted from when this plugin first saw that state.

= Can I see all my client sites in one place? =

Yes. Turn on the hub under Plugins > Licenses > Settings, install the plugin on each client site, create a user with the License reporter role there (it can read the license report and nothing else), make an application password for it and add the site on the Sites tab. The hub reads each site once a day and never changes anything on it.

= Is the hub safe to use with client sites? =

The hub sends one read-only request per site. The application password is stored encrypted (AES-256-GCM) with a key derived from your site's salts, it is never shown again or included in any export, and removing a site deletes it. Only https addresses are allowed, and addresses inside a private network are refused.

= How does the calendar feed stay private? =

The feed is off until you turn it on. Its address holds a long random token, so only people with the link can read it. Events hold the product, vendor, cost and site, never keys, fingerprints or emails. If the link leaks, make a new one and the old one stops working at once.

= Does it work on multisite? =

Yes, per site. Plugins are network-wide on multisite, so every site lists the same plugins, and each site has its own hub and calendar feed. When the plugin is network-activated, each site gets the License reporter role on its first load, and new sites get it when they are created. A Network Admin screen is planned.

= Why does it say an update "will not be" available after the renewal date? =

The update data WordPress holds has a download link for the newer version today, and the stored license state says it works. After the license ends most vendors stop serving that link. The plugin never asks the vendor, so treat the line as a prompt to take the update now, after rehearsing it.

= We renewed, but the site still says expired. Why? =

Vendors keep the license status they last read, often for 12 hours or a day, and WordPress checks for updates twice a day. Use Mark as renewed on the license. If the site still has the old status two days later, the Licenses screen says which of these it is and links to the vendor's own screen that reads the license again. The plugin never asks the vendor itself.

= Who sees the Update Rehearsal link? =

Only people who can use Update Rehearsal on the main site, when it is active. Others who can update plugins get a plain update link, and everyone else gets none.

= Why does it say my site is a copy? =

The plugin remembers the address where it first saw each license key. If the same key is read on another address, or the site says it is staging or a development site, the license is flagged, because some vendors count every address that uses a key as another site. Each vendor has its own fix, shown on the edit screen. If your own domain changed, choose "This is the real address". The address compared is the one in Settings > General, so a plugin that changes the front-end address by language does not trigger it. If this plugin was first switched on on a staging copy that was cloned earlier, the staging address is what it recorded as the first one, so only the staging check can flag it.

= Is a license key stored when it changes? =

No. Only the short fingerprint before and after, who made the change and when. The key itself is never stored.

= How does it know if a plugin is still used? =

From when the plugin was switched on or off, and from the shortcodes and blocks it registers: it counts the published, scheduled and private posts that hold one. A plugin with neither, such as a caching plugin, cannot be seen this way, and the screen says so. So does a plugin that keeps its data in fields, forms or settings, such as ACF PRO or a form builder: it is never shown as unused because no post holds its shortcode, and its reminder does not suggest letting it lapse. It does not read settings.

= Is the kept package safe? =

It is a copy of what the vendor's updater would have installed. Before it is kept, the zip must open, hold no unsafe paths, be under the size limit and carry the version the vendor offered. It sits in a folder with a random name under uploads, with deny files for Apache and IIS, and is only handed out through the admin to people who can update plugins. Turning the option off deletes it. Only plugins are kept, not themes, and the PHP zip extension must be available.

= Is the owner link safe to send? =

The link holds a record number and 32 random characters, and only a hash of those is stored. It works once and expires a few days after the renewal date. Opening it changes nothing: the answer needs a button press, so a mail scanner that opens every link cannot answer. After five wrong guesses the link is locked. The page shows the product name, the renewal date and the cost, and the answer only records a choice or ignores the license, which you can undo. It never touches the license, a key or the vendor.

= How reliable is the upgrade check? =

It reads what each plugin declares and tokenises its PHP files for functions and syntax that newer PHP removed or deprecated. It never runs a plugin. That finds signs of trouble, not proof: a plugin with nothing found can still fail at run time, and one with a finding may guard it. Treat "Stuck and not ready" as the list to test first on a staging copy.

= Does it install plugins by itself? =

No. Keeping only saves the file. Installing it is a button on the license's edit screen, behind a confirm step, for people who can update plugins. It uses WordPress's own plugin upgrader on the saved file, the same way an update does, and puts the old folder back if the copy fails. The plugin cannot install anything else, and nothing is installed from a remote address.

= Does it slow down the site? =

No. The code scan reads at most 3 folders deep and 512 KB per file, runs 5 plugins at a time in the background, and is cached until a plugin changes version. Nothing runs on the front end.

== Screenshots ==

1. Plugins > Licenses: license state and age, update risk, renewal dates and costs. Type and owner sit under the name, and the actions show on hover.
2. Editing the details detection cannot know: renewal, cost, cycle and owner first, the rest under More details.
3. The License column on the Plugins screen.
4. The dashboard widget: what needs a look and the next renewals.
5. Plugins > Licenses after a renewal: a notice to rehearse the jump before updating.
6. Renewed, but the site did not notice: why, and the vendor screen that checks the license again.

== Changelog ==

= 1.5.0 =
* New: name the plugin it works well with above the footer

= 1.4.0 =
* New: read Yoast, WPForms, WP Rocket and Astra licenses

= 1.3.2 =
* Fix: reactivate after a failed install of the kept version
* Fix: keep backslashes typed into license details

= 1.3.1 =
* Fix: keep the owner's answer link working after wrong guesses

= 1.3.0 =
* New: ask the owner whether to renew, with a private link
* New: see which lapsed plugins can follow a PHP upgrade
* Fix: count content by whole shortcode and block name
* Fix: stop calling field and form plugins unused
* Fix: remove the kept package when its plugin is deleted
* Fix: stop flagging a copy on multi-domain sites
* Fix: stop the kept zip download truncating behind compression
* Fix: correct the privacy policy sentence and a translators note
* Fix: keep an ignore you set on purpose when letting it lapse
* Fix: keep packages out of the daily reminder job
* Fix: say that the kept version installs from the stored zip
* Fix: roll back a failed install of the kept version

= 1.2.0 =
* New: copies, key history, usage at renewal and kept versions

= 1.1.0 =
* New: mark a license as renewed, with undo, and say when the site did not notice
* Fix: roll hand-entered renewal dates forward, flag lapses, and give control over reminder emails
* Fix: open the phone toolbar's Axle menus from the bar's edge
* Fix: match WordPress core layout on every screen size

= 1.0.1 =
* Fix: escape at output and drop core includes for WordPress.org review

= 1.0.0 =
* First release.
