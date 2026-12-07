#!/usr/bin/env bash
# One-command install of the MailInfra control panel on a fresh Linux server (run from the repository root).
#
#   sudo deploy/install.sh --panel-host panel.example.com --public-host u.example.com \
#        --allow "203.0.113.0/24 198.51.100.7/32" --admin-email you@company.com
#
# What it does, in order:
#   1. Preflight: Docker + Compose present, ports 80/443 free, both hostnames resolve to this server.
#   2. Writes deploy/.env.production with freshly generated secrets, ONLY if the file does not exist yet.
#      An existing file is never overwritten: replacing CREDENTIAL_KEYS would make every stored mailbox
#      password undecryptable.
#   3. Builds and starts the stack, waits until Caddy serves both hosts over HTTPS.
#   4. Creates the first admin (password typed at a hidden prompt, never on the command line).
#
# Flags: --dry-run (preflight + env file only, nothing started), --skip-dns-check, --env-file PATH.
# Re-running is safe: it keeps the env file, rebuilds and restarts (this is also how you upgrade).
set -euo pipefail

cd "$(dirname "$0")/.."
ENV_FILE=deploy/.env.production
COMPOSE_FILE=deploy/docker-compose.prod.yml
PANEL_HOST="" PUBLIC_HOST="" ALLOW="" ADMIN_EMAIL="" ADMIN_NAME="Admin" DRY_RUN=0 SKIP_DNS=0

red() { printf '\033[31m%s\033[0m\n' "$*" >&2; }
grn() { printf '\033[32m%s\033[0m\n' "$*"; }
ylw() { printf '\033[33m%s\033[0m\n' "$*"; }
die() { red "ERROR: $*"; exit 1; }
usage() { sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }

while [ $# -gt 0 ]; do
  case "$1" in
    --panel-host) PANEL_HOST="${2:-}"; shift 2 ;;
    --public-host) PUBLIC_HOST="${2:-}"; shift 2 ;;
    --allow) ALLOW="${2:-}"; shift 2 ;;
    --admin-email) ADMIN_EMAIL="${2:-}"; shift 2 ;;
    --admin-name) ADMIN_NAME="${2:-}"; shift 2 ;;
    --env-file) ENV_FILE="${2:-}"; shift 2 ;;
    --dry-run) DRY_RUN=1; shift ;;
    --skip-dns-check) SKIP_DNS=1; shift ;;
    -h|--help) usage 0 ;;
    *) red "Unknown option: $1"; usage 1 ;;
  esac
done

host_re='^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$'
cidr_re='^[0-9a-fA-F:.]+(/[0-9]{1,3})?$'

# ---------------------------------------------------------------- env file
env_get() { [ -f "$ENV_FILE" ] && grep -E "^$1=" "$ENV_FILE" | tail -1 | cut -d= -f2- || true; }

if [ -f "$ENV_FILE" ]; then
  ylw "Keeping existing $ENV_FILE (secrets are never regenerated)."
  [ -n "$PANEL_HOST" ] && [ "$PANEL_HOST" != "$(env_get PANEL_HOST)" ] && die "--panel-host differs from PANEL_HOST in $ENV_FILE. Edit the file by hand if you really mean to change it."
  [ -n "$PUBLIC_HOST" ] && [ "$PUBLIC_HOST" != "$(env_get PUBLIC_HOST)" ] && die "--public-host differs from PUBLIC_HOST in $ENV_FILE. Edit the file by hand if you really mean to change it."
  PANEL_HOST=$(env_get PANEL_HOST); PUBLIC_HOST=$(env_get PUBLIC_HOST); ALLOW=$(env_get PANEL_ALLOWED_IPS)
  for k in POSTGRES_PASSWORD CREDENTIAL_KEYS CREDENTIAL_ACTIVE_KEY UNSUBSCRIBE_SECRET; do
    [ -n "$(env_get $k)" ] || die "$k is empty in $ENV_FILE."
  done
else
  [ -n "$PANEL_HOST" ] && [ -n "$PUBLIC_HOST" ] && [ -n "$ALLOW" ] || { red "First install needs --panel-host, --public-host and --allow."; usage 1; }
fi

