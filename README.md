# Sightline Web (PHP + MySQL)

Sightline Web is the PHP website form of Sightline. It stores all data in a MySQL database. It has local login, users, roles and permissions, asset inventory, findings, reports, website monitors, network tools, remote site sync and update checks.

The PHP site cannot see a site's local network from a web server. The **Windows portable app** is the site agent. It keeps all data in a local database, and can optionally sync one site's assets up to this PHP site over HTTPS with a site key. The web version can also queue commands for a remote site; the Windows portable app downloads and runs them on its next sync.

## Shared core

Sightline has two forms that share one code base:

- Portable Windows app: `https://github.com/robsiefken/sightline-portable`
- PHP website (this repo): `https://github.com/robsiefken/sightline-web`
- Site agent: the Windows portable app (optional web sync)

This repo contains `core/` (the shared module: data model, status/ping logic, discovery logic, update check and the React UI source) and `public/` (the shared UI built from `core/ui`). The PHP backend is specific to this website form.

## Requirements

- PHP 8.1 or newer with `pdo_mysql`, `curl`, `openssl`, `mbstring`, `json` and `ctype`
- MySQL 8.0+ or MariaDB 10.6+
- A web server (Apache, Nginx) or the PHP built-in server for testing
- HTTPS on the public site URL (the site app sends its site key over HTTPS)

No Composer is needed on the web server.

## Quick start

1. Upload or clone this repo to the server, for example `/var/www/sightline-web`.
2. Make sure MySQL is running and you have a database user that can create a database (or create the database first).
3. Run the database setup script from the repo folder:

```bash
php scripts/setup.php --host 127.0.0.1 --port 3306 --name sightline \
  --user sightline --password 'your-db-password'
```

The script:

- connects to MySQL and prints a clear OK or FAIL line at each step,
- creates the database (`utf8mb4`),
- creates all tables from `web/schema.sql`,
- seeds the built-in roles (Super Admin, Site Admin, Technician, Viewer), 10 device types and 6 categories,
- writes `config/config.php` with the database settings and a generated 64-hex app key (mode 0600; do not commit it),
- prints the next steps.

Options: `--host`, `--port`, `--name`, `--user`, `--password`, `--app-key <64 hex>`, `--base-url <url>`, `--force`, `--help`. Environment variables `SIGHTLINE_DB_HOST`, `SIGHTLINE_DB_PORT`, `SIGHTLINE_DB_NAME`, `SIGHTLINE_DB_USER`, `SIGHTLINE_DB_PASSWORD`, `SIGHTLINE_APP_KEY` and `SIGHTLINE_BASE_URL` are used as defaults. The script is safe to run again (tables use `CREATE TABLE IF NOT EXISTS`; built-in rows use `INSERT IGNORE`).

### Setup without the command line (shared hosting)

If your hosting service does not give you a terminal, open `https://your-site/setup.php` in a browser instead of step 3.

- **New install:** enter the database host, port, database name, user and password from your hosting control panel, then select **Create tables and finish setup**. The page creates the database when the user is allowed to do so, creates all tables from `web/schema.sql`, adds the built-in roles, device types and categories, generates the app key and writes `config/config.php`. If the server cannot write that file, the page shows the content to paste into `config/config.php` with your hosting file manager.
- **Existing install (upgrade):** sign in at the site with a Super Admin account, then open `/setup.php` and select **Update database**. The page adds missing tables and default rows and keeps all existing data.
- **Update app files:** open `/update.php` as a Super Admin to get the latest files and schema directly from GitHub without a download. See **Direct update from GitHub** below.
- **Security:** this page is open only when the site has no user accounts yet. After the first Super Admin account exists, it requires a Super Admin sign-in. Keep `setup.php` private, or remove it after setup if you do not need future in-browser upgrades. The command line script `scripts/setup.php` still works on servers with shell access.

4. Start the site. For a quick test with the PHP built-in server:

```bash
php -S 0.0.0.0:8080 -t public public/router.php
```

Open `http://localhost:8080` and create the first Super Admin account on the first-run setup screen.

### Apache

Point the site DocumentRoot at the `public` folder (or a subfolder). `public/.htaccess` serves existing files directly and sends every other path to `index.php` (API and UI routes). Allow `.htaccess` overrides (`AllowOverride All`) and enable `mod_rewrite`.

### Nginx

```nginx
server {
    listen 443 ssl;
    server_name sightline.example.com;
    root /var/www/sightline-web/public;
    index index.html;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location ~ /\.(?!well-known) { deny all; }
}
```

