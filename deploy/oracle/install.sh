#!/bin/bash
# Installs «مسماري» (FileNest) on a fresh Ubuntu server (made for an Oracle Cloud Free Tier instance).
# Run as the ubuntu user:   curl -fsSL <raw url of this file> -o masmari.sh && bash masmari.sh
# It keeps running on the server if the terminal closes; follow it with: tail -f ~/masmari-install.log
#
# What it does: swap on small servers, Docker, opens 80/443 in the server firewall (Oracle's Ubuntu
# images block them), a Caddy container for HTTPS, then the same deploy as the main server
# (deploy/vps/deploy.sh). The site gets the address https://masmari.<ip-with-dashes>.sslip.io unless
# DOMAIN=... is given. Safe to run again: it updates the code and redeploys.
set -euo pipefail

if [ -z "${MASMARI_BG:-}" ]; then
    LOG="$HOME/masmari-install.log"
    MASMARI_BG=1 nohup bash "$0" "$@" > "$LOG" 2>&1 < /dev/null &
    pid=$!
    echo "التنصيب بدأ على السيرفر (يكمل حتى لو تسكر الشاشة). السجل: $LOG"
    echo "لمتابعته: tail -f $LOG   (Ctrl+C يطلع من المتابعة بس، ما يوقف التنصيب)"
    sleep 2
    exec tail -n +1 -f --pid="$pid" "$LOG"
fi

REPO="${REPO:-hakamiraqi/File-manager-}"
REF="${REF:-main}"
APP_DIR="${APP_DIR:-$HOME/filenest}"
EDGE_DIR="$HOME/headscale"
step() { echo; echo "==== $(date +%H:%M:%S) $*"; }

command -v apt-get >/dev/null || { echo "This script needs Ubuntu (apt). Make the instance with an Ubuntu image." >&2; exit 1; }

IP="${PUBLIC_IP:-$(curl -fsS --max-time 10 https://api.ipify.org || curl -fsS --max-time 10 https://ifconfig.me)}"
DOMAIN="${DOMAIN:-masmari.${IP//./-}.sslip.io}"
mem_mb=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
echo "Server: $(uname -m), ${mem_mb} MB memory, $(nproc) CPU, public IP $IP"
echo "Site address: https://$DOMAIN"

step "Swap (small servers need it to build the images)"
if [ "$mem_mb" -lt 7000 ] && [ "$(awk '/SwapTotal/ {print $2}' /proc/meminfo)" -eq 0 ]; then
    size=4G; [ "$mem_mb" -lt 1500 ] && size=6G
    sudo fallocate -l "$size" /swapfile || sudo dd if=/dev/zero of=/swapfile bs=1M count=$(( ${size%G} * 1024 ))
    sudo chmod 600 /swapfile && sudo mkswap /swapfile >/dev/null && sudo swapon /swapfile
    grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab >/dev/null
    echo "Added $size swap."
else
    echo "Swap already present or not needed."
fi

step "Server firewall: allow web traffic (80, 443)"
# Oracle's Ubuntu images end the INPUT chain with a REJECT rule; put ours first. Done before Docker
# so the saved rules don't include Docker's own chains.
for p in 80 443; do
    sudo iptables -C INPUT -p tcp --dport "$p" -m state --state NEW -j ACCEPT 2>/dev/null \
        || sudo iptables -I INPUT 1 -p tcp --dport "$p" -m state --state NEW -j ACCEPT
done
sudo iptables -C INPUT -p udp --dport 443 -j ACCEPT 2>/dev/null || sudo iptables -I INPUT 1 -p udp --dport 443 -j ACCEPT
if command -v netfilter-persistent >/dev/null && ! command -v docker >/dev/null; then
    sudo netfilter-persistent save >/dev/null 2>&1 && echo "Firewall rules saved."
elif [ -d /etc/iptables ] && ! command -v docker >/dev/null; then
    sudo sh -c 'iptables-save > /etc/iptables/rules.v4' && echo "Firewall rules saved."
fi

