<div align="center">

![Siternet Website Migration: export, import, smart replace, migration and restore for WordPress](siternet%20migration.png)

# Siternet Website Migration

**Back up, move and clone WordPress sites with one `.zip`: files and database out, drag-and-drop in, links updated to the new domain.**

[![CI](https://github.com/sobhanizd/Website-Migration/actions/workflows/ci.yml/badge.svg)](https://github.com/sobhanizd/Website-Migration/actions/workflows/ci.yml)
[![WordPress.org plugin](https://img.shields.io/wordpress/plugin/v/siternet-website-migration?label=wordpress.org)](https://wordpress.org/plugins/siternet-website-migration/)
![Requires WordPress 5.8+](https://img.shields.io/badge/WordPress-5.8%2B-21759b?logo=wordpress)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](https://www.gnu.org/licenses/gpl-2.0.html)

</div>

---

Siternet Website Migration is a WordPress plugin that exports a whole site (themes, plugins, uploads and the database) into a single `.zip`, and restores that `.zip` on another host. During the restore it rewrites the old site's addresses to the new domain, including inside serialized PHP data and page-builder JSON, so links, media and settings keep working after the move.

The **Demos** tab moves only parts of a site (media, menus, pages, posts, WooCommerce data, users, or a full theme demo) without replacing everything else. Themes can also ship ready-made demo packs that show up with an **Import** button.

> [!TIP]
> **Want the always up-to-date version?** Get it from WordPress.org: **https://wordpress.org/plugins/siternet-website-migration/**
>
> WordPress.org always has the latest release, and sites that install it from there receive updates automatically. This repository holds the source code.

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [How it works](#how-it-works)
- [Storage and security](#storage-and-security)
- [Configuration](#configuration)
- [Development](#development)
- [Testing status](#testing-status)
- [Limitations](#limitations)
- [Changelog, contributing and license](#changelog-contributing-and-license)

## Features

- **Full-site export** to one `.zip`: `wp-content` (themes, plugins, uploads, must-use plugins) plus a database dump and a `manifest.json`. No size limit is set by the plugin; work is split into short requests so large sites do not hit host timeouts.
- **Drag-and-drop import** with chunked uploads (512 KB pieces by default), so a small `upload_max_filesize` does not block large backups.
- **Automatic URL rewriting** from the old domain to the new one: `http`/`https`, `www`/non-`www`, URL-encoded and JSON-escaped forms, serialized PHP values (string lengths are recalculated), Elementor data, email domains and the old content folder path.
- **Table prefix migration**: a backup from a `wp_` site restores into a site that uses a different prefix.
- **Host-side backups list**: restore, download or delete archives kept on the server.
- **Demos tab**: export or import selected packs (Images, Menus, Pages, Posts + images, WooCommerce, Users, Full theme demo) without wiping the site.
- **Theme demo packs**: a theme can ship `theme-demos/*.zip`; they are listed with screenshot, description and an Import button.
- **After-import link guard**: if a theme or plugin still builds links to the old domain in code, they are rewritten in URL filters, redirects, REST responses and the finished page.
- **Resilient steps**: auto-retry after dropped connections, per-step locks so retries never overlap, and an import mode in which the plugin's own requests do not load the plugin and theme files being replaced.
- **Translation source for 11 locales**: Persian, Arabic, French, German (Germany and Austria), Italian, Spanish, Russian, Chinese (Simplified), Japanese and Norwegian Bokmål, plus right-to-left admin styles. The compiled `.mo` files are built with a script and are not shipped in the release yet; see [Development](#development).

## Requirements

| | |
|---|---|
| WordPress | 5.8 or later (single site; multisite is not supported) |
| PHP | 7.4 or later. CI checks syntax on 7.4 to 8.5 |
| PHP extensions | `zip` (`ZipArchive`), required for import. Export can use the system `zip` command instead when `exec()` is allowed |
| Disk | Write access to `wp-content`, and at least 200 MB free to start an export |
| Database | MySQL or MariaDB. MySQL 8 collations and MariaDB `USING HASH` keys are adjusted during import |

## Installation

### From WordPress.org (recommended for sites)

1. In WordPress, go to **Plugins → Add New**, search for **Siternet Website Migration**, then **Install** and **Activate**.
2. Open **Website Backup** in the admin menu.

### From this repository

Clone into a folder named `siternet-website-migration`, the same folder name WordPress.org uses:

```bash
cd wp-content/plugins
git clone https://github.com/sobhanizd/Website-Migration.git siternet-website-migration
```

Then activate **Siternet Website Migration** under **Plugins**.

> [!IMPORTANT]
> Use that folder name. The exporter currently leaves out its own code only when the folder is called `siternet-website-migration`. With any other name, backups include a copy of the plugin, and the destination site ends up with a second, inactive copy after an import.

No build step is needed: the plugin runs from source.

## Usage

Everything lives under **Website Backup** in the WordPress admin. You need the `manage_options` capability (administrators).

### Export a site

1. Open **Website Backup → Export** and start the export.
2. Keep the tab open while it runs. Progress is shown live, and dropped requests are retried automatically.
3. When it finishes, you are taken to **Backups**, where you can download the `.zip`.

### Import or restore a site

> [!WARNING]
> Import replaces the destination site's files in `wp-content` and its whole database. Make a backup of the destination first if you may need to go back.

1. Install and activate the plugin on the destination site.
2. Open **Website Backup → Import** and drop the `.zip` onto the upload area. To restore an archive that is already on the server, use **Backups → Restore** instead.
3. The import runs in four steps: restore files into `wp-content`, restore must-use plugins, restore the database, then activate the exported site's plugins and theme.
4. When it finishes, **log in with a username and password from the exported site**. Users come from the backup.
5. Open **Settings → Permalinks** and click **Save Changes** twice to rebuild rewrite rules.

The destination keeps its own address: the restored database is rewritten to the destination's `home` and `siteurl`. A copy of every uploaded backup is also kept under **Backups**, so you can restore it again later.

### Demos: move only part of a site

**Website Backup → Demos** exports and imports selected packs instead of the whole site:

| Pack | Contents |
|---|---|
| Images | Media Library uploads |
| Menus | Navigation menus and their locations |
| Pages | All pages, with featured images |
| Posts + images | Blog posts with featured and attached images |
| WooCommerce | Products, images, store settings and order history |
| Users | User accounts (passwords kept as hashes) |
| Full theme demo | All of the above plus Customizer settings, widgets and front-page settings |

### Ship demos with a theme

Put demo packs exported from the Demos tab in a `theme-demos` folder inside the theme (or its parent theme). They appear in the Demos tab with an **Import** button.

- `theme-demos/demo.zip` with `theme-demos/demo.jpg` next to it as the screenshot, or
- a `theme-demos/demos.json` file that describes several packs:

```json
[
  {
    "file": "agency.zip",
    "title": "Agency",
    "description": "One-page agency site",
    "screenshot": "agency.jpg",
    "preview": "https://example.com/agency"
  }
]
```

## How it works

Long operations are **jobs** made of short AJAX **steps**. Each step works for a few seconds (export 8 s, import 4 s by default), saves its position, and returns; the browser then asks for the next step. Throughput comes from many small requests instead of one long one, which keeps each request under host and proxy timeouts.

```text
Export:  db ──► scan ──► zip ──► finish          → uploads/Siternet Backup/backups/<host>-<date>.zip
Import:  upload chunks ──► extract ──► mu_plugins ──► db ──► finish
```

- **Export** writes the database one SQL statement per line, reading each table in primary-key order so rows are never skipped or repeated between batches. Table prefixes are replaced with a token so the backup can be restored under any prefix. Files are stored in the zip without compression, which is much faster to pack. The plugin's storage folders, caches and `debug.log` are left out.
- **Import** extracts files straight into `wp-content`. It skips the plugin's own folder, drop-ins such as `object-cache.php` and `db.php`, and host-specific must-use plugins, and it rejects archive paths that would escape `wp-content`. The options table is restored into a side table and swapped in with one `RENAME`, so `siteurl` stays readable while the database is restored. Each step commits its own transaction.
- **URL rewriting** happens inside each SQL statement while it is restored. It covers plain, `www`, scheme, URL-encoded, JSON-escaped and serialized forms, with serialized string lengths recalculated.
- **Import isolation**: while an import runs, a temporary must-use loader makes the plugin's own step requests load only this plugin and no theme, so a half-copied plugin cannot crash them. Normal page views are not affected. The loader is removed when the import ends, and expires on its own after two hours.
- **After the import**, a URL guard rewrites any remaining links to the old host in URL filters, redirects (sent as not cacheable), REST/JSON responses and the page output, and clears common page caches and Elementor's CSS cache once.

| File | Responsibility |
|---|---|
| `siternet-website-migration.php` | Bootstrap: constants, class loading, clean-up of a stale import loader |
| `includes/class-plugin.php` | Hooks, request pacing and time budgets, status/heartbeat endpoints, import isolation |
| `includes/class-job.php` | Job state files, per-job secrets, `flock()` step locks, protected storage folder |
| `includes/class-exporter.php` | Export steps, backup list, download and delete |
| `includes/class-importer.php` | Chunked upload and the import steps |
| `includes/class-database.php` | Batched SQL export/import, prefix tokens, options table swap, MySQL/MariaDB adjustments |
| `includes/class-search-replace.php` | URL replacement in plain, serialized, JSON, escaped and base64 data |
| `includes/class-url-guard.php` | After-import link guard and one-time cache purge |
| `includes/class-demo.php` | Demo packs and theme-bundled demos |
| `includes/class-admin.php` | Admin menu, tabs, assets and notices |
| `includes/class-archive.php` | `ZipArchive` helpers and safe extraction paths |
| `includes/class-i18n.php`, `class-logo.php` | Locale and right-to-left helpers, logo markup |
| `assets/` | Admin JavaScript (uploads, step loop, retries) and styles, including RTL |
| `languages/` | `.pot` template, translations source (`translations.json`) and the script that builds `.po`/`.mo` files |
| `uninstall.php` | Removes the plugin's options and storage folders |

## Storage and security

Backups and job files live in `wp-content/uploads/Siternet Backup/`:

```text
Siternet Backup/
├── backups/   full-site .zip archives
├── demos/     demo pack archives
├── jobs/      job state (progress, per-job secret)
├── tmp/       upload chunks and work files
├── .htaccess  denies web access (Apache)
├── web.config denies web access (IIS)
└── index.php
```

- **A backup is a full copy of the site**, including the database: user emails, password hashes and any API keys stored in options. Download it over HTTPS, keep it private, and delete old archives from **Backups** when you no longer need them.
- On **Apache** and **IIS** the folder is closed to direct web requests by the files above. **Nginx ignores `.htaccess`**, so add a rule like this to the server block:

  ```nginx
  location ~* "^/wp-content/uploads/(Siternet Backup|siternet-website-migration)/" {
      deny all;
  }
  ```

- Admin actions check the `manage_options` capability and a nonce. Step, status and heartbeat requests may run without a login cookie, because the import replaces the users table mid-run; they must present the job's random secret, which is compared with `hash_equals()`.
- **Uninstalling the plugin deletes this folder, including every backup in it.** Download the archives you want to keep first.

To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Configuration

There is no settings page. The plugin is meant to work with its defaults. One filter adjusts how long each step works before handing back to the browser:

```php
// Give each step more time on a fast, dedicated server (seconds).
add_filter( 'sitewemi_request_time_budget', function ( $seconds, $context ) {
    // $context is 'export', 'import', 'scan' or 'default'.
    return 'export' === $context ? 15 : $seconds;
}, 10, 2 );
```

Shorter budgets are safer on shared hosting with strict gateway timeouts. The plugin never goes below 2 s (import) or 3 s (other steps).

## Development

The plugin is plain PHP and JavaScript with no build step. Composer is used only for development tools.

```bash
composer install          # PHP_CodeSniffer + PHPCompatibilityWP (dev only)
vendor/bin/phpcs          # PHP compatibility check, PHP 7.4 to 8.5
find . -name '*.php' -not -path './vendor/*' -exec php -l {} \;   # syntax check
node --check assets/admin.js
```

**CI** ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)) runs on every push to `main` and on every pull request:

- PHP syntax check on 7.4, 8.0, 8.1, 8.2, 8.3, 8.4 and 8.5
- PHPCompatibilityWP for the supported PHP range
- The plugin header version, `SITEWEMI_VERSION` and the `readme.txt` *Stable tag* must match
- JavaScript syntax, and the translation script and data

**Translations**: strings live in `languages/siternet-website-migration.pot`. Translations are kept in `languages/translations.json`, keyed by locale and then by the original string. To build `.po` and `.mo` files into `languages/`:

```bash
pip3 install polib
python3 languages/build-translations.py
```

WordPress loads the built `.mo` files from the plugin's `languages/` folder; this was checked with `fa_IR` on WordPress 7.2. The current release does not include them, and WordPress.org has no language packs for the plugin yet, so the admin screens show in English for now.

**Releasing**: bump the version in the plugin header, `SITEWEMI_VERSION` and the `readme.txt` *Stable tag* together (CI checks this), and add a changelog entry to `readme.txt`. `git archive` leaves out repository-only files such as `.github/`, `README.md` and `composer.json` (see `.gitattributes`).

## Testing status

There are no automated tests that run WordPress yet. CI covers syntax and compatibility only.

A manual end-to-end check was run on 2026-12-13 with **WordPress 7.2, PHP 8.3 (Apache) and MariaDB 11**. It used two fresh sites on different host names and table prefixes (`wp_` → `wpb_`) and drove the same AJAX requests the admin screens send: export, download from **Backups**, chunked upload, import. Results:

- Export, download, upload and import all completed, with no PHP notices, warnings or errors in `debug.log` on either site.
- The destination kept its own `home` and `siteurl`. Links in post content (`http`, `https` and `www` forms), serialized options and post meta (string lengths recalculated), attachment GUIDs and custom menu links all pointed at the new domain. The only database reference to the old host left was the plugin's own after-import record. Pages had no links to the old host.
- Media files, the `/%postname%/` permalink structure and literal `%` text, active plugins and theme, and the table prefix change all came across correctly. Logging in with the exported site's account worked.
- A direct web request for a backup `.zip` was refused (HTTP 403) on Apache.

**Not tested yet:** the Demos tab, WooCommerce and Elementor content, multi-gigabyte sites, Nginx/LiteSpeed/IIS hosts, and real shared-hosting limits.

## Limitations

- Single-site WordPress only; multisite is not supported.
- Only `.zip` files exported by this plugin can be imported. Archives from other migration plugins are not compatible.
- Import replaces the destination's `wp-content` files and database. It does not merge.
- The exporter leaves out `.htaccess`, `robots.txt` and other files in the site root, and never changes `wp-config.php`.

## Changelog, contributing and license

- **Changelog**: see the Changelog section of [`readme.txt`](readme.txt) (the WordPress.org changelog).
- **Contributing**: see [CONTRIBUTING.md](CONTRIBUTING.md). Bug reports and pull requests are welcome.
- **Security**: see [SECURITY.md](SECURITY.md).
- **License**: [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html), as declared in the plugin header.

Made by [Siternet](https://www.siternet.com/).
