# Security policy

Siternet Website Migration handles complete copies of WordPress sites, including their databases, so security reports are taken seriously.

## Supported versions

Only the latest release, the one published on [WordPress.org](https://wordpress.org/plugins/siternet-website-migration/), receives security fixes.

## Reporting a vulnerability

**Please do not report security problems in public issues, discussions or the WordPress.org forum.**

Report privately through GitHub: open the repository's **Security** tab and click **Report a vulnerability** ([direct link](https://github.com/sobhanizd/Website-Migration/security/advisories/new)).

Please include:

- the plugin version, and the WordPress and PHP versions,
- what an attacker can do and what they need first (for example: no login, subscriber account, or administrator),
- steps to reproduce, or a proof of concept against a test site.

Never include real site backups, database dumps, passwords or personal data in a report.

## What to expect

- An acknowledgement within a few days.
- An assessment and, if confirmed, a fix released on WordPress.org as soon as practical.
- Credit in the changelog if you would like it.

## Scope

In scope: this plugin's code, for example access to backups or job data without permission, authentication or nonce bypasses, SQL injection, path traversal while extracting archives, or cross-site scripting in the admin screens.

Out of scope: problems in WordPress core, other plugins, or the hosting server's configuration. One exception: if a backup folder can be read over the web, please report it, together with the web server you use.