PANEL_HOST=$(printf '%s' "$PANEL_HOST" | tr 'A-Z' 'a-z'); PUBLIC_HOST=$(printf '%s' "$PUBLIC_HOST" | tr 'A-Z' 'a-z')
[[ "$PANEL_HOST" =~ $host_re ]] || die "Invalid panel host: $PANEL_HOST"
[[ "$PUBLIC_HOST" =~ $host_re ]] || die "Invalid public host: $PUBLIC_HOST"
[ "$PANEL_HOST" != "$PUBLIC_HOST" ] || die "The panel and public hosts must differ (the public host only serves /u/*)."
for c in $ALLOW; do
  [[ "$c" =~ $cidr_re ]] || die "Invalid --allow entry: $c (use IPs or CIDR ranges, space separated)"
  case "$c" in 0.0.0.0/0|::/0) die "--allow $c would open the panel to the whole internet." ;; esac
done

# ---------------------------------------------------------------- preflight
echo "== Preflight"
fails=0
check() { if "$@"; then :; else fails=$((fails+1)); fi; }

have() { command -v "$1" >/dev/null 2>&1; }
need_tools() {
  local ok=0
  for t in openssl curl; do have "$t" || { red "  missing: $t"; ok=1; }; done
  return $ok
}
check need_tools

docker_ok() {
  if ! have docker; then red "  Docker is not installed. Install Docker Engine: https://docs.docker.com/engine/install/"; return 1; fi
  if ! docker info >/dev/null 2>&1; then red "  Docker is installed but not reachable (run with sudo, or add your user to the docker group)."; return 1; fi
  if ! docker compose version >/dev/null 2>&1; then red "  The Docker Compose plugin is missing (docker compose)."; return 1; fi
  grn "  Docker $(docker version --format '{{.Server.Version}}' 2>/dev/null) with Compose: ok"
}
[ "$DRY_RUN" = 1 ] && ! have docker && ylw "  Docker not found (dry run: not required)" || check docker_ok

ports_ok() {
  local busy=""
  have ss || { ylw "  ss not found; skipping the port check"; return 0; }
  for p in 80 443; do
    if [ -n "$(ss -ltnH "sport = :$p" 2>/dev/null)" ]; then
      # Our own Caddy holding the port on a re-run is fine.
      if grep -qE "^mailinfra-prod-caddy.*:$p->" <<<"$(docker ps --format '{{.Names}} {{.Ports}}' 2>/dev/null)"; then continue; fi
      busy="$busy $p"
    fi
  done
  [ -z "$busy" ] && { grn "  Ports 80 and 443: free"; return 0; }
  red "  Port(s)$busy already in use by another program. Stop it (e.g. nginx/apache) first: Caddy needs both for HTTPS."
  return 1
}
check ports_ok

