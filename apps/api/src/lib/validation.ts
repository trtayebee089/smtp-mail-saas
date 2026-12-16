import { domainToASCII } from 'node:url';

const LABEL = /^(?!-)[a-z0-9-]{1,63}(?<!-)$/;
const TLD = /^(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/;

export type DomainValidation = { ok: true; domain: string } | { ok: false; error: string };

/** Normalises and validates a bare domain name (no scheme, path, port or wildcard). */
export function validateDomain(input: string): DomainValidation {
  const raw = (input ?? '').trim().toLowerCase().replace(/\.$/, '');
  if (!raw) return { ok: false, error: 'Domain is empty' };
  if (/[/:@\s*]/.test(raw)) return { ok: false, error: 'Enter a bare domain such as example.com (no scheme, path, port, @ or wildcard)' };
  const ascii = domainToASCII(raw);
  if (!ascii) return { ok: false, error: 'Domain contains invalid characters' };
  if (ascii.length > 253) return { ok: false, error: 'Domain is longer than 253 characters' };
  const labels = ascii.split('.');
  if (labels.length < 2) return { ok: false, error: 'Domain must include a TLD, e.g. example.com' };
  if (!labels.every((l) => LABEL.test(l))) return { ok: false, error: 'Each label must be 1-63 chars of a-z, 0-9 or "-", not starting or ending with "-"' };
  if (!TLD.test(labels[labels.length - 1])) return { ok: false, error: 'Invalid top-level domain' };
  return { ok: true, domain: ascii };
}

const LOCAL = /^[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?$/;

export type EmailValidation =
  | { ok: true; email: string; localPart: string; domain: string }
  | { ok: false; error: string };

/**
 * Validates a mailbox address we intend to create or manage. Deliberately stricter than RFC 5322:
 * no quoted locals, no consecutive dots, and only characters that every provider and sequencer accepts.
 */
export function validateMailboxAddress(input: string): EmailValidation {
  const raw = (input ?? '').trim().toLowerCase();
  const at = raw.lastIndexOf('@');
  if (at < 1) return { ok: false, error: 'Email must look like name@domain' };
  const local = raw.slice(0, at);
  const d = validateDomain(raw.slice(at + 1));
  if (!d.ok) return { ok: false, error: d.error };
  if (local.length > 64) return { ok: false, error: 'Local part is longer than 64 characters' };
  if (!LOCAL.test(local) || local.includes('..'))
    return { ok: false, error: 'Local part may use a-z, 0-9, ".", "_", "+", "-" and must start and end with a letter or digit' };
  const reserved = ['postmaster', 'abuse', 'hostmaster', 'webmaster', 'mailer-daemon', 'noc', 'security'];
  if (reserved.includes(local)) return { ok: false, error: `"${local}" is a reserved role address (RFC 2142) and is not provisioned as a sending mailbox` };
  return { ok: true, email: `${local}@${d.domain}`, localPart: local, domain: d.domain };
}

/** A DNS name that may hold TXT records, so labels such as `_spf` or `_dmarc` are allowed (not the last two labels). */
export function isValidDnsName(name: string): boolean {
  const labels = (name ?? '').trim().toLowerCase().replace(/\.$/, '').split('.');
  let i = 0;
  while (i < labels.length - 2 && /^_[a-z0-9-]{1,62}$/.test(labels[i])) i++;
  return validateDomain(labels.slice(i).join('.')).ok;
}

export function isValidHostname(host: string): boolean {
  if (!host) return false;
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(host)) return host.split('.').every((o) => Number(o) <= 255);
  return validateDomain(host).ok;
}

/** Default SMTP port/encryption pairings. Port 25 is MTA-to-MTA and is not used for submission. */
export function validateSmtpEndpoint(host: string | null, port: number | null, security: string | null): string[] {
  const problems: string[] = [];
  if (!host || !isValidHostname(host)) problems.push('SMTP hostname is missing or invalid');
  if (!port || port < 1 || port > 65535) problems.push('SMTP port is missing or invalid');
  if (!security || !['ssl', 'starttls', 'none'].includes(security)) problems.push('SMTP encryption must be ssl, starttls or none');
  if (port === 465 && security === 'starttls') problems.push('Port 465 is implicit TLS. Use encryption "ssl", not "starttls".');
  if (port === 587 && security === 'ssl') problems.push('Port 587 normally uses STARTTLS, not implicit SSL.');
  if (security === 'none') problems.push('Unencrypted SMTP submission is not allowed for credentialed mailboxes.');
  return problems;
}