Do **not** expose `config/`, `web/` or `scripts/` through the web server. Only `public/` is the document root.

## Features

The shared UI and API contract:

- **Login and users:** first-run Super Admin setup, email login, HTTP-only session cookie (7 days), logout, change own password (signs out other sessions), theme. Users & roles (Super Admin, Site Admin, Technician, Viewer plus custom roles). Super Admin can manage the web version and all remote sites. Site Admin can fully manage only the remote sites assigned to that user. The server checks every permission on every API request.
- **Inventory:** assets list with search, filters, sort and paging; manual add; full asset detail with findings and activity; admin-only system fields; bulk site move; pending scan changes (accept or dismiss); CSV and JSON export; categories, device types, sites, people, departments and manufacturers.
- **Findings and reports:** findings list, summary, resolve/reopen; the Overview/Reports page (stats, distributions, recent assets/scans/activity, attention list, protocol health).
- **Discovery:** scans page with live **SSH** scans. A live SSH scan is queued and a background CLI worker (`scripts/scan-worker.php`, started by the web server) checks TCP port 22 (or the port in the SSH profile) on the target, opens an SSH session with the bundled phpseclib 3 library, runs one read-only shell probe and adds or updates the asset (manual fields stay in place). When the target is an IP range or CIDR block, new devices stay out of the inventory and show up in the **Found devices** card on the scan page. Select **Add** for each company device, or **Dismiss** for guest and other devices. Existing assets are still refreshed. The target is limited to 1024 addresses. The **Subnet scan** page runs read-only subnet investigations with a background PHP worker (`scripts/subnet-worker.php`): it probes common TCP ports across a private subnet of up to 1024 addresses and uses a saved SSH profile (when selected) for OS and hardware facts. Found devices show in the page and history only, never in the inventory. **Export CSV** downloads the devices from the selected investigation as a CSV file. Live SNMP, LLDP and WMI scans run in the Windows portable app; the UI marks those protocols as not available on the web form.
- **Website monitors:** add, edit, pause, delete and check now; HTTP 200–399 is up; response time, 24-hour uptime, recent checks, HTTPS certificate expiry, down/recovery alerts and the alert menu.
- **Network tools:** DNS lookup, URL status, WHOIS/RDAP, TCP port check, ping and traceroute run from the PHP server with PHP functions and `ping`/`traceroute` commands.
- **Integrations:** credential profiles and cloud accounts are stored with secrets encrypted (AES-256-GCM with the app key) and never shown again. SSH credential profiles can be tested against a host. SNMP and WMI credential tests, cloud sync, SSH/telnet terminals, remote power actions, the Windows command runner and Shared Contacts are **not available on the PHP site**; the UI hides them or marks them as available only in the Windows portable app. The UI reads `/api/capabilities` to know what this form can run.
- **Device images:** an asset page looks up a product photo by manufacturer and model (Brave if a key is set, then Openverse, then Wikimedia Commons), keeps only results that name the model, and caches the image in the asset row. A failed lookup is remembered for 10 minutes by default.
- **Remote sites:** site keys, site app sync and queued commands for a remote site (see below).
- **Update check:** once a week and from **Settings → Check for updates** (see below).

## Remote sites (site app sync and queued commands)

The Windows portable app is the site agent. It runs at a site and keeps all data in its local SQLite database. The link to the web version is optional; the app works fully offline.

1. In Sightline Web, open **Settings → Remote sites** and create a site key (or use the API with a Super Admin session, or a Site Admin session for an assigned site: `POST /api/sites/:id/agent-key`, body `{}`). The response shows a new key `sk_...` **once**. Store it safely. The site stores only a SHA-256 hash and a short prefix.
2. In the Windows portable app at the site, open **Settings → Web sync**. Enter the web URL, the site key, choose the local site this app represents, and set a sync frequency. The frequency is optional (0 = manual sync only). Use **Sync now** to test.
3. When the app syncs, it sends only the assets assigned to the chosen local site and receives queued commands for that site.

The web version can queue **Update app** for a site. On the next sync, the Windows portable app checks GitHub for the latest `robsiefken/sightline-portable` release, downloads the release zip, installs the new files while keeping `data/` and `logs/`, posts the result, and starts again. The app folder must be writable.

Site-sync endpoints on this site (all require the `X-Site-Key` header; the app checks the HTTPS certificate):

