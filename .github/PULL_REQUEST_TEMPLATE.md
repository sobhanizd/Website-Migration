## What this changes

<!-- One or two sentences. Link the issue it closes, e.g. "Closes #12". -->

## Why

<!-- The problem this solves, or what was wrong before. -->

## How it was tested

<!-- Which WordPress and PHP versions, and which scenario (export, import onto another domain, restore, demos...). -->

- [ ] CI passes
- [ ] Tested manually on a WordPress site (describe below)

## Checklist

- [ ] Works on PHP 7.4 (no PHP 8-only syntax or functions)
- [ ] New or changed admin actions check capability and nonce; step requests use the job secret
- [ ] User-facing change noted in the `readme.txt` changelog
- [ ] Changed strings are in `languages/siternet-website-migration.pot`
- [ ] No backups, database dumps, secrets or personal data committed
