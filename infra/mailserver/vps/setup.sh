#!/usr/bin/env bash
# One-shot setup of a mail host on a fresh Ubuntu 22.04/24.04 VPS (run as root from the repository root):
#   cp infra/mailserver/vps/env.example infra/mailserver/vps/.env   # fill it in
#   sudo bash infra/mailserver/vps/setup.sh
#
# It installs Docker, the firewall, automatic security updates and certbot, gets the TLS certificate,
# starts the mailbox database (PostgreSQL, or MySQL with MAILDB_DRIVER=mysql) and the mail server (Postfix + Dovecot + OpenDKIM), creates least-privilege
# database roles, sets up the daily backup to Backblaze B2 (when the BACKUP_* settings are filled in), and checks what it can: outbound port 25, the hostname, reverse DNS for every sending IP.
# Safe to run again: every step checks before it changes anything.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
ENV_FILE="$HERE/.env"
# COMPOSE gets its --profile (the database engine) once the settings are read, below.

say()  { printf '\n\033[1m== %s\033[0m\n' "$*"; }
ok()   { printf '   ok    %s\n' "$*"; }
warn() { printf '   WARN  %s\n' "$*"; WARNINGS=$((WARNINGS + 1)); }
die()  { printf '   FAIL  %s\n' "$*" >&2; exit 1; }
WARNINGS=0

[[ $EUID -eq 0 ]] || die "Run as root (sudo bash $0)"
[[ -f "$ENV_FILE" ]] || die "Missing $ENV_FILE. Copy env.example to .env and fill it in."
grep -qi ubuntu /etc/os-release || warn "Written for Ubuntu; continuing anyway"

# ---- Settings ----
set -a; . "$ENV_FILE"; set +a
[[ "${MAIL_HOSTNAME:-}" =~ ^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "MAIL_HOSTNAME must be a full hostname such as mail1.example.com"
[[ "${POSTMASTER_ADDRESS:-}" == *@*.* ]] || die "POSTMASTER_ADDRESS must be an email address you read"
MAILDB_BIND="${MAILDB_BIND:-127.0.0.1}"
MAILDB_DRIVER="${MAILDB_DRIVER:-pgsql}"
case "$MAILDB_DRIVER" in pgsql|mysql) ;; *) die "MAILDB_DRIVER must be pgsql or mysql (got '$MAILDB_DRIVER')" ;; esac
export MAILDB_DRIVER
COMPOSE=(docker compose -f "$HERE/docker-compose.yml" --env-file "$ENV_FILE" --profile "$MAILDB_DRIVER")
case "$MAILDB_BIND" in 127.*|10.*|192.168.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*) ;; *) die "MAILDB_BIND=$MAILDB_BIND is not a loopback or private address; the database must never be public" ;; esac

gen() { openssl rand -base64 30 | tr -d '/+=' | cut -c1-32; }
for v in MAILDB_PASSWORD MAIL_READER_PASSWORD MAIL_PROVISIONER_PASSWORD; do
  if [[ -z "${!v:-}" ]]; then
    val="$(gen)"; printf -v "$v" '%s' "$val"; export "$v"
    sed -i "s|^$v=.*|$v=$val|" "$ENV_FILE"
    ok "generated $v (saved in $ENV_FILE)"
  fi
done
chmod 600 "$ENV_FILE"
# The passwords are put into SQL and a database URL below: letters, digits, - and _ only.
for v in MAILDB_PASSWORD MAIL_READER_PASSWORD MAIL_PROVISIONER_PASSWORD; do
  [[ "${!v}" =~ ^[A-Za-z0-9_-]{12,}$ ]] || die "$v must be at least 12 letters, digits, - or _ (or leave it empty to generate one)"
done

# ---- Packages ----
say "Packages: Docker, firewall, automatic security updates, certbot, DNS tools"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq docker.io docker-compose-v2 ufw unattended-upgrades certbot dnsutils openssl ca-certificates restic curl cron >/dev/null
systemctl enable --now docker >/dev/null
dpkg-reconfigure -f noninteractive unattended-upgrades >/dev/null
ok "installed"

# ---- Hostname ----
say "Hostname"
if [[ "$(hostname -f 2>/dev/null)" != "$MAIL_HOSTNAME" ]]; then hostnamectl set-hostname "$MAIL_HOSTNAME"; ok "set to $MAIL_HOSTNAME"; else ok "$MAIL_HOSTNAME"; fi

# ---- Firewall: SSH, SMTP, submission, IMAPS, and 80 for certificate renewal. Nothing else. ----
say "Firewall"
ufw allow OpenSSH >/dev/null
for p in 25/tcp 587/tcp 993/tcp 80/tcp; do ufw allow "$p" >/dev/null; done
ufw --force enable >/dev/null
ok "open: 22, 25, 587, 993, 80 (certificate renewal). Database and IMAP 143 stay closed."