- `POST /api/site-sync` → body `{agentVersion, platform, localSiteName, assets:[...], commandResults:[...]}`. Upserts the sent assets for the key's site only and returns `{site, serverTime, created, updated, skipped, commands:[{id,type,payload,createdAt}]}`. Asset identity is `externalId` when set, otherwise `local:<sourceId>`. Manual fields on the web version stay in place, and an empty local note does not clear a web note. The first queued commands for the site are marked `delivered` and returned once.
- `POST /api/site-sync/results` → body `{commandResults:[{id, ok, message, data}]}`. Marks delivered commands as `completed` or `failed` for the key's site only.

Command types the site app runs locally:

- `check_status` (payload `{}`): pings the site's own assets with an IP address and updates their status.
- `ping` (payload `{host}`): pings one private IPv4 address, loopback or hostname.
- `run_scan` (payload `{target, profile, protocols?}`): starts a live scan on the site app. Private targets only.
- `update_app` (payload `{}`): downloads the latest Windows portable app release from GitHub, installs it over the app folder (keeps `data/` and `logs/`) and restarts the app. The command result says the new version, or that the app is already up to date.

Web management API: Super Admin (`users.manage`) can manage all remote sites. Site Admin (`sites.manage`) can manage only the sites assigned to that user. Endpoints: `GET /api/agents` (site keys, last sync status, queued count, recent commands), `POST /api/sites/:id/agent-key`, `DELETE /api/sites/:id/agent-key` (revoke), `POST /api/site-commands` (body `{siteId, type, payload}`), `DELETE /api/site-commands/:id` (cancel a queued command). Assign remote sites to a Site Admin user in **Users & roles**; the user record accepts `siteIds` as a list of site IDs.

The old standalone agent API (`/api/agent/config`, `/api/agent/heartbeat`, `/api/agent/results`) is removed. Existing installs must run the database setup again (open `/setup.php` and select **Update database**, or run `php scripts/setup.php` again) to add the `site_commands`, `scan_candidates` and `subnet_scans` tables. The `robsiefken/sightline-agent` repo is no longer needed.

## Direct update from GitHub (no download, no command line)

Open `https://your-site/update.php` in a browser and sign in as a Super Admin. Select **Update now**.

- The server downloads the latest branch archive (`main` by default) of `robsiefken/sightline-web` from GitHub directly. You do not download a file to your computer and you do not need a terminal.
- It unpacks the archive with the PHP ZipArchive extension when it is available, and falls back to pure PHP when ZipArchive is missing (the curl extension is needed, plus zlib for the fallback). It validates the files, backs up files it will replace, copies the new app files and runs the database schema and default seed rows. Existing data stays in place.
- It keeps `config/`, `logs/`, `storage/` and `data/` untouched. Other files you added outside the repo files also stay.
- If a step fails, the page restores the backed-up old files and shows the error. The app folder must be writable by PHP; a permission error names the file or folder to fix in your hosting control panel.
- The installed commit is saved in the `app_settings` table. The page shows the installed commit, the latest GitHub commit and whether they match. Use **Check and update again** to reinstall the same commit and repair changed files.
- Only accounts with the `users.manage` permission (Super Admin) can open the update controls. Other users see the sign-in form only. Keep `update.php` private, or remove it if you do not want in-browser updates.
- `SIGHTLINE_UPDATE_BRANCH` overrides the branch (default `main`). `SIGHTLINE_GITHUB_TOKEN` is optional and raises the GitHub API rate limit. `SIGHTLINE_UPDATE_REPO` and `SIGHTLINE_UPDATE_API_BASE` work the same way as for the update check.

## Update check

The PHP site also checks its own public GitHub repo (`robsiefken/sightline-web`) for a newer release:

- **On start:** the first `GET /api/auth/status` (the app start call) and `scripts/cron.php` run the check when the last check is missing or older than 7 days. The result is cached in the `app_settings` table.
- **Check now:** **Settings → Updates → Check for updates** calls `POST /api/updates/check`.
- `GET /api/updates/status` returns the cached result: `currentVersion`, `latestVersion`, `updateAvailable`, `releaseName`, `releaseUrl`, `downloadUrl`, `publishedAt`, `notes`, `repo`, `checkedAt`, `intervalDays` (7) and `error` when a check failed.
- It reads the latest published GitHub release (`tag_name` such as `v1.0.0`), compares versions numerically, and picks the first `.zip`/`.exe` asset as the download link (otherwise the release page).
- The update check **never installs updates**. Rob must create a release with a version tag on GitHub for a new version to show. To install the latest files without a download, use `/update.php` (see above).

