#!/bin/bash
# Status page for the Oracle servers, served by this server's Caddy and refreshed every minute:
#   https://status.<ip-with-dashes>.sslip.io/<secret>/
# Shows this server's memory/disk/CPU, the site and its containers, and the A1 retry loop (a1.log),
# then the A1 server's site once it exists. Run on the server as ubuntu:  bash status-setup.sh
set -euo pipefail
IP="${PUBLIC_IP:-$(curl -fsS --max-time 10 https://api.ipify.org)}"
DASH="${IP//./-}"
SDOMAIN="status.$DASH.sslip.io"
DIR=/home/ubuntu/status
mkdir -p "$DIR/www"
TOKEN_FILE="$DIR/token"
[ -s "$TOKEN_FILE" ] || head -c 12 /dev/urandom | base64 | tr -dc 'a-z0-9' | head -c 10 > "$TOKEN_FILE"
TOKEN=$(cat "$TOKEN_FILE")
mkdir -p "$DIR/www/$TOKEN"

cat > "$DIR/gen.sh" <<'GEN'
#!/bin/bash
# Writes the status page (run every minute by /etc/cron.d/masmari-status).
DIR=/home/ubuntu/status; TOKEN=$(cat $DIR/token); OUT=$DIR/www/$TOKEN/index.html
IP=$(cat $DIR/ip); SITE="https://masmari.${IP//./-}.sslip.io"
esc() { sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g'; }
now=$(TZ=Asia/Baghdad date '+%Y-%m-%d %H:%M')
read -r mt mu <<<"$(free -m | awk '/Mem:/ {print $2, $3}')"
read -r st su <<<"$(free -m | awk '/Swap:/ {print $2, $3}')"
read -r dt du dp <<<"$(df -h / | awk 'NR==2 {print $2, $3, $5}')"
load=$(cut -d' ' -f1-3 /proc/loadavg); up=$(uptime -p | sed 's/up //')
code=$(curl -s -o /dev/null -w '%{http_code} (%{time_total}s)' --max-time 20 "$SITE/login")
case "$code" in 200*) sok=ok;; *) sok=bad;; esac
cont=$(docker ps -a --format '{{.Names}}|{{.Status}}' 2>/dev/null | sort | while IFS='|' read -r n s; do
    c=ok; case "$s" in Up*) ;; *) c=bad;; esac; echo "<tr><td>$n</td><td class=$c>$s</td></tr>"; done)
LOG=/home/ubuntu/a1.log
if pgrep -f /home/ubuntu/a1.sh >/dev/null; then loop="<span class=warn>شغال يحاول</span>"; else loop="<span class=muted>واكف</span>"; fi
tries=$(grep -o 'try [0-9]*/' "$LOG" 2>/dev/null | tail -1 | tr -dc 0-9)
a1ip=$(grep -o 'IP: [0-9.]*' "$LOG" 2>/dev/null | tail -1 | cut -d' ' -f2)
a1box="<p>ما انخلق بعد. المحاولات: <b>${tries:-0}</b></p>"
if [ -n "$a1ip" ]; then
    loop="<span class=ok>نجح ✅</span>"
    A1SITE="https://masmari.${a1ip//./-}.sslip.io"
    a1code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$A1SITE/login")
    if [ "$a1code" = 200 ]; then a1s="<span class=ok>الموقع شغال</span>"; else a1s="<span class=warn>يتنصّب (رد: $a1code)</span>"; fi
    a1box="<p>IP: <b>$a1ip</b> · $a1s</p><p><a href=\"$A1SITE\">$A1SITE</a></p>"
