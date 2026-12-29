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

/** One POST to the alert address. Never throws: the outcome goes to the audit log, without the address. */
async function deliver(orgId: string, body: Record<string, unknown> & { event: string; ip: string }, id: string): Promise<'off' | 'sent' | 'failed'> {
  const url = config.ALERT_WEBHOOK_URL;
  if (!url) return 'off';
  const target = { type: 'sending_ip', id };
  const meta = { event: body.event, ip: body.ip, channel: 'webhook' };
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
    console.warn(JSON.stringify({ t: new Date().toISOString(), level: 'warn', msg: 'sending IP alert was not delivered', event: body.event, ip: body.ip, error }));
    await audit(systemActor(orgId), 'sending_ip.alert_failed', target, { ...meta, error });
  } catch (e) {
    // eslint-disable-next-line no-console
    console.warn(JSON.stringify({ t: new Date().toISOString(), level: 'warn', msg: 'sending IP alert could not be recorded', event: body.event, ip: body.ip, error: (e as Error)?.name ?? 'Error' }));
  }
  return error ? 'failed' : 'sent';
}

/**
 * Tell the owner that a sending IP was paused automatically. Called once per pause, by the code that did the pause
 * (autoPauseListedIp); it is not called when the IP was already paused.
 */
export async function sendingIpPausedAlert(orgId: string, p: SendingIpPausedAlert): Promise<'off' | 'sent' | 'failed'> {
  const lists = p.listedOn.join(', ');
  const where = p.provider ? ` on mail server ${p.provider}` : '';
  const text = p.pushed === false
    ? `Sending IP ${p.ip}${where} is listed on ${lists} and was paused in the panel, but the mail server could not be reached: pause it again from the panel.`
    : `Sending IP ${p.ip}${where} was paused automatically because it is listed on ${lists}; its mail waits in the queue until an owner resumes it.`;
  return deliver(orgId, { event: 'sending_ip.paused', ip: p.ip, provider: p.provider, listedOn: p.listedOn, pausedAt: p.pausedAt, text }, p.id);
}

/**
 * Tell the owner that a sending IP is newly on a list that only alerts (ALERT_ONLY_IP_LISTS). The IP is not paused.
 * Called once per check that finds new listings, with all of them.
 */
export async function sendingIpListedAlert(orgId: string, p: { id: string; ip: string; provider: string | null; listedOn: string[] }): Promise<'off' | 'sent' | 'failed'> {
  const where = p.provider ? ` on mail server ${p.provider}` : '';
  const text = `Sending IP ${p.ip}${where} is now listed on ${p.listedOn.join(', ')}. It was not paused and keeps sending: check the cause, and pause it from the panel if needed.`;
  return deliver(orgId, { event: 'sending_ip.listed', ip: p.ip, provider: p.provider, listedOn: p.listedOn, text }, p.id);
}
