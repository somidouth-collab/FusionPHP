# FusionPHP AI Developer Guide

This guide describes the architecture, conventions, security rules, and packaging formats for **FusionPHP** so AI agents can inspect, extend, and build **base apps**, **plugins**, and **themes** cleanly.

---

## 1. Repository Layout

    public/
      index.php              # Front controller; routes /installer or missing HomeController to installer/index.php
      assets/
        css/fusionphpstyle.css # Core CSS toolkit & design tokens
        js/fusionphp.js      # First-party JavaScript & AJAX helper library
        js/code.js           # Standalone syntax highlighter & copy-to-clipboard widget (IIFE, slate palette)
        themes/<id>/         # Synced active theme assets (theme.css)
        plugins/<id>/        # Synced enabled plugin assets
    app/
      config.php             # Protected app config (never overwritten by BaseInstaller)
      AppMiddleware.php      # Protected middleware (Session, Flash, security headers, fb_theme_mode script injection)
      layouts/main.fpf       # Protected master layout (navbar, #fb-theme-toggle, fusionphp.js, code.js, {% yield content %})
      home/HomeController.php# Base app entry module (presence marks a base app as installed)
      admin/AdminController.php # Optional admin module; when present, /installer requires $_SESSION['fb_admin_authed']
      tests/                 # Bundled tests extracted from installed base app (tests/test_*.php)
    fusionphp/
      core/                  # Router, Controller, Model, Database, Migrations, Session, Csrf, Auth, Template (v3), PhpCache
      helpers/view.php       # View/escaping helpers
    installer/
      index.php              # Web Installer & Extension Hub (/installer)
      BaseInstaller.php      # Installs/uninstalls base app .zip/.tar/.tar.gz into app/ and tracks files + tests in registry.json
      ExtensionManager.php   # Discovers, installs (.zip/.tar/.tar.gz), enables/disables, updates, uninstalls plugins & themes + tests
      HookBus.php            # Static event/render bus (HookBus::on, HookBus::trigger, HookBus::render)
      PluginDB.php           # Isolated per-plugin SQLite PDO helper (storage/plugins/<id>.sqlite)
      plugins/<id>/          # Installed plugins (including optional tests/test_*.php)
      themes/<id>/           # Installed themes (including optional tests/test_*.php)
    storage/
      app.sqlite             # Base app SQLite database
      plugins/registry.json  # Tracks installed base_app, enabled plugins, and active_theme
      cache/                 # Compiled templates, urlmap.php, classmap.php
    dist/                    # Distributable .zip / .tar / .tar.gz packages for base apps, plugins, and themes
    tests/                   # Core framework, harsh security, installer, and dynamic package test runner (run_all.php)

---

## 2. Core Framework Conventions

### Controllers & Routing
- Controllers live under `app/<module>/<Name>Controller.php` in namespace `App\<Module>` and extend `Fusion\Core\Controller`.
- Define routes by overriding `protected function views(): array`:

      protected function views(): array
      {
          return [
              'index' => [
                  'aliases'  => ['/'],
                  'methods'  => ['GET', 'POST'],
                  'handlers' => ['GET' => 'index', 'POST' => 'submit'],
              ],
          ];
      }

