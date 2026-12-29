#!/usr/bin/env bash
# Daily off-site backup of the mail host: every mailbox's mail (/srv/mailserver/vmail) and a dump of the
# mailbox database, encrypted on this host and stored in a Backblaze B2 bucket (through B2's S3-compatible
# API, the way restic recommends). Run as root. setup.sh installs restic and the daily cron line.
#
#   infra/mailserver/vps/backup.sh                       # back up now, then drop snapshots older than BACKUP_KEEP_DAYS
#   infra/mailserver/vps/backup.sh --init                # only connect to the bucket and create the repository
#   infra/mailserver/vps/backup.sh --list                # the snapshots in the bucket
#   infra/mailserver/vps/backup.sh --check               # verify the repository; fails if the newest snapshot is older than 36 h
#   infra/mailserver/vps/backup.sh --restore latest /srv/restore
#                                                        # copy a snapshot into an EMPTY directory (never over live mail)
#
# Settings are the BACKUP_* lines of infra/mailserver/vps/.env (see env.example).
#
# NOT in the backup, on purpose:
#   - DKIM private keys: export them again from the panel (npm run dkim:export).
#   - The TLS certificate: certbot issues a new one.
#   - .env itself. Keep a copy of BACKUP_PASSWORD somewhere else: without it the backup cannot be read by anyone.
#
# Bringing a lost server back is described in docs/mailserver/DEPLOY.md ("Backups").
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
ENV_FILE="${ENV_FILE:-$HERE/.env}"

log() { printf '%s %s\n' "$(date -u +%FT%TZ)" "$*"; }
die() { log "ERROR: $*" >&2; exit 1; }

[[ -f "$ENV_FILE" ]] || die "Missing $ENV_FILE. Copy env.example to .env and fill it in."
set -a; . "$ENV_FILE"; set +a

MAILDB_DRIVER="${MAILDB_DRIVER:-pgsql}"
VMAIL_DIR="${VMAIL_DIR:-/srv/mailserver/vmail}"
WORK_DIR="${BACKUP_WORK_DIR:-/srv/mailserver/backup}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
HOST_TAG="${MAIL_HOSTNAME:-$(hostname -f)}"
COMPOSE=(docker compose -f "$HERE/docker-compose.yml" --env-file "$ENV_FILE" --profile "$MAILDB_DRIVER")

[[ "$KEEP_DAYS" =~ ^[0-9]+$ ]] && (( KEEP_DAYS >= 1 )) || die "BACKUP_KEEP_DAYS must be a number of days, 1 or more"
[[ -n "${BACKUP_PASSWORD:-}" ]] || die "BACKUP_PASSWORD is empty. Run setup.sh (it generates one) or set it in $ENV_FILE."
# BACKUP_REPOSITORY (a full restic repository string) is for tests and other S3 hosts; normally it is built from the bucket.
if [[ -z "${BACKUP_REPOSITORY:-}" ]]; then
  [[ -n "${BACKUP_BUCKET:-}" && -n "${BACKUP_S3_ENDPOINT:-}" ]] || die "Set BACKUP_BUCKET and BACKUP_S3_ENDPOINT in $ENV_FILE."
  [[ -n "${BACKUP_KEY_ID:-}" && -n "${BACKUP_APP_KEY:-}" ]] || die "Set BACKUP_KEY_ID and BACKUP_APP_KEY in $ENV_FILE."
  BACKUP_REPOSITORY="s3:https://${BACKUP_S3_ENDPOINT#https://}/${BACKUP_BUCKET}/${HOST_TAG}"
fi
command -v restic >/dev/null || die "restic is not installed (setup.sh installs it: apt-get install restic)."

export RESTIC_REPOSITORY="$BACKUP_REPOSITORY" RESTIC_PASSWORD="$BACKUP_PASSWORD"
export RESTIC_CACHE_DIR="${RESTIC_CACHE_DIR:-/var/cache/restic}"
export AWS_ACCESS_KEY_ID="${BACKUP_KEY_ID:-}" AWS_SECRET_ACCESS_KEY="${BACKUP_APP_KEY:-}"

umask 077
mkdir -p "$WORK_DIR"

# One run at a time: a second start while a long upload is still going exits instead of piling up.
exec 9>"$WORK_DIR/.lock"
flock -n 9 || die "another backup is still running"

# Tell someone when the nightly run fails: a backup that silently stopped is the usual way backups are lost.
alert() {
  [[ -n "${BACKUP_ALERT_WEBHOOK_URL:-}" ]] || return 0
  curl -fsS -m 15 -H 'Content-Type: application/json' \
    -d "{\"event\":\"mail_backup.failed\",\"host\":\"$HOST_TAG\",\"text\":\"Mail backup FAILED on $HOST_TAG at step: $1. See /var/log/mailvolt-mail-backup.log on the server.\"}" \
    "$BACKUP_ALERT_WEBHOOK_URL" >/dev/null 2>&1 || log "the failure alert could not be delivered"
}

