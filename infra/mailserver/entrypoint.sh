#!/bin/bash
# Mail server entrypoint: renders config from the environment, starts syslog, OpenDKIM, Dovecot and Postfix,
# then supervises them. DKIM keys are picked up from /dkim (written by `npm run dkim:export -- --out <dir>`)
# and reloaded whenever that directory changes.
set -euo pipefail

: "${MAIL_HOSTNAME:?MAIL_HOSTNAME is required (FQDN of this server, matching its PTR record)}"
: "${DB_HOST:?DB_HOST is required}"
: "${DB_NAME:?DB_NAME is required}"
: "${DB_USER:?DB_USER is required}"
: "${DB_PASSWORD:?DB_PASSWORD is required}"
: "${POSTMASTER_ADDRESS:?POSTMASTER_ADDRESS is required (a monitored mailbox for postmaster@ and abuse@ of every domain)}"
# Which database engine holds the mailboxes: pgsql (default) or mysql. It picks the Postfix map set
# (pgsql-*.cf / mysql-*.cf), the Dovecot SQL driver and the client used below. The tables are the same.
export MAILDB_DRIVER="${MAILDB_DRIVER:-pgsql}"
case "$MAILDB_DRIVER" in
  pgsql) default_db_port=5432 ;;
  mysql) default_db_port=3306 ;;
  *) echo "[mailserver] MAILDB_DRIVER must be 'pgsql' or 'mysql' (got '$MAILDB_DRIVER')" >&2; exit 1 ;;
esac
export DB_PORT="${DB_PORT:-$default_db_port}"
export RELAYHOST="${RELAYHOST:-}"
export MILTER_DEFAULT_ACTION="${MILTER_DEFAULT_ACTION:-tempfail}"
export TLS_CERT="${TLS_CERT:-/etc/mailserver/tls/fullchain.pem}"
export TLS_KEY="${TLS_KEY:-/etc/mailserver/tls/privkey.pem}"
DKIM_SOURCE="${DKIM_SOURCE:-/dkim}"
VARS='${MAILDB_DRIVER} ${MAIL_HOSTNAME} ${DB_HOST} ${DB_PORT} ${DB_NAME} ${DB_USER} ${DB_PASSWORD} ${RELAYHOST} ${MILTER_DEFAULT_ACTION} ${TLS_CERT} ${TLS_KEY} ${POSTMASTER_ADDRESS}'

log() { echo "[mailserver] $*"; }

# ---- TLS: a real certificate is mounted in production; a self-signed one is generated only as a fallback ----
if [[ ! -s "$TLS_CERT" || ! -s "$TLS_KEY" ]]; then
  if [[ "${ALLOW_SELF_SIGNED:-false}" != "true" ]]; then
    log "No TLS certificate at $TLS_CERT. Mount one (e.g. Let's Encrypt) or set ALLOW_SELF_SIGNED=true for development."
    exit 1
  fi
  log "WARNING: generating a self-signed certificate for $MAIL_HOSTNAME (development only)"
  mkdir -p "$(dirname "$TLS_CERT")" "$(dirname "$TLS_KEY")"
  openssl req -x509 -newkey rsa:2048 -nodes -days 365 -subj "/CN=$MAIL_HOSTNAME" \
    -addext "subjectAltName=DNS:$MAIL_HOSTNAME" -keyout "$TLS_KEY" -out "$TLS_CERT" 2>/dev/null
fi
chmod 600 "$TLS_KEY"

# ---- Database: wait for it; apply the schema only when explicitly asked (development) ----
if [[ "$MAILDB_DRIVER" == mysql ]]; then
  db_sql() { MYSQL_PWD="$DB_PASSWORD" mariadb --no-defaults --connect-timeout=5 -N -B -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -D "$DB_NAME" "$@"; }
  db_ping() { db_sql -e 'SELECT 1'; }
  db_apply_schema() { db_sql < /opt/mailserver/schema.mysql.sql; }
