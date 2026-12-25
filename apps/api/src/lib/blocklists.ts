/**
 * IP blocklists that are recorded but never acted on: a listing does not pause the sending IP, does not block a
 * resume and does not fail the go-live check. UCEPROTECT levels 2 and 3 list whole networks and providers, not one
 * sender, so a listing there says nothing about this IP's own mail (decision of 2026-12-25).
 */
export const LOG_ONLY_IP_LISTS = ['dnsbl-2.uceprotect.net', 'dnsbl-3.uceprotect.net'];
export const isLogOnlyList = (list: string) => LOG_ONLY_IP_LISTS.includes(list);
