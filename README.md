# Sightline Web (PHP + MySQL)

Sightline Web is the PHP website form of Sightline. It shows the same shared UI as the Node.js app and stores all data in a MySQL database. It has local login, users, roles and permissions, asset inventory, findings, reports, website monitors, network tools, site agents and update checks.

The PHP site cannot see a site's local network from a web server. The **Sightline site agent** (`https://github.com/robsiefken/sightline-agent`) runs ping and LLDP checks on each site's local network and sends the results to this PHP site over HTTPS with a site key.

## Shared core

Sightline has three forms that share one code base:

- Node.js app: `https://github.com/robsiefken/sightline` (source of the shared core)
- Portable Windows app: `https://github.com/robsiefken/sightline-portable`
- PHP website (this repo): `https://github.com/robsiefken/sightline-web`
- Site agent: `https://github.com/robsiefken/sightline-agent`

This repo contains `core/` (a copy of the shared module: data model, status/ping logic, discovery logic, update check and the React UI source) and `public/` (the shared UI built from `core/ui`). Make shared changes only in `robsiefken/sightline` `core/`, build the UI there, then run:

```bash
node scripts/sync-core.mjs ../sightline
```

That copies `core/` and the rebuilt `dist/` (into `public/`) from a sibling sightline checkout. The PHP backend is specific to this website form.

## Requirements

- PHP 8.1 or newer with `pdo_mysql`, `curl`, `openssl`, `mbstring`, `json` and `ctype`
- MySQL 8.0+ or MariaDB 10.6+
- A web server (Apache, Nginx) or the PHP built-in server for testing
- HTTPS on the public site URL (the site agent sends its site key over HTTPS)

No Composer and no Node.js are needed on the web server.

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
- seeds the built-in roles (Administrator, Technician, Viewer), 10 device types and 6 categories,
- writes `config/config.php` with the database settings and a generated 64-hex app key (mode 0600; do not commit it),
- prints the next steps.

Options: `--host`, `--port`, `--name`, `--user`, `--password`, `--app-key <64 hex>`, `--base-url <url>`, `--force`, `--seed-demo`, `--help`. Environment variables `SIGHTLINE_DB_HOST`, `SIGHTLINE_DB_PORT`, `SIGHTLINE_DB_NAME`, `SIGHTLINE_DB_USER`, `SIGHTLINE_DB_PASSWORD`, `SIGHTLINE_APP_KEY` and `SIGHTLINE_BASE_URL` are used as defaults. The script is safe to run again (tables use `CREATE TABLE IF NOT EXISTS`; built-in rows use `INSERT IGNORE`).

4. Start the site. For a quick test with the PHP built-in server:

```bash
php -S 0.0.0.0:8080 -t public public/router.php
```

Open `http://localhost:8080` and create the first administrator account on the first-run setup screen.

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

The same shared UI and API contract as the Node app:

- **Login and users:** first-run administrator setup, email login, HTTP-only session cookie (7 days), logout, change own password (signs out other sessions), theme. Users & roles with the same permission checks as the Node app (Administrator, Technician, Viewer plus custom roles). The server checks every permission on every API request.
- **Inventory:** assets list with search, filters, sort and paging; manual add; full asset detail with findings and activity; admin-only system fields; bulk site move; pending scan changes (accept or dismiss); CSV and JSON export; categories, device types, sites, people, departments and manufacturers.
- **Findings and reports:** findings list, summary, resolve/reopen; the Overview/Reports page (stats, distributions, recent assets/scans/activity, attention list, protocol health).
- **Discovery:** scans page with a working **Demo lab** mode (synthetic demo assets and one finding; no packets are sent). Live scans are recorded as failed with a clear message: live discovery runs from the site agent on the site network. Schedules can be created, paused and deleted; cron records due runs.
- **Website monitors:** add, edit, pause, delete and check now; HTTP 200–399 is up; response time, 24-hour uptime, recent checks, HTTPS certificate expiry, down/recovery alerts and the alert menu.
- **Network tools:** DNS lookup, URL status, WHOIS/RDAP, TCP port check, ping and traceroute run from the PHP server with PHP functions and `ping`/`traceroute` commands.
- **Integrations:** credential profiles and cloud accounts are stored with secrets encrypted (AES-256-GCM with the app key) and never shown again. Credential tests, cloud sync, live SNMP/WMI/SSH probes, SSH/telnet terminals, remote power actions, Windows command runner and Shared Contacts are **not available on the PHP site**; the UI shows a clear message for each. Use the Node app or portable app for those actions.
- **Site agents:** site keys and agent reports (see below).
- **Update check:** once a week and from **Settings → Check for updates** (see below).

## Site agents (local network checks at each site)

