import type { IconName } from './icons';

/** `min`: lowest role that sees the item (the page also redirects others away). */
export type NavItem = { section: string } | { to: string; label: string; icon: IconName; title: string; crumb: string; min?: 'operator' | 'admin' | 'owner' };
export type NavLinkItem = Extract<NavItem, { to: string }>;

export const NAV: NavItem[] = [
  { section: 'Overview' },
  { to: '/', label: 'Dashboard', icon: 'dashboard', title: 'Dashboard', crumb: 'Real-time infrastructure overview' },
  { to: '/golive', label: 'Go-live checklist', icon: 'flag', title: 'Go-live checklist', crumb: 'What still blocks the pilot, measured from live data' },
  { section: 'Infrastructure' },
  { to: '/domains', label: 'Domains', icon: 'globe', title: 'Domains', crumb: 'Inventory, DNS authentication and readiness' },
  { to: '/dns', label: 'DNS', icon: 'dns', title: 'DNS', crumb: 'Automatic provider detection, Domain Connect and record management' },
  { to: '/mailboxes', label: 'Mailboxes', icon: 'mail', title: 'Mailboxes', crumb: 'Inventory, health and SMTP tests' },
  { to: '/volume', label: 'Sending volume', icon: 'chart', title: 'Sending volume', crumb: 'Messages sent per mailbox, day by day' },
  { to: '/provisioning', label: 'Provisioning', icon: 'rocket', title: 'Provisioning', crumb: 'Queue-based mailbox creation and verification' },
  { to: '/providers', label: 'Providers & SMTP', icon: 'server', title: 'Providers & SMTP', crumb: 'Platform owner only: provider adapters, SMTP defaults and limits', min: 'owner' },
  { to: '/reputation', label: 'Reputation', icon: 'shield', title: 'Reputation', crumb: 'Blocklists, PTR and listing events' },
  { section: 'Sending' },
  { to: '/campaigns', label: 'Campaigns', icon: 'play', title: 'Campaigns', crumb: 'Permission-based sending with enforced limits' },
  { to: '/pilot', label: 'Pilot & placement', icon: 'gauge', title: 'Pilot & placement', crumb: 'Seed inbox placement, go/no-go checks and scaling' },
  { section: 'Compliance' },
  { to: '/suppressions', label: 'Suppressions', icon: 'ban', title: 'Suppression list', crumb: 'Unsubscribes, hard bounces and complaints' },
  { to: '/activity', label: 'Activity log', icon: 'list', title: 'Activity log', crumb: 'Audit trail of sensitive operations' },
  { to: '/settings', label: 'Settings', icon: 'gear', title: 'Settings', crumb: 'Users, API tokens and system configuration' },
];

/** Mailbox mode: the phase-1 flow only, in the order it is used, with plain labels. */
export const NAV_MAILBOXES: NavItem[] = [
  { section: 'Overview' },
  { to: '/', label: 'Dashboard', icon: 'dashboard', title: 'Dashboard', crumb: 'Your domains and mailboxes at a glance' },
  { section: 'Mailboxes' },
  { to: '/domains', label: 'Domains', icon: 'globe', title: 'Domains', crumb: 'Step 1: add your domain' },
  { to: '/dns', label: 'DNS setup', icon: 'dns', title: 'DNS setup', crumb: 'Step 2: add the DNS records your domain needs' },
  { to: '/provisioning', label: 'Create mailboxes', icon: 'rocket', title: 'Create mailboxes', crumb: 'Step 3: create as many mailboxes as you need' },
  { to: '/mailboxes', label: 'Mailboxes', icon: 'mail', title: 'Mailboxes', crumb: 'Step 4: check them and send them to Instantly or Smartlead' },
  { to: '/volume', label: 'Sending volume', icon: 'chart', title: 'Sending volume', crumb: 'Messages sent per mailbox, day by day' },
  { section: 'Admin' },
  { to: '/providers', label: 'Mail servers', icon: 'server', title: 'Mail servers', crumb: 'Platform owner only: where mailboxes are created', min: 'owner' },
  { to: '/activity', label: 'Activity log', icon: 'list', title: 'Activity log', crumb: 'Who did what, and when' },
  { to: '/settings', label: 'Settings', icon: 'gear', title: 'Settings', crumb: 'Team, connected tools and system settings' },
];

/** Routes that exist only in full mode (their API routes are not registered in mailbox mode). */
export const FULL_ONLY_ROUTES = ['/golive', '/reputation', '/campaigns', '/pilot', '/suppressions'];
