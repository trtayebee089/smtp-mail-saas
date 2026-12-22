import { createContext, lazy, Suspense, useContext, useEffect, useLayoutEffect, useRef, useState, type FormEvent } from 'react';
import { NavLink, Navigate, Route, Routes, useLocation, useNavigate } from 'react-router-dom';
import { api, setCsrf, setUnauthorizedHandler } from './api';
import { gsap, reducedMotion } from './anim';
import { BrandMark, Icon, useToast } from './ui';

const Dashboard = lazy(() => import('./pages/Dashboard'));
const Domains = lazy(() => import('./pages/Domains'));
const Mailboxes = lazy(() => import('./pages/Mailboxes'));
const Provisioning = lazy(() => import('./pages/Provisioning'));
const Providers = lazy(() => import('./pages/Providers'));
const Suppressions = lazy(() => import('./pages/Suppressions'));
const Campaigns = lazy(() => import('./pages/Campaigns'));
const Pilot = lazy(() => import('./pages/Pilot'));
const Reputation = lazy(() => import('./pages/Reputation'));
const Activity = lazy(() => import('./pages/Activity'));
const Settings = lazy(() => import('./pages/Settings'));
const GoLive = lazy(() => import('./pages/GoLive'));
const Dns = lazy(() => import('./pages/Dns'));
const ConnectReturn = lazy(() => import('./pages/Dns').then((m) => ({ default: m.ConnectReturn })));

export type Mode = 'full' | 'mailboxes';
export type Me = { id: string; email: string; name: string; role: 'owner' | 'admin' | 'operator' | 'viewer'; mode?: Mode };
const MeCtx = createContext<Me | null>(null);
export const useMe = () => useContext(MeCtx)!;
const RANK = { viewer: 0, operator: 1, admin: 2, owner: 3 };
export const can = (me: Me, role: keyof typeof RANK) => RANK[me.role] >= RANK[role];
/** Phase-1 Mailbox mode hides sending, warm-up, pilot, reputation and suppressions (see docs/PHASE1_SIMPLE_PLAN.md). */
export const isMailboxMode = (me: Me) => me.mode === 'mailboxes';

type NavItem = { section: string } | { to: string; label: string; icon: (p: { size?: number }) => JSX.Element; title: string; crumb: string };
const NAV: NavItem[] = [
  { section: 'Overview' },
  { to: '/', label: 'Dashboard', icon: Icon.dashboard, title: 'Dashboard', crumb: 'Real-time infrastructure overview' },
  { to: '/golive', label: 'Go-live checklist', icon: Icon.flag, title: 'Go-live checklist', crumb: 'What still blocks the pilot, measured from live data' },
  { section: 'Infrastructure' },
  { to: '/domains', label: 'Domains', icon: Icon.globe, title: 'Domains', crumb: 'Inventory, DNS authentication and readiness' },
  { to: '/dns', label: 'DNS', icon: Icon.dns, title: 'DNS', crumb: 'Automatic provider detection, Domain Connect and record management' },
  { to: '/mailboxes', label: 'Mailboxes', icon: Icon.mail, title: 'Mailboxes', crumb: 'Inventory, health and SMTP tests' },
  { to: '/provisioning', label: 'Provisioning', icon: Icon.rocket, title: 'Provisioning', crumb: 'Queue-based mailbox creation and verification' },
  { to: '/providers', label: 'Providers & SMTP', icon: Icon.server, title: 'Providers & SMTP', crumb: 'Provider adapters, SMTP defaults and limits' },
  { to: '/reputation', label: 'Reputation', icon: Icon.shield, title: 'Reputation', crumb: 'Blocklists, PTR and listing events' },
  { section: 'Sending' },
  { to: '/campaigns', label: 'Campaigns', icon: Icon.play, title: 'Campaigns', crumb: 'Permission-based sending with enforced limits' },
  { to: '/pilot', label: 'Pilot & placement', icon: Icon.gauge, title: 'Pilot & placement', crumb: 'Seed inbox placement, go/no-go checks and scaling' },
  { section: 'Compliance' },
  { to: '/suppressions', label: 'Suppressions', icon: Icon.ban, title: 'Suppression list', crumb: 'Unsubscribes, hard bounces and complaints' },
  { to: '/activity', label: 'Activity log', icon: Icon.list, title: 'Activity log', crumb: 'Audit trail of sensitive operations' },
  { to: '/settings', label: 'Settings', icon: Icon.gear, title: 'Settings', crumb: 'Users, API tokens and system configuration' },
];