resolve() { # prints the A records of $1, one per line
  if have dig; then dig +short A "$1" | grep -E '^[0-9.]+$'
  elif have getent; then getent ahostsv4 "$1" | awk '{print $1}' | sort -u
  else host -t A "$1" 2>/dev/null | awk '/has address/{print $4}'; fi
}
dns_ok() {
  local me; me=$(curl -4 -fsS --max-time 8 https://api.ipify.org 2>/dev/null || true)
  [ -n "$me" ] || { ylw "  Could not determine this server's public IPv4; skipping the DNS check"; return 0; }
  local bad=0
  for h in "$PANEL_HOST" "$PUBLIC_HOST"; do
    local ips; ips=$(resolve "$h" | tr '\n' ' ')
    if [ -z "$ips" ]; then red "  $h has no A record. Point it at $me."; bad=1
    elif [[ " $ips " == *" $me "* ]]; then grn "  $h -> $me: ok"
    else red "  $h resolves to $ips, not this server ($me). Let's Encrypt will fail."; bad=1; fi
  done
  return $bad
}
if [ "$SKIP_DNS" = 1 ]; then ylw "  DNS check skipped (--skip-dns-check)"; else check dns_ok; fi

[ "$fails" -eq 0 ] || die "$fails preflight check(s) failed. Fix them and run again; nothing has been changed."

# ---------------------------------------------------------------- write env file (first install only)
if [ ! -f "$ENV_FILE" ]; then
  echo "== Generating $ENV_FILE"
  rnd() { openssl rand -base64 48 | tr -d '\n=+/' | cut -c1-"$1"; }
  KEY_VERSION="v$(date +%s)"
  PG_PW=$(rnd 32); UNSUB=$(rnd 48); KEY="$KEY_VERSION:$(openssl rand -base64 32 | tr -d '\n')"
  umask 077
  tmp=$(mktemp "${ENV_FILE}.XXXXXX")
  # Start from the example so every optional setting stays documented, then set the required ones.
  awk -v ph="$PANEL_HOST" -v pu="$PUBLIC_HOST" -v al="$ALLOW" -v pg="$PG_PW" -v ck="$KEY" -v kv="$KEY_VERSION" -v us="$UNSUB" '
    /^PANEL_HOST=/ {print "PANEL_HOST=" ph; next}
    /^PUBLIC_HOST=/ {print "PUBLIC_HOST=" pu; next}
    /^PANEL_ALLOWED_IPS=/ {print "PANEL_ALLOWED_IPS=" al; next}
    /^POSTGRES_PASSWORD=/ {print "POSTGRES_PASSWORD=" pg; next}
    /^CREDENTIAL_KEYS=/ {print "CREDENTIAL_KEYS=" ck; next}
    /^CREDENTIAL_ACTIVE_KEY=/ {print "CREDENTIAL_ACTIVE_KEY=" kv; next}
    /^UNSUBSCRIBE_SECRET=/ {print "UNSUBSCRIBE_SECRET=" us; next}
    {print}' deploy/.env.production.example > "$tmp"
  sed -i.bak '1s/.*/# Generated by deploy\/install.sh on '"$(date -u +%Y-%m-%dT%H:%MZ)"'. Never commit this file./' "$tmp" && rm -f "$tmp.bak"
  mv "$tmp" "$ENV_FILE"
  chmod 600 "$ENV_FILE"
  grn "  Written with mode 600."
  ylw "  BACK UP CREDENTIAL_KEYS NOW, somewhere other than this server and other than the database backups."
  ylw "  Without it, the stored mailbox passwords cannot be decrypted. Show it with: grep ^CREDENTIAL_KEYS= $ENV_FILE"
fi

if [ "$DRY_RUN" = 1 ]; then
  grn "== Dry run complete: preflight passed and $ENV_FILE is ready. Nothing was started."
  exit 0
fi

# ---------------------------------------------------------------- start
echo "== Building and starting (first build takes a few minutes)"
dc() { docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"; }
dc up -d --build

echo "== Waiting for HTTPS (Caddy is obtaining certificates)"
up=0
for _ in $(seq 1 60); do
  if curl -fsS --max-time 5 "https://$PUBLIC_HOST/health/live" >/dev/null 2>&1; then up=1; break; fi
  sleep 5
done
if [ "$up" = 1 ]; then grn "  https://$PUBLIC_HOST/health/live: ok"
else
  red "  https://$PUBLIC_HOST did not answer within 5 minutes. Check: docker compose -f $COMPOSE_FILE --env-file $ENV_FILE logs caddy api"
  exit 1
fi
# The admin API must NOT answer on the public host.
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "https://$PUBLIC_HOST/api/auth/me" || true)
if [ "$code" = 404 ]; then grn "  Admin API hidden on the public host: ok"; else red "  https://$PUBLIC_HOST/api/auth/me answered $code (expected 404). Check deploy/Caddyfile."; fi

# ---------------------------------------------------------------- first admin
if [ -n "$ADMIN_EMAIL" ]; then
  exists=$(dc exec -T postgres psql -U mailinfra -d mailinfra -tAc "SELECT count(*) FROM users" 2>/dev/null | tr -d '[:space:]' || echo "?")
  if [ "$exists" = "0" ]; then
    echo "== Creating the first admin ($ADMIN_EMAIL)"
    while :; do
      read -r -s -p "  Password (min 12 characters): " PW1; echo
      read -r -s -p "  Repeat: " PW2; echo
      [ "$PW1" = "$PW2" ] && [ "${#PW1}" -ge 12 ] && break
      red "  Passwords differ or are shorter than 12 characters; try again."
    done
    ADMIN_PASSWORD="$PW1" dc exec -T -e ADMIN_PASSWORD api node apps/api/dist/cli/create-admin.js --email "$ADMIN_EMAIL" --name "$ADMIN_NAME"
    unset PW1 PW2
  else
    ylw "  Users already exist ($exists); not creating an admin."
  fi
fi

grn "== Done. Open https://$PANEL_HOST/golive from an allowed IP ($ALLOW)."
echo "   Daily backups: add deploy/backup.sh to cron (see docs/DEPLOY_PANEL.md)."