Set `SIGHTLINE_DISABLE_UPDATE_CHECK=1` to turn off automatic checks (manual checks still work). `SIGHTLINE_UPDATE_REPO` overrides the repo, and `SIGHTLINE_UPDATE_API_BASE` changes the GitHub API base URL (used by tests).

## Cron

Website monitors need a scheduler to run checks when the page is not open. Add a cron job every minute (or every 5 minutes):

```cron
* * * * * php /var/www/sightline-web/scripts/cron.php >> /var/log/sightline-cron.log 2>&1
```

`scripts/cron.php` runs due website monitor checks, the weekly update check when due, and records due schedules (live scans run from the site app). It is safe to run as often as you like.

## Configuration reference

`config/config.php` (created by setup) returns an array, and `SIGHTLINE_*` environment variables override it:

| Setting | Env var | Default | Purpose |
| --- | --- | --- | --- |
| `db_host` | `SIGHTLINE_DB_HOST` | `127.0.0.1` | MySQL host |
| `db_port` | `SIGHTLINE_DB_PORT` | `3306` | MySQL port |
| `db_name` | `SIGHTLINE_DB_NAME` | `sightline` | Database name |
| `db_user` | `SIGHTLINE_DB_USER` | `root` | MySQL user |
| `db_password` | `SIGHTLINE_DB_PASSWORD` | (empty) | MySQL password |
| `app_key` | `SIGHTLINE_APP_KEY` | generated | 64 hex characters (or other text hashed with SHA-256). Encrypts stored secrets. Keep the same key for the life of the database. |
| `base_url` | `SIGHTLINE_BASE_URL` | (empty) | Public site URL (documentation and links) |
| `update_repo` | `SIGHTLINE_UPDATE_REPO` | `robsiefken/sightline-web` | Repo for the update check and direct updates |
| | `SIGHTLINE_UPDATE_BRANCH` | `main` | Branch used by `/update.php` |
| | `SIGHTLINE_GITHUB_TOKEN` | (none) | Optional GitHub token to raise the API rate limit for update checks |
| | `SIGHTLINE_UPDATE_API_BASE` | `https://api.github.com` | GitHub API base URL override |
| | `SIGHTLINE_DISABLE_UPDATE_CHECK` | (none) | Set to `1` to turn off automatic weekly checks |
| | `SIGHTLINE_RDAP_BASE_URL` | `https://rdap.org` | RDAP (WHOIS) service base URL |
| | `SIGHTLINE_PHP_CLI` | (auto) | PHP CLI binary that starts the background SSH scan worker. Set it when the web server runs php-fpm or another non-CLI binary, or to a wrapper script. |
| | `SIGHTLINE_BRAVE_SEARCH_API_KEY` | (none) | Optional Brave Search API key. Device images use Brave first when it is set, then Openverse, then Wikimedia Commons. |
| | `SIGHTLINE_DEVICE_IMAGE_SEARCH_URL` | Openverse URL | Device image search provider URL override (used by tests). |
| | `SIGHTLINE_BRAVE_IMAGE_SEARCH_URL` | Brave URL | Brave image search URL override. |
| | `SIGHTLINE_COMMONS_IMAGE_SEARCH_URL` | Wikimedia Commons URL | Commons image search URL override. |
| | `SIGHTLINE_DEVICE_IMAGE_FAILURE_TTL_MS` | `600000` | How long a failed device image lookup is remembered (1 second to 1 hour). |

If the database is missing or not reachable, the API returns HTTP 503 with a message that says to open `/setup.php` or run `php scripts/setup.php`; the UI can still load and shows the error.

## Security notes

- Serve the site over **HTTPS** only. The session cookie is marked `Secure` when HTTPS is detected (direct or via `X-Forwarded-Proto`). The site app verifies HTTPS certificates.
- Keep `config/config.php` private (mode 0600) and outside any git commit. `.gitignore` excludes it.
- The app key encrypts stored credential and cloud secrets (AES-256-GCM). If it changes, saved secrets cannot be read.
- Site keys are high-entropy random values (`sk_` + 48 hex characters). Only the SHA-256 hash and a 12-character prefix are stored. Revoke a key in Settings and generate a new one if a site computer is lost.
- Passwords use PHP `password_hash` (bcrypt/argon2) and must have at least 8 characters with 1 uppercase, 1 lowercase, 1 number and 1 symbol. Login failures return `Invalid email or password.` without saying which field was wrong.
- Every API route checks the signed-in session and the same permission names as the shared core (`core/model/auth.ts`). All SQL uses prepared statements.
- Security headers are set by the front controller: `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Cache-Control: no-store` on API replies.
- Do not expose `web/`, `scripts/`, `tests/` or `config/` from the web server. Only `public/` is public.
- The PHP site sends no commands to targets directly. Network tools only run read-only checks from the PHP server. Ping/traceroute need the `ping`/`traceroute` binaries and `exec`; if they are missing or disabled, the tool reports a clear error. Remote commands are queued here and run by the site app; the site app limits pings and live scans to private networks.

