#!/usr/bin/env bash
# Read-only check of the AWS server before adding the Nuqta POS site (2026-12-06): memory, disk,
# containers, Caddy sites and DNS for pos.azoclinic.duckdns.org. Changes nothing.
set -u
echo "== memory"; free -m; swapon --show
echo "== disk"; df -h / | tail -1
echo "== containers (memory)"; sudo docker stats --no-stream --format '{{.Name}}\t{{.MemUsage}}\t{{.CPUPerc}}' | sort
echo "== networks"; sudo docker network ls --format '{{.Name}}'
echo "== caddy sites"; grep -E '^[a-z0-9:*.-]+.*\{' /home/ubuntu/headscale/Caddyfile
echo "== dns"; getent hosts pos.azoclinic.duckdns.org || echo "pos.azoclinic.duckdns.org does not resolve"
echo "== load"; uptime; nproc
echo "== home"; ls /home/ubuntu
echo "== sites after POS (2026-12-06)"; for s in pos files sis dental; do curl -s -o /dev/null -w "$s %{http_code}\n" "https://$s.azoclinic.duckdns.org/login"; done
