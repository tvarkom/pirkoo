# Development

`readme.txt` is the WordPress.org readme for store owners. This file is for working on the code.

The plugin is procedural WordPress code: a main file and `includes/`, every function, constant,
option, table, CSS class and REST route prefixed `pirkoo` / `PIRKOO` (since 0.2.3; nothing on a
store carries another name). It supports PHP 7.4+ and WordPress 6.5+, and
needs WooCommerce. Text domain: `pirkoo`, the WordPress.org slug
(it must always equal the slug). The plugin is called Pirkoo; "the all-in-one WooCommerce management and analytics panel"
is its description, never its name. The repo and folder are `pirkoo`.

## How it works

Since 0.3.0 the plugin is a connector to app.pirkoo.com, with no screen in wp-admin (the app's
repo, `docs/archive/PROPOSAL-0.3.0.md` 3.5, has the protocol).

```
Plugins screen: Connect to Pirkoo ──▶ admin-post pirkoo_connect: one-time code (10 min)
        ──▶ browser to app.pirkoo.com/connect?store=…&code=…  ──▶ an Owner or Admin confirms
        ◀── app: POST /wp-json/pirkoo/v1/connect {code} ──▶ {secret} (stored in the option pirkoo)
App "Scan now" ──▶ POST /wp-json/pirkoo/v1/collect (signed) ──▶ the store's data ──▶ gateway
Plugins screen: Disconnect from Pirkoo ──▶ POST app/api/stores/disconnect (signed), secret deleted
App "Disconnect" ──▶ POST /wp-json/pirkoo/v1/disconnect (signed) ──▶ secret deleted
```

- Nothing is collected or sent before the store is connected, and then only when the app asks.
- Signed requests: headers `X-Pirkoo-Timestamp` and `X-Pirkoo-Signature`, the hex HMAC-SHA256 with
  the secret of timestamp, method, the route as `/wp-json/pirkoo/v1/<route>` (whatever the site's
  REST address) and the body's sha256,
  one per line (`pirkoo_signature()`). Refused: more than 5 minutes of clock difference, a
  signature already used (a transient for 10 minutes), a wrong one. `tests/test-connect.php` and
  the app's `internal/storelink` tests share one signature vector: keep them in line.
- One collection at a time (`pirkoo_lock()`): a second gets 409.
- `PIRKOO_APP_URL` (default `https://app.pirkoo.com`) can be overridden in wp-config.php.
- The white label (`includes/white-label.php`, 0.7.0) may carry `app_url` (0.8.0): the company's
  own domain for the app, an https origin, sent only in the app's signed requests while that domain
  is served. Only the Plugins screen's Open link uses it (`pirkoo_app_link()`); every request to
  the app still goes to `PIRKOO_APP_URL`.
- The Connect link also sends the plugin's REST address (`rest_url( 'pirkoo/v1' )`, 0.3.1), so
  stores with plain permalinks (`?rest_route=`) or WordPress in a subfolder connect too; the app
  accepts it only on the store's own host.

## Files