## Troubleshooting

### Error 500 after uploading only the public folder

If `/` loads the Sightline page but `/setup.php`, `/update.php` and `/api/health` return error 500, the web server probably serves only the files from `public/`. Setup needs the `web/` folder one level above `public/`.

Check that your app folder has this layout:

```text
sightline-web/
  public/
    setup.php
    update.php
    web-files-check.php
    index.php
    router.php
    .htaccess
    index.html
    assets/
  web/
    bootstrap.php
    setup_web.php
    updater.php
    schema.sql
  scripts/
  config/
  core/
  vendor/
  logs/
  README.md
  LICENSE
```

Upload the complete `sightline-web` folder, not just the files inside `public/`. Then point the domain document root to the `public` folder, for example `/home/USER/sightline-web/public`. The document root must end with `/public`.

The updated `public/index.php`, `public/setup.php` and `public/update.php` check for the required `web/` files before they load them. They share `public/web-files-check.php`. If files are missing, these pages show a page with the missing files and the expected folder layout instead of a blank error 500. They also show a clear PHP version error page when the server runs PHP older than 8.1. Always upload `public/web-files-check.php` together with `public/index.php`, `public/setup.php` and `public/update.php`. If you still see a blank error 500, the server may be running an older copy of `index.php`, `setup.php` or `update.php`; upload all four files and check the PHP version is 8.1 or newer.

To check the layout over SSH, run:

```bash
cd /home/USER/sightline-web
ls -la public/index.php public/setup.php public/update.php public/web-files-check.php web/bootstrap.php web/setup_web.php web/updater.php web/schema.sql
php -v
```

Replace `/home/USER/sightline-web` with your real app folder. If one of the files is missing, upload the complete `sightline-web` folder again. If the document root points to `sightline-web` instead of `sightline-web/public`, change it in the hosting panel.

## Tests

### Settings UI tests

Install the local test packages, then run the Settings UI tests:

```bash
npm install
npm run typecheck
npm test
```

`npm run typecheck` runs `tsc --noEmit` on `core/` and `tests/`. `npm test` runs Vitest and checks the Settings tabs, the `?tab=` URL value and the permission rules.

### End-to-end smoke test

The end-to-end smoke test uses real PHP, real MySQL and mock HTTP servers (GitHub releases, RDAP, website up/down) and a real PHP built-in server for the site. It resets the tables of a test database whose name ends in `_test`.

```bash
# 1. Create and seed a test database (adjust host/port/user/password)
export SIGHTLINE_DB_HOST=127.0.0.1 SIGHTLINE_DB_PORT=3306 SIGHTLINE_DB_NAME=sightline_web_test \
       SIGHTLINE_DB_USER=root SIGHTLINE_DB_PASSWORD='' \
       SIGHTLINE_APP_KEY=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
php scripts/setup.php --force

# 2. Install test packages (optional; adds ssh2 for the mock SSH server)
npm install

# 3. Run the smoke test (about 200 checks: UI, auth, CRUD, scans, updates, remote site sync and commands, monitors, tools, subnet scans)
php tests/smoke.php
```

It covers: UI and SPA fallback, first-run setup, login/logout, password/theme, health, meta, capabilities; sites/people/departments/manufacturers/device types/categories; users, roles, permissions and safeguards; assets CRUD, filters, bulk move, pending changes, exports; scan history, live-scan rejections, findings; overview; credentials, cloud, schedules; update check (newer release, no-release 404); site keys, site sync (site-scoped asset create and update, manual status protection, web note kept, bad keys), queued commands (site scoping, delivery once, results, cancel, revocation); website monitors and alerts; network tools; device images from a mock provider; and the "not available on the PHP site" replies.

