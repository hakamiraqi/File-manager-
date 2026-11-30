#!/bin/bash
# Turns the Masmari site on this server into the public demo for buyers
# (English, demo account on the login page, data reset every night).
# Run on the server:  curl -fsSL https://raw.githubusercontent.com/hakamiraqi/File-manager-/<branch>/deploy/oracle/demo.sh | bash
# Keeps .env and the database password; replaces the code with the chosen branch and wipes the data.
set -euo pipefail

REPO="${REPO:-hakamiraqi/File-manager-}"
REF="${REF:-claude/project-thread-k5zi5e}"
APP_DIR="${APP_DIR:-$HOME/filenest}"

[ -f "$APP_DIR/.env" ] || { echo "No Masmari install in $APP_DIR (run deploy/oracle/install.sh first)." >&2; exit 1; }
cd "$APP_DIR"

echo "== Code ($REPO @ $REF)"
curl -fsSL "https://codeload.github.com/$REPO/tar.gz/$REF" \
    | tar xzf - -C "$APP_DIR" --strip-components=1 \
        --no-wildcards-match-slash --exclude='*/mobile' --exclude='*/offline' --exclude='*/tests' --exclude='*/.github'

echo "== Demo settings in .env"
setenv() { grep -q "^$1=" .env && sed -i "s|^$1=.*|$1=$2|" .env || echo "$1=$2" >> .env; }
setenv MASMARI_DEMO true
setenv MASMARI_DEMO_EMAIL admin@demo.test
setenv MASMARI_DEMO_PASSWORD demo1234
setenv APP_LOCALE en
setenv MASMARI_TIMEZONE UTC
setenv MASMARI_CURRENCY USD
sed -i 's/^MAIL_FROM_NAME=.*/MAIL_FROM_NAME="Masmari Demo"/; s/^VITE_APP_NAME=.*/VITE_APP_NAME="Masmari"/' .env

echo "== Build and start"
sh deploy/vps/deploy.sh

echo "== Fill the demo"
sudo docker exec -u www-data filenest-app php artisan config:clear >/dev/null
sudo docker exec -u www-data filenest-app php artisan masmari:demo-reset --force
sudo docker compose --env-file .env -f deploy/vps/docker-compose.yml restart queue scheduler >/dev/null

url=$(grep '^APP_URL=' .env | cut -d= -f2-)
echo
echo "Demo ready: $url  (admin@demo.test / demo1234, reset nightly at 03:00 UTC)"