ensure_repository() {
  restic cat config >/dev/null 2>&1 && return 0
  log "no repository found at the bucket yet: creating it"
  restic init >/dev/null || die "could not reach or create the repository: check BACKUP_BUCKET, BACKUP_S3_ENDPOINT, the key and BACKUP_PASSWORD"
}

case "${1:-}" in
  --init)
    ensure_repository; log "repository ready: $RESTIC_REPOSITORY"; exit 0 ;;
  --list)
    restic snapshots --host "$HOST_TAG"; exit 0 ;;
  --check)
    restic check
    newest="$(restic snapshots --host "$HOST_TAG" --json | tr -d '\n' | grep -o '"time":"[^"]*"' | tail -n1 | cut -d'"' -f4)"
    [[ -n "$newest" ]] || die "the repository has no snapshot for $HOST_TAG"
    age=$(( $(date -u +%s) - $(date -u -d "$newest" +%s) ))
    (( age <= 36 * 3600 )) || die "the newest snapshot is from $newest: older than 36 hours"
    log "repository is consistent; newest snapshot: $newest"; exit 0 ;;
  --restore)
    snap="${2:-}"; target="${3:-}"
    [[ -n "$snap" && -n "$target" ]] || die "usage: $0 --restore <snapshot id|latest> <empty directory>"
    case "$(readlink -m "$target")" in
      "$(readlink -m "$VMAIL_DIR")"|"$(readlink -m "$VMAIL_DIR")"/*|/|/srv|/srv/mailserver) die "refusing to restore into $target: choose a new, empty directory" ;;
    esac
    [[ ! -e "$target" || -z "$(ls -A "$target" 2>/dev/null)" ]] || die "$target is not empty"
    mkdir -p "$target"
    if [[ "$snap" == latest ]]; then restic restore latest --host "$HOST_TAG" --target "$target"
    else restic restore "$snap" --target "$target"; fi
    log "restored snapshot $snap into $target (mail under .$VMAIL_DIR, database dump under .$WORK_DIR). Nothing live was changed."
    exit 0 ;;
  "") ;;
  *) die "unknown option: $1" ;;
esac

step="starting"
trap 'rc=$?; if (( rc != 0 )); then log "ERROR: backup failed at step: $step"; alert "$step"; fi' EXIT

[[ -d "$VMAIL_DIR" ]] || die "$VMAIL_DIR does not exist"

step="database dump"
dump="$WORK_DIR/maildb.sql"
rm -f "$dump" "$dump.partial"
cd "$ROOT"
if [[ "$MAILDB_DRIVER" == mysql ]]; then
  "${COMPOSE[@]}" exec -T -e MYSQL_PWD="${MAILDB_PASSWORD:-}" maildb-mysql \
    mysqldump -uroot --single-transaction --no-tablespaces mailserver > "$dump.partial"
  trailer="-- Dump completed"
else
  # --clean --if-exists: the dump can be loaded over the empty schema that setup.sh creates on a new server.
  "${COMPOSE[@]}" exec -T maildb \
    pg_dump -U maildb_admin -d mailserver --no-owner --no-privileges --clean --if-exists > "$dump.partial"
  trailer="PostgreSQL database dump complete"
fi
# A dump that ended early is not a backup: require the line the tool writes at the end on success
# (newer PostgreSQL adds an \unrestrict line after it, so look at the last 20 lines, not the last one).
tail -n 20 "$dump.partial" | grep -q -- "$trailer" || { rm -f "$dump.partial"; die "the database dump is incomplete; nothing was uploaded"; }
mv "$dump.partial" "$dump"

step="connecting to the bucket"
ensure_repository

step="upload"
restic backup --quiet --host "$HOST_TAG" --tag mail "$VMAIL_DIR" "$dump"
rm -f "$dump"

step="removing old snapshots"
# --keep-daily keeps the newest snapshot of each of the last N days that HAVE one, so if backups stop,
# the old ones stay.
restic forget --quiet --host "$HOST_TAG" --tag mail --keep-daily "$KEEP_DAYS" --prune

step="done"
date -u +%FT%TZ > "$WORK_DIR/last-success"
count="$(restic snapshots --host "$HOST_TAG" --json | tr -d '\n' | grep -o '"short_id"' | wc -l)"
log "backup complete: $count snapshot(s) kept for $HOST_TAG in $RESTIC_REPOSITORY"
