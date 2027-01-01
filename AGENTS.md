# AGENTS.md - chrisputnam9/links

Lightweight self-hosted PHP URL shortener, file host, and raw text snippet host.

## Architecture

- `pub/index.php` - Public entrypoint for resolving shortlinks (`/<slug>`).
- `pub/_/index.php` - Authenticated API / admin entrypoint (`inc/api/index.php`, `inc/api/process.php`).
- `inc/com.php` - Bootstrap (directory constants, optional Composer autoloader, config, Sentry).
- `inc/com/class_link.php` - Core `Link` model: slug generation (`set_slug`), shortening (`shorten`), validation helpers, and route handlers (`redirect`, `serve`, `text`, `reserved`).
- `inc/com/auth.php` - Query-token (`Config::$auth_token`) + `password_verify()` login gate.
- `inc/com/class_cloudflare.php` - Optional Cloudflare cache purge client.
- `inc/com/class_logger.php` - File logger (`inc/log/`).
- `inc/com/db.php` - PDO MySQL connection helper (`_db()`).
- `inc/404.php` - Fallback 404 page.
- `inc/sql/tables.sql` - MySQL `link` table schema.
- `tests/run.php` - Zero-dependency PHP CLI unit test suite.

## Setup & Verification Commands

For cloud VMs without PHP preinstalled (such as Google Jules), install PHP CLI first:

```bash
sudo apt-get update && sudo apt-get install -y php-cli php-mbstring php-curl
php -v
```

Run both checks before finishing any change:

```bash
find inc pub tests -name '*.php' -not -path 'inc/vendor/*' -print0 | xargs -0 -n1 php -l
php tests/run.php
```

## Guardrails

- Do **not** modify `.github/workflows/` or `LICENSE` unless explicitly requested in the issue.
- Do **not** add or upgrade Composer dependencies (`inc/composer.json`, `inc/composer.lock`) unless the issue specifically asks for it.
- Keep PRs small and focused on one issue (avoid unrelated formatting sweeps).
- Add or update unit tests in `tests/run.php` for any bugfix or new feature.
- Preserve security invariants:
  - Always escape output in HTML templates (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`).
  - Always use `hash_equals()` for auth token comparisons.
  - Validate redirect URLs (`Link::is_safe_redirect_url()`) and serve paths (`Link::resolve_serve_path()`).
- Never commit `inc/config.php`, `inc/config-db.php`, `inc/vendor/`, logs, uploaded media, credentials, or personal domains.
