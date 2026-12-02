#!/bin/sh
# GreenTDS container entrypoint: prepares a fresh checkout so that
# `docker compose up -d` is the only step needed to get a working tracker.
#
#   1. creates the runtime directories and hands them to the web user;
#   2. on the first start generates the admin password (or takes GREENTDS_ADMIN_PASSWORD);
#   3. downloads the GeoIP databases when they are missing and refreshes them monthly;
#   4. refreshes currency rates every hour;
#   5. starts PHP-FPM.
set -eu

APP_DIR=/var/www/html
WEB_USER=www-data
GEO_REFRESH_DAYS=30

log() {
    echo "[greentds] $*"
}

as_web_user() {
    runuser -u "$WEB_USER" -- "$@"
}

prepare_runtime_directories() {
    for dir in db tmp logs clientlogs backups bases \
        caching/landings caching/whites caching/whites_curl caching/devices \
        caching/currency caching/proxyvpn caching/runtime; do
        mkdir -p "$APP_DIR/$dir"
    done
    # Pure runtime directories belong to the web user.
    chown -R "$WEB_USER:$WEB_USER" \
        "$APP_DIR/tmp" "$APP_DIR/logs" "$APP_DIR/clientlogs" "$APP_DIR/backups" "$APP_DIR/caching"
    # db/ and bases/ also hold tracked code, which must stay writable for whoever
    # runs `git pull` on the host. So the directories are opened up for both users
    # and only the data files themselves change owner.
    chmod 0777 "$APP_DIR/db" "$APP_DIR/bases"
    find "$APP_DIR/db" -maxdepth 1 \( -name '*.db' -o -name '*.db-shm' -o -name '*.db-wal' \) \
        -exec chown "$WEB_USER:$WEB_USER" {} +
    find "$APP_DIR/bases" -maxdepth 1 \( -name '*.mmdb' -o -name 'update.txt' \) \
        -exec chown "$WEB_USER:$WEB_USER" {} +
}

initialize_settings() {
    if [ -f "$APP_DIR/settings.local.php" ]; then
        return 0
    fi

    GREENTDS_ADMIN_PASSWORD="${GREENTDS_ADMIN_PASSWORD:-}" php -r '
        $root = $argv[1];
        require $root . "/settings.php";
        $password = (string)getenv("GREENTDS_ADMIN_PASSWORD");
        $generated = $password === "";
        if ($generated) {
            $password = rtrim(strtr(base64_encode(random_bytes(18)), "+/", "-_"), "=");
        }
        $settings = SettingsManager::defaults();
        $settings["adminPassword"] = $password;
        $settings["debug"] = false;
        (new SettingsManager($root))->initializeLocal($settings);
        chmod($root . "/settings.local.php", 0640);
        if ($generated) {
            file_put_contents(
                $root . "/tmp/admin-credentials.txt",
                "GreenTDS admin panel\npath: /admin/\npassword: " . $password . "\n\n"
                . "Generated on the first start. Change the password in Settings > Security and delete this file.\n"
            );
            chmod($root . "/tmp/admin-credentials.txt", 0600);
        }
    ' "$APP_DIR"
    chown "$WEB_USER:$WEB_USER" "$APP_DIR/settings.local.php"

    if [ -f "$APP_DIR/tmp/admin-credentials.txt" ]; then
        chown "$WEB_USER:$WEB_USER" "$APP_DIR/tmp/admin-credentials.txt"
        log "Admin password generated. It is stored in code/tmp/admin-credentials.txt:"
        sed -n '2,3p' "$APP_DIR/tmp/admin-credentials.txt" | sed 's/^/[greentds]   /'
    else
        log "Admin password taken from GREENTDS_ADMIN_PASSWORD."
    fi
}

geo_bases_present() {
    [ -s "$APP_DIR/bases/country.mmdb" ] && [ -s "$APP_DIR/bases/asn.mmdb" ]
}

download_geo_bases() {
    as_web_user php -r '
        $directory = $argv[1];
        $base = "https://github.com/sapics/ip-location-db/releases/download/latest";
        foreach (["country.mmdb" => "geolite2-country.mmdb", "asn.mmdb" => "origin-asn.mmdb"] as $target => $source) {
            $temporary = $directory . "/" . $target . ".download";
            $file = fopen($temporary, "wb");
            $curl = curl_init($base . "/" . $source);
            curl_setopt_array($curl, [
                CURLOPT_FILE => $file,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_FAILONERROR => true,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_USERAGENT => "GreenTDS GeoBases Updater",
            ]);
            $ok = curl_exec($curl);
            $error = curl_error($curl);
            curl_close($curl);
            fclose($file);
            // An MMDB file is never this small; treat anything tiny as a failed download.
            if ($ok === false || filesize($temporary) < 100000) {
                @unlink($temporary);
                fwrite(STDERR, "download of " . $source . " failed: " . $error . "\n");
                exit(1);
            }
            rename($temporary, $directory . "/" . $target);
        }
        file_put_contents($directory . "/update.txt", date("d.m.y") . "\n");
    ' "$APP_DIR/bases"
}

ensure_geo_bases() {
    if geo_bases_present; then
        return 0
    fi
    log "GeoIP databases are missing, downloading..."
    if download_geo_bases; then
        log "GeoIP databases downloaded."
    else
        log "WARNING: GeoIP databases could not be downloaded. The tracker will not process traffic"
        log "WARNING: until they are in place. The download is retried every hour."
    fi
}

background_maintenance() {
    while true; do
        sleep 3600
        as_web_user php "$APP_DIR/cron/refresh_currency_rates.php" >> "$APP_DIR/logs/currency-cron.log" 2>&1 || true
        if ! geo_bases_present \
            || [ -n "$(find "$APP_DIR/bases/update.txt" -mtime "+$GEO_REFRESH_DAYS" 2>/dev/null)" ]; then
            download_geo_bases >> "$APP_DIR/logs/geobases-cron.log" 2>&1 || true
        fi
    done
}

prepare_runtime_directories
initialize_settings
ensure_geo_bases
background_maintenance &

exec "$@"