| File | What it holds |
|---|---|
| `pirkoo.php` | Plugin header, constants, includes and every hook |
| `includes/settings.php` | The option `pirkoo`: secret, `connected_at`, the connection code in progress; the clean-up after an update from 0.2.x |
| `includes/connect.php` | The Plugins screen links and their handlers, the REST routes (connect, collect, disconnect), signatures, the collection lock, the suggested privacy policy text |
| `includes/menus.php` | Classic menus (PIRKOO-18): the signed route `/menus` (list, search pages/products/product categories, save a whole menu). A save is checked whole before anything changes; kept items change only title, place and, for a custom link, address; new items link only to published pages, products, product categories or an http(s) address; items not sent are removed. Block-theme navigation is out of scope |
| `includes/orders.php` | Order and stock changes (PIRKOO-161, PIRKOO-238): the signed routes `/order` (status, note, delete a private note, items, address), `/orders` (manual order, coupons, totals, payment, fulfillment, refunds, delete/trash) and `/stock` (set, adjust, stock status). WooCommerce CRUD only, so emails, hooks and stock rules behave as in wp-admin. A request carries the record's `modified` time as the app saw it; a newer store copy gets 409 with the current record (`data.order` / `data.product`, also through relay). Answers hold the record in the `/sync` shape. A refund is recorded in WooCommerce with its reason and without calling the payment gateway (`refund_payment` false), so no card data is read or stored and a refusal leaves no partial refund |
| `includes/customer.php` | Customer changes (PIRKOO-239, PIRKOO-245): the signed route `/customer` (update only). WooCommerce's customer CRUD, with field whitelists, country and email validation, and the record's `modified` time as the conflict check (409 with the current customer). It neither creates nor deletes a customer or a WordPress user: those actions return 400 and change nothing, and stay in wp-admin |
| `includes/coupons.php` | Coupon changes (PIRKOO-240): the signed route `/coupon` (create, change, delete). WooCommerce's `WC_Coupon` only; the route takes a whitelist of fields, checks each value and the products and categories it names, and leaves every field not sent as it is. A request carries the coupon's `modified` time as the app saw it; a newer store copy gets 409 with the current coupon (`data.coupon`, also through relay). Answers hold the coupon in the `/sync` shape |
| `includes/products.php` | Product changes (PIRKOO-241, PIRKOO-245): the signed route `/product` (get, options, media, save), through WooCommerce's own product objects. Owners and Admins change every field of existing simple and variable products; the app's other roles send only the fields they may change, and the route checks each one again. Prices, attributes, pictures and variations are checked whole before anything is saved, so invalid data writes nothing. Pictures are chosen from the store's media library by id; nothing is uploaded, downloaded or fetched from outside the store. A save carries the product's `modified` time and answers 409 with the current record. The route creates or deletes no product, variation or taxonomy term: a product_id of 0, a variation that would be added or deleted, and a tags field are refused with 400 and nothing changes. The app keeps the answer's `/sync`-shaped record, with every variation |
| `includes/content.php`, `class-pirkoo-elementor-slot-*.php` | Content slots (PIRKOO-47): the signed route `/content` (list, create, rename, delete, set), the `[pirkoo_slot]` shortcode, the Elementor Pro "Pirkoo slot" dynamic tags (loaded only with Elementor Pro; PHPStan knows Elementor's classes from `phpstan-elementor-stubs.php`), page cache purges. Images arrive base64 (at most 4 MB), are checked to be jpg/png/webp/gif and go into the media library marked `_pirkoo_slot`; only those can be put back by Undo, and none is ever deleted |
| `includes/metrics.php` | The store metrics sent with each scan (schema 3) |
| `includes/site-health.php` | The site checks sent as `detailed.site_health` (updates, debug output, search visibility, table engines, transients, administrators, file editor), merged with the two files below |
| `includes/server-checks.php` | Upload limit, PHP extensions, disk space, load and memory (null when the host doesn't let PHP read them) |
| `includes/wordpress-checks.php` | Paused plugins and themes, fatal errors (7 days, a count from the log), automatic updates, permalinks, database latency and clutter, core checksums (api.wordpress.org), wp-config.php permissions, an "admin" username, open registration |
| `includes/business.php`, `funnel.php`, `detailed.php`, `profile*.php`, `class-pirkoo-profiler.php` | The collectors: business context, daily shop totals (table `pirkoo_funnel`), detailed diagnostics, the checkout profiler (header `X-Pirkoo-Profile`) |
| `uninstall.php` | Removes the option, lock, tokens and the daily totals table |

## Checks

The CI (`.github/workflows/ci.yml`) runs phpcs (WordPress Coding Standards + PHP 7.4
compatibility), PHPStan level 6, `php -l` and PHPUnit on PHP 7.4 and 8.4 with MySQL. Locally, without PHP installed: `PHP=7.4 npx @php-wasm/cli` runs
`vendor/bin/phpcs` and `vendor/bin/phpstan` (phpcs needs `--runtime-set installed_paths` and
`-d sys_temp_dir`; its exit code is always 0, read the output).

`tests/` uses the WordPress test suite with WooCommerce loaded; every request to
`PIRKOO_APP_URL` (`https://app.test` in the tests) is answered by the fake app in
`Pirkoo_Test_Case`, and any other request fails as if offline. PHPStan through php-wasm needs one
worker (`parallel.maximumNumberOfProcesses: 1` in a local config).

## Release

Build the zip from a tagged commit, its folder named after the slug
(`pirkoo/`), with only the shipped files: `pirkoo.php`, `uninstall.php`,
`readme.txt`, `includes/`, `languages/`, `legal/`.

`languages/pirkoo-pt_BR.po` is the Brazilian Portuguese translation (owner decision of 15 Nov 2026) and
`pirkoo-pt_BR.mo` its compiled form: change both together (`msgfmt -o languages/pirkoo-pt_BR.mo
languages/pirkoo-pt_BR.po`), and add every new translatable text to them in the same commit.

`legal/` holds only the texts in force, as published on pirkoo.com; drafts under review (Terms and
Privacy Policy 0.5, the Data Processing Agreement, the sub-processor register) live in
`legal-drafts/`, which is never shipped, until the owner approves and publishes them.

`legal/privacy-policy.txt` is Pirkoo's privacy policy (the app at app.pirkoo.com, this plugin and
pirkoo.com), published at https://pirkoo.com/privacy/: the pirkoo-website repo (`../../website`)
generates that page from a copy of this file (its `content/privacy-policy.txt`,
`go run ./cmd/legalpage`), and its test fails when they differ. `legal/terms-of-use.txt` is Pirkoo's
Terms of Use, published at https://pirkoo.com/terms/ the same way. tvarkom.com keeps only a short
notice for its own site. Both texts change only with the owner's approval. Pirkoo's addresses:
support@pirkoo.com (help), privacy@pirkoo.com (privacy requests), contact@pirkoo.com.

The dashboard, the scores and the scan schedule live in app.pirkoo.com (repo `pirkoo-app`) since
0.3.0: this plugin only connects the store and answers its scans.