# ---- Checks that need the outside world ----
say "Network checks"
MAIN_IP="$(dig +short "$MAIL_HOSTNAME" A | tail -n1)"
[[ -n "$MAIN_IP" ]] || die "$MAIL_HOSTNAME has no A record yet. Point it at this server's main IP first."
ip -4 addr | grep -qw "$MAIN_IP" && ok "$MAIL_HOSTNAME → $MAIN_IP (on this host)" || warn "$MAIL_HOSTNAME resolves to $MAIN_IP, which is not configured on this host"
check_ptr() { # ip expected-hostname
  local ptr fwd; ptr="$(dig +short -x "$1" | sed 's/\.$//' | head -n1)"; fwd="$(dig +short "$ptr" A 2>/dev/null)"
  if [[ -z "$ptr" ]]; then warn "$1 has no reverse DNS (PTR). Set it to $2 in your VPS provider's panel."
  elif [[ "${ptr,,}" != "${2,,}" ]]; then warn "$1 PTR is $ptr, expected $2"
  elif ! grep -qw "$1" <<<"$fwd"; then warn "$ptr does not resolve back to $1 (forward-confirmed reverse DNS fails)"
  else ok "$1 ↔ $2 (forward-confirmed)"; fi
}
check_ptr "$MAIN_IP" "$MAIL_HOSTNAME"
for entry in ${SENDING_IPS//,/ }; do
  IFS=: read -r name ip helo <<<"$entry"
  ip -4 addr | grep -qw "$ip" && ok "$name: $ip is configured on this host" || warn "$name: $ip is not configured on any interface (add it in netplan first)"
  check_ptr "$ip" "$helo"
done
if timeout 8 bash -c '</dev/tcp/gmail-smtp-in.l.google.com/25' 2>/dev/null; then ok "outbound port 25 is open"
else warn "outbound port 25 looks blocked: ask your VPS provider to unblock it, or no mail can be delivered"; fi

# ---- TLS certificate ----
say "TLS certificate (Let's Encrypt)"
if [[ -s "/etc/letsencrypt/live/$MAIL_HOSTNAME/fullchain.pem" ]]; then ok "already present"
else
  certbot certonly --standalone --non-interactive --agree-tos -m "$POSTMASTER_ADDRESS" -d "$MAIL_HOSTNAME" || die "certbot failed: is port 80 reachable and the A record correct?"
  ok "issued"
fi
mkdir -p /etc/letsencrypt/renewal-hooks/deploy
cat > /etc/letsencrypt/renewal-hooks/deploy/restart-mailserver.sh <<HOOK
#!/bin/sh
# Postfix and Dovecot read the certificate at start: restart after each renewal.
cd "$ROOT" && ${COMPOSE[*]} restart mailserver
HOOK
chmod +x /etc/letsencrypt/renewal-hooks/deploy/restart-mailserver.sh
ok "renewal restarts the mail server"

# ---- Data directories ----
mkdir -p /srv/mailserver/dkim /srv/mailserver/vmail
chown 5000:5000 /srv/mailserver/vmail; chmod 700 /srv/mailserver/vmail /srv/mailserver/dkim

# ---- Database: schema and least-privilege roles ----
say "Mailbox database"
cd "$ROOT"
if [[ "$MAILDB_DRIVER" == mysql ]]; then
  "${COMPOSE[@]}" up -d maildb-mysql
  mysql_admin() { "${COMPOSE[@]}" exec -T -e MYSQL_PWD="$MAILDB_PASSWORD" maildb-mysql mysql -uroot "$@"; }
  for _ in $(seq 1 60); do mysql_admin -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 2; done
  mysql_admin -e 'SELECT 1' >/dev/null || die "the MySQL mailbox database did not start: see  ${COMPOSE[*]} logs maildb-mysql"
  mysql_admin mailserver < docs/mailserver/mailserver-schema.mysql.sql
  # roles.mysql.sql with the real passwords (ALTER USER also updates them when this script is run again).
  { sed -e "s/change-me-reader/$MAIL_READER_PASSWORD/" -e "s/change-me-provisioner/$MAIL_PROVISIONER_PASSWORD/" docs/mailserver/roles.mysql.sql
    printf "ALTER USER 'mail_reader'@'%%' IDENTIFIED BY '%s';\nALTER USER 'mailinfra_provisioner'@'%%' IDENTIFIED BY '%s';\n" "$MAIL_READER_PASSWORD" "$MAIL_PROVISIONER_PASSWORD"
  } | mysql_admin
  DB_URL_SCHEME=mysql; DB_URL_PORT=3306
else
  "${COMPOSE[@]}" up -d maildb
  for _ in $(seq 1 30); do "${COMPOSE[@]}" exec -T maildb pg_isready -U maildb_admin -d mailserver >/dev/null 2>&1 && break; sleep 2; done
  psql_admin() { "${COMPOSE[@]}" exec -T maildb psql -q -v ON_ERROR_STOP=1 -U maildb_admin -d mailserver "$@"; }
  psql_admin < docs/mailserver/mailserver-schema.sql
  psql_admin -v reader="$MAIL_READER_PASSWORD" -v prov="$MAIL_PROVISIONER_PASSWORD" <<'SQL'
SELECT 'CREATE ROLE mail_reader LOGIN' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'mail_reader') \gexec
SELECT 'CREATE ROLE mailinfra_provisioner LOGIN' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'mailinfra_provisioner') \gexec
ALTER ROLE mail_reader PASSWORD :'reader';
ALTER ROLE mailinfra_provisioner PASSWORD :'prov';
GRANT CONNECT ON DATABASE mailserver TO mail_reader, mailinfra_provisioner;
GRANT USAGE ON SCHEMA public TO mail_reader, mailinfra_provisioner;
GRANT SELECT ON mail_domains, mail_users, mail_aliases, mail_transport_state, mail_send_counters TO mail_reader;
GRANT INSERT, UPDATE ON mail_send_counters TO mail_reader;
GRANT SELECT, INSERT, UPDATE ON mail_domains, mail_users, mail_aliases, mail_transport_state TO mailinfra_provisioner;
GRANT SELECT ON mail_send_counters TO mailinfra_provisioner;
SQL
  DB_URL_SCHEME=postgres; DB_URL_PORT=5432
