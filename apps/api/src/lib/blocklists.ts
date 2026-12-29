/**
 * IP blocklists that are recorded but never acted on: a listing does not pause the sending IP, does not block a
 * resume and does not fail the go-live check. UCEPROTECT levels 2 and 3 list whole networks and providers, not one
 * sender, so a listing there says nothing about this IP's own mail (decision of 2026-12-25).
 */
export const LOG_ONLY_IP_LISTS = ['dnsbl-2.uceprotect.net', 'dnsbl-3.uceprotect.net'];
export const isLogOnlyList = (list: string) => LOG_ONLY_IP_LISTS.includes(list);

/**
 * IP blocklists that only raise an alert: a new listing is recorded and sent to the alert address, but it does not
 * pause the sending IP and does not block a resume. It still counts as "listed" on the Reputation page and in the
 * go-live check (decision of 2026-12-28: Barracuda pauses, SpamCop and PSBL only alert).
 */
export const ALERT_ONLY_IP_LISTS = ['bl.spamcop.net', 'psbl.surriel.com'];
export const isAlertOnlyList = (list: string) => ALERT_ONLY_IP_LISTS.includes(list);

/** Every list whose listing never pauses an IP and never blocks a resume. */
export const NON_PAUSING_IP_LISTS = [...LOG_ONLY_IP_LISTS, ...ALERT_ONLY_IP_LISTS];
