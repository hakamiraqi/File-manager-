#!/usr/bin/env bash
# Clinic app update mirror on the AWS server (2026-12-02, by request).
# Same job as rayan23923-cell/tab-host tools/app-updates/install-mirror.sh, but with no nginx on the
# host: Caddy already owns ports 80/443 for every site. The files go into the clinic site's
# public/downloads folder (bind-mounted into dental-web), so they are served at
#   https://dental.azoclinic.duckdns.org/downloads/azo-updates/latest.json
set -euo pipefail

ROOT=/home/ubuntu/dental-laravel/public/downloads/azo-updates
SYNC=/usr/local/bin/azo-updates-sync

sudo tee "$SYNC" >/dev/null <<'SYNCSCRIPT'
#!/usr/bin/env bash
# Copies the newest clinic app release from GitHub into the clinic site (every 10 minutes by cron).
set -euo pipefail
BASE="https://github.com/rayan23923-cell/tab-host/releases/latest/download"
ROOT="/home/ubuntu/dental-laravel/public/downloads/azo-updates"
mkdir -p "$ROOT"; chmod 755 "$ROOT"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
code=$(curl -sSL --retry 3 -w '%{http_code}' "$BASE/latest.json" -o "$TMP/latest.json" || true)
if [ "$code" = "404" ]; then echo "$(date -u +%FT%TZ) no release on GitHub yet"; exit 0; fi
[ "$code" = "200" ] || { echo "$(date -u +%FT%TZ) latest.json HTTP $code"; exit 1; }
new=$(grep -o '"versionCode": *[0-9]*' "$TMP/latest.json" | grep -o '[0-9]*$')
old=0
if [ -f "$ROOT/latest.json" ]; then old=$(grep -o '"versionCode": *[0-9]*' "$ROOT/latest.json" | grep -o '[0-9]*$' || echo 0); fi
[ "$new" -gt "$old" ] || exit 0
file=$(grep -o '"file": *"[^"]*"' "$TMP/latest.json" | sed 's/.*"\([^"]*\)"$/\1/')
sha=$(grep -o '"sha256": *"[^"]*"' "$TMP/latest.json" | sed 's/.*"\([^"]*\)"$/\1/')
case "$file" in ''|*/*|.*) echo "bad file name: $file"; exit 1;; esac
curl -fsSL --retry 3 "$BASE/$file" -o "$TMP/$file"
echo "$sha  $TMP/$file" | sha256sum -c - >/dev/null
install -m 644 "$TMP/$file" "$ROOT/$file"
install -m 644 "$TMP/latest.json" "$ROOT/latest.json.new" && mv "$ROOT/latest.json.new" "$ROOT/latest.json"
ls -1t "$ROOT"/*.apk 2>/dev/null | tail -n +3 | xargs -r rm -f
echo "$(date -u +%FT%TZ) published $file (versionCode $new)"
SYNCSCRIPT
sudo chmod 755 "$SYNC"

echo '*/10 * * * * root /usr/local/bin/azo-updates-sync >> /var/log/azo-updates.log 2>&1' | sudo tee /etc/cron.d/azo-updates >/dev/null
sudo chmod 644 /etc/cron.d/azo-updates

echo "== first sync"; sudo "$SYNC" || echo "first sync failed; cron retries every 10 minutes"
echo "== folder"; ls -la "$ROOT"
echo "== does the clinic deploy clean untracked files?"; grep -rn "git clean" /home/ubuntu/dental-laravel/deploy 2>/dev/null || echo "no git clean"
echo "== test file through the site"
echo ok | sudo tee "$ROOT/ping.txt" >/dev/null
curl -s -o /dev/null -w 'ping.txt %{http_code}\n' --resolve dental.azoclinic.duckdns.org:443:127.0.0.1 https://dental.azoclinic.duckdns.org/downloads/azo-updates/ping.txt
sudo rm -f "$ROOT/ping.txt"
curl -s -o /dev/null -w 'site login %{http_code}\n' --resolve dental.azoclinic.duckdns.org:443:127.0.0.1 https://dental.azoclinic.duckdns.org/login
curl -s -o /dev/null -w 'files site %{http_code}\n' --resolve files.azoclinic.duckdns.org:443:127.0.0.1 https://files.azoclinic.duckdns.org/
curl -s -o /dev/null -w 'sis site %{http_code}\n' --resolve sis.azoclinic.duckdns.org:443:127.0.0.1 https://sis.azoclinic.duckdns.org/
