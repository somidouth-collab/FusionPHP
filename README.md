# FusionPHP

FusionPHP is a standalone, zero-dependency PHP 8.2+ framework for server-rendered applications and JSON APIs. Controllers, models, and `.fpf` templates live together in application modules alongside a web-based Installer & Extension Hub (`/installer`), the `FusionPHPStyle` CSS toolkit, first-party JavaScript helpers (`fusionphp.js` and `code.js`), and isolated SQLite storage.

## Run locally

Use PHP 8.2 or later with `pdo_sqlite` and sessions enabled. Start PHP's built-in development server from the project root:

    php -S 127.0.0.1:8000 -t public public/index.php

Open `http://127.0.0.1:8000/` (or `http://127.0.0.1:8000/installer` if no base app is installed yet).

| Area | Location |
| --- | --- |
| Framework core (`Router`, `Controller`, `Template`, `Database`, `Csrf`, `Session`) | `fusionphp/core/` |
| Base application modules & master layout | `app/` (`app/layouts/main.fpf`, `app/home/`) |
| Web Installer & Extension Hub (`/installer`) | `installer/` (`BaseInstaller.php`, `ExtensionManager.php`, `HookBus.php`, `PluginDB.php`) |
| CSS & JavaScript assets | `public/assets/css/fusionphpstyle.css`, `public/assets/js/fusionphp.js`, `public/assets/js/code.js` |
| Core & package test suites | `tests/run_all.php` |

## Packages: Base Apps, Plugins & Themes

FusionPHP installs modular `.zip`, `.tar`, and `.tar.gz` (`.tgz`) archives via `/installer`:

- **Base Apps (`BaseInstaller`)**: Installed into `app/` with optional `migrations.sql` (`storage/app.sqlite`), `public/assets/`, and bundled `tests/test_*.php` (`app/tests/`). Protected core files (`app/config.php`, `app/AppMiddleware.php`, `app/layouts/main.fpf`) are preserved across installs and removals.
- **Plugins (`ExtensionManager`)**: Installed into `installer/plugins/<id>/` with isolated SQLite databases (`storage/plugins/<id>.sqlite`), `HookBus` event hooks, synced `public/assets/plugins/<id>/` assets, and bundled `tests/test_*.php`.
- **Themes (`ExtensionManager`)**: Installed into `installer/themes/<id>/` with synced `theme.css` (`public/assets/themes/<id>/theme.css`), automatic light/dark toggle support (`#fb-theme-toggle` + `fb_theme_mode`), and bundled `tests/test_*.php`.

## Security & Template Rules

- **Strict `.fpf` Compilation (`Template` v3)**: Templates automatically escape `{{ ... }}` output, validate `{{ url ... }}` schemes, block `<svg>`, `<iframe>`, `<object>`, inline `on*` attributes, and inline `<script>...</script>` blocks while permitting external `<script src="...">` tags.
- **CSRF & Admin Camouflage**: Built-in `Csrf` token generation/validation and automatic `404` camouflage for `/installer` when a base app with `app/admin/AdminController.php` is installed and unauthenticated.

## Run Tests

Run the full PHP test suite (core framework, harsh security checks, installer hub, and any bundled `tests/test_*.php` inside installed base apps, plugins, or themes):

    php tests/run_all.php

Individual suites can also be run directly:

    php tests/run.php
    php tests/harsh.php
    php tests/installer.php

See [AGENTS.md](AGENTS.md) for full architecture details, hook references, and package conventions.