The PHP site cannot reach a site's LAN. Put one copy of the agent (`robsiefken/sightline-agent`, `SightlineAgent.exe`) at each site, for example on a USB drive or a small always-on PC.

1. In Sightline Web, open **Settings → Site agents** (or use the API with an administrator session: `POST /api/sites/:id/agent-key`, body `{}`). The response shows a new key `sk_...` **once**. Store it safely. The site stores only a SHA-256 hash and a short prefix.
2. Assign assets with IP addresses to that site (Site field on the asset). The agent gets the asset list for its site from the server.
3. On the site computer, copy `SightlineAgent.exe` and create `agent.config.json` beside it (or run `SightlineAgent.exe --init`), for example:

```json
{
  "siteUrl": "https://sightline.example.com",
  "siteKey": "sk_...",
  "siteName": "Denver Office",
  "intervalMinutes": 15,
  "lldp": {
    "community": "public",
    "targets": ["192.168.30.2", "192.168.30.3"]
  }
}
```

4. Test with `SightlineAgent.exe --once`, then keep it running (Task Scheduler at startup or leave the window open). It checks in on start and then every interval.

Agent endpoints on this site (all require the `X-Site-Key` header; HTTPS is verified by the agent):

- `GET /api/agent/config` → `{site, assets:[{id,hostname,ip,type,status}], lldpTargets, serverTime}` (updates the agent's last-seen time)
- `POST /api/agent/heartbeat` → `{ok:true}` (updates version, last IP and last-seen time)
- `POST /api/agent/results` → applies ping results and LLDP links/neighbors (see below)

What the PHP site does with an agent report:

- **Ping result:** sets the asset to **Online** or **Offline** when the status was not set by hand. If a user set the status manually, the asset keeps its manual status and the report appears as a pending change with source **Network probe** (accept or dismiss on the asset page). An unknown result leaves the status unchanged.
- **LLDP result:** merges the links into the local device's **LLDP neighbors** table (deduplicated), adds `LLDP: <port> → <neighbor> (<neighborPort>) · <capabilities>` lines to its notes, adds `lldp` to its sources, creates a neighbor asset when no asset matches by name, MAC or management IP (type from capabilities, manufacturer from the system description), and adds the return link on the neighbor asset. One activity entry records each report.

Site-key management API (admin session, `users.manage`): `GET /api/agents`, `POST /api/sites/:id/agent-key`, `DELETE /api/sites/:id/agent-key` (revoke).

## Update check

The PHP site checks its own public GitHub repo (`robsiefken/sightline-web`) for a newer release:

- **On start:** the first `GET /api/auth/status` (the app start call) and `scripts/cron.php` run the check when the last check is missing or older than 7 days. The result is cached in the `app_settings` table.
- **Check now:** **Settings → Updates → Check for updates** calls `POST /api/updates/check`.
- `GET /api/updates/status` returns the cached result: `currentVersion`, `latestVersion`, `updateAvailable`, `releaseName`, `releaseUrl`, `downloadUrl`, `publishedAt`, `notes`, `repo`, `checkedAt`, `intervalDays` (7) and `error` when a check failed.
- It reads the latest published GitHub release (`tag_name` such as `v1.0.0`), compares versions numerically, and picks the first `.zip`/`.exe` asset as the download link (otherwise the release page).
- It **never installs updates**. Rob must create a release with a version tag on GitHub for a new version to show.

Set `SIGHTLINE_DISABLE_UPDATE_CHECK=1` to turn off automatic checks (manual checks still work). `SIGHTLINE_UPDATE_REPO` overrides the repo, and `SIGHTLINE_UPDATE_API_BASE` changes the GitHub API base URL (used by tests).

## Cron

Website monitors need a scheduler to run checks when the page is not open. Add a cron job every minute (or every 5 minutes):

```cron
* * * * * php /var/www/sightline-web/scripts/cron.php >> /var/log/sightline-cron.log 2>&1
```

`scripts/cron.php` runs due website monitor checks, the weekly update check when due, and records due schedules (live scans run from the site agent). It is safe to run as often as you like.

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
| `update_repo` | `SIGHTLINE_UPDATE_REPO` | `robsiefken/sightline-web` | Repo for the update check |
| | `SIGHTLINE_UPDATE_API_BASE` | `https://api.github.com` | GitHub API base URL override |
| | `SIGHTLINE_DISABLE_UPDATE_CHECK` | (none) | Set to `1` to turn off automatic weekly checks |
| | `SIGHTLINE_RDAP_BASE_URL` | `https://rdap.org` | RDAP (WHOIS) service base URL |

If the database is missing or not reachable, the API returns HTTP 503 with a message that says to run `php scripts/setup.php`; the UI can still load and shows the error.

## Security notes

- Serve the site over **HTTPS** only. The session cookie is marked `Secure` when HTTPS is detected (direct or via `X-Forwarded-Proto`). The site agent verifies HTTPS certificates.
- Keep `config/config.php` private (mode 0600) and outside any git commit. `.gitignore` excludes it.
- The app key encrypts stored credential and cloud secrets (AES-256-GCM). If it changes, saved secrets cannot be read.
- Site keys are high-entropy random values (`sk_` + 48 hex characters). Only the SHA-256 hash and a 12-character prefix are stored. Revoke a key in Settings and generate a new one if a site computer is lost.
- Passwords use PHP `password_hash` (bcrypt/argon2) and must have at least 8 characters with 1 uppercase, 1 lowercase, 1 number and 1 symbol. Login failures return `Invalid email or password.` without saying which field was wrong.
- Every API route checks the signed-in session and the same permission names as the shared core (`core/model/auth.ts`). All SQL uses prepared statements.
- Security headers are set by the front controller: `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Cache-Control: no-store` on API replies.
- Do not expose `web/`, `scripts/`, `tests/` or `config/` from the web server. Only `public/` is public.
- The PHP site sends no commands to targets. Network tools only run read-only checks from the PHP server. Ping/traceroute need the `ping`/`traceroute` binaries and `exec`; if they are missing or disabled, the tool reports a clear error.

## Tests

The end-to-end smoke test uses real PHP, real MySQL and mock HTTP servers (GitHub releases, RDAP, website up/down) and a real PHP built-in server for the site. It resets the tables of a test database whose name ends in `_test`.

```bash
# 1. Create and seed a test database (adjust host/port/user/password)
export SIGHTLINE_DB_HOST=127.0.0.1 SIGHTLINE_DB_PORT=3306 SIGHTLINE_DB_NAME=sightline_web_test \
       SIGHTLINE_DB_USER=root SIGHTLINE_DB_PASSWORD='' \
       SIGHTLINE_APP_KEY=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
php scripts/setup.php --force

# 2. Run the smoke test (about 130 checks: UI, auth, CRUD, scans, updates, agent, monitors, tools)
php tests/smoke.php
```

It covers: UI and SPA fallback, first-run setup, login/logout, password/theme, health, meta; sites/people/departments/manufacturers/device types/categories; users, roles, permissions and safeguards; assets CRUD, filters, bulk move, pending changes, exports; demo and live scans; findings; overview; credentials, cloud, schedules; update check (newer release, no-release 404); site keys and agent config/heartbeat/results (ping status, manual status protection, accept pending change, LLDP links, neighbor asset creation, key revocation, bad keys); website monitors and alerts; network tools; and the "not available on the PHP site" replies.

PHP syntax check for every file:

```bash
for f in web/*.php public/*.php scripts/*.php tests/*.php; do php -l "$f"; done
```

## Repository layout

```
core/               shared module copy (model, status, discovery, updates, ui) - do not edit here; change in robsiefken/sightline
public/             web document root: built shared UI (index.html, assets/) and PHP front controller (index.php, router.php, .htaccess)
web/bootstrap.php   config, PDO, helpers, auth, permissions, shared constants
web/auth_handlers.php  auth, account, users, roles
web/entities.php    sites, people, departments, manufacturers, device types, categories, meta
web/assets.php      assets, findings, CSV/JSON exports
web/overview.php    overview/reports data, health
web/integrations.php  scans, credentials, cloud accounts, schedules
web/monitors.php    website monitors, checks, alerts
web/tools.php       DNS, URL, WHOIS/RDAP, port, ping, traceroute
web/updates.php     weekly update check
web/agents.php      site agent endpoints and site key management
web/schema.sql      MySQL schema (data model matching core/model/types.ts)
scripts/setup.php   database setup script
scripts/cron.php    scheduled monitor checks, update check, due schedules
scripts/sync-core.mjs  copy core/ (+ built UI) from a sibling sightline checkout
tests/smoke.php     end-to-end smoke test (starts its own servers)
tests/mock-router.php  mock GitHub/RDAP/website server for the smoke test
config/config.php   created by setup (gitignored)
```

## Known limits of the PHP form

These features stay on the Node.js app / portable app or the site agent:

- Live SNMP, WMI and SSH discovery scans run from the Node/portable app. On the PHP site live scans fail with a clear message; **Demo lab** scans work.
- Website ping/LLDP status checks use the **site agent** (the PHP server cannot reach a site LAN). The **Check status** button on an asset page says this.
- SSH and Telnet terminals, remote Windows power actions, the Windows command runner, cloud sync, credential connection tests, printer-health collection (Printer MIB reads) and the Google Workspace Shared Contacts manager are not available on the PHP site.
- Remote device images are not looked up (the endpoint returns `{image: null}`).

## License

MIT. See `LICENSE`.