/** Mailbox mode: the phase-1 flow only, in the order it is used, with plain labels. */
const NAV_MAILBOXES: NavItem[] = [
  { section: 'Overview' },
  { to: '/', label: 'Dashboard', icon: Icon.dashboard, title: 'Dashboard', crumb: 'Your domains and mailboxes at a glance' },
  { section: 'Mailboxes' },
  { to: '/domains', label: 'Domains', icon: Icon.globe, title: 'Domains', crumb: 'Step 1: add your domain' },
  { to: '/dns', label: 'DNS setup', icon: Icon.dns, title: 'DNS setup', crumb: 'Step 2: add the DNS records your domain needs' },
  { to: '/provisioning', label: 'Create mailboxes', icon: Icon.rocket, title: 'Create mailboxes', crumb: 'Step 3: create as many mailboxes as you need' },
  { to: '/mailboxes', label: 'Mailboxes', icon: Icon.mail, title: 'Mailboxes', crumb: 'Step 4: check them and send them to Instantly or Smartlead' },
  { section: 'Admin' },
  { to: '/providers', label: 'Mail providers', icon: Icon.server, title: 'Mail providers', crumb: 'Where mailboxes are created: our own mail server or Maildoso' },
  { to: '/activity', label: 'Activity log', icon: Icon.list, title: 'Activity log', crumb: 'Who did what, and when' },
  { to: '/settings', label: 'Settings', icon: Icon.gear, title: 'Settings', crumb: 'Team, connected tools and system settings' },
];

export function App() {
  const [me, setMe] = useState<Me | null | undefined>(undefined);
  const navigate = useNavigate();
  useEffect(() => {
    setUnauthorizedHandler(() => { setMe(null); setCsrf(null); });
    api<{ user: Me; csrfToken: string | null; mode?: Mode }>('/api/auth/me').then((r) => { setCsrf(r.csrfToken); setMe({ ...r.user, mode: r.mode }); }).catch(() => setMe(null));
  }, []);
  if (me === undefined) return <div className="login-wrap"><div className="spinner" /></div>;
  if (!me) return <Login onDone={(u) => { setMe(u); navigate('/'); }} />;
  return (
    <MeCtx.Provider value={me}>
      <Shell onLogout={async () => { await api('/api/auth/logout', { method: 'POST' }).catch(() => undefined); setCsrf(null); setMe(null); }} />
    </MeCtx.Provider>
  );
}

