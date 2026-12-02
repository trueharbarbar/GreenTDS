# VPS Installation

GreenTDS can be installed on a clean Debian/Ubuntu VPS with `install.sh`. The script installs nginx, PHP-FPM, an HTTPS certificate, the MMDB C extension for faster geobase reads, and blocks external access to private runtime files such as SQLite databases, logs, temp files, settings, MMDB databases, and repository metadata.

For the automatic installer, choose a clean Debian or Ubuntu server without a hosting control panel.

## Short Command

```bash
git clone https://github.com/trueharbarbar/GreenTDS.git
sudo bash GreenTDS/code/install.sh
```

The repository is private: sign in to GitHub on the server first (`gh auth login`) or use a personal access token for `git clone`.

The script asks for the primary domain and, at the end, prints the admin panel address and the generated admin password (shown once). Before issuing the certificate, it verifies that the domain DNS points to the VPS public IP. If the domain is not pointed yet, installation stops and shows the expected IP and currently resolved IPs.

The full installation path has been verified on clean Ubuntu 22.04 and 24.04 systems. An Ubuntu 22.04 `sites-enabled: No such file or directory` error usually means that a hosting panel has replaced the standard nginx layout; the current installer detects common panels and stops before making changes.

## What the Installer Does

- installs nginx, PHP 8.4 FPM/CLI, SQLite, curl, mbstring, zip/xml, APCu, and certbot;
- enables APCu for PHP-FPM; DeviceDetector uses it for regex-catalog caching and automatically keeps using the PHP file cache when APCu is unavailable;
- installs `libmaxminddb` and the PECL `maxminddb` extension;
- enables `maxminddb` for PHP CLI and FPM and verifies the extension is loaded;
- downloads `country.mmdb` and `asn.mmdb` from `sapics/ip-location-db` GitHub Releases into `bases/`;
- configures writable permissions for `db/`, `logs/`, `clientlogs/`, `tmp/`, `caching/`, and `bases/`;
- creates the nginx config and issues an HTTPS certificate with certbot.

## Hosting Control Panels

The automatic installer is intended for a clean VPS and must not be run on top of FastPanel, Plesk, cPanel/WHM, DirectAdmin, HestiaCP, VestaCP, aaPanel, ISPmanager, CyberPanel, or CloudPanel. These panels manage nginx/Apache virtual hosts, PHP-FPM, SSL certificates, and website directories themselves. When a supported panel is detected, `install.sh` stops before changing the server configuration.

GreenTDS works on a panel-managed server, but the website, PHP version, rewrite, permissions, private-file protection, and SSL must be configured through the panel itself. Follow [Installing with Hosting Control Panels](hosting-panels.md) for tested FastPanel, HestiaCP, aaPanel, CloudPanel, and CyberPanel procedures, plus analogous guidance for Plesk, cPanel/WHM, DirectAdmin, ISPmanager, and VestaCP.

## Adding Domains

To add domains to an existing instance without creating a new database:

```bash
sudo bash GreenTDS/code/install.sh --add-domain
```

The script asks for the existing GreenTDS installation directory and comma-separated domains:

```text
tds1.example.com,tds2.example.com,track.example.net
```

Each domain is checked through DNS, gets its own nginx config and HTTPS certificate, and points to the same GreenTDS directory and SQLite database.

## Updating an installation

There is no built-in updater in the admin panel. To bring an installation up to the repository version:

```bash
cd GreenTDS && git pull
sudo bash code/install.sh --update
```

The script asks for the installation directory (or takes it from `GREENTDS_APP_DIR`), updates the application files and the admin panel under its current path, and restarts PHP-FPM. The database, settings, password, GeoBases, logs and uploaded landings are not touched.

## Environment Variables

For automation, pass values non-interactively:

```bash
sudo GREENTDS_DOMAIN=tds.example.com bash GreenTDS/code/install.sh
```

For batch domain additions:

```bash
sudo GREENTDS_APP_DIR=/var/www/tds.example.com GREENTDS_DOMAINS=tds1.example.com,tds2.example.com bash GreenTDS/code/install.sh --add-domain
```

Supported variables:

- `GREENTDS_DOMAIN` — primary domain for full install;
- `GREENTDS_DOMAINS` — comma-separated domains for `--add-domain`;
- `GREENTDS_APP_DIR` — install directory or existing instance directory;
- `GREENTDS_ADMIN_PASSWORD` — admin password; by default a random one is generated and printed at the end;
- `GREENTDS_REPO_ZIP` — repository ZIP URL when a custom source is needed;
- `SKIP_SSL=1` — skip certbot in test environments.

## Private File Protection

The installer nginx config denies direct access to:

- SQLite/data files: `.db`, `.sqlite`, `.sqlite3`, `.db-wal`, `.db-shm`;
- `settings.php`, `.env`, `.git`, SQL, log/cache/backup files;
- `db/`, `logs/`, `clientlogs/`, `tmp/`;
- `bases/*.mmdb`, `bases/*.phar`, `bases/*.txt`;
- `composer.json`, `composer.lock`, `phpunit.xml`, `agents.md`, `AGENTS.md`.

Public entrypoints, admin assets, JS assets, landing and safe-page static assets, thank-you assets, and direct-load routing remain available.

The installer creates `settings.local.php` next to `settings.php`. No separate nginx deny rule is added for it: it is a PHP script that returns an array and emits no output when requested directly. Further system configuration is managed through **Settings** in the admin panel.