else
  db_sql() { PGPASSWORD="$DB_PASSWORD" PGCONNECT_TIMEOUT=5 psql -X -q -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" "$@"; }
  db_ping() { db_sql -tAc 'SELECT 1'; }
  db_apply_schema() { db_sql -v ON_ERROR_STOP=1 -f /opt/mailserver/schema.sql; }
fi
for i in $(seq 1 30); do
  db_ping >/dev/null 2>&1 && break
  [[ $i == 30 ]] && { log "Database ($MAILDB_DRIVER) $DB_HOST:$DB_PORT/$DB_NAME is not reachable"; exit 1; }
  sleep 2
done
if [[ "${APPLY_SCHEMA:-false}" == "true" ]]; then
  log "Applying mail-server schema ($MAILDB_DRIVER) to $DB_NAME"
  db_apply_schema
fi
log "Mailbox database: $MAILDB_DRIVER at $DB_HOST:$DB_PORT/$DB_NAME"

# ---- Render configuration ----
render() { envsubst "$VARS" < "/opt/mailserver/conf/$1" > "$2"; }
render main.cf /etc/postfix/main.cf
for n in domains users sender-login sender-transport aliases; do
  f="${MAILDB_DRIVER}-${n}.cf"
  render "$f" "/etc/postfix/$f"; chown root:postfix "/etc/postfix/$f"; chmod 640 "/etc/postfix/$f"
done
render dovecot.conf /etc/dovecot/dovecot.conf
if [[ "$MAILDB_DRIVER" == mysql ]]; then render dovecot-sql-mysql.conf.ext /etc/dovecot/dovecot-sql.conf.ext
else render dovecot-sql.conf.ext /etc/dovecot/dovecot-sql.conf.ext; fi
chown root:dovecot /etc/dovecot/dovecot-sql.conf.ext; chmod 640 /etc/dovecot/dovecot-sql.conf.ext
render opendkim.conf /etc/opendkim.conf

# master.cf: no chroot (simpler in a container), plus the authenticated submission service on 587.
postconf -F '*/*/chroot = n'
postconf -M 'submission/inet=submission inet n - n - - smtpd'
postconf -P \
  'submission/inet/syslog_name=postfix/submission' \
  'submission/inet/smtpd_tls_security_level=encrypt' \
  'submission/inet/smtpd_sasl_auth_enable=yes' \
  'submission/inet/smtpd_tls_auth_only=yes' \
  'submission/inet/smtpd_helo_restrictions=' \
  'submission/inet/smtpd_client_restrictions=permit_sasl_authenticated,reject' \
  'submission/inet/smtpd_sender_restrictions=reject_sender_login_mismatch,permit_sasl_authenticated,reject' \
  'submission/inet/smtpd_relay_restrictions=permit_sasl_authenticated,reject' \
  'submission/inet/smtpd_recipient_restrictions=permit_sasl_authenticated,reject' \
  'submission/inet/milter_macro_daemon_name=ORIGINATING'
# Daily sending limit per mailbox: a policy service asked once per message at the end of DATA on the submission
# port, where the authenticated mailbox and the number of accepted recipients are known (daily-limit-policy).
# It runs as its own unprivileged user and reads the database settings from a file only that user's group can read.
mkdir -p /etc/mailserver
{ for v in MAILDB_DRIVER DB_HOST DB_PORT DB_NAME DB_USER DB_PASSWORD; do printf '%s=%q\n' "$v" "${!v}"; done; } > /etc/mailserver/policy.env
chown root:policyd /etc/mailserver/policy.env; chmod 640 /etc/mailserver/policy.env
postconf -M 'policy-limit/unix=policy-limit unix - n n - 0 spawn user=policyd argv=/usr/local/bin/daily-limit-policy'
# (postconf -P takes no spaces in a value, so the restriction itself is the main.cf setting submission_end_of_data_restrictions.)
postconf -P 'submission/inet/smtpd_end_of_data_restrictions=$submission_end_of_data_restrictions'
# postmaster@/abuse@ of the server's own hostname.
printf 'postmaster@%s %s\nabuse@%s %s\n' "$MAIL_HOSTNAME" "$POSTMASTER_ADDRESS" "$MAIL_HOSTNAME" "$POSTMASTER_ADDRESS" > /etc/postfix/static-aliases

# ---- Sending IPs: one Postfix transport per IP, each with its own source address and HELO name ----
# SENDING_IPS="ip1:203.0.113.10:mail1.example.com ip2:203.0.113.11:mail2.example.com" (spaces or commas).
# The panel binds each domain to a fixed pool of 1-4 of these names (mail_domains.transports); a mailbox always uses
# the same one, the pool never changes by itself, and a paused name defers its mail instead of using another IP.
# The HELO name must be the IP's PTR. In production the container needs host networking to bind public IPs.
SENDING_IPS="${SENDING_IPS:-}"
for entry in ${SENDING_IPS//,/ }; do
  IFS=: read -r name ip helo <<<"$entry"
  if [[ ! "$name" =~ ^[a-z][a-z0-9_-]{0,19}$ ]] || [[ ! "$ip" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || [[ ! "$helo" =~ ^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]]; then
    log "Invalid SENDING_IPS entry '$entry' (expected name:ipv4:helo-hostname)"; exit 1
  fi
  if [[ "$name" =~ ^(smtp|lmtp|local|virtual|relay|submission|error|retry|discard)$ ]]; then log "SENDING_IPS name '$name' is reserved"; exit 1; fi
  postconf -M "${name}/unix=${name} unix - - n - - smtp"
  postconf -P "${name}/unix/smtp_bind_address=${ip}" "${name}/unix/smtp_helo_name=${helo}" "${name}/unix/syslog_name=postfix/${name}"
  log "Sending IP ${name}: ${ip} (HELO ${helo})"
done
[[ -z "$SENDING_IPS" ]] && log "SENDING_IPS not set: all domains send from the primary IP as ${MAIL_HOSTNAME}"

postfix check

# ---- OpenDKIM keys ----
mkdir -p /etc/opendkim/keys /run/opendkim
chown opendkim:opendkim /run/opendkim
printf '127.0.0.1\nlocalhost\n' > /etc/opendkim/TrustedHosts
dkim_fingerprint() { [[ -d "$DKIM_SOURCE" ]] && find "$DKIM_SOURCE" -type f -exec md5sum {} + 2>/dev/null | sort | md5sum | cut -d' ' -f1 || echo none; }
# $DKIM_SOURCE may hold one export directly, or several exports in subdirectories (merged; key paths are per domain).
sync_dkim() {
  rm -rf /etc/opendkim/keys/* ; : > /etc/opendkim/KeyTable ; : > /etc/opendkim/SigningTable
  local d
  for d in "$DKIM_SOURCE" "$DKIM_SOURCE"/*/; do
    d="${d%/}"
    [[ -s "$d/KeyTable" && -s "$d/SigningTable" ]] || continue
    sed 's/\r$//' "$d/KeyTable" >> /etc/opendkim/KeyTable
    sed 's/\r$//' "$d/SigningTable" >> /etc/opendkim/SigningTable
    [[ -d "$d/keys" ]] && cp -r "$d/keys/." /etc/opendkim/keys/
  done
  if [[ -s /etc/opendkim/KeyTable ]]; then
    log "DKIM: $(grep -c . /etc/opendkim/KeyTable) signing key(s) loaded"
  else
    log "DKIM: no keys in $DKIM_SOURCE yet; mail is sent unsigned until keys are exported"
  fi
  chown -R opendkim:opendkim /etc/opendkim
  find /etc/opendkim/keys -type f -exec chmod 600 {} +
}
start_opendkim() { rm -f /run/opendkim/opendkim.pid; opendkim -x /etc/opendkim.conf; }
# Stop OpenDKIM and wait until it has released its socket before starting it again.
stop_opendkim() {
  pkill -x opendkim || true
  for _ in $(seq 1 40); do pgrep -x opendkim >/dev/null || return 0; sleep 0.25; done
  pkill -9 -x opendkim || true; sleep 0.5
}

# ---- Start services ----
busybox syslogd -n -O /proc/1/fd/1 &
mkdir -p /var/spool/postfix/private
cp /etc/resolv.conf /var/spool/postfix/etc/resolv.conf 2>/dev/null || true
sync_dkim; start_opendkim
dovecot
postfix start
log "Ready: $MAIL_HOSTNAME (MX :25, submission :587, IMAP :143/:993)"

shutdown() { log "Stopping"; postfix stop || true; doveadm stop || true; stop_opendkim; exit 0; }
trap shutdown TERM INT

last="$(dkim_fingerprint)"
while true; do
  sleep 5 & wait $!
  now="$(dkim_fingerprint)"
  if [[ "$now" != "$last" ]]; then
    log "DKIM key directory changed; reloading OpenDKIM keys"
    # SIGUSR1 makes OpenDKIM re-read its config and key tables in place: no window where mail is refused.
    sync_dkim; pkill -USR1 -x opendkim || start_opendkim; last="$now"
  fi
  pgrep -x opendkim >/dev/null || { log "OpenDKIM exited; restarting"; start_opendkim; }
  pgrep -x dovecot >/dev/null || { log "Dovecot exited"; exit 1; }
  postfix status >/dev/null 2>&1 || { log "Postfix exited"; exit 1; }
done