fi
tail_log=$(tail -n 6 "$LOG" 2>/dev/null | esc)
cat > "$OUT.tmp" <<HTML
<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="refresh" content="60">
<title>حالة السيرفرات</title><style>
:root{--bg:#F7F1E8;--card:#fff;--ink:#1F2A44;--mut:#6b7280;--ok:#15803d;--bad:#b91c1c;--warn:#B5532E}
@media (prefers-color-scheme:dark){:root{--bg:#141B2D;--card:#1d2640;--ink:#F3E6D3;--mut:#9aa3b5;--ok:#4ade80;--bad:#f87171;--warn:#E07A50}}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.6 system-ui,'Noto Kufi Arabic',sans-serif;padding:16px}
h1{font-size:20px;margin:0 0 4px}.t{color:var(--mut);font-size:13px;margin-bottom:12px}
.c{background:var(--card);border-radius:12px;padding:12px 14px;margin-bottom:12px;box-shadow:0 1px 3px #0002}
h2{font-size:16px;margin:0 0 8px}.g{display:grid;grid-template-columns:1fr 1fr;gap:6px}.g b{display:block;font-size:18px}
.ok{color:var(--ok)}.bad{color:var(--bad)}.warn{color:var(--warn)}.muted{color:var(--mut)}
table{width:100%;border-collapse:collapse;font-size:14px}td{padding:3px 0;border-bottom:1px solid #8882}
pre{direction:ltr;text-align:left;white-space:pre-wrap;word-break:break-all;font-size:12px;margin:6px 0 0;color:var(--mut)}
a{color:var(--warn);word-break:break-all}</style></head><body>
<h1>حالة سيرفرات مسماري</h1><div class=t>آخر تحديث: $now (بغداد) · تتحدث كل دقيقة</div>
<div class=c><h2>السيرفر الصغير · $IP</h2><div class=g>
<div>الرام<b>$mu / $mt MB</b></div><div>Swap<b>$su / $st MB</b></div>
<div>القرص<b>$du / $dt ($dp)</b></div><div>الحمل<b dir=ltr>$load</b></div></div>
<p class=muted>شغال من: $up</p></div>
<div class=c><h2>الموقع</h2><p class=$sok>$code</p><p><a href="$SITE">$SITE</a></p><table>$cont</table></div>
<div class=c><h2>سيرفر A1 (2 معالج / 12GB) · $loop</h2>$a1box<pre>$tail_log</pre></div>
</body></html>
HTML
mv "$OUT.tmp" "$OUT"
GEN
chmod +x "$DIR/gen.sh"
echo "$IP" > "$DIR/ip"
echo "* * * * * root /home/ubuntu/status/gen.sh >/dev/null 2>&1" | sudo tee /etc/cron.d/masmari-status >/dev/null
sudo bash "$DIR/gen.sh"

# Caddy needs to see the page folder: recreate it once with that folder mounted (certificates stay in caddy_data).
if ! sudo docker inspect -f '{{range .Mounts}}{{.Destination}} {{end}}' caddy | grep -q /srv/status; then
    echo "Restarting Caddy with the status folder (a few seconds)..."
    sudo docker rm -f caddy >/dev/null
    sudo docker run -d --name caddy --restart unless-stopped --network headscale_default \
        -p 80:80 -p 443:443 -p 443:443/udp \
        -v /home/ubuntu/headscale/Caddyfile:/etc/caddy/Caddyfile -v "$DIR/www:/srv/status:ro" \
        -v caddy_data:/data -v caddy_config:/config caddy:2 >/dev/null
    sleep 3
fi
if ! grep -q "^$SDOMAIN" /home/ubuntu/headscale/Caddyfile; then
    printf '\n# Status page (deploy/oracle/status-setup.sh)\n%s {\n\troot * /srv/status\n\tfile_server\n}\n' "$SDOMAIN" \
        | sudo tee -a /home/ubuntu/headscale/Caddyfile >/dev/null
    sudo docker exec caddy caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile
fi
echo "Waiting for the certificate..."
for i in $(seq 1 20); do
    curl -fsS -o /dev/null --max-time 10 "https://$SDOMAIN/$TOKEN/" && break; sleep 5
done
echo
echo "STATUS PAGE: https://$SDOMAIN/$TOKEN/"
