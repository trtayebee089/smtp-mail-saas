#!/usr/bin/env bash
# Local check of infra/mailserver/vps/backup.sh. Needs only Docker. Run from the repository root:
#   bash infra/mailserver/check-backup.sh
#
# It starts a throwaway S3 server (rclone serve s3, standing in for Backblaze B2's S3 API) and an Ubuntu container with
# restic, then runs the real backup script against made-up mail. The `docker compose exec … pg_dump` call is
# replaced by a stand-in that prints a fake dump, so this does NOT prove the dump command against a real
# database, nor anything about Backblaze itself. Everything it starts is removed at the end.
set -euo pipefail
cd "$(dirname "$0")/../.."
NET=mailvolt-backup-check
cleanup() { docker rm -f "$NET-s3" >/dev/null 2>&1 || true; docker network rm "$NET" >/dev/null 2>&1 || true; }
trap cleanup EXIT
cleanup
docker network create "$NET" >/dev/null
docker run -d --name "$NET-s3" --network "$NET" --network-alias s3 \
  --entrypoint sh rclone/rclone -c 'mkdir -p /data/mailvolt-test && exec rclone serve s3 --addr :9000 --auth-key testkeyid,testappkey123 /data' >/dev/null

MSYS_NO_PATHCONV=1 docker run --rm -i --network "$NET" -v "$(pwd -W 2>/dev/null || pwd)/infra/mailserver/vps:/kit:ro" ubuntu:24.04 bash -s <<'INNER'
set -uo pipefail
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq >/dev/null && apt-get install -y -qq restic curl python3-minimal util-linux >/dev/null 2>&1 || { echo "FAIL: could not install restic"; exit 1; }
echo "restic: $(restic version)"

# The script works from a copy laid out like the repository (it resolves ../../.. as the repository root).
mkdir -p /repo/infra/mailserver/vps && cp /kit/backup.sh /kit/docker-compose.yml /repo/infra/mailserver/vps/
S=/repo/infra/mailserver/vps/backup.sh; chmod +x "$S"

# Stand-in for `docker compose … exec … pg_dump|mysqldump`.
cat > /usr/local/bin/docker <<'STUB'
#!/bin/sh
echo "$*" >> /tmp/docker-calls
[ -n "${FAKE_DUMP_FAILS:-}" ] && exit 1
echo "-- secret-marker-in-dump: \$2y\$10\$hashhashhash"
case "$*" in
  *mysqldump*) [ -n "${FAKE_DUMP_CUT:-}" ] || echo "-- Dump completed on 2026-12-29" ;;
  *pg_dump*)   [ -n "${FAKE_DUMP_CUT:-}" ] || { echo "--"; echo "-- PostgreSQL database dump complete"; echo "--"; } ;;
  *) echo "unexpected docker call: $*" >&2; exit 9 ;;
esac
STUB
chmod +x /usr/local/bin/docker

