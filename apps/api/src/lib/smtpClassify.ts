/**
 * Classifies an SMTP submission outcome into what the sending engine should do.
 * Rules (RFC 5321 / RFC 3463):
 *  - auth failure (535/534/530, EAUTH)            → pause mailbox, hold message (not the recipient's fault)
 *  - network / timeout / no reply code            → temporary: retry with backoff
 *  - 4xx                                          → temporary: retry with backoff (deferred)
 *  - 5xx with x.1.x (bad mailbox/address) or "user unknown" wording → hard bounce: suppress recipient, never retry
 *  - other 5xx (x.7.x policy, spam, blocked, ...) → rejected: never retry; counts toward the mailbox circuit breaker
 */
export type SmtpOutcome =
  | { kind: 'auth'; code: number | null; text: string }
  | { kind: 'temporary'; code: number | null; text: string }
  | { kind: 'hard_bounce'; code: number; text: string; enhanced: string | null }
  | { kind: 'rejected'; code: number; text: string; enhanced: string | null };

const HARD_TEXT = /(user unknown|unknown user|no such (user|mailbox|recipient)|does not exist|mailbox (unavailable|not found)|recipient (address )?rejected: (user|address) unknown|invalid (recipient|mailbox)|address rejected)/i;

export function enhancedStatus(text: string): string | null {
  return /\b([245])\.(\d{1,3})\.(\d{1,3})\b/.exec(text)?.[0] ?? null;
}

export function classifySmtpError(err: { code?: string; responseCode?: number; response?: string; message?: string }): SmtpOutcome {
  const code = typeof err.responseCode === 'number' ? err.responseCode : null;
  const text = (err.response ?? err.message ?? 'unknown error').slice(0, 1000);
  if (err.code === 'EAUTH' || code === 535 || code === 534 || code === 530) return { kind: 'auth', code, text };
  if (code === null || code < 500) return { kind: 'temporary', code, text };
  const enhanced = enhancedStatus(text);
  if ((enhanced && /^5\.1\.(1|2|3|6|10)$/.test(enhanced)) || (!enhanced?.startsWith('5.7') && HARD_TEXT.test(text))) {
    return { kind: 'hard_bounce', code, text, enhanced };
  }
  return { kind: 'rejected', code, text, enhanced };
}

/** Backoff for temporary failures: 5m, 30m, 2h, 6h, 12h. */
export function backoffMs(attempt: number): number {
  const steps = [5, 30, 120, 360, 720];
  return steps[Math.min(Math.max(attempt, 1), steps.length) - 1] * 60_000;
}
