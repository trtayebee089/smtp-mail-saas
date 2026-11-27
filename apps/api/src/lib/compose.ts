import type Mail from 'nodemailer/lib/mailer/index.js';

/**
 * Builds the outgoing message. Every campaign message carries:
 *  - an honest From (display name + the real mailbox address) and optional Reply-To
 *  - List-Unsubscribe (HTTPS) + List-Unsubscribe-Post: One-Click (RFC 8058, required by Gmail/Yahoo bulk-sender rules)
 *  - a visible footer with sender identification (physical address) and the unsubscribe link
 *  - X-MI-Message-Id so bounces and complaints can be matched back to the message
 */

const VAR = /\{\{\s*([a-z0-9_]+)\s*\}\}/gi;

export function renderText(tpl: string, vars: Record<string, string>): string {
  return tpl.replace(VAR, (_, k: string) => vars[k.toLowerCase()] ?? '');
}

const escapeHtml = (s: string) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]!));

export function renderHtml(tpl: string, vars: Record<string, string>): string {
  return tpl.replace(VAR, (_, k: string) => escapeHtml(vars[k.toLowerCase()] ?? ''));
}

export type ComposeInput = {
  messageId: string;
  from: { name: string; address: string };
  to: { name?: string | null; address: string };
  replyTo?: string | null;
  subject: string;
  text: string;
  html?: string | null;
  vars: Record<string, string>;
  /** Campaign messages must have these; test messages to authorized recipients may omit them. */
  unsubscribeUrl?: string | null;
  physicalAddress?: string | null;
  /** Additional headers (e.g. X-MI-Seed-Token for placement tests). */
  extraHeaders?: Record<string, string>;
};

export function composeMessage(c: ComposeInput): Mail.Options {
  const domain = c.from.address.split('@')[1];
  const vars = { email: c.to.address, name: c.to.name ?? '', ...c.vars };
  let text = renderText(c.text, vars);
  let html = c.html ? renderHtml(c.html, vars) : undefined;
  const headers: Record<string, string> = { ...(c.extraHeaders ?? {}), 'X-MI-Message-Id': c.messageId };
  if (c.unsubscribeUrl) {
    headers['List-Unsubscribe'] = `<${c.unsubscribeUrl}>`;
    headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
    const footer = [`${c.from.name}${c.physicalAddress ? ` · ${c.physicalAddress}` : ''}`, `Unsubscribe: ${c.unsubscribeUrl}`];
    text = `${text.trimEnd()}\n\n--\n${footer.join('\n')}\n`;
    if (html) {
      html += `<hr style="border:none;border-top:1px solid #ddd;margin:24px 0 8px"><p style="font-size:12px;color:#666">${escapeHtml(footer[0])}<br>`
        + `<a href="${escapeHtml(c.unsubscribeUrl)}">Unsubscribe</a></p>`;
    }
  }
  return {
    from: { name: c.from.name, address: c.from.address },
    to: c.to.name ? { name: c.to.name, address: c.to.address } : c.to.address,
    replyTo: c.replyTo ?? undefined,
    subject: renderText(c.subject, vars).replace(/[\r\n]+/g, ' '),
    text,
    html,
    messageId: `<${c.messageId}@${domain}>`,
    headers,
  };
}