step "Docker"
if ! command -v docker >/dev/null; then
    # On first boot Ubuntu may still be updating itself; wait for it to free apt.
    for i in $(seq 1 120); do sudo fuser /var/lib/dpkg/lock-frontend /var/lib/apt/lists/lock >/dev/null 2>&1 || break; sleep 5; done
    curl -fsSL https://get.docker.com | sudo sh
fi
sudo systemctl enable --now docker >/dev/null 2>&1 || true
sudo docker compose version

step "Code ($REPO @ $REF)"
mkdir -p "$APP_DIR"
curl -fsSL "https://codeload.github.com/$REPO/tar.gz/$REF" \
    | tar xzf - -C "$APP_DIR" --strip-components=1 \
        --no-wildcards-match-slash --exclude='*/mobile' --exclude='*/offline' --exclude='*/tests' --exclude='*/.github'
cd "$APP_DIR"
# The new server's address, before deploy.sh makes .env from this file on the first run.
sed -i "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" deploy/vps/env.example
[ -f .env ] && sed -i "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" .env

if [ "$mem_mb" -lt 3500 ]; then
    # Small server: smaller database cache and fewer PHP workers (local copy only).
    sed -i 's/--innodb-buffer-pool-size=512M/--innodb-buffer-pool-size=128M/' deploy/vps/docker-compose.yml
    sed -i 's/^pm.max_children = .*/pm.max_children = 5/; s/^pm.start_servers = .*/pm.start_servers = 2/; s/^pm.min_spare_servers = .*/pm.min_spare_servers = 1/; s/^pm.max_spare_servers = .*/pm.max_spare_servers = 3/' deploy/vps/php/zz-pool.conf
    echo "Small-server settings applied (${mem_mb} MB)."
fi

step "HTTPS front door (Caddy)"
sudo docker network inspect headscale_default >/dev/null 2>&1 || sudo docker network create headscale_default >/dev/null
mkdir -p "$EDGE_DIR"
[ -f "$EDGE_DIR/Caddyfile" ] || printf '# Sites served on this server (deploy/vps/caddy-site.sh adds to it)\n' > "$EDGE_DIR/Caddyfile"
if ! sudo docker ps -a --format '{{.Names}}' | grep -qx caddy; then
    sudo docker run -d --name caddy --restart unless-stopped --network headscale_default \
        -p 80:80 -p 443:443 -p 443:443/udp \
        -v "$EDGE_DIR/Caddyfile:/etc/caddy/Caddyfile" -v caddy_data:/data -v caddy_config:/config \
        caddy:2 >/dev/null
fi
sudo docker start caddy >/dev/null
echo "Caddy is running."

step "Build and start the site (the first build is slow on a small server: up to an hour)"
FILENEST_DOMAIN="$DOMAIN" CADDYFILE="$EDGE_DIR/Caddyfile" sh deploy/vps/deploy.sh

step "Keep-alive (Oracle reclaims Always Free servers idle for 7 days: CPU and network under 20%)"
(crontab -l 2>/dev/null | grep -v keepalive; echo '*/10 * * * * timeout 90 nice -n 19 sh -c "while :; do :; done" # keepalive') | crontab -
echo "Added: 90 s of lowest-priority CPU every 10 min."

step "Checking the site"
ok=no
for i in $(seq 1 40); do
    code=$(curl -s -o /dev/null -w '%{http_code}' "https://$DOMAIN/login" || true)
    [ "$code" = 200 ] && { ok=yes; break; }
    sleep 6
done
echo
if [ "$ok" = yes ]; then
    echo "تم ✅  الموقع شغال: https://$DOMAIN"
else
    echo "الموقع بعده ما يجاوب على https://$DOMAIN (آخر رد: ${code:-none})."
    echo "تأكد إن البورتات 80 و443 مفتوحة بـ Security List، وشوف: sudo docker logs caddy --tail 30"
fi
echo "دخول المدير:"
cat "$HOME/filenest-admin-password.txt"
echo "MASMARI-INSTALL-DONE"