- Web aliases cannot start with `/api` (reserved for API routes).
- Render templates with `$this->view('template_name', $data)` (looks up `.fpf` in the controller's module directory).
- Clear route/class caches after structural changes if needed (`Router::clearCache()`, `Autoloader::clearCache()`).

### `.fpf` Template Engine (`Fusion\Core\Template` v3)
Templates use `.fpf` syntax and enforce strict compile-time security checks:
- Layout inheritance: `{% extends "main" %}` and `{% block content %}...{% endblock %}`.
- Output escaping: `{{ variable }}`, `{{ default title "Fallback" }}`, `{{ url path }}` (blocks `javascript:`, `data:`, `vbscript:`, protocol-relative `//`, and backslashes).
- Control flow: `{% if cond %}...{% elseif cond %}...{% else %}...{% endif %}`, `{% foreach items as item %}...{% endforeach %}`.
- **Hard template rules (will throw on compile if violated):**
  1. **Script tag restriction**: Inline `<script>...</script>` blocks are strictly forbidden. Only external `<script src="...">` tags with a valid non-empty `src` attribute and empty body are permitted.
  2. **No `<svg>`, `<iframe>`, or `<object>` tags** in `.fpf` files.
  3. **No inline `on*` event attributes** (e.g., `onclick="..."`).
  4. **No `{%` directives inside HTML tags** (e.g., `<div {% if x %}...{% endif %}>` is forbidden). Put conditionals outside tags or compute class strings in the controller.

### Security Helpers & Frontend Assets
- **CSRF**: `Fusion\Core\Csrf::token()`, `Csrf::field()` (`_csrf`), `Csrf::protect()` (accepts `_csrf` POST field or `X-CSRF-Token` header). Always call `Session::start()` before generating/verifying tokens.
- **Database**: Use PDO prepared statements (`Fusion\Core\Database` or `PluginDB::get($id)`).
- **Frontend Assets (`main.fpf`)**: Includes `fusionphpstyle.css`, `/assets/js/fusionphp.js`, and `/assets/js/code.js` (IIFE architecture using `#141d2e` dark slate background, `#3d4e69` border, syntax highlighting classes, and copy-to-clipboard buttons).

---

## 3. Building a Base App

A base app package is a `.zip`, `.tar`, or `.tar.gz` (`.tgz`) archive containing:

    manifest.json
    migrations.sql           # Optional SQLite schema/seed run on install into storage/app.sqlite
    app/
      home/
        HomeController.php   # Required: serves '/'
        index.fpf
      shared/                # Optional shared stores/models
      admin/                 # Optional admin module (e.g. AdminController.php)
    public/assets/           # Optional static assets synced to public/assets/
    tests/test_*.php         # Optional base app tests extracted to app/tests/ and tracked in registry.json

### `manifest.json` (Base App)

    {
      "id": "my-app",
      "name": "My FusionPHP App",
      "version": "1.0.0",
      "description": "Short description of the base application."
    }

### Important Base App Rules
- **Protected files** (`app/config.php`, `app/AppMiddleware.php`, `app/layouts/main.fpf`) are **never overwritten** by `BaseInstaller` and never deleted on uninstall.
- **Theme integration**: Pass `'themeCss' => $this->activeThemeCss()` to views (reading `storage/plugins/registry.json`'s `active_theme` -> `"/assets/themes/{$t}/theme.css"`).
- **Installer access control**:
  - If your app includes `app/admin/AdminController.php`, `/installer` is camouflaged as `404` unless `$_SESSION['fb_admin_authed']` is truthy and `$_SESSION['fb_admin_role']` is `'admin'`.
  - If your app has **no** `app/admin/AdminController.php` (e.g. a docs or public-only app), `/installer` remains accessible via its own `Protected Installer` password gate.
- **Clean uninstall**: `BaseInstaller` records all installed files/dirs (including `app/tests/test_*.php`) in `storage/plugins/registry.json` (`base_app`) and removes them + `storage/app.sqlite` on uninstall while preserving plugins and themes.

---

## 4. Building a Plugin

A plugin package is a `.zip`, `.tar`, or `.tar.gz` (`.tgz`) archive (optionally wrapped in a single root folder) containing:

    manifest.json
    bootstrap.php            # Executed on every request when plugin is enabled
    migrations.sql           # Optional SQLite schema run into storage/plugins/<id>.sqlite on enable
    assets/                  # Optional; synced to public/assets/plugins/<id>/ on enable
    views/                   # Optional .fpf views
    tests/test_*.php         # Optional plugin tests discovered by ExtensionManager::discoverTests()

### `manifest.json` (Plugin)

    {
      "id": "my-plugin",
      "name": "My Plugin",
      "version": "1.0.0",
      "type": "plugin",
      "description": "What this plugin adds."
    }

- `id` must match `/^[a-z0-9\-_]+$/i`.
- Use `PluginDB::get('my-plugin')` for isolated SQLite storage (`storage/plugins/my-plugin.sqlite`).
- Never write outside your plugin directory, `storage/plugins/`, or `HookBus` hooks.

---

## 5. Building a Theme

A theme package is a `.zip`, `.tar`, or `.tar.gz` (`.tgz`) archive containing:

    manifest.json
    assets/
      theme.css              # Synced to public/assets/themes/<id>/theme.css when activated (root theme.css also supported)
    tests/test_*.php         # Optional theme tests discovered by ExtensionManager::discoverTests()

### `manifest.json` (Theme)

    {
      "id": "my-theme",
      "name": "My Theme",
      "version": "1.0.0",
      "type": "theme",
      "description": "Custom FusionPHP theme."
    }

### Dual Light/Dark Mode Support
`app/layouts/main.fpf` automatically renders `#fb-theme-toggle` in the navbar whenever `themeCss` is active, and both `app/AppMiddleware.php` and `installer/index.php` inject `localStorage` persistence using key `fb_theme_mode` and `document.documentElement.setAttribute("data-theme", "dark"|"light")`.
To support instant CSS-only + persisted dark/light switching in `assets/theme.css`:

    :root:has(#fb-theme-toggle:checked),
    :root[data-theme="dark"] {
      /* Dark mode CSS custom properties */
    }

---

## 6. Running Tests & Packaging

### Modular Test Harness (`tests/run_all.php`)
The test runner executes core suites and dynamically discovers bundled `tests/test_*.php` suites from any currently installed base app (`app/tests/`), plugins (`installer/plugins/*/tests/`), and themes (`installer/themes/*/tests/`), rolling back workspace changes in isolation after each suite:

    php tests/run.php
    php tests/harsh.php
    php tests/installer.php
    php tests/run_all.php

Pass `-d session.save_path=/tmp` if `/var/lib/php/sessions` is not writable. Use `--only=<filter>` (e.g., `php tests/run_all.php --only=installer`) to run a subset of suites.

### Packaging Checklist
- Packages support `.zip`, `.tar`, and `.tar.gz` (`.tgz`) formats (`BaseInstaller` and `ExtensionManager` handle both `ZipArchive`/`zipfile` and `PharData`).
- Ensure `manifest.json` is at the archive root (or single top-level wrapper directory) with `id`, `name`, `version`, and `type` (`"plugin"` or `"theme"` for extensions).
- Bundle package-specific tests in `tests/test_<name>.php` returning `static function (TestSuite $suite, string $baseUrl): void { ... }`. Keep theme and plugin tests independent of any specific base app unless guarded.
- Never include `..`, leading `/`, or Windows drive paths in archive entries (rejected by zip-slip checks).
- Ensure all `.fpf` templates have zero inline `<script>` tags (only external `<script src="...">` allowed) and zero `{%` directives inside HTML tags.
