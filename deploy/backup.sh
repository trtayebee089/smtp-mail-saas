#!/usr/bin/env bash
# Database backup for the production stack (run from anywhere; uses the repository's deploy/ files).
#
#   deploy/backup.sh                 # writes deploy/backups/mailinfra-YYYYmmdd-HHMMSS.sql.gz, keeps the newest 14
#   KEEP=30 deploy/backup.sh         # keep 30 instead
#   BACKUP_DIR=/srv/backups deploy/backup.sh
#
# Cron, daily at 03:15:
#   15 3 * * * /opt/mailinfra/deploy/backup.sh >> /var/log/mailinfra-backup.log 2>&1
#
# The dump holds mailbox passwords only in encrypted form. They can be decrypted only with CREDENTIAL_KEYS
# from deploy/.env.production, which is deliberately NOT included: keep the key backup somewhere else.
#
# Restore (stops the app, replaces the database; check the file first):
#   deploy/backup.sh --restore deploy/backups/mailinfra-20261207-031500.sql.gz
set -euo pipefail

cd "$(dirname "$0")/.."
ENV_FILE=${ENV_FILE:-deploy/.env.production}
COMPOSE_FILE=deploy/docker-compose.prod.yml
BACKUP_DIR=${BACKUP_DIR:-deploy/backups}
KEEP=${KEEP:-14}
dc() { docker compose -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"; }

[ -f "$ENV_FILE" ] || { echo "ERROR: $ENV_FILE not found (run deploy/install.sh first)." >&2; exit 1; }

if [ "${1:-}" = "--restore" ]; then
  file=${2:-}
  [ -f "$file" ] || { echo "ERROR: backup file not found: $file" >&2; exit 1; }
  gzip -t "$file" || { echo "ERROR: $file is not a valid gzip file." >&2; exit 1; }
  echo "This REPLACES the current database with $file."
  echo "The app and worker are stopped during the restore and started again afterwards."
  read -r -p "Type RESTORE to continue: " answer
  [ "$answer" = "RESTORE" ] || { echo "Cancelled."; exit 1; }
  # Safety copy of the current state first.
  "$0"
  # Stop only the app services that are running, and start exactly those again afterwards.
  mapfile -t was_running < <(dc ps --services --status running | grep -xE 'api|worker' || true)
  [ ${#was_running[@]} -eq 0 ] || dc stop "${was_running[@]}"
  dc exec -T postgres psql -v ON_ERROR_STOP=1 -q -U mailinfra -d postgres \
    -c "DROP DATABASE IF EXISTS mailinfra WITH (FORCE);" -c "CREATE DATABASE mailinfra OWNER mailinfra;"
  gunzip -c "$file" | dc exec -T postgres psql -v ON_ERROR_STOP=1 -q -U mailinfra -d mailinfra
  [ ${#was_running[@]} -eq 0 ] || dc start "${was_running[@]}"
  echo "Restored from $file. Open the panel and check the Activity log and Mailboxes."
  exit 0
fi

umask 077
mkdir -p "$BACKUP_DIR"
out="$BACKUP_DIR/mailinfra-$(date -u +%Y%m%d-%H%M%S).sql.gz"
tmp="$out.partial"
dc exec -T postgres pg_dump -U mailinfra -d mailinfra --no-owner --no-privileges | gzip -9 > "$tmp"
# A dump that ended early is not a backup: require the trailer pg_dump writes on success.
[[ "$(gunzip -c "$tmp" | tail -n 5)" == *"PostgreSQL database dump complete"* ]] || { rm -f "$tmp"; echo "ERROR: pg_dump output is incomplete; no backup written." >&2; exit 1; }
mv "$tmp" "$out"
echo "$(date -u +%FT%TZ) backup written: $out ($(du -h "$out" | cut -f1))"

# Keep the newest $KEEP backups.
ls -1t "$BACKUP_DIR"/mailinfra-*.sql.gz 2>/dev/null | tail -n +"$((KEEP + 1))" | while read -r old; do rm -f -- "$old"; echo "removed old backup: $old"; done