fi
ok "$MAILDB_DRIVER: schema applied; roles mail_reader (reads, and writes only its own send counters) and mailinfra_provisioner (no DELETE)"

# ---- Mail server ----
say "Mail server"
"${COMPOSE[@]}" up -d --build mailserver
for _ in $(seq 1 30); do
  st="$(docker inspect -f '{{.State.Health.Status}}' "$("${COMPOSE[@]}" ps -q mailserver)" 2>/dev/null || true)"
  [[ "$st" == healthy ]] && break; sleep 3
done
[[ "${st:-}" == healthy ]] && ok "running and healthy" || die "not healthy: see  ${COMPOSE[*]} logs mailserver"

# ---- Daily off-site backup ----
say "Backups (Backblaze B2)"
if [[ -z "${BACKUP_BUCKET:-}" ]]; then
  rm -f /etc/cron.d/mailvolt-mail-backup
  warn "no off-site backup: set the BACKUP_* lines in $ENV_FILE and run this script again before real mail is sent"
else
  [[ -n "${BACKUP_S3_ENDPOINT:-}" && -n "${BACKUP_KEY_ID:-}" && -n "${BACKUP_APP_KEY:-}" ]] || die "BACKUP_BUCKET is set: BACKUP_S3_ENDPOINT, BACKUP_KEY_ID and BACKUP_APP_KEY are needed too"
  if [[ -z "${BACKUP_PASSWORD:-}" ]]; then
    BACKUP_PASSWORD="$(gen)"
    # Written back to .env whether or not the line exists: a password that changes on every run would make every backup unreadable.
    if grep -q '^BACKUP_PASSWORD=' "$ENV_FILE"; then sed -i "s|^BACKUP_PASSWORD=.*|BACKUP_PASSWORD=$BACKUP_PASSWORD|" "$ENV_FILE"
    else printf '\nBACKUP_PASSWORD=%s\n' "$BACKUP_PASSWORD" >> "$ENV_FILE"; fi
    ok "generated BACKUP_PASSWORD (saved in $ENV_FILE)"
    NEW_BACKUP_PASSWORD=1
  fi
  chmod +x "$HERE/backup.sh"
  if "$HERE/backup.sh" --init >/dev/null 2>&1; then ok "bucket reachable, repository ready"
  else warn "could not reach the backup bucket: run  $HERE/backup.sh --init  to see why"; fi
  cat > /etc/cron.d/mailvolt-mail-backup <<CRON
# Daily mail backup to Backblaze B2 (02:30 UTC). Written by setup.sh.
30 2 * * * root $HERE/backup.sh >> /var/log/mailvolt-mail-backup.log 2>&1
CRON
  chmod 644 /etc/cron.d/mailvolt-mail-backup
  ok "daily at 02:30 UTC, log in /var/log/mailvolt-mail-backup.log. Run it once now:  $HERE/backup.sh"
  [[ -z "${NEW_BACKUP_PASSWORD:-}" ]] || warn "copy BACKUP_PASSWORD from $ENV_FILE to a password manager now: without it the backup cannot be read, and it is not in the backup"
fi

# ---- What the panel needs ----
say "Done"
cat <<EOF
In the panel (owner) → Mail servers → Add provider → "Self-hosted Postfix + Dovecot":
  SMTP host      $MAIL_HOSTNAME   port 587, STARTTLS      IMAP port 993
  Server hostname $MAIL_HOSTNAME   Auth timeout 30000 ms
  Secret (database URL, keep private):
    $DB_URL_SCHEME://mailinfra_provisioner:<MAIL_PROVISIONER_PASSWORD from $ENV_FILE>@<this host via tunnel/VPN>:$DB_URL_PORT/mailserver
Then: Sending IPs (one per IP above), Make default, Health check, Run check (must say ready).
DKIM keys: npm run dkim:export -w apps/api -- --out /srv/mailserver/dkim   (the server reloads them within ~5 s)
EOF
(( WARNINGS )) && printf '\n%d warning(s) above: fix them before sending real mail.\n' "$WARNINGS" || true
