#!/usr/bin/env bash
# Read-only look at how the clinic site is served (2026-12-02).
set +e
echo "== containers"; sudo docker ps --format '{{.Names}}\t{{.Image}}\t{{.Ports}}'
for c in $(sudo docker ps --format '{{.Names}}' | grep -Ei 'caddy|dental-web|dental-app'); do
  echo "== mounts $c"; sudo docker inspect -f '{{range .Mounts}}{{.Type}} {{.Source}} -> {{.Destination}}{{"\n"}}{{end}}' "$c"
  echo "== labels $c"; sudo docker inspect -f '{{index .Config.Labels "com.docker.compose.project.working_dir"}} {{index .Config.Labels "com.docker.compose.project.config_files"}}' "$c"
done
echo "== Caddyfile"; sudo cat /home/ubuntu/headscale/Caddyfile
echo "== dental nginx conf"; sudo docker exec dental-web sh -c 'cat /etc/nginx/conf.d/*.conf' 2>&1 | head -60
echo "== port 80"; sudo ss -ltnp | grep -E ':80 |:443 '
echo "== nginx host"; command -v nginx; systemctl is-active nginx
echo "== disk"; df -h / | tail -1; free -m | head -2
