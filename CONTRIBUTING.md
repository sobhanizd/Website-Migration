# Contributing

Thanks for helping improve Siternet Website Migration. Bug reports, fixes, translations and documentation are all welcome.

## Before you start

- **Bugs and ideas**: open an [issue](https://github.com/sobhanizd/Website-Migration/issues/new/choose) first, so we can agree on the approach before you write code.
- **Security problems**: do not open a public issue. Follow [SECURITY.md](SECURITY.md).
- **Help using the plugin**: the [WordPress.org support forum](https://wordpress.org/support/plugin/siternet-website-migration/) is the best place.

## Set up a development site

You need a local WordPress site (WordPress 5.8+, PHP 7.4+). Any setup works: Docker, `wp-env`, LocalWP, MAMP and so on. Clone the repository into the site's plugins folder **with the folder name `siternet-website-migration`**:

```bash
cd wp-content/plugins
git clone https://github.com/sobhanizd/Website-Migration.git siternet-website-migration
```

The plugin runs straight from source. There is no build step.

To test migrations properly you need **two** sites, ideally on different host names and with different table prefixes (for example `wp_` and `wpb_`). Export on one and import on the other. Turn on logging in `wp-config.php` and check `wp-content/debug.log` afterwards:

```php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false ); // Keeps notices out of the AJAX JSON responses.
```

## Checks

CI runs these on every pull request. Run them locally before you push:

```bash
composer install
vendor/bin/phpcs                                                   # PHP compatibility, 7.4 to 8.5
find . -name '*.php' -not -path './vendor/*' -exec php -l {} \;    # PHP syntax
node --check assets/admin.js                                       # JavaScript syntax
```

## Code conventions

- Follow the [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/): tabs, spaces inside parentheses, Yoda conditions.
- Keep the code running on **PHP 7.4**: no `match`, `?->`, named arguments, union types or `str_contains()`.
- Prefix everything global: classes `SITEWEMI_`, functions, options, hooks and AJAX actions `sitewemi_`, constants `SITEWEMI_`.
- Every admin action checks `SITEWEMI_Plugin::current_user_can()` and the `sitewemi_admin` nonce. Step, status and heartbeat requests must authenticate with the job secret (`SITEWEMI_Job::authenticate()`).
- Escape output (`esc_html()`, `esc_attr()`, `esc_url()`), sanitize input, and use `$wpdb->prepare()` for values in SQL.
- Text domain: `siternet-website-migration`. If you add or change strings, update `languages/siternet-website-migration.pot`, for example with `wp i18n make-pot . languages/siternet-website-migration.pot`.
- Remember the import replaces the database and `wp-content` while it runs. Code that runs during an import must not depend on other plugins, the theme, or options that are being restored.

## Never commit site data

Backups and database dumps hold real user data and secrets. `.gitignore` already keeps out `*.zip`, `*.sql` and `.env` files. Do not force-add them, and remove domain names, emails and keys from logs before you paste them into an issue.

## Pull requests

1. Create a branch from `main`, for example `fix/session-tokens` or `feature/nginx-notice`.
2. Keep each pull request to one change, and explain **why** in the description. The template asks for this.
3. Describe how you tested it: which WordPress and PHP versions, and which migration scenario.
4. For a user-facing change, add a line to the next version's entry in the *Changelog* of `readme.txt`.
5. Version numbers are bumped only in release pull requests, together in three places: the plugin header, `SITEWEMI_VERSION` and the `readme.txt` *Stable tag*. CI checks that they match.

By contributing you agree that your contributions are licensed under the project's license, GPL-2.0-or-later.
