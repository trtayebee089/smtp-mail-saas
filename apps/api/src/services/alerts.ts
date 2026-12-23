import { config } from '../config.js';
import { audit, systemActor } from './audit.js';

/**
 * Outbound alerts. One channel: a webhook (ALERT_WEBHOOK_URL; empty = off). The body has a `text` key, so a
 * Slack-style incoming webhook shows it as a message.
 * An alert never throws into its caller: a failure is logged as a warning and recorded in the audit log, without
 * the URL (it can carry a secret path).
 */

export const ALERT_TIMEOUT_MS = 5000;

export type SendingIpPausedAlert = {
  /** sending_ips.id, for the audit entry. */
  id: string;
  ip: string;
  /** Name of the mail server (provider). */
  provider: string | null;
  /** Names of the blocklists the IP is on. */
  listedOn: string[];
  /** ISO time the pause was stored. */
  pausedAt: string;
  /** false = paused in the panel only, the mail server could not be reached. */
  pushed?: boolean;
};

/**
 * Tell the owner that a sending IP was paused automatically. Called once per pause, by the code that did the pause
 * (autoPauseListedIp); it is not called when the IP was already paused.
 */
export async function sendingIpPausedAlert(orgId: string, p: SendingIpPausedAlert): Promise<'off' | 'sent' | 'failed'> {
  const url = config.ALERT_WEBHOOK_URL;
  if (!url) return 'off';
  const lists = p.listedOn.join(', ');
  const where = p.provider ? ` on mail server ${p.provider}` : '';
  const text = p.pushed === false
    ? `Sending IP ${p.ip}${where} is listed on ${lists} and was paused in the panel, but the mail server could not be reached: pause it again from the panel.`
    : `Sending IP ${p.ip}${where} was paused automatically because it is listed on ${lists}; its mail waits in the queue until an owner resumes it.`;
  const body = { event: 'sending_ip.paused', ip: p.ip, provider: p.provider, listedOn: p.listedOn, pausedAt: p.pausedAt, text };
  const target = { type: 'sending_ip', id: p.id };
  const meta = { event: 'sending_ip.paused', ip: p.ip, channel: 'webhook' };
  let error: string | null = null;
  try {
    const res = await fetch(url, {
      method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body),
      redirect: 'manual', signal: AbortSignal.timeout(ALERT_TIMEOUT_MS),
    });
    if (!res.ok) error = `HTTP ${res.status}`;
    await res.body?.cancel().catch(() => undefined);
  } catch (e) {
    // The error text can contain the URL: keep only its kind.
    const name = (e as Error)?.name ?? 'Error';
    error = name === 'TimeoutError' || name === 'AbortError' ? 'timeout' : `request failed (${name})`;
  }
  try {
    if (!error) {
      await audit(systemActor(orgId), 'sending_ip.alert_sent', target, meta);
      return 'sent';
    }
    // eslint-disable-next-line no-console
    console.warn(JSON.stringify({ t: new Date().toISOString(), level: 'warn', msg: 'sending IP pause alert was not delivered', ip: p.ip, error }));
    await audit(systemActor(orgId), 'sending_ip.alert_failed', target, { ...meta, error });
  } catch (e) {
    // eslint-disable-next-line no-console
    console.warn(JSON.stringify({ t: new Date().toISOString(), level: 'warn', msg: 'sending IP pause alert could not be recorded', ip: p.ip, error: (e as Error)?.name ?? 'Error' }));
  }
  return error ? 'failed' : 'sent';
}
