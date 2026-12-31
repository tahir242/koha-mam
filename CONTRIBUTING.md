# Contributing to koha-mam

Thanks for helping improve the MAM. This guide covers local setup, testing and opening a pull request.

The [Developer Guide](docs/DEVELOPER_GUIDE.md) is the main reference for the architecture, security model and tests. The Koha plugin has its own repository, [koha-media-manager](https://github.com/tahir242/koha-media-manager).

Pick an open issue and comment on it before you start, so we can agree on the scope. For something new, open an issue first.

## Setup

You need PHP 8.3+, Composer 2 and Node 20+.

```bash
composer install && npm ci && npm run build
cp .env.example .env && php artisan key:generate && php artisan migrate --seed
```

To try the whole flow with Koha, run the Docker demo in [`demo/`](demo/README.md).

## Tests

```bash
php artisan test
```

The tests use SQLite in memory and a fake Koha (`tests/Support/FakeKoha.php`), so you don't need a database server or a Koha instance. Some processing tests skip when ImageMagick is not installed.

**Never run the tests directly where `php artisan config:cache` has been run.** Laravel would ignore `phpunit.xml` and could wipe the live database. Use separate cache paths there:

```bash
APP_CONFIG_CACHE=storage/framework/testing-config.php APP_ROUTES_CACHE=storage/framework/testing-routes.php php artisan test
```

If you fix a bug, add a test that covers it where practical.

## Code rules

- Format PHP with `vendor/bin/pint`.
- Make every asset state change through `AssetWorkflow`.
- Make every access decision through `MediaAccess`. Originals are never served.
- Never commit `.env`, databases, storage contents or credentials.

## Pull requests

1. Fork the repository and create a branch from `main`, named for the change, such as `feature/...`, `fix/...` or `docs/...`.
2. Keep each pull request small and focused on one change. Describe what changed and why, and link the issue.
3. When behaviour changes, update the guides in `docs/` and add an entry under *Unreleased* in `CHANGELOG.md` (Keep a Changelog format).
4. Say what you tested and anything you could not test.

## Reporting issues

Use the issue forms. Remove patron data, tokens, passwords and other secrets from logs before sharing them.

For security vulnerabilities, see [SECURITY.md](SECURITY.md) instead of opening a public issue.
