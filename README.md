# Shop-App · Rental Management System

A self-hosted rental / production management system for theatre, AV and event companies. It is a ground-up
recreation of [AdamRMS](https://github.com/adam-rms/adam-rms) in **plain, secure PHP 8 + MySQL**. The UI uses only
**[Tabler UI](https://docs.tabler.io/ui)**. There is no Composer, Node or build step, so you upload it to cPanel and it runs.

## Features

The app is split into six colour-coded **modules**, shown with icons in the top navigation bar. Each module has its
own sub-menu, and pages inside a module use tabs.

| Module | Colour | What's inside |
| --- | --- | --- |
| **Projects** | Blue | Shows/projects (assets, finance, notes, files, history), calendar, clients, locations, project types and statuses |
| **Assets** | Green | Catalogue (asset types), individual assets with tags, groups, barcodes, categories, manufacturers, assignment statuses |
| **Maintenance** | Orange | Maintenance jobs with message threads, asset flagging and blocking, priorities, statuses |
| **People** | Pink | Team directory and wiki (CMS) |
| **Reports** | Purple | Pluggable report library with filters, charts and CSV export |
| **Admin** | Dark | Users, roles and permissions, business, appearance and module settings, audit log, system info |

### UI features (Tabler throughout)
* **Page loader** on every page, shown during navigation and form submits.
* **Advanced selects** (Tom Select) on *every* select, with coloured options, icons, remote search and tagging.
* **Colour pickers** (Coloris with the Tabler palette), Tabler swatch inputs, icon pickers with live preview, and the
  Tabler datepicker.
* **Gradient cards** for dashboards and stats.
* **Drag-and-drop ordering** (SortableJS) on every ordered list: statuses, types, categories,
  wiki pages, roles and so on.
* ApexCharts charts, FullCalendar calendar, HugeRTE rich-text editor, dark mode, and print-friendly pages.
* Fully customisable: rename, recolour, re-icon or disable modules, set your brand colour, and build roles from
  fine-grained permissions.
* **Branding & theme** (Admin › Settings › Appearance): upload your own logo image, pick the Tabler background
  base (**Slate** by default; also Gray, Zinc, Neutral, Stone, Mist), and set the corner radius (0px, 3px or 6px).
* **Passkey sign-in**: users type their username or email first. If that account has a passkey, the form animates
  to a *Sign in with passkey* button; otherwise it slides open the password box. Passkeys are added, renamed and
  removed under *My account › Security*.

## Security
* All SQL goes through PDO prepared statements, with native prepares and no emulation.
* CSRF token on every POST.
* Sessions are hardened: HttpOnly, SameSite, Secure on HTTPS, ID rotated on login, password-change fingerprint,
  idle timeout.
* Passwords use bcrypt via `password_hash`. Logins are throttled per email/IP and timing-safe.
* Passkeys (WebAuthn) are verified server-side with no third-party library: single-use challenges that expire after
  5 minutes, origin and RP ID checks, user-verification required, and signature-counter clone detection. The account
  lookup step is rate-limited and doesn't reveal whether an account exists.
* Strict Content-Security-Policy with per-request nonces, plus `X-Frame-Options`, `nosniff`, `Referrer-Policy` and HSTS.
* Output is escaped everywhere. Rich text goes through an allow-list HTML sanitiser.
* Uploads are kept in `storage/` under random names, with an extension allow-list and MIME sniffing. They are served
  through a permission-checked download route.
* Role-based permissions are checked on every page and action. Every change is written to the audit log.
* `.htaccess` blocks direct access to `app/`, `modules/`, `database/`, `storage/` and `tests/`.

## Installing on cPanel
1. **Create a database.** In cPanel › *MySQL® Databases*, create a database and a user, then add the user to the
   database with *ALL PRIVILEGES*.
2. **Upload the files.** Upload the repository contents to `public_html/` (or a sub-folder, or a sub-domain's
   document root) with *File Manager* or Git™ Version Control.
3. **Pick a PHP version.** In cPanel › *MultiPHP Manager*, select **PHP 8.1 or newer**. Make sure these extensions are
   enabled: `pdo_mysql`, `mbstring`, `fileinfo`, `openssl`, `dom`.
4. **Check permissions.** `storage/` (and its sub-folders) and `app/config/` must be writable by PHP. The default
   cPanel permissions (755 folders, 644 files) normally work.
5. **Run the installer.** Visit `https://your-domain/install`. Enter the database details, your business name and
   the first administrator account. The installer does the following, after which `/install` is permanently
   disabled:
   * creates the tables
   * loads the default lookups
   * writes `app/config/config.php`
   * creates `storage/install.lock`
6. **Log in** and visit **Admin › Settings** to set your currency, timezone, brand colour, logo and modules.

### Passkeys
Passkeys only work over **HTTPS** (or `localhost`), and are tied to the domain they were created on. If the site is
behind a proxy or you see "origin" errors, set `'base_url' => 'https://your-domain'` in `app/config/config.php`.
A passkey made on `dev-inventory.example.com` will not work on another domain.

### Updating an existing install
Upload the new files over the old ones. Database changes live in `database/migrations/NNNN_name.sql` and are applied
automatically on the next page load (applied migrations are recorded in the `system.migrations` setting). This
update, for example, removes the old crew/vacancy/training tables. It also adds usernames and passkeys.

### Tabler assets (local or CDN)
By default Tabler, its libraries and Tabler Icons load from the jsDelivr CDN. To self-host them, copy:
* the `dist/` folder of the [`@tabler/core`](https://www.npmjs.com/package/@tabler/core) package to
  `assets/tabler/dist/`
* the [`@tabler/icons-webfont`](https://www.npmjs.com/package/@tabler/icons-webfont) `dist/` files to
  `assets/tabler-icons/` (`tabler-icons.min.css` and `fonts/`)

The app detects the local copy automatically. You can force either source with `tabler.source` in
`app/config/config.php`.

### Troubleshooting: "500 Internal Server Error" on every page
1. **Read the error.** Before installation the app shows fatal errors on screen. They are also logged to
   `storage/logs/php-error.log`, or to cPanel's `error_log` file in the site folder if `storage/logs` isn't writable.
   cPanel › *Metrics › Errors* shows Apache errors.
2. **PHP version / extensions.** A page titled *"This server is not ready to run the app yet"* lists what to change
   in *MultiPHP Manager* / *Select PHP Version*. PHP 8.1+ is required.
3. **Permissions.** On suPHP/suEXEC hosts PHP refuses to run files or folders that are group/world-writable. Use
   755 for folders and 644 for files (never 777). In a terminal: `find . -type d -exec chmod 755 {} +` and
   `find . -type f -exec chmod 644 {} +`.
4. **.htaccess.** If the Apache error log mentions *".htaccess: ... not allowed here"*, your host limits which
   directives `.htaccess` may use. Remove the line it names (usually `Options` or a `php_value`) from `.htaccess`.
5. **Document root.** The folder containing `index.php` and `.htaccess` must be the domain/sub-domain's document root
   (or a sub-folder of it). Don't upload the files nested one level deeper (e.g. `public_html/Shop-App/`) unless you
   browse to that sub-folder.

## Project layout
```
index.php               Entry point: checks PHP version + extensions, then loads app/front.php
app/front.php           Front controller (routing, auth, CSRF, layout)
app/bootstrap.php       Config, DB, security headers
app/lib/                Framework: DB, Router, Auth, View (Tabler form helpers), Files, Domain (pricing)
app/config/             modules.php (6 modules + menus), permissions.php, config.php (generated)
app/pages/              System pages: login, account, home, search, files, install, sort
app/views/              Layouts (app, auth, error) and partials
modules/<module>/<page>/index.php   Pages, e.g. /projects/shows        -> modules/projects/shows/index.php
                        new.php      /projects/shows/new                -> modules/projects/shows/new.php
                        view.php     /projects/shows/1                  -> modules/projects/shows/view.php
                        edit.php     /projects/shows/1/edit             -> modules/projects/shows/edit.php
                        _*.php       Partials (never routable)
modules/reports/_definitions/       One file per report, picked up automatically
assets/                 app.css, app.js (Tabler enhancements), optional local Tabler copy
database/               schema.sql + seed.sql (used by the installer)
storage/                Uploads, logs, cache (not web-accessible)
tests/                  CLI tests + PHP dev-server router
```

## Extending
* **New page:** create `modules/<module>/<page>/index.php`. Start it with `defined('APP_ROOT') || exit;` and call
  `page(['title' => ...])`. Use the `form_*()` helpers from `app/lib/View.php` so every field gets Tabler styling,
  advanced selects, colour pickers and so on. Add a menu entry in `app/config/modules.php`.
* **New permission:** add it to `app/config/permissions.php`. It then appears in the role editor automatically.
* **New report:** add a definition file to `modules/reports/_definitions/`. See the existing ones for the format.
* **Sortable list:** add `data-sortable data-sort-url="/sort" data-sort-table="<table>"` to the list and `data-id` to
  each item, then whitelist the table in `app/pages/sort.php`.

## Development
```bash
php -S localhost:8000 -t . tests/dev-router.php   # local dev server (Apache uses .htaccess instead)
php tests/run.php                                  # run the test-suite
```
