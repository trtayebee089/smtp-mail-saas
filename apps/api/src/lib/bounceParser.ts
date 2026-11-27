/**
 * Parses inbound bounce (DSN, RFC 3464) and complaint (ARF, RFC 5965) reports from a raw RFC 5322 message.
 * Pure function: no I/O. The caller matches `messageRefs` against our messages table.
 *
 * Correlation: our outgoing messages carry `X-MI-Message-Id: <uuid>` and `Message-ID: <uuid@domain>`, and DSN/ARF
 * reports normally include the original headers, so any of those UUIDs can be matched.
 * Limitation: base64-encoded report parts are not decoded (rare for delivery-status / feedback-report parts).
 */

export type DsnRecipient = { recipient: string; action: string | null; status: string | null; diagnostic: string | null; severity: 'hard' | 'soft' | 'success' | 'unknown' };
export type ParsedReport =
  | { kind: 'dsn'; recipients: DsnRecipient[]; messageRefs: string[]; reportingMta: string | null; fallback: boolean }
  | { kind: 'arf'; feedbackType: string; recipient: string | null; messageRefs: string[]; sourceIp: string | null }
  | { kind: 'unrecognised'; reason: string };

const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
const ADDR = /<?([^\s<>;"']+@[^\s<>;"']+\.[a-z0-9-]{2,})>?/i;

function field(block: string, name: string): string | null {
  const m = new RegExp(`^${name}:[ \\t]*(.*(?:\\n[ \\t]+.*)*)`, 'im').exec(block);
  return m ? m[1].replace(/\n[ \t]+/g, ' ').trim() : null;
}

function addressFrom(value: string | null): string | null {
  if (!value) return null;
  const v = value.includes(';') ? value.split(';').slice(1).join(';') : value;
  return ADDR.exec(v)?.[1]?.toLowerCase() ?? null;
}

function severityOf(action: string | null, status: string | null): DsnRecipient['severity'] {
  const a = action?.toLowerCase() ?? '';
  if (a === 'delivered' || a === 'relayed' || a === 'expanded') return 'success';
  if (status?.startsWith('5') || a === 'failed') return status?.startsWith('4') ? 'soft' : 'hard';
  if (status?.startsWith('4') || a === 'delayed') return 'soft';
  return 'unknown';
}

export function findMessageRefs(raw: string): string[] {
  const refs = new Set<string>();
  for (const m of raw.matchAll(new RegExp(`X-MI-Message-Id:\\s*(${UUID})`, 'gi'))) refs.add(m[1].toLowerCase());
  for (const m of raw.matchAll(new RegExp(`(?:Message-ID|Original-Message-ID|References|In-Reply-To):[^\\n]*<(${UUID})@`, 'gi'))) refs.add(m[1].toLowerCase());
  return [...refs];
}

export function parseReport(rawInput: string): ParsedReport {
  const raw = rawInput.replace(/\r\n/g, '\n');
  const headerEnd = raw.indexOf('\n\n');
  const headers = headerEnd > 0 ? raw.slice(0, headerEnd) : raw;
  const contentType = (field(headers, 'Content-Type') ?? '').toLowerCase();
  const anyReportType = /report-type="?([a-z-]+)/i.exec(raw)?.[1]?.toLowerCase();
  const reportType = /report-type="?([a-z-]+)/.exec(contentType)?.[1] ?? anyReportType;
  const refs = findMessageRefs(raw.slice(headerEnd > 0 ? headerEnd : 0));

  if (reportType === 'feedback-report' || /^Feedback-Type:/im.test(raw)) {
    const feedbackType = (field(raw, 'Feedback-Type') ?? 'abuse').toLowerCase();
    const rcpt = addressFrom(field(raw, 'Original-Rcpt-To'))
      // Fall back to the To: of the embedded original message (after the feedback-report part).
      ?? addressFrom([...raw.matchAll(/^To:[ \t]*(.+)$/gim)].map((m) => m[1]).slice(1)[0] ?? null);
    return { kind: 'arf', feedbackType, recipient: rcpt, messageRefs: refs, sourceIp: field(raw, 'Source-IP') };
  }

  if (reportType === 'delivery-status' || /^Final-Recipient:/im.test(raw)) {
    const recipients: DsnRecipient[] = [];
    for (const block of raw.split(/\n\s*\n/)) {
      const fr = field(block, 'Final-Recipient') ?? field(block, 'Original-Recipient');
      const addr = addressFrom(fr);
      if (!addr) continue;
      const action = field(block, 'Action')?.toLowerCase() ?? null;
      const status = /\d\.\d{1,3}\.\d{1,3}/.exec(field(block, 'Status') ?? '')?.[0] ?? null;
      const diagnostic = field(block, 'Diagnostic-Code');
      if (!recipients.some((r) => r.recipient === addr)) recipients.push({ recipient: addr, action, status, diagnostic, severity: severityOf(action, status) });
    }
    if (recipients.length) return { kind: 'dsn', recipients, messageRefs: refs, reportingMta: field(raw, 'Reporting-MTA'), fallback: false };
  }

  // Non-standard bounces (some MTAs send plain-text failure notices).
  const subject = field(headers, 'Subject') ?? '';
  if (/(undeliver|delivery status notification|returned mail|failure notice|mail delivery (failed|subsystem)|delivery has failed)/i.test(subject)) {
    const body = raw.slice(headerEnd);
    const addr = /(?:following address(?:\(es\)|es)? failed:\s*|wasn't delivered to |could not be delivered to:?\s*\n?\s*|<)([^\s<>@]+@[^\s<>]+\.[a-z]{2,})/i.exec(body)?.[1]?.toLowerCase();
    const status = /\b([45]\.\d{1,3}\.\d{1,3})\b/.exec(body)?.[1] ?? (/\b5\d\d\b/.test(body) ? '5.0.0' : null);
    if (addr && status) {
      return { kind: 'dsn', fallback: true, reportingMta: null, messageRefs: refs,
        recipients: [{ recipient: addr, action: 'failed', status, diagnostic: body.split('\n').find((l) => l.includes(status))?.trim().slice(0, 300) ?? null, severity: status.startsWith('5') ? 'hard' : 'soft' }] };
    }
  }
  return { kind: 'unrecognised', reason: 'Not a delivery-status or feedback report' };
}
