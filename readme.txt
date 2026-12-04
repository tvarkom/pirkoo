=== Pirkoo – Multi-Store WooCommerce Manager – Monitoring & Reports ===
Contributors: tvarkom
Tags: woocommerce, multi-store, monitoring, reports, uptime
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.16.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage, monitor and report on all your WooCommerce stores from one dashboard, with your team.

== Description ==

Connect your WooCommerce stores to **Pirkoo** and see every store's health, sales and upkeep in one place, with your team, and act on what needs attention.

**Heads up:** Pirkoo is a paid service. The plugin connects your store to app.pirkoo.com, where plans start from 10 stores. You can try it free for 14 days, no credit card required. **[Start your free trial](https://app.pirkoo.com/signup)**

= What is Pirkoo? =

Pirkoo is a Multi-Store WooCommerce Manager, made for store owners and for the agencies that look after them. Connect a store in a click: Pirkoo checks it every day, watches it around the clock and turns its orders, customers and products into clear reports, next to all your other stores.

**At a glance:**

* ✅ A health score for every store, from 44 checks
* ✅ Uptime monitoring every 5 minutes, with email alerts
* ✅ A daily performance test with Google PageSpeed
* ✅ A weekly hunt for broken links and images
* ✅ Plugin and theme updates in one click; WordPress updates pointed out
* ✅ Known vulnerabilities and PHP errors
* ✅ Orders, refunds, customers and coupons, with order and stock changes
* ✅ Product, category and stock reports
* ✅ Nightly backups of the database and files, encrypted, kept 30 days, with restores of store data, setup, content or the whole site
* ✅ Teams with roles, for agencies and their clients
* ✅ In English and Brazilian Portuguese
* 💥 14-day free trial, no credit card required (see the FAQ)

= 🩺 Store Health Score =

Every store gets a **score out of 100** and a risk level, updated every day. Pirkoo looks at your store the way a shopper does, and from the inside: speed, cart and checkout, database, background tasks, security and email.

* See each store's score and how it changed over time.
* The problems that cost the most come first.
* Short steps to fix each one, with recommended plugins.
* Every check at a glance, in red, orange, yellow or green.
* A checkout speed test from inside your store, to find what slows it down.

= 📈 Uptime & Performance Monitoring =

Know your store is down before your customers tell you.

* Your home page is checked every 5 minutes.
* An email when a store goes down, and another when it's back.
* Response times and HTTPS certificate expiry.
* A daily Google PageSpeed test, on mobile and desktop.
* Every week, up to 200 pages checked for broken links and images.

= 🔄 Updates & Security =

Keep every store up to date without logging in to each one.

* Every store's plugins, themes and WordPress version, with the updates waiting.
* Update plugins and themes in one click from Pirkoo; WordPress updates are shown, and done from your store's admin.
* Install and activate the WordPress.org plugins Pirkoo recommends for a problem it found, from Pirkoo.
* Known vulnerabilities in what you have installed.
* The PHP errors of the last 7 days, grouped.
* Warnings about exposed backups, error messages shown to visitors, open registration and more.

= 🛒 Sales Reports =

Your stores' orders and customers, updated every day, without slowing the stores down.

* Orders and refunds from the last 12 months.
* Customers and what they bought.
* Coupons and how often they're used.
* Only your company's Owners and Admins see who your shoppers are.

= 👕 Product & Stock Reports =

* Products, variations and categories, with what they sold.
* Top sellers.
* Stock velocity: how fast each product sells.
* Sales by variation attribute, such as size or colour.
* Products often bought together.

= 👥 Made for Agencies & Teams =

* All your stores, or all your clients' stores, in one dashboard.
* Invite your team as Owners, Admins, Members or Viewers.
* Log in with a link sent to your email: no password to remember.
* Use Pirkoo in English or Brazilian Portuguese.
* White label: show the plugin under your agency's name, description and author on your clients' Plugins screens, or hide it there.

= ⚡ Light on Your Store =

The plugin has no settings to fill in and sends nothing until you connect. Pirkoo does its work on its own servers: the plugin only answers its requests, once a day at night and when you ask. If your firewall blocks Pirkoo, it can connect the other way round.

= 🚀 Get Started in 3 Steps =

1. Install and activate Pirkoo. Nothing is sent yet.
2. On the Plugins screen, click **Connect to Pirkoo** under its name.
3. Create your Pirkoo account (14-day free trial, no credit card), or log in, and confirm the connection.

Or start in the app: **Add a store** at app.pirkoo.com checks the store, opens its plugin page to install Pirkoo, then its **Connect to Pirkoo** page, where you click the one button.

👉 **[Start your free trial](https://app.pirkoo.com/signup)**

== External services ==

The technical details of what the plugin sends, when and why.

This plugin connects your store to Pirkoo (https://app.pirkoo.com), run by MB TVARKOM SOFTWARE (Lithuania). Nothing is sent until an administrator clicks **Connect to Pirkoo** (on the Plugins screen, or on the plugin's Connect to Pirkoo page that app.pirkoo.com opens when the store is added there) and confirms on app.pirkoo.com, right under a list of what is collected, which accepts Pirkoo's Privacy Policy. Opening that page sends nothing; its button sends the browser to app.pirkoo.com with the one-time code and the app's setup token, unchanged.

Once connected, app.pirkoo.com sends requests signed with a secret shared only with your store to the plugin's routes (`/wp-json/pirkoo/v1/`), and the plugin answers with:

* **Scans** (once a day at night in your store's timezone, and when you ask): store settings and versions, database and server figures, background task health, site and security checks, order and sales counts for the last 30 days, and a profile of one checkout page load (nothing is ordered). Never customers' details, option contents, task arguments or payment settings.
* **WordPress management** (once a day, and when you open those pages): WordPress's version and each installed plugin and theme with their updates, and the PHP errors of the last 7 days, with emails, IP addresses and links removed. A plugin or theme update runs only when an Owner or Admin clicks Update; WordPress itself is never updated from Pirkoo. From 0.6, an Owner or Admin can also install and activate one of the WordPress.org plugins Pirkoo recommends (only those): the plugin downloads it from WordPress.org (`https://api.wordpress.org/plugins/info/` and `https://downloads.wordpress.org/`), as Plugins → Add New does.
* **Store records** (the last 12 months when you connect, then what changed, daily): orders with the customer's billing and shipping names, email, phone, company and addresses, the order's notes, the note written at checkout and its custom fields; registered customers; products, variations, categories and coupons. Never IP addresses, browser details, payment details or custom fields whose names suggest secrets. Pirkoo processes this data on your behalf and keeps orders 12 months; ask privacy@pirkoo.com for a data processing agreement. From 0.16, app.pirkoo.com also asks for one order or registered customer, as the daily copy sends it, when someone opens its page in Pirkoo, and no longer keeps the phone numbers, street addresses, notes and custom fields it reads that way.

**White label** (from 0.7): app.pirkoo.com also sends the name, description, author, author address and logo address your company set for the plugin, or that it should be hidden, and the plugin shows itself that way on the Plugins screen and Dashboard → Updates. From 0.8, when your company uses the app on its own domain, it also sends that domain's address, and the plugin's Open link on the Plugins screen points there. Nothing is sent back. Disconnecting removes it.

**Content slots** (from 0.11): when the agency sets up content editing in Pirkoo, the plugin can change the content slots (the `[pirkoo_slot]` shortcode and the Elementor Pro "Pirkoo slot" tag) the agency chose, and adds uploaded images to the media library. It changes nothing else on the site, and never deletes an image. app.pirkoo.com sends the slot's new text, or the image with its alt text; the plugin answers the slots' names, texts and images' addresses. Uninstalling removes the slots but keeps the images in the media library.

**Menus** (from 0.11): when the agency's team or client changes a menu in Pirkoo, the plugin changes the site's classic WordPress menus (Appearance → Menus): their items' titles, order and nesting, removing items, and adding links to existing pages, products, product categories or a web address. It never creates or changes pages. app.pirkoo.com sends the menu's items; the plugin answers the menus' names, items, where they're shown, and the titles and addresses of pages, products and categories found by a search.

**Backups** (from 0.13): every night, and when an Owner or Admin asks, the plugin exports the store's WordPress database, compresses and encrypts it on the store with a key app.pirkoo.com keeps for the store, and uploads it straight to Pirkoo's storage in the EU (Hetzner), through upload addresses app.pirkoo.com gives it for each file. From 0.15 it also backs up the site's files (wp-content, wp-config.php and .htaccess; caches, other backup plugins' archives and upgrade folders are left out), encrypted the same way; a file that hasn't changed is uploaded once and reused. Pirkoo keeps each backup 30 days.

**Restore** (from 0.14): when an Owner or Admin asks to restore store data from a backup, the plugin downloads that backup's database files from Pirkoo's storage through addresses app.pirkoo.com gives it, decrypts them on the store into temporary tables, and sends app.pirkoo.com only how many orders, refunds, coupons and customers are missing and how many products' stock differs. Nothing changes until someone confirms in Pirkoo; then the plugin adds back the missing records, never replacing one the store still has, puts stock back only if asked, sends the counts of what it added, and deletes the temporary tables.

From 0.15 an Owner or Admin can also restore the store setup (settings, tax rates, shipping zones) or content (posts, pages, products, categories and menus) that changed or were deleted since the backup: the plugin sends app.pirkoo.com the names of the settings and the titles of the items that differ, with the settings' old and new values (values that look like passwords, keys or tokens are hidden), and puts back only what someone picks. Or the whole site: the plugin sends only how many tables and files the backup has and how many files differ; once someone confirms by typing the store's address, Pirkoo takes a new backup first, then the plugin swaps in the backup's tables at once and writes only the files that differ, each checked against its hash. The site's address, Pirkoo's connection, wp-config.php and Pirkoo's own folder stay as they are; tables and files added since the backup are kept.

In relay mode (only for a store whose firewall blocks Pirkoo, and only if an administrator accepts it), the plugin fetches the same requests from app.pirkoo.com and sends back the same answers, every 5 minutes.

Without the plugin, app.pirkoo.com checks your home page every 5 minutes, reads up to 200 of your public pages once a week for broken links, and once a day sends only your home page's address to Google PageSpeed Insights (terms: https://developers.google.com/terms, privacy: https://policies.google.com/privacy). Vulnerabilities come from Wordfence Intelligence's public list (https://www.wordfence.com/threat-intel/); nothing about your store is sent to Wordfence.

For its core files check, the plugin asks WordPress.org (`https://api.wordpress.org/core/checksums/1.0/`) for the official checksums of your WordPress version and language, as WordPress does for its own updates. WordPress.org's privacy policy: https://wordpress.org/about/privacy/

To stop, click **Disconnect from Pirkoo** on the Plugins screen (**Disconnect** when the plugin shows under your agency's name; when it's hidden there, turn off hiding in Pirkoo's Settings → White label first, or deactivate it with WP-CLI). Uninstalling deletes the plugin's settings, secret and data from your store; to have Pirkoo's copies deleted sooner than their retention periods, email privacy@pirkoo.com.

* Privacy Policy, with everything collected and how long it's kept: https://pirkoo.com/privacy/ (also shipped with the plugin, `legal/privacy-policy.txt`)
* Terms of Use: https://pirkoo.com/terms/ (also shipped with the plugin, `legal/terms-of-use.txt`)
* White Label Data Processing Addendum, for companies that use the app on their own domain: https://pirkoo.com/white-label-dpa/ (also shipped with the plugin, `legal/white-label-addendum.txt`)

== Frequently Asked Questions ==

= How is the health score worked out? =

Pirkoo's scanner runs 44 checks, stage by stage: server, store pages, front end, database, background tasks, platform, security and email. Every problem a check finds lowers the score by a share of what's left: more for the cart, checkout, HTTPS, search visibility and registration, less for upkeep issues. Checks that couldn't be measured, or don't apply to your site (for example, search engines blocked on a staging site), are left out. A score of 80–100 is low risk, 50–79 moderate and 0–49 high. Click a check in the app to see what was measured and against which reference.

= Does it slow down my store? =

No. Apart from adding one to a daily total when a shopper adds to cart, opens the checkout or orders, the plugin runs only when Pirkoo scans the store (once a day, at night in your store's timezone, and when you ask): it collects its figures and loads your checkout once to profile it. Nothing runs in the background. The scanner runs on Pirkoo's servers and loads your public pages like one visitor would.

= Why does my store need to be public? =

Pirkoo's scanner measures your store from the internet, like a shopper. Stores on localhost, behind a password or in maintenance mode can't be scanned, and app.pirkoo.com needs to reach the WordPress REST API at `/wp-json/pirkoo/` (allow it in a security plugin or firewall that blocks it).

= How often is my store scanned? =

Once a day on its own, between 02:00 and 05:00 in your store's timezone (skipped if a scan ran in the 12 hours before). You can also click **Scan now** in the app, from 10 minutes after the previous scan finishes, up to 30 times a day.

= How much does Pirkoo cost? =

The plugin is free; Pirkoo, the service it connects to, is paid. A person's first plan starts with a 14-day free trial, without a credit card: sign up at https://app.pirkoo.com/signup, choose a plan and connect your stores. Add a card before the trial ends to keep the plan; without one, the company is paused.

Plans are for 10, 20 or 40 stores (more on request), paid monthly or yearly, with their prices, VAT included, on pirkoo.com and the app's Billing page. Every plan includes all of Pirkoo: every report for 12 months, the steps and plugins to fix each problem, uptime every 5 minutes with email alerts, daily PageSpeed, weekly broken links, one-click updates and installs, your whole team with roles, and white label. Plans are for businesses and are paid through Stripe; cancel at any time from the app's Billing page. A company without a plan, or holding more stores than its plan allows, is paused (dashboards and history stay; scans, the daily copies, updates and monitoring pause) until it removes stores or buys a plan.

= Does it send anything on its own? =

No. Nothing is sent before the store is connected, and after that only when app.pirkoo.com asks the plugin for a scan's data: once a day, and when someone starts a scan. To stop, disconnect the store; to remove its settings, delete the plugin.

= What if my wp-admin has another address? =

The Connect and Disconnect links are built with WordPress's own admin address (`admin_url()`), which plugins that rename wp-admin (for example to /meu-painel) change too, and app.pirkoo.com only calls `/wp-json/pirkoo/`, never wp-admin.

= Who makes Pirkoo? =

Pirkoo is made by tvarkom (MB TVARKOM SOFTWARE, Lithuania), which builds diagnostic tools for WooCommerce stores. Contact: support@pirkoo.com.

== Changelog ==

= 0.16.1 =
* The Terms of Use (version 0.4.14) and the Privacy Policy shipped with the plugin describe client reports, which an agency can now prepare for any period it chooses, not only the month before.

= 0.16.0 =
* Less shopper data kept in Pirkoo: app.pirkoo.com no longer keeps shoppers' phone numbers, street addresses, checkout notes, order notes or order custom fields. The order and customer pages read them from your store when they open, through a new signed request for that one order or customer.

= 0.15.0 =
* File backups: each backup also holds the site's files (wp-content, wp-config.php and .htaccess), encrypted on the store with its own key. Only files that changed are uploaded again.
* Restore the store setup or content: settings, tax rates, shipping zones, posts, pages, products, categories and menus that changed or were deleted since a backup, one, some or all, after a preview.
* Restore the whole site: the database and files go back to the backup, after a preview and a new backup. The site's address, Pirkoo's connection and wp-config.php stay as they are.
* The Terms of Use (version 0.4.13) and the Privacy Policy shipped with the plugin describe file backups, restores and monthly client reports.

= 0.14.0 =
* Restore store data: from a backup in app.pirkoo.com, an Owner or Admin can add back the orders (with their items, notes and refunds), coupons and customers deleted since the backup. Pirkoo first shows what would come back; nothing changes until someone confirms. Records the store still has are never changed, and stock is put back only when asked.
* Relay mode: backups and restores asked for through relay now start (the answer was misread, and steps weren't scheduled when the app's poke arrived).
* This readme describes what backups and restores send.

= 0.13.0 =
* Backups: every night Pirkoo backs up the store's WordPress database, encrypted on the store with the store's own key, straight to Pirkoo's storage in the EU, and keeps each backup 30 days. The agency's Owners and Admins can start a backup and download a backup's database from app.pirkoo.com. The backup runs in short steps through Action Scheduler (part of WooCommerce), so it works on hosts with short PHP time limits.
* The Terms of Use (version 0.4.12) and the Privacy Policy shipped with the plugin describe backups, and name Hetzner as the provider that stores them.

= 0.12.0 =
* Orders: the agency's team, or the clients it allows, can change an order from app.pirkoo.com: its status, notes (private, or to the shopper), the items of an order not yet completed (totals recalculated, stock adjusted) and the billing and shipping details. No refunds. A change made on an order that changed in WooCommerce since Pirkoo last copied it is refused, and the app shows the current order.
* Stock: the agency's team, or the clients it allows, can set a product's or variation's stock quantity, or the stock status of a product that doesn't track it.
* The Terms of Use (version 0.4.11) and the Privacy Policy shipped with the plugin describe order and stock changes and their history.

= 0.11.1 =
* The Terms of Use (version 0.4.10) and the Privacy Policy shipped with the plugin match pirkoo.com. They describe the store and billing emails, the account activity log, the off-site backup, the agencies we contact, and, from 1 January 2027, the deletion of a disconnected store's shoppers after 30 days and of a company's stores 90 days after its paid plan ends. No code changes.

= 0.11.0 =
* Content editing: when the agency sets up content slots in Pirkoo, the `[pirkoo_slot]` shortcode and the Elementor Pro "Pirkoo slot" tag show a text or image that the agency's team, or the clients it allows, change from app.pirkoo.com, with the last 50 changes kept so a change can be undone. Uploaded images are added to the media library and never deleted.
* Menus: the agency's team, or the clients it allows, can change the site's classic WordPress menus (Appearance → Menus) from app.pirkoo.com: rename, reorder, nest and remove items, and add links to pages, products, product categories or a web address.
* The Terms of Use (version 0.4.8) and the Privacy Policy shipped with the plugin describe content editing: what changes on the store, who is responsible for what is published, and that the slots' history keeps the last 50 changes.

= 0.10.1 =
* The Terms of Use (version 0.4.7) and the Privacy Policy shipped with the plugin describe the 14-day free trial instead of the former free plan, no longer offer the 60-day money-back guarantee (companies whose plan started before 29 November 2026 keep it), and say that the stores of a trial that ends without a card, or is cancelled before its first payment, are deleted 30 days later, after an email to the Owners. No change in what the plugin does.

= 0.10.0 =
* Pirkoo is a paid service with a 14-day free trial, no credit card required: the readme says so near the top and in the FAQ, without the former free plan, and the Plugins screen shows the same short line, with a link to start the trial, while the store isn't connected. Connect to Pirkoo now opens app.pirkoo.com's signup page for people without an account, and returns to the connection after it.

= 0.9.0 =
* Add a store from app.pirkoo.com: the app can open the plugin's new Connect to Pirkoo page (for administrators who can activate plugins), which shows the store's name and one button. Opening the page connects nothing; clicking the button connects the store as Connect to Pirkoo on the Plugins screen does, and returns the app's setup token with it. The Plugins screen link works as before.

= 0.8.0 =
* For agencies that use app.pirkoo.com on their own domain: the plugin's Open link on the Plugins screen points to that domain, and with a white label it takes the plugin's new name ("Open Agency Care") instead of naming Pirkoo. The address arrives only in app.pirkoo.com's signed requests; removing the domain or disconnecting points the link back to app.pirkoo.com.

= 0.7.1 =
* The plans of app.pirkoo.com from 23 November 2026: the readme says what the free plan includes and what paid plans add; the Terms of Use (version 0.4.5) shipped with the plugin describe the free plan, monthly or yearly plans with VAT included and a 60-day money-back guarantee, and the Privacy Policy what is copied and kept for a store on the free plan. No change in what the plugin does.

= 0.7.0 =
* White label: the company managing the store can set, at app.pirkoo.com, the name, description, author and logo the plugin shows on the Plugins screen and Dashboard → Updates, or hide it there. Disconnecting removes it.

= 0.6.2 =
* The Plugins screen now lists the plugin simply as "Pirkoo".

= 0.6.1 =
* WordPress itself is no longer updated from app.pirkoo.com: the app shows the update waiting and links to the store's Dashboard → Updates. Plugin and theme updates are unchanged.

= 0.6.0 =
* Install and activate from app.pirkoo.com: an Owner or Admin can install one of the WordPress.org plugins Pirkoo recommends for a problem it found, and the plugin activates it. Only those plugins can be installed this way.
* Fix: an update from app.pirkoo.com on a server where WordPress can't write to its own files (it would ask for FTP details) could be reported as done although nothing changed. Plugin and theme updates and installs now check first and say why they can't.

= 0.5.0 =
* The records app.pirkoo.com copies now carry what its order, customer, product and coupon pages show: billing and shipping addresses, order notes, the note written at checkout, custom fields (leaving out any whose name suggests a secret, card details, an IP address or a user agent), fee and shipping lines, the payment method's id, how and from where an order came (WooCommerce's order attribution), customers' roles, product page and image addresses, and coupons' restrictions. Each scan also sends the address of the store's wp-admin, for the app's Edit links. The Privacy Policy shipped with the plugin lists them.

= 0.4.8 =
* The orders app.pirkoo.com copies now carry their fees and the names of their shipping methods, for the Sales reports. The Privacy Policy shipped with the plugin lists them.

= 0.4.7 =
* Plan prices are shown only in the app: removed from the plugin page and from the Terms of Use (version 0.4.4) shipped with the plugin.

= 0.4.6 =
* Paid plans for more stores on app.pirkoo.com: the readme, the Terms of Use (version 0.4.3) and the Privacy Policy shipped with the plugin describe them.

= 0.4.5 =
* A person's first company on app.pirkoo.com is now free for 1 store: the readme, the Terms of Use (version 0.4.2) and the Privacy Policy shipped with the plugin say so.

= 0.4.4 =
* Plugin page wording.

= 0.4.3 =
* A shorter plugin page.

= 0.4.2 =
* A new name, Pirkoo - Multi-Store WooCommerce Manager - Monitoring & Reports, and a new plugin page.

= 0.4.1 =
* Pirkoo is now the Multi-Store WooCommerce Manager.
* A person's first company on app.pirkoo.com is free for up to 3 stores, with no time limit: the readme, the Terms of Use (version 0.4.1) and the Privacy Policy shipped with the plugin say so, and no longer describe a 14-day trial.

= 0.4.0 =
* Relay mode, for a store whose firewall blocks app.pirkoo.com: when the app can't reach the plugin, it offers to connect the other way round, and the store then calls app.pirkoo.com for its requests (when the app asks, and every 5 minutes).
* In Brazilian Portuguese too, as is app.pirkoo.com (choose the language in its account menu).
* Works behind more firewalls: the plugin's own signed routes pass a site that blocks the REST API for visitors who aren't logged in, and app.pirkoo.com reaches the plugin through `?rest_route=` when `/wp-json/` is blocked.
* Plugins, themes and WordPress core in app.pirkoo.com, with their updates, an Update button for Owners and Admins, known vulnerabilities and the store's PHP errors of the last 7 days.
* Each scan sends the installed plugins' folder names and whether each is active, so app.pirkoo.com can tick the recommended plugins your store already has.
* app.pirkoo.com shows your store's orders, refunds, customers, products, variations, categories, top sellers, products bought together, stock velocity, variation attributes and coupons: the plugin answers its signed requests for them (the last 12 months when you connect, then what changed, once a day).

= 0.3.2 =
* The readme and the suggested privacy policy text describe Pirkoo's daily scans, and link the Terms of Use at https://pirkoo.com/terms/.
* The Privacy Policy and Terms of Use shipped with the plugin cover app.pirkoo.com: accounts, companies and daily scans.

= 0.3.1 =
* Stores with plain permalinks or WordPress in a subfolder can connect: the plugin tells Pirkoo its REST address.
* Each scan sends the titles your store gives its payment and shipping methods, so the app shows them as your shoppers see them.

= 0.3.0 =
* Pirkoo becomes a connector to app.pirkoo.com: Connect to Pirkoo and Disconnect from Pirkoo on the Plugins screen; scans start in the app, which asks the plugin for the store's data with signed requests.
* The WooCommerce → Pirkoo page, its dashboard and the store's key are removed (an update from 0.2.x deletes the key: connect the store again).
* The store's name, timezone, date and time formats and language are sent with each scan, for the app's pages.

= 0.2.3 =
* Everything the plugin creates on your site is named after Pirkoo: its settings, its table of daily totals, its page's styles and the address the service checks when connecting (`/wp-json/pirkoo/v1/verify`).

= 0.2.2 =
* Pirkoo's own address: the plugin now talks to https://api.pirkoo.com; the Privacy Policy is at https://pirkoo.com/privacy/; help at support@pirkoo.com and privacy requests at privacy@pirkoo.com.

= 0.2.1 =
* The privacy policy shipped with the plugin is the current text, the same as tvarkom.com/privacy/.

= 0.2.0 =
* The plugin's page is WooCommerce → Pirkoo.
* A new dashboard: the store summary, the store health score with how many checks it's based on, what needs attention first, your store's health trends, and your store's profile (sales and checkout as counted, catalog, operations, traffic and marketing).
* Every check now counts towards the score, by how much it matters; earlier scores keep the scoring model they were made with and aren't compared with new ones.
* The scan also sends the site's WordPress environment type, so a staging copy isn't marked down for blocking search engines or showing debug output.
* The store pipeline: every check as a coloured job, with what was measured and its reference.
* New checks: compression, WordPress and theme updates, debug output, search engine visibility, MyISAM tables and character set, expired transients, administrators and the file editor; upload limit, PHP extensions, disk space, server load and memory; paused plugins, fatal errors, automatic updates and permalinks; database latency and clutter; core files against WordPress.org's checksums, readable files, wp-config.php permissions, an "admin" username and open registration.
* Each scan now sends more store data (business context and a profile of one checkout page load), plus the site checks above, listed under External services; the plugin keeps a small table of daily shop totals.

= 0.1.0 =
* First release: scan on demand (once a week), and a dashboard with the score, the points lost, server response, homepage weight, database and server figures, HTTPS and email records, and the score over time.
