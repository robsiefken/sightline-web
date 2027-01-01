-- Sightline web database schema for MySQL 8.0+ / MariaDB 10.6+.
-- The data model matches the shared core (core/model/types.ts).
-- Run scripts/setup.php to create the database, apply this file and seed defaults.

CREATE TABLE IF NOT EXISTS roles (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  description TEXT NOT NULL,
  permissions TEXT NOT NULL,
  is_builtin TINYINT(1) NOT NULL DEFAULT 0,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  username VARCHAR(190) NOT NULL,
  display_name VARCHAR(160) NOT NULL,
  role_id VARCHAR(64) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  theme VARCHAR(16) NOT NULL DEFAULT 'dark',
  last_login_at VARCHAR(32) NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_users_username (username),
  KEY idx_users_role (role_id),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
  token_hash VARCHAR(128) NOT NULL PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL,
  expires_at VARCHAR(32) NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  ip_address VARCHAR(80) NOT NULL DEFAULT '',
  browser VARCHAR(80) NOT NULL DEFAULT '',
  os VARCHAR(80) NOT NULL DEFAULT '',
  device_type VARCHAR(40) NOT NULL DEFAULT '',
  KEY idx_sessions_user (user_id),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sites (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_sites_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Remote sites assigned to a Site Admin user.
CREATE TABLE IF NOT EXISTS user_sites (
  user_id VARCHAR(64) NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  PRIMARY KEY (user_id, site_id),
  KEY idx_user_sites_site (site_id),
  CONSTRAINT fk_user_sites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_sites_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One site key per site for the remote site app (Windows portable app). The key is stored as a SHA-256 hash.
CREATE TABLE IF NOT EXISTS site_agents (
  site_id VARCHAR(64) NOT NULL PRIMARY KEY,
  key_hash CHAR(64) NOT NULL,
  key_prefix VARCHAR(12) NOT NULL DEFAULT '',
  agent_version VARCHAR(32) NULL,
  last_seen_at VARCHAR(32) NULL,
  last_ip VARCHAR(80) NULL,
  last_error TEXT NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  CONSTRAINT fk_site_agents_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Commands queued on the web version for a remote site. The site app downloads them on sync, runs them locally and reports the result.
CREATE TABLE IF NOT EXISTS site_commands (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  site_id VARCHAR(64) NOT NULL,
  command_type VARCHAR(32) NOT NULL,
  payload LONGTEXT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'queued',
  created_by VARCHAR(64) NULL,
  created_at VARCHAR(32) NOT NULL,
  delivered_at VARCHAR(32) NULL,
  completed_at VARCHAR(32) NULL,
  result LONGTEXT NULL,
  error TEXT NULL,
  KEY idx_site_commands_site (site_id, status, created_at),
  CONSTRAINT fk_site_commands_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS people (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_people_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_departments_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS manufacturers (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(200) NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_manufacturers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_types (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  `key` VARCHAR(64) NOT NULL,
  label VARCHAR(80) NOT NULL,
  built_in TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_device_types_key (`key`),
  UNIQUE KEY uq_device_types_label (label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  built_in TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assets (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  external_id VARCHAR(240) NULL,
  hostname VARCHAR(255) NOT NULL,
  ip VARCHAR(120) NULL,
  ip_configurations LONGTEXT NOT NULL,
  mac VARCHAR(64) NULL,
  type VARCHAR(40) NOT NULL DEFAULT 'unknown',
  manufacturer VARCHAR(200) NULL,
  model VARCHAR(200) NULL,
  serial VARCHAR(200) NULL,
  os VARCHAR(200) NULL,
  os_version VARCHAR(120) NULL,
  firmware VARCHAR(200) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'online',
  criticality VARCHAR(20) NOT NULL DEFAULT 'medium',
  location VARCHAR(120) NULL,
  site_id VARCHAR(64) NULL,
  department VARCHAR(120) NULL,
  owner VARCHAR(120) NULL,
  subnet VARCHAR(64) NULL,
  vlan VARCHAR(64) NULL,
  gateway VARCHAR(120) NULL,
  uptime_hours INT NULL,
  logged_on_user VARCHAR(200) NULL,
  pending_restart LONGTEXT NULL,
  installed_apps LONGTEXT NOT NULL,
  cpu_model VARCHAR(200) NULL,
  cpu_cores INT NULL,
  memory_gb DOUBLE NULL,
  memory_modules LONGTEXT NOT NULL,
  shares LONGTEXT NOT NULL,
  printers LONGTEXT NOT NULL,
  printer_health LONGTEXT NULL,
  lldp_links LONGTEXT NOT NULL,
  category_id VARCHAR(64) NOT NULL DEFAULT 'unclassified',
  disk_gb DOUBLE NULL,
  open_ports LONGTEXT NOT NULL,
  sources LONGTEXT NOT NULL,
  tags LONGTEXT NOT NULL,
  notes LONGTEXT NOT NULL,
  manual_fields LONGTEXT NOT NULL,
  pending_changes LONGTEXT NOT NULL,
  cloud_provider VARCHAR(80) NULL,
  cloud_region VARCHAR(80) NULL,
  cloud_account_id VARCHAR(200) NULL,
  instance_type VARCHAR(120) NULL,
  device_image LONGTEXT NULL,
  first_seen VARCHAR(32) NOT NULL,
  last_seen VARCHAR(32) NOT NULL,
  last_scan_id VARCHAR(64) NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  KEY idx_assets_ip (ip),
  KEY idx_assets_external (external_id),
  KEY idx_assets_type (type),
  KEY idx_assets_site (site_id),
  KEY idx_assets_status (status),
  KEY idx_assets_category (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS findings (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  asset_id VARCHAR(64) NOT NULL,
  title VARCHAR(240) NOT NULL,
  description TEXT NOT NULL,
  severity VARCHAR(20) NOT NULL,
  category VARCHAR(80) NOT NULL,
  remediation TEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'open',
  detected_at VARCHAR(32) NOT NULL,
  resolved_at VARCHAR(32) NULL,
  KEY idx_findings_asset (asset_id),
  KEY idx_findings_status (status),
  CONSTRAINT fk_findings_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS scans (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  target VARCHAR(255) NOT NULL,
  profile VARCHAR(40) NOT NULL,
  mode VARCHAR(16) NOT NULL DEFAULT 'live',
  protocols LONGTEXT NOT NULL,
  credential_ids LONGTEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'queued',
  progress INT NOT NULL DEFAULT 0,
  phase VARCHAR(120) NOT NULL DEFAULT 'Queued',
  discovered INT NOT NULL DEFAULT 0,
  updated INT NOT NULL DEFAULT 0,
  failed INT NOT NULL DEFAULT 0,
  started_at VARCHAR(32) NULL,
  completed_at VARCHAR(32) NULL,
  duration_ms INT NULL,
  logs LONGTEXT NOT NULL,
  error TEXT NULL,
  created_at VARCHAR(32) NOT NULL,
  KEY idx_scans_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Devices found by a range or CIDR scan. They stay out of the inventory until a user selects Add.
CREATE TABLE IF NOT EXISTS scan_candidates (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  scan_id VARCHAR(64) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',
  payload LONGTEXT NOT NULL,
  asset_id VARCHAR(64) NULL,
  created_at VARCHAR(32) NOT NULL,
  resolved_at VARCHAR(32) NULL,
  KEY idx_scan_candidates_scan (scan_id, status),
  CONSTRAINT fk_scan_candidates_scan FOREIGN KEY (scan_id) REFERENCES scans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Read-only subnet investigation results. These rows never become assets.
CREATE TABLE IF NOT EXISTS subnet_scans (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  target VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'queued',
  progress INT NOT NULL DEFAULT 0,
  phase VARCHAR(120) NOT NULL DEFAULT 'Queued',
  total_targets INT NOT NULL DEFAULT 0,
  devices LONGTEXT NOT NULL,
  logs LONGTEXT NOT NULL,
  error TEXT NULL,
  ssh_credential_id VARCHAR(64) NULL,
  created_at VARCHAR(32) NOT NULL,
  started_at VARCHAR(32) NULL,
  completed_at VARCHAR(32) NULL,
  duration_ms INT NULL,
  KEY idx_subnet_scans_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS credentials (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  protocol VARCHAR(20) NOT NULL,
  kind VARCHAR(40) NOT NULL,
  host_hint VARCHAR(120) NULL,
  username VARCHAR(160) NULL,
  summary TEXT NOT NULL,
  meta LONGTEXT NOT NULL,
  secret_encrypted LONGTEXT NOT NULL,
  last_used_at VARCHAR(32) NULL,
  last_test_status VARCHAR(20) NULL,
  last_test_message TEXT NULL,
  created_at VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cloud_accounts (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  provider VARCHAR(20) NOT NULL,
  name VARCHAR(160) NOT NULL,
  account_id VARCHAR(160) NOT NULL,
  regions LONGTEXT NOT NULL,
  summary TEXT NOT NULL,
  meta LONGTEXT NOT NULL,
  credential_encrypted LONGTEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'connected',
  asset_count INT NOT NULL DEFAULT 0,
  last_sync VARCHAR(32) NULL,
  last_error TEXT NULL,
  created_at VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedules (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  target VARCHAR(255) NOT NULL,
  profile VARCHAR(40) NOT NULL,
  mode VARCHAR(16) NOT NULL DEFAULT 'live',
  protocols LONGTEXT NOT NULL,
  cadence VARCHAR(20) NOT NULL DEFAULT 'daily',
  next_run VARCHAR(32) NULL,
  last_run VARCHAR(32) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS website_monitors (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  url VARCHAR(500) NOT NULL,
  frequency_minutes INT NOT NULL DEFAULT 5,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_checked_at VARCHAR(32) NULL,
  next_check_at VARCHAR(32) NULL,
  last_up TINYINT(1) NULL,
  last_http_status INT NULL,
  last_response_ms INT NULL,
  last_error TEXT NULL,
  last_cert_expires_at VARCHAR(32) NULL,
  created_at VARCHAR(32) NOT NULL,
  updated_at VARCHAR(32) NOT NULL,
  KEY idx_website_monitors_next (enabled, next_check_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS website_checks (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  monitor_id VARCHAR(64) NOT NULL,
  checked_at VARCHAR(32) NOT NULL,
  up TINYINT(1) NOT NULL,
  http_status INT NULL,
  response_ms INT NULL,
  error TEXT NULL,
  cert_expires_at VARCHAR(32) NULL,
  KEY idx_website_checks_monitor (monitor_id, checked_at),
  CONSTRAINT fk_website_checks_monitor FOREIGN KEY (monitor_id) REFERENCES website_monitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS website_alerts (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  monitor_id VARCHAR(64) NOT NULL,
  kind VARCHAR(20) NOT NULL,
  name VARCHAR(160) NOT NULL,
  url VARCHAR(500) NOT NULL,
  detail TEXT NOT NULL,
  created_at VARCHAR(32) NOT NULL,
  KEY idx_website_alerts_created (created_at),
  CONSTRAINT fk_website_alerts_monitor FOREIGN KEY (monitor_id) REFERENCES website_monitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  type VARCHAR(20) NOT NULL,
  title VARCHAR(240) NOT NULL,
  detail TEXT NOT NULL,
  asset_id VARCHAR(64) NULL,
  created_at VARCHAR(32) NOT NULL,
  KEY idx_activity_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Small key/value store for the web form: weekly update check result, site sync status, app metadata.
CREATE TABLE IF NOT EXISTS app_settings (
  setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
  setting_value LONGTEXT NOT NULL,
  updated_at VARCHAR(32) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