Live SSH checks use a small mock SSH server (`tests/mock-ssh-server.cjs`). The smoke test starts it when Node and the local `ssh2` package from `npm install` are available. Set `SIGHTLINE_SSH2_MODULE` to another `ssh2` package folder to override the local one; otherwise those checks are skipped with a note. They cover SSH credential tests (good and bad password), a range SSH live scan that holds found devices for review, dismissing and adding a found device, asset creation and a later scan that updates the same asset, plus a read-only subnet investigation that adds no assets.

PHP syntax check for every file:

```bash
for f in web/*.php public/*.php scripts/*.php tests/*.php; do php -l "$f"; done
```

## Repository layout

```
core/               shared module for the PHP web UI (model, status, discovery, updates, ui)
public/             web document root: built shared UI (index.html, assets/) and PHP front controller (index.php, router.php, .htaccess)
web/bootstrap.php   config, PDO, helpers, auth, permissions, shared constants
web/capabilities.php  what this form can run (/api/capabilities)
web/auth_handlers.php  auth, account, users, roles
web/entities.php    sites, people, departments, manufacturers, device types, categories, meta
web/assets.php      assets, findings, CSV/JSON exports
web/overview.php    overview/reports data, health
web/integrations.php  scans, credentials, cloud accounts, schedules
web/ssh_collector.php  SSH session, read-only probe and fact parsing (phpseclib 3)
web/ssh_scan.php    live SSH scan runner, target expansion, TCP probe, asset merge
web/subnet_scan.php read-only subnet investigation, storage, TCP probe and SSH facts
web/device_image.php  device image lookup and cache
web/monitors.php    website monitors, checks, alerts
web/tools.php       DNS, URL, WHOIS/RDAP, port, ping, traceroute
web/updates.php     weekly update check
web/updater.php     direct GitHub updater (download, ZipArchive with pure-PHP fallback unzip, backup, file copy, schema)
web/agents.php      site sync endpoints, queued site commands, site key management
web/schema.sql      MySQL schema (data model matching core/model/types.ts)
scripts/setup.php   database setup script
web/setup_web.php   helpers for the browser database setup page
public/setup.php    browser setup and upgrade page for shared hosting
public/update.php   browser page to update app files directly from GitHub
scripts/cron.php    scheduled monitor checks, update check, due schedules
scripts/scan-worker.php  background worker for live SSH scans
scripts/subnet-worker.php  background worker for read-only subnet investigations
vendor/phpseclib/   bundled phpseclib 3 library (MIT) for SSH scans
logs/scan-worker.log  worker errors (created on first use, gitignored)
tests/smoke.php     end-to-end smoke test (starts its own servers)
tests/traceroute-checks.php  direct checks for traceroute reached detection and geolocation parsing
tests/mock-router.php  mock GitHub/RDAP/ipwho/website/device image server for the smoke test
tests/mock-ssh-server.cjs  optional mock SSH server for live SSH scan checks
config/config.php   created by setup (gitignored)
```

## Known limits of the PHP form

These features stay on the Windows portable app. The shared UI reads `/api/capabilities` and hides or marks them, so the PHP site does not show buttons that always fail.

- **Live scans:** the PHP site runs live **SSH** scans only. Live SNMP, LLDP and WMI scans (and WMI/Windows actions) need the Windows portable app. The scan dialog disables those protocols for live scans and says why; the API rejects them with a 400 message.
- **SSH scan worker:** the web server must be able to start a PHP CLI process (`exec`, `proc_open` or `popen`) and run `scripts/scan-worker.php`. If not, `/api/capabilities` reports that live scans are not available and the UI says so. Worker errors go to `logs/scan-worker.log`.
- **Credential tests:** SSH profiles can be tested on the PHP site. The Test button for SNMP and WMI profiles is replaced by a "Test in portable app" tag.
- **Scheduled discovery:** the schedules section is replaced by a note; schedules run in the Windows portable app. The API still stores schedules for compatibility.
- **Cloud sync:** cloud accounts can be listed and removed, but Connect and Sync now are hidden and account status shows "Saved only". Cloud sync runs in the Windows portable app.
- **Terminals and Windows actions:** SSH/Telnet terminals, remote Windows power actions and the Windows command runner are hidden, with a note on Network Tools. Asset pages already hide their buttons through the API flags.
- **Shared Contacts:** the nav is hidden and the route shows a note that it is not available on the web form.
- **Website ping/LLDP status checks** use the **site app** (the PHP server cannot reach a site LAN). Queue a **Check status** command under **Settings → Remote sites**, or run it in the Windows portable app. The **Check status** button on an asset page says this.
- Printer-health collection (Printer MIB reads) is not available on the PHP site.

## License

MIT. See `LICENSE`.
