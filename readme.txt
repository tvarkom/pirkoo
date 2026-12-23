=== Pirkoo: All-in-One WooCommerce Management and Analytics Panel ===
Contributors: tvarkom
Tags: woocommerce, admin panel, monitoring, reports, uptime
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.18.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage, monitor and report on all your WooCommerce shops from one panel, with your team.

== Description ==

Connect your WooCommerce shops to **Pirkoo** and see every shop's health, sales and upkeep in one place, with your team, and act on what needs attention.

**Heads up:** Pirkoo is a paid service. The plugin connects your shop to app.pirkoo.com, where plans start from 1 shop. You can try it free for 14 days, no credit card required. **[Start your free trial](https://app.pirkoo.com/signup)**

= What is Pirkoo? =

Pirkoo is the all-in-one WooCommerce management and analytics panel for shop owners and for the agencies that look after them. Connect a shop in a click: Pirkoo checks it every day, watches it around the clock and turns its orders, customers and products into clear reports, next to all your other shops.

**At a glance:**

* ✅ A health score for every shop, from 44 checks
* ✅ Uptime monitoring every 5 minutes, with email alerts
* ✅ A daily performance test with Google PageSpeed
* ✅ A weekly hunt for broken links and images
* ✅ Plugin and theme updates in one click; WordPress updates pointed out
* ✅ Known vulnerabilities and PHP errors
* ✅ Orders, refunds, customers and coupons, with order and stock changes
* ✅ Product, category and stock reports
* ✅ Nightly backups of the database and files, encrypted, kept 30 days, with restores of shop data, setup, content or the whole site
* ✅ Teams with roles, for shop owners, agencies and their clients
* ✅ In English and Brazilian Portuguese
* 💥 14-day free trial, no credit card required (see the FAQ)

= 🩺 Shop Health Score =

Every shop gets a **score out of 100** and a risk level, updated every day. Pirkoo looks at your shop the way a shopper does, and from the inside: speed, cart and checkout, database, background tasks, security and email.

* See each shop's score and how it changed over time.
* The problems that cost the most come first.
* Short steps to fix each one, with recommended plugins.
* Every check at a glance, in red, orange, yellow or green.
* A checkout speed test from inside your shop, to find what slows it down.

= 📈 Uptime & Performance Monitoring =

Know your shop is down before your customers tell you.

* Your home page is checked every 5 minutes.
* An email when a shop goes down, and another when it's back.
* Response times and HTTPS certificate expiry.
* A daily Google PageSpeed test, on mobile and desktop.
* Every week, up to 200 pages checked for broken links and images.

= 🔄 Updates & Security =

Keep every shop up to date without logging in to each one.

* Every shop's plugins, themes and WordPress version, with the updates waiting.
* Update plugins and themes in one click from Pirkoo; WordPress updates are shown, and done from your shop's admin.
* Install and activate the WordPress.org plugins Pirkoo recommends for a problem it found, from Pirkoo.
* Known vulnerabilities in what you have installed.
* The PHP errors of the last 7 days, grouped.
* Warnings about exposed backups, error messages shown to visitors, open registration and more.

= 🛒 Sales Reports =

Your shops' orders and customers, updated every day, without slowing the shops down.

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

= 👥 Made for Shop Owners, Agencies & Teams =

* All your shops, or all your clients' shops, in one dashboard.
* Invite your team as Owners, Admins, Members or Viewers.
* Log in with a 6-digit code sent to your email: no password to remember.
* Use Pirkoo in English or Brazilian Portuguese.
* White label (Growth and Business plans, with an active paid subscription): show the plugin under your agency's name, description and author on your clients' Plugins screens, or hide it there.

= ⚡ Light on Your Shop =

The plugin has no settings to fill in and sends nothing until you connect. Pirkoo does its work on its own servers: the plugin only answers its requests, once a day at night and when you ask. If your firewall blocks Pirkoo, it can connect the other way round.

= 🚀 Get Started in 3 Steps =

1. Install and activate Pirkoo. Nothing is sent yet.
2. On the Plugins screen, click **Connect to Pirkoo** under its name.
3. Create your Pirkoo account (14-day free trial, no credit card), or log in, and confirm the connection.

Or start in the app: **Add a shop** at app.pirkoo.com checks the shop, opens its plugin page to install Pirkoo, then its **Connect to Pirkoo** page, where you click the one button.

👉 **[Start your free trial](https://app.pirkoo.com/signup)**

== Frequently Asked Questions ==

= How is the health score worked out? =

Pirkoo's scanner runs 44 checks, stage by stage: server, shop pages, front end, database, background tasks, platform, security and email. Every problem a check finds lowers the score by a share of what's left: more for the cart, checkout, HTTPS, search visibility and registration, less for upkeep issues. Checks that couldn't be measured, or don't apply to your site (for example, search engines blocked on a staging site), are left out. A score of 80–100 is low risk, 50–79 moderate and 0–49 high. Click a check in the app to see what was measured and against which reference.

= Does it slow down my shop? =

No. Apart from adding one to a daily total when a shopper adds to cart, opens the checkout or orders, the plugin runs only when Pirkoo scans the shop (once a day, at night in your shop's timezone, and when you ask): it collects its figures and loads your checkout once to profile it. Nothing runs in the background. The scanner runs on Pirkoo's servers and loads your public pages like one visitor would.

= Why does my shop need to be public? =

Pirkoo's scanner measures your shop from the internet, like a shopper. Shops on localhost, behind a password or in maintenance mode can't be scanned, and app.pirkoo.com needs to reach the WordPress REST API at `/wp-json/pirkoo/` (allow it in a security plugin or firewall that blocks it).

= How often is my shop scanned? =

Once a day on its own, between 02:00 and 05:00 in your shop's timezone (skipped if a scan ran in the 12 hours before). You can also click **Scan now** in the app, from 10 minutes after the previous scan finishes, up to 30 times a day.

= How much does Pirkoo cost? =

The plugin is free; Pirkoo, the service it connects to, is paid. A person's first plan starts with a 14-day free trial, without a credit card: sign up at https://app.pirkoo.com/signup, choose a plan and connect your shops. The trial starts in the app, with no Stripe screen. Subscribe before it ends to keep the plan; without a subscription, the account is locked when the trial ends, only its Owner can open the app to choose a plan, and its shops pause. If no plan is bought, the shops and their data are deleted 90 days after the trial ends; Owners are emailed at least 7 days before.

Plans are Solo (1 shop), Growth (up to 5 shops) and Business (up to 10 shops), with more on request, paid monthly or yearly, with their prices, VAT included, on pirkoo.com and the app's Billing page. Every plan includes every report for 12 months, the steps and plugins to fix each problem, uptime every 5 minutes with email alerts, daily PageSpeed, weekly broken links, one-click updates and installs, and your whole team with roles. Growth and Business also include white label and your own domain for the app, with an active paid subscription (not during the trial). Plans are for businesses and are paid through Stripe; subscribe or cancel at any time from the app's Billing page. A company whose trial ended without a subscription, or whose paid plan ended (not while Stripe retries a payment), is locked: only its Owner can open the app, to choose a plan and subscribe, and its shops pause. A company holding more shops than its plan allows keeps its pages and history; its scans, daily copies, updates and monitoring pause until it removes shops or buys a plan.

= Does it send anything on its own? =

No. Nothing is sent before the shop is connected, and after that only when app.pirkoo.com asks the plugin for a scan's data: once a day, and when someone starts a scan. To stop, disconnect the shop; to remove its settings, delete the plugin.

= What if my wp-admin has another address? =

The Connect and Disconnect links are built with WordPress's own admin address (`admin_url()`), which plugins that rename wp-admin (for example to /meu-painel) change too, and app.pirkoo.com only calls `/wp-json/pirkoo/`, never wp-admin.

= Who makes Pirkoo? =

Pirkoo is made by tvarkom (MB TVARKOM SOFTWARE, Lithuania), which builds diagnostic tools for WooCommerce shops. Contact: support@pirkoo.com.

== Screenshots ==

1. All your shops in one dashboard, with each shop's health score and what needs attention.
2. Every check in the health scan, with what was measured, how to fix it and plugins that can help.
3. Uptime monitoring every 5 minutes, with response time, HTTPS certificate expiry and incidents.
4. Sales reports with net revenue, orders, refunds and what sold.
5. Top-selling products and categories.
6. Client reports with sales, care and the work done, ready to edit and send.
7. Nightly encrypted backups of the shop's database and files, kept for 30 days, with restores.
8. White label (Growth and Business, with an active paid subscription): show the plugin under your agency's name in your clients' WordPress admin.

== Changelog ==

= 0.18.4 =
* Wording: the plugin's messages and its readme say "shop" instead of "store", and the Privacy Policy (23 December 2026) and Terms of Use 0.4.26 use it too (PIRKOO-347). No change in what the plugin does.

= 0.18.3 =
* Legal texts updated: the Privacy Policy (23 December 2026) now covers the free shop-down alert on pirkoo.com, and the Terms of Use 0.4.25 (23 December 2026) add the free tools on pirkoo.com (PIRKOO-347). No change in what the plugin does.

= 0.18.2 =
* Legal texts updated: Terms of Use 0.4.24 (15 December 2026) now says the app downloads orders, refunds, customers, products, coupons and reports as CSV files, and still has no full-shop archive export (PIRKOO-312). No change in what the plugin does.

= 0.18.1 =
* Pairing page: a note under the Copy code button that the window can be closed now (PIRKOO-335). No change in what the plugin does.

= 0.18.0 =
* Connect from the Add a shop screen with a one-time pairing code shown in the shop's admin after activation (PIRKOO-335). The code works once, within 10 minutes, and is dropped after 5 wrong attempts.

= 0.17.14 =
* Readme: tested up to WordPress 7.2 (PIRKOO-335). No change in what the plugin does.

= 0.17.13 =
* Readme: product screenshots added to the WordPress.org directory (PIRKOO-332). No change in what the plugin does.

= 0.17.12 =
* Readme: login is with a 6-digit code sent by email, not a link (PIRKOO-326).
* Privacy Policy corrected to match what the app does (14 December 2026): Owners and Admins can change every product field the app offers; Members and the Customers the company allows change only its stock, description, short description and categories; tags stay as the shop has them (PIRKOO-327). No change in what the plugin does.

= 0.17.11 =
* Legal texts updated for the free trial started in the app (PIRKOO-325): Terms of Use 0.4.23 (14 December 2026) and Privacy Policy (14 December 2026) say the trial starts in Pirkoo without Stripe, white label and the own domain need an active paid plan, and an account is locked when the trial ends without a subscription or a paid plan ends unpaid or cancelled. The readme says the same. No change in what the plugin does.

= 0.17.10 =
* Legal texts corrected: Terms of Use 0.4.22 (14 December 2026). Deleted data can remain in database snapshots for up to 5 days and in the off-site backup for up to 7 days; the Privacy Policy already described both. No change in what the plugin does.

= 0.17.9 =
* Legal texts corrected to match what the app does: Terms of Use 0.4.21 (14 December 2026) and Privacy Policy (14 December 2026). Owners and Admins see the shoppers' data, and a Customer for the shops given to them; Members and Viewers see the orders, products and reports without what identifies the shoppers. Members change an existing order's status, notes and items but not its billing or shipping details. No change in what the plugin does.

= 0.17.8 =
* New name on WordPress.org: Pirkoo: All-in-One WooCommerce Management and Analytics Panel. Terms of Use 0.4.20; the suggested privacy notice describes the shoppers' fields read live. No change in what the plugin does.

= 0.17.7 =
* Legal texts corrected to match what the app does: Terms of Use 0.4.19 (12 December 2026) and Privacy Policy (12 December 2026). The first copy holds the last 12 months of orders and refunds, and customers, products and coupons from the shop's beginning; phone numbers, street lines, checkout notes, order notes and custom fields are read live and not kept, except an order's address change in the history; WordPress itself is updated in wp-admin; setup and content restores are from 0.14. No change in what the plugin does.

= 0.17.6 =
* Legal texts updated for the 90-day retention: Terms of Use 0.4.18 (12 December 2026), Privacy Policy (12 December 2026) and White Label DPA 1.1. No change in what the plugin does.

= 0.17.5 =
* New name on WordPress.org: Pirkoo: WooCommerce Panel for Shop Owners and Agencies. The Terms of Use (version 0.4.16) and the suggested privacy policy text describe Pirkoo the same way. No change in what the plugin does.

= 0.17.4 =
* The Terms of Use (version 0.4.15) shipped with the plugin say what Members and Customers can change: Members, a shop's existing orders and stock; Customers, where the company allows it, content slots and menus, existing orders and stock. No change in what the plugin does.

= 0.17.3 =
* Readme: Pirkoo is for shop owners and agencies, and the plans are Solo (1 shop), Growth (5) and Business (10); white label comes with Growth and Business. No change in what the plugin does.

= 0.17.2 =
* Privacy Policy updated (8 December 2026): it describes changing a shop's orders, customers, coupons and products from the app, the history kept, and refunds recorded in WooCommerce without moving money. No change in what the plugin does.

= 0.17.1 =
* Pirkoo no longer creates or deletes customers, products or product variations, and no longer creates product tags from the app. Editing an existing customer, product or variation stays; creating or deleting them stays in WordPress. Coupons and orders are unchanged.

= 0.17.0 =
* Manage orders, customers, coupons and products from app.pirkoo.com, with the roles your agency sets. Owners and Admins can create, change and delete; Members and clients can make the changes allowed to them.
* Orders: a manual order, coupons, totals, payment and fulfillment, refunds recorded in WooCommerce without calling the payment gateway, and trash or permanent delete.
* Customers: create, change and delete a customer and their addresses; creating a WordPress account never shows or emails a password.
* Coupons: create, change and delete a coupon, its discount, expiry, usage and spend limits, and product and category restrictions.
* Products: create, change and delete simple and variable products, with prices, stock, categories, pictures from the shop's media library, attributes and variations.
* Every change checks that the record didn't change in the shop since it was loaded, keeps its own history and appears in the app's activity log.

= 0.16.2 =
* New name on WordPress.org: Pirkoo – Multi-Shop WooCommerce Manager for Agencies, and a new banner. No code changes.

= 0.16.1 =
* The Terms of Use (version 0.4.14) and the Privacy Policy shipped with the plugin describe client reports, which an agency can now prepare for any period it chooses, not only the month before.

= 0.16.0 =
* Less shopper data kept in Pirkoo: app.pirkoo.com no longer keeps shoppers' phone numbers, street addresses, checkout notes, order notes or order custom fields. The order and customer pages read them from your shop when they open, through a new signed request for that one order or customer.

= 0.15.0 =
* File backups: each backup also holds the site's files (wp-content, wp-config.php and .htaccess), encrypted on the shop with its own key. Only files that changed are uploaded again.
* Restore the shop setup or content: settings, tax rates, shipping zones, posts, pages, products, categories and menus that changed or were deleted since a backup, one, some or all, after a preview.
* Restore the whole site: the database and files go back to the backup, after a preview and a new backup. The site's address, Pirkoo's connection and wp-config.php stay as they are.
* The Terms of Use (version 0.4.13) and the Privacy Policy shipped with the plugin describe file backups, restores and monthly client reports.

= 0.14.0 =
* Restore shop data: from a backup in app.pirkoo.com, an Owner or Admin can add back the orders (with their items, notes and refunds), coupons and customers deleted since the backup. Pirkoo first shows what would come back; nothing changes until someone confirms. Records the shop still has are never changed, and stock is put back only when asked.
* Relay mode: backups and restores asked for through relay now start (the answer was misread, and steps weren't scheduled when the app's poke arrived).
* This readme describes what backups and restores send.

= 0.13.0 =
* Backups: every night Pirkoo backs up the shop's WordPress database, encrypted on the shop with the shop's own key, straight to Pirkoo's storage in the EU, and keeps each backup 30 days. The agency's Owners and Admins can start a backup and download a backup's database from app.pirkoo.com. The backup runs in short steps through Action Scheduler (part of WooCommerce), so it works on hosts with short PHP time limits.
* The Terms of Use (version 0.4.12) and the Privacy Policy shipped with the plugin describe backups, and name Hetzner as the provider that shops them.

= 0.12.0 =
* Orders: the agency's team, or the clients it allows, can change an order from app.pirkoo.com: its status, notes (private, or to the shopper), the items of an order not yet completed (totals recalculated, stock adjusted) and the billing and shipping details. No refunds. A change made on an order that changed in WooCommerce since Pirkoo last copied it is refused, and the app shows the current order.
* Stock: the agency's team, or the clients it allows, can set a product's or variation's stock quantity, or the stock status of a product that doesn't track it.
* The Terms of Use (version 0.4.11) and the Privacy Policy shipped with the plugin describe order and stock changes and their history.

= 0.11.1 =
* The Terms of Use (version 0.4.10) and the Privacy Policy shipped with the plugin match pirkoo.com. They describe the shop and billing emails, the account activity log, the off-site backup, the agencies we contact, and, from 1 January 2027, the deletion of a disconnected shop's shoppers after 30 days and of a company's shops 90 days after its paid plan ends. No code changes.

= 0.11.0 =
* Content editing: when the agency sets up content slots in Pirkoo, the `[pirkoo_slot]` shortcode and the Elementor Pro "Pirkoo slot" tag show a text or image that the agency's team, or the clients it allows, change from app.pirkoo.com, with the last 50 changes kept so a change can be undone. Uploaded images are added to the media library and never deleted.
* Menus: the agency's team, or the clients it allows, can change the site's classic WordPress menus (Appearance → Menus) from app.pirkoo.com: rename, reorder, nest and remove items, and add links to pages, products, product categories or a web address.
* The Terms of Use (version 0.4.8) and the Privacy Policy shipped with the plugin describe content editing: what changes on the shop, who is responsible for what is published, and that the slots' history keeps the last 50 changes.

= 0.10.1 =
* The Terms of Use (version 0.4.7) and the Privacy Policy shipped with the plugin describe the 14-day free trial instead of the former free plan, no longer offer the 60-day money-back guarantee (companies whose plan started before 29 November 2026 keep it), and say that the shops of a trial that ends without a card, or is cancelled before its first payment, are deleted 30 days later, after an email to the Owners. No change in what the plugin does.

= 0.10.0 =
* Pirkoo is a paid service with a 14-day free trial, no credit card required: the readme says so near the top and in the FAQ, without the former free plan, and the Plugins screen shows the same short line, with a link to start the trial, while the shop isn't connected. Connect to Pirkoo now opens app.pirkoo.com's signup page for people without an account, and returns to the connection after it.

= 0.9.0 =
* Add a shop from app.pirkoo.com: the app can open the plugin's new Connect to Pirkoo page (for administrators who can activate plugins), which shows the shop's name and one button. Opening the page connects nothing; clicking the button connects the shop as Connect to Pirkoo on the Plugins screen does, and returns the app's setup token with it. The Plugins screen link works as before.

= 0.8.0 =
* For agencies that use app.pirkoo.com on their own domain: the plugin's Open link on the Plugins screen points to that domain, and with a white label it takes the plugin's new name ("Open Agency Care") instead of naming Pirkoo. The address arrives only in app.pirkoo.com's signed requests; removing the domain or disconnecting points the link back to app.pirkoo.com.

= 0.7.1 =
* The plans of app.pirkoo.com from 23 November 2026: the readme says what the free plan includes and what paid plans add; the Terms of Use (version 0.4.5) shipped with the plugin describe the free plan, monthly or yearly plans with VAT included and a 60-day money-back guarantee, and the Privacy Policy what is copied and kept for a shop on the free plan. No change in what the plugin does.

= 0.7.0 =
* White label: the company managing the shop can set, at app.pirkoo.com, the name, description, author and logo the plugin shows on the Plugins screen and Dashboard → Updates, or hide it there. Disconnecting removes it.

= 0.6.2 =
* The Plugins screen now lists the plugin simply as "Pirkoo".

= 0.6.1 =
* WordPress itself is no longer updated from app.pirkoo.com: the app shows the update waiting and links to the shop's Dashboard → Updates. Plugin and theme updates are unchanged.

= 0.6.0 =
* Install and activate from app.pirkoo.com: an Owner or Admin can install one of the WordPress.org plugins Pirkoo recommends for a problem it found, and the plugin activates it. Only those plugins can be installed this way.
* Fix: an update from app.pirkoo.com on a server where WordPress can't write to its own files (it would ask for FTP details) could be reported as done although nothing changed. Plugin and theme updates and installs now check first and say why they can't.

= 0.5.0 =
* The records app.pirkoo.com copies now carry what its order, customer, product and coupon pages show: billing and shipping addresses, order notes, the note written at checkout, custom fields (leaving out any whose name suggests a secret, card details, an IP address or a user agent), fee and shipping lines, the payment method's id, how and from where an order came (WooCommerce's order attribution), customers' roles, product page and image addresses, and coupons' restrictions. Each scan also sends the address of the shop's wp-admin, for the app's Edit links. The Privacy Policy shipped with the plugin lists them.

= 0.4.8 =
* The orders app.pirkoo.com copies now carry their fees and the names of their shipping methods, for the Sales reports. The Privacy Policy shipped with the plugin lists them.

= 0.4.7 =
* Plan prices are shown only in the app: removed from the plugin page and from the Terms of Use (version 0.4.4) shipped with the plugin.

= 0.4.6 =
* Paid plans for more shops on app.pirkoo.com: the readme, the Terms of Use (version 0.4.3) and the Privacy Policy shipped with the plugin describe them.

= 0.4.5 =
* A person's first company on app.pirkoo.com is now free for 1 shop: the readme, the Terms of Use (version 0.4.2) and the Privacy Policy shipped with the plugin say so.

= 0.4.4 =
* Plugin page wording.

= 0.4.3 =
* A shorter plugin page.

= 0.4.2 =
* A new name, Pirkoo - Multi-Shop WooCommerce Manager - Monitoring & Reports, and a new plugin page.

= 0.4.1 =
* Pirkoo is now the Multi-Shop WooCommerce Manager.
* A person's first company on app.pirkoo.com is free for up to 3 shops, with no time limit: the readme, the Terms of Use (version 0.4.1) and the Privacy Policy shipped with the plugin say so, and no longer describe a 14-day trial.

= 0.4.0 =
* Relay mode, for a shop whose firewall blocks app.pirkoo.com: when the app can't reach the plugin, it offers to connect the other way round, and the shop then calls app.pirkoo.com for its requests (when the app asks, and every 5 minutes).
* In Brazilian Portuguese too, as is app.pirkoo.com (choose the language in its account menu).
* Works behind more firewalls: the plugin's own signed routes pass a site that blocks the REST API for visitors who aren't logged in, and app.pirkoo.com reaches the plugin through `?rest_route=` when `/wp-json/` is blocked.
* Plugins, themes and WordPress core in app.pirkoo.com, with their updates, an Update button for Owners and Admins, known vulnerabilities and the shop's PHP errors of the last 7 days.
* Each scan sends the installed plugins' folder names and whether each is active, so app.pirkoo.com can tick the recommended plugins your shop already has.
* app.pirkoo.com shows your shop's orders, refunds, customers, products, variations, categories, top sellers, products bought together, stock velocity, variation attributes and coupons: the plugin answers its signed requests for them (the last 12 months when you connect, then what changed, once a day).

= 0.3.2 =
* The readme and the suggested privacy policy text describe Pirkoo's daily scans, and link the Terms of Use at https://pirkoo.com/terms/.
* The Privacy Policy and Terms of Use shipped with the plugin cover app.pirkoo.com: accounts, companies and daily scans.

= 0.3.1 =
* Shops with plain permalinks or WordPress in a subfolder can connect: the plugin tells Pirkoo its REST address.
* Each scan sends the titles your shop gives its payment and shipping methods, so the app shows them as your shoppers see them.

= 0.3.0 =
* Pirkoo becomes a connector to app.pirkoo.com: Connect to Pirkoo and Disconnect from Pirkoo on the Plugins screen; scans start in the app, which asks the plugin for the shop's data with signed requests.
* The WooCommerce → Pirkoo page, its dashboard and the shop's key are removed (an update from 0.2.x deletes the key: connect the shop again).
* The shop's name, timezone, date and time formats and language are sent with each scan, for the app's pages.

= 0.2.3 =
* Everything the plugin creates on your site is named after Pirkoo: its settings, its table of daily totals, its page's styles and the address the service checks when connecting (`/wp-json/pirkoo/v1/verify`).

= 0.2.2 =
* Pirkoo's own address: the plugin now talks to https://api.pirkoo.com; the Privacy Policy is at https://pirkoo.com/privacy/; help at support@pirkoo.com and privacy requests at privacy@pirkoo.com.

= 0.2.1 =
* The privacy policy shipped with the plugin is the current text, the same as tvarkom.com/privacy/.

= 0.2.0 =
* The plugin's page is WooCommerce → Pirkoo.
* A new dashboard: the shop summary, the shop health score with how many checks it's based on, what needs attention first, your shop's health trends, and your shop's profile (sales and checkout as counted, catalog, operations, traffic and marketing).
* Every check now counts towards the score, by how much it matters; earlier scores keep the scoring model they were made with and aren't compared with new ones.
* The scan also sends the site's WordPress environment type, so a staging copy isn't marked down for blocking search engines or showing debug output.
* The shop pipeline: every check as a coloured job, with what was measured and its reference.
* New checks: compression, WordPress and theme updates, debug output, search engine visibility, MyISAM tables and character set, expired transients, administrators and the file editor; upload limit, PHP extensions, disk space, server load and memory; paused plugins, fatal errors, automatic updates and permalinks; database latency and clutter; core files against WordPress.org's checksums, readable files, wp-config.php permissions, an "admin" username and open registration.
* Each scan now sends more shop data (business context and a profile of one checkout page load), plus the site checks above, listed in the Privacy Policy; the plugin keeps a small table of daily shop totals.

= 0.1.0 =
* First release: scan on demand (once a week), and a dashboard with the score, the points lost, server response, homepage weight, database and server figures, HTTPS and email records, and the score over time.
