# Self-hosted mail server for the dovecot_sql provider:
#   Postfix  - inbound MX on 25 (own domains only, never relays) and authenticated submission on 587
#   Dovecot  - IMAP (TLS required), LMTP delivery, SASL auth for Postfix
#   OpenDKIM - signs mail from authenticated users, verifies DKIM on inbound mail
# Mailboxes live in a small database that the control panel writes: PostgreSQL (docs/mailserver/mailserver-schema.sql,
# the default) or MySQL (mailserver-schema.mysql.sql). MAILDB_DRIVER=pgsql|mysql picks the engine at start.
# daily-limit-policy enforces each mailbox's daily sending limit on the submission port.
# Build context is the repository root (see docker-compose.yml).
FROM debian:bookworm-slim

ENV DEBIAN_FRONTEND=noninteractive
RUN echo "postfix postfix/main_mailer_type select No configuration" | debconf-set-selections \
 && apt-get update \
 && apt-get install -y --no-install-recommends \
      postfix postfix-pgsql postfix-mysql \
      dovecot-core dovecot-imapd dovecot-lmtpd dovecot-pgsql dovecot-mysql \
      opendkim opendkim-tools \
      postgresql-client mariadb-client-core gettext-base openssl ca-certificates busybox procps \
 && rm -rf /var/lib/apt/lists/* \
 && groupadd -g 5000 vmail && useradd -u 5000 -g vmail -d /var/vmail -s /usr/sbin/nologin vmail \
 && mkdir -p /var/vmail && chown vmail:vmail /var/vmail \
 && useradd -r -U -d /nonexistent -s /usr/sbin/nologin policyd

COPY infra/mailserver/conf/ /opt/mailserver/conf/
COPY docs/mailserver/mailserver-schema.sql /opt/mailserver/schema.sql
COPY docs/mailserver/mailserver-schema.mysql.sql /opt/mailserver/schema.mysql.sql
COPY infra/mailserver/daily-limit-policy /usr/local/bin/daily-limit-policy
COPY infra/mailserver/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh /usr/local/bin/daily-limit-policy /opt/mailserver/conf/* /opt/mailserver/*.sql \
 && chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/daily-limit-policy

EXPOSE 25 587 143 993
VOLUME ["/var/vmail"]
HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=5 \
  CMD postfix status >/dev/null 2>&1 && pgrep -x dovecot >/dev/null && pgrep -x opendkim >/dev/null || exit 1
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