# Webhook receiver that writes each POST body to /tmp/alerts.
cat > /tmp/hook.py <<'PY'
from http.server import BaseHTTPRequestHandler, HTTPServer
class H(BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', 0)))
        open('/tmp/alerts', 'ab').write(body + b'\n'); self.send_response(204); self.end_headers()
    def log_message(self, *a): pass
HTTPServer(('127.0.0.1', 8099), H).serve_forever()
PY
python3 /tmp/hook.py & sleep 1

mkdir -p /srv/mailserver/vmail/example.com/anna/Maildir/cur
echo "Subject: hello plaintext-marker-in-mail" > /srv/mailserver/vmail/example.com/anna/Maildir/cur/1.eml
env_file() { # extra lines on stdin
  { cat <<E
MAIL_HOSTNAME=mail1.check.test
SENDING_IPS="ip1:203.0.113.10:mail1.check.test ip2:203.0.113.11:mail2.check.test"
MAILDB_DRIVER=${DRIVER:-pgsql}
MAILDB_PASSWORD=dbpassword1234
BACKUP_KEY_ID=testkeyid
BACKUP_APP_KEY=testappkey123
BACKUP_PASSWORD=${PASS-correct-horse-battery}
BACKUP_KEEP_DAYS=14
BACKUP_ALERT_WEBHOOK_URL=http://127.0.0.1:8099/hook
E
    cat; } > /repo/infra/mailserver/vps/.env
}
S3='BACKUP_REPOSITORY=s3:http://s3:9000/mailvolt-test/mail1.check.test'
pass=0; fail=0
t() { # name expected-exit command...
  local name="$1" want="$2"; shift 2
  "$@" > /tmp/out.new 2>&1; local got=$?
  [ "$1" = has ] || mv /tmp/out.new /tmp/out   # `has` looks at the output of the command before it
  if { [ "$want" = 0 ] && [ $got -eq 0 ]; } || { [ "$want" != 0 ] && [ $got -ne 0 ]; }; then pass=$((pass+1)); echo "  ok    $name"
  else fail=$((fail+1)); echo "  FAIL  $name (exit $got)"; sed 's/^/        /' /tmp/out; fi
}
has() { grep -q -- "$1" /tmp/out; }
for _ in $(seq 1 30); do curl -s -o /dev/null http://s3:9000/ && break; sleep 1; done

echo "== S3 bucket (stand-in for Backblaze B2)"
env_file <<<"$S3"
t "first backup creates the repository and uploads" 0 "$S"
t "  says one snapshot is kept" 0 has "1 snapshot(s) kept"
t "  the dump is removed from the server afterwards" 1 test -e /srv/mailserver/backup/maildb.sql
t "  the dump was asked from the pgsql service" 0 grep -q -- "--profile pgsql exec -T maildb pg_dump" /tmp/docker-calls
echo "Subject: second" > /srv/mailserver/vmail/example.com/anna/Maildir/cur/2.eml
t "second backup the same day" 0 "$S"
# restic keeps the newest snapshot of a day, and also the very oldest one while fewer than BACKUP_KEEP_DAYS days exist.
t "  two snapshots: the oldest and the newest" 0 has "2 snapshot(s) kept"
echo "Subject: third" > /srv/mailserver/vmail/example.com/anna/Maildir/cur/3.eml
t "third backup the same day" 0 "$S"
t "  the middle one was removed: still two" 0 has "2 snapshot(s) kept"
t "--list shows the snapshot" 0 "$S" --list
t "--check passes on a fresh snapshot" 0 "$S" --check
t "--restore into a new directory" 0 "$S" --restore latest /tmp/restore
t "  restored mail equals the mail on the server" 0 diff -r /srv/mailserver/vmail /tmp/restore/srv/mailserver/vmail
t "  restored dump is complete" 0 grep -q "PostgreSQL database dump complete" /tmp/restore/srv/mailserver/backup/maildb.sql
t "--restore refuses a directory that is not empty" 1 "$S" --restore latest /tmp/restore
t "--restore refuses the live mail directory" 1 "$S" --restore latest /srv/mailserver/vmail/x
t "nothing was written under the live mail directory" 1 test -e /srv/mailserver/vmail/x

echo "== Failures"
rm -f /tmp/alerts
t "a dump that ended early fails the run" 1 env FAKE_DUMP_CUT=1 "$S"
t "  and says nothing was uploaded" 0 has "incomplete; nothing was uploaded"
t "  one failure alert was posted" 0 test "$(wc -l < /tmp/alerts 2>/dev/null)" = 1
t "  the alert names the event and the host" 0 grep -q '"event":"mail_backup.failed","host":"mail1.check.test"' /tmp/alerts
t "a failing dump command fails the run" 1 env FAKE_DUMP_FAILS=1 "$S"
PASS=wrong-password env_file <<<"$S3"
t "a wrong BACKUP_PASSWORD fails" 1 "$S"
PASS= env_file <<<"$S3"
t "an empty BACKUP_PASSWORD fails before anything runs" 1 "$S"
env_file <<<""
t "no bucket set fails with a clear message" 1 "$S"
t "  message names the settings" 0 has "Set BACKUP_BUCKET and BACKUP_S3_ENDPOINT"
env_file <<<"$S3"
t "an unknown option is refused" 1 "$S" --delete-everything
t "a good run still works after the failures" 0 "$S"

echo "== MySQL mail database, local repository (to look at what is stored)"
: > /tmp/docker-calls
DRIVER=mysql env_file <<<"BACKUP_REPOSITORY=/tmp/localrepo"
t "backup with MAILDB_DRIVER=mysql" 0 "$S"
t "  the dump was asked from the mysql service" 0 grep -q -- "--profile mysql exec -T -e MYSQL_PWD=dbpassword1234 maildb-mysql mysqldump" /tmp/docker-calls
t "  stored data does not contain the mail text" 1 grep -rq "plaintext-marker-in-mail" /tmp/localrepo
t "  stored data does not contain the dump text" 1 grep -rq "secret-marker-in-dump" /tmp/localrepo
t "  work directory is private (700)" 0 test "$(stat -c %a /srv/mailserver/backup)" = 700

echo "== Bucket address built from the settings"
env_file <<<$'BACKUP_BUCKET=my-bucket\nBACKUP_S3_ENDPOINT=s3.eu-central-003.backblazeb2.invalid'
t "--init against an unreachable endpoint fails" 1 timeout 60 "$S" --init

echo
echo "$pass passed, $fail failed"
[ $fail -eq 0 ]
INNER