function Shell({ onLogout }: { onLogout: () => void }) {
  const me = useMe();
  const loc = useLocation();
  const navRef = useRef<HTMLElement>(null);
  const indRef = useRef<HTMLDivElement>(null);
  const contentRef = useRef<HTMLDivElement>(null);
  const mailboxMode = isMailboxMode(me);
  const nav = mailboxMode ? NAV_MAILBOXES : NAV;
  const current = nav.find((n) => 'to' in n && (n.to === '/' ? loc.pathname === '/' : loc.pathname.startsWith(n.to))) as Extract<NavItem, { to: string }> | undefined;
  const [menuOpen, setMenuOpen] = useState(false); // small screens: the sidebar is a drawer
  useEffect(() => { setMenuOpen(false); }, [loc.pathname]);
  const [theme, setTheme] = useState(() => document.documentElement.dataset.theme ?? 'dark');

  // Sliding active indicator in the sidebar.
  useLayoutEffect(() => {
    const active = navRef.current?.querySelector<HTMLElement>('a.active');
    if (!active || !indRef.current) return;
    const y = active.offsetTop;
    if (reducedMotion()) gsap.set(indRef.current, { y, opacity: 1 });
    else gsap.to(indRef.current, { y, opacity: 1, duration: 0.45, ease: 'expo.out' });
  }, [loc.pathname]);

  // Sidebar entrance on first load.
  useLayoutEffect(() => {
    if (reducedMotion()) return;
    // context + revert keeps React StrictMode's mount/unmount/mount cycle from freezing elements mid-tween
    const ctx = gsap.context(() => {
      gsap.fromTo('.nav a, .brand', { autoAlpha: 0, x: -12 }, { autoAlpha: 1, x: 0, stagger: 0.035, duration: 0.5, delay: 0.05, clearProps: 'all' });
    });
    return () => ctx.revert();
  }, []);

  const toggleTheme = () => {
    const next = theme === 'light' ? 'dark' : 'light';
    setTheme(next);
    document.documentElement.dataset.theme = next;
    try { localStorage.setItem('mi-theme', next); } catch { /* storage unavailable */ }
  };

  return (
    <div className="shell">
      {menuOpen && <div className="sidebar-backdrop" onClick={() => setMenuOpen(false)} />}
      <aside className={`sidebar ${menuOpen ? 'open' : ''}`}>
        <div className="brand">
          <BrandMark size={32} />
          <div><div className="brand-name">MailVolt</div><div className="brand-sub">{mailboxMode ? 'Mailboxes for your domains' : 'Email infrastructure'}</div></div>
          <button className="btn sm ghost menu-close" aria-label="Close menu" onClick={() => setMenuOpen(false)}><Icon.x /></button>
        </div>
        <nav className="nav" ref={navRef}>
          <div ref={indRef} className="nav-indicator" />
          {nav.map((n, i) => 'section' in n
            ? <div key={i} className="nav-section">{n.section}</div>
            : <NavLink key={n.to} to={n.to} end={n.to === '/'}><n.icon />{n.label}</NavLink>)}
        </nav>
        <div className="sidebar-foot">
          <div className="small"><div style={{ fontWeight: 600 }}>{me.name}</div><div className="muted">{me.email} · {me.role}</div></div>
          <div className="row">
            <button className="btn sm ghost" onClick={toggleTheme} title="Toggle theme"><Icon.sun />{theme === 'light' ? 'Dark' : 'Light'}</button>
            <button className="btn sm ghost" onClick={onLogout}><Icon.logout />Sign out</button>
          </div>
        </div>
      </aside>
      <main className="main">
        <header className="topbar">
          <button className="btn sm ghost menu-btn" aria-label="Open menu" aria-expanded={menuOpen} onClick={() => setMenuOpen(true)}><Icon.menu size={20} /></button>
          <div><h1>{current?.title ?? 'MailVolt'}</h1><div className="crumb">{current?.crumb}</div></div>
        </header>
        <div className="content" ref={contentRef}>
          <Suspense fallback={<div className="row" style={{ padding: 30 }}><div className="spinner" /><span className="muted">Loading…</span></div>}>
            <Routes>
              <Route path="/" element={<Dashboard />} />
              <Route path="/domains" element={<Domains />} />
              <Route path="/mailboxes" element={<Mailboxes />} />
              <Route path="/provisioning" element={<Provisioning />} />
              <Route path="/providers" element={<Providers />} />
              {!mailboxMode && <>
                <Route path="/campaigns" element={<Campaigns />} />
                <Route path="/pilot" element={<Pilot />} />
                <Route path="/reputation" element={<Reputation />} />
                <Route path="/suppressions" element={<Suppressions />} />
                <Route path="/golive" element={<GoLive />} />
              </>}
              <Route path="/activity" element={<Activity />} />
              <Route path="/settings" element={<Settings />} />
              <Route path="/dns" element={<Dns />} />
              <Route path="/dns/connect-return" element={<ConnectReturn />} />
              <Route path="*" element={<Navigate to="/" />} />
            </Routes>
          </Suspense>
        </div>
      </main>
    </div>
  );
}

function Login({ onDone }: { onDone: (u: Me) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const toast = useToast();
  const card = useRef<HTMLFormElement>(null);
  useLayoutEffect(() => {
    if (reducedMotion()) return;
    const ctx = gsap.context(() => {
      gsap.timeline()
        .fromTo(card.current, { autoAlpha: 0, y: 24, scale: 0.98 }, { autoAlpha: 1, y: 0, scale: 1, duration: 0.6 })
        .fromTo('[data-stagger]', { autoAlpha: 0, y: 10 }, { autoAlpha: 1, y: 0, stagger: 0.06, duration: 0.4 }, '-=0.3');
    }, card);
    return () => ctx.revert();
  }, []);
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const r = await api<{ user: Me; csrfToken: string; mode?: Mode }>('/api/auth/login', { method: 'POST', body: { email, password } });
      setCsrf(r.csrfToken);
      gsap.to(card.current, { autoAlpha: 0, y: -10, duration: 0.25, onComplete: () => onDone({ ...r.user, mode: r.mode }) });
    } catch (err) {
      toast('bad', (err as Error).message);
      if (!reducedMotion()) gsap.fromTo(card.current, { x: -8 }, { x: 0, duration: 0.5, ease: 'elastic.out(1, 0.3)' });
    } finally { setBusy(false); }
  };
  return (
    <div className="login-wrap">
      <form ref={card} className="card login stack" onSubmit={submit}>
        <div className="brand" data-stagger style={{ padding: 0 }}>
          <BrandMark size={36} />
          <div><div className="brand-name">MailVolt</div><div className="brand-sub">Sign in to your panel</div></div>
        </div>
        <div className="field" data-stagger><label>Email</label><input className="input" type="email" autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} required autoFocus /></div>
        <div className="field" data-stagger><label>Password</label><input className="input" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required /></div>
        <button className="btn primary" data-stagger disabled={busy}>{busy ? <span className="spinner" /> : 'Sign in'}</button>
        <div className="muted small" data-stagger>Authorized administrators only. All sensitive actions are audited.</div>
      </form>
    </div>
  );
}
