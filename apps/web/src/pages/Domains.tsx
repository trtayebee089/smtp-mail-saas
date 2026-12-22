import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { api, qs, type Paged } from '../api';
import { gsap, reducedMotion, useRowsIn, usePageEnter } from '../anim';
import { useNavigate } from 'react-router-dom';
import { can, useMe } from '../App';
import { ConnectPanel } from './connect';
import { DkimKeys, DnsAutomation } from './domainDns';
import { CsvInput, Drawer, Empty, Field, fmtAgo, fmtDate, Icon, ImportResults, Modal, Notice, Pager, Pill, ScoreRing, useAction, useQuery, PageHero } from '../ui';

const STATUSES = ['pending', 'configuring', 'active', 'warning', 'suspended', 'failed'];

export default function Domains() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLTableSectionElement>(null);
  const [f, setF] = useState({ page: 1, search: '', status: '', providerId: '', sort: 'created_at', dir: 'desc' as 'asc' | 'desc' });
  const list = useQuery<Paged<any>>(`/api/domains${qs({ ...f, pageSize: 50 })}`);
  const providers = useQuery<any[]>('/api/providers');
  const [openId, setOpenId] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [importing, setImporting] = useState(false);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const { run, busy } = useAction();
  usePageEnter(ref);
  useRowsIn(body, list.data);

  const sortBy = (k: string) => setF((x) => ({ ...x, sort: k, dir: x.sort === k && x.dir === 'desc' ? 'asc' : 'desc' }));
  const items = list.data?.items ?? [];
  const toggle = (id: string) => setSelected((s) => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n; });

  return (
    <div className="page stack" ref={ref}>
      <PageHero icon={<Icon.globe size={20} />} title="Your domains" text="Add a domain by its name. The panel finds its DNS host, registrar and mail provider, then tracks whether its DNS records are in place." />
      <div className="card" data-stagger>
        <div className="toolbar">
          <div className="row" style={{ position: 'relative' }}>
            <span style={{ position: 'absolute', left: 10, color: 'var(--muted)', display: 'flex' }}><Icon.search size={15} /></span>
            <input className="input" style={{ paddingLeft: 32, width: 240 }} placeholder="Search domains" value={f.search} onChange={(e) => setF({ ...f, search: e.target.value, page: 1 })} />
          </div>
          <select className="select" value={f.status} onChange={(e) => setF({ ...f, status: e.target.value, page: 1 })}>
            <option value="">All statuses</option>{STATUSES.map((s) => <option key={s}>{s}</option>)}
          </select>
          <select className="select" value={f.providerId} onChange={(e) => setF({ ...f, providerId: e.target.value, page: 1 })}>
            <option value="">All providers</option>{providers.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>
          <span className="spacer" />
          {selected.size > 0 && can(me, 'operator') && (
            <button className="btn" disabled={busy} onClick={() => run(() => api('/api/domains/dns-check', { method: 'POST', body: { ids: [...selected] } }), (r: any) => `Queued ${r.queued} DNS checks`).then(() => setSelected(new Set()))}>
              <Icon.refresh />Check DNS ({selected.size})
            </button>
          )}
          {can(me, 'operator') && <>
            <button className="btn" onClick={() => setImporting(true)}><Icon.upload />Import CSV</button>
            <button className="btn primary" onClick={() => setAdding(true)}><Icon.plus />Add domain</button>
          </>}
        </div>
        <div className="table-wrap">
          <table className="t">
            <thead><tr>
              <th className="w-check"><input type="checkbox" className="check" checked={items.length > 0 && items.every((d) => selected.has(d.id))} onChange={(e) => setSelected(e.target.checked ? new Set(items.map((d) => d.id)) : new Set())} /></th>
              <th className="sortable" onClick={() => sortBy('name')}>Domain</th>
              <th className="sortable" onClick={() => sortBy('status')}>Status</th>
              <th>Provider</th><th>Mailboxes</th><th>MX</th><th>SPF</th><th>DKIM</th><th>DMARC</th>
              <th className="sortable" onClick={() => sortBy('readiness_score')}>Readiness</th>
              <th className="sortable" onClick={() => sortBy('dns_checked_at')}>Checked</th>
            </tr></thead>
            <tbody ref={body}>
              {items.map((d) => (
                <tr key={d.id} className={`clickable ${selected.has(d.id) ? 'selected' : ''}`} onClick={() => setOpenId(d.id)}>
                  <td onClick={(e) => e.stopPropagation()}><input type="checkbox" checked={selected.has(d.id)} onChange={() => toggle(d.id)} /></td>
                  <td><div style={{ fontWeight: 600 }}>{d.name}</div><div className="muted small">{d.registrar ?? '—'} · DNS {d.dns_provider ?? '—'}</div></td>
                  <td><Pill value={d.status} /></td>
                  <td>{d.provider_name ?? <span className="muted">unassigned</span>}</td>
                  <td className="nowrap">{d.mailbox_count} / {d.mailbox_capacity}</td>
                  <td><Pill value={d.mx_status} /></td><td><Pill value={d.spf_status} /></td><td><Pill value={d.dkim_status} /></td><td><Pill value={d.dmarc_status} /></td>
                  <td className="nowrap">{d.readiness_score ?? '—'}</td>
                  <td className="muted nowrap">{fmtAgo(d.dns_checked_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {!list.loading && !items.length && <Empty title="No domains yet">Import your existing domains from CSV or add one manually.</Empty>}
        </div>
        {list.data && <Pager page={f.page} pageSize={50} total={list.data.total} onPage={(p) => setF({ ...f, page: p })} />}
      </div>

      <AddDomain open={adding} onClose={() => setAdding(false)} providers={providers.data ?? []} onDone={() => { setAdding(false); list.reload(); }} />
      <ImportDomains open={importing} onClose={() => setImporting(false)} providers={providers.data ?? []} onDone={list.reload} />
      <DomainDrawer id={openId} onClose={() => setOpenId(null)} providers={providers.data ?? []} onChanged={list.reload} />
    </div>
  );
}

type Setup = {
  error?: string;
  dnsHost: { detected: string | null; link: string; account: string | null; message: string | null } | null;
  registrar: { status: string; value?: string; message?: string };
  provider: { status: string; id?: string; name?: string; message: string; candidates?: Array<{ id: string; name: string }> };
  connect: any;
};

const LINK_TEXT: Record<string, string> = {
  linked: 'linked to your API account (read-only)', already_linked: 'already linked', no_account: 'no API account for it yet',
  no_api: 'records are added by hand or Domain Connect', not_found: 'zone not found in your API accounts', error: 'lookup failed',
};

/**
 * Add a domain by name only. The server detects the DNS host (nameservers), the registrar (RDAP) and the mail provider
 * (current MX, or the only provider), then this dialog shows the records still to add. Nothing writes DNS.
 */
function AddDomain({ open, onClose, providers, onDone }: { open: boolean; onClose: () => void; providers: any[]; onDone: () => void }) {
  const blank = { name: '', providerId: '', mailboxCapacity: '', notes: '' };
  const [v, setV] = useState(blank);
  const [more, setMore] = useState(false);
  const [res, setRes] = useState<{ id: string; name: string; setup: Setup } | null>(null);
  const { run, busy } = useAction();
  const navigate = useNavigate();
  const close = () => { if (res) onDone(); setRes(null); setV(blank); setMore(false); onClose(); };
  const submit = () => run(() => api<any>('/api/domains', { method: 'POST', body: {
    name: v.name.trim(), providerId: v.providerId || null, mailboxCapacity: v.mailboxCapacity ? Number(v.mailboxCapacity) : undefined, notes: v.notes || null,
  } })).then((r) => { if (r) setRes({ id: r.id, name: r.name, setup: r.setup }); });
  const rerun = () => res && run(() => api<Setup>(`/api/domains/${res.id}/auto-setup`, { method: 'POST' })).then((s) => { if (s) setRes({ ...res, setup: s }); });
  const recheck = () => res && run(() => api<any>(`/api/domains/${res.id}/dns/connect?refresh=true`)).then((c) => { if (c) setRes({ ...res, setup: { ...res.setup, connect: c } }); });
  const choose = (providerId: string) => res && run(() => api(`/api/domains/${res.id}`, { method: 'PATCH', body: { providerId } })).then((ok) => { if (ok) rerun(); });

  if (res) {
    const s = res.setup;
    return (
      <Modal open={open} onClose={close} wide title={`${res.name} added`}
        footer={<><button className="btn" disabled={busy} onClick={recheck}><Icon.refresh />Check DNS again</button><button className="btn" onClick={close}>Done</button>
          <button className="btn primary" disabled={!s.provider?.id} title={s.provider?.id ? undefined : 'Choose a mail provider first'}
            onClick={() => { const id = res.id; close(); navigate(`/provisioning?domain=${id}`); }}>Next: create mailboxes →</button></>}>
        {s.error ? <Notice tone="warn">The domain was added, but automatic detection failed: {s.error}. <button className="link" onClick={rerun}>Try again</button></Notice> : <>
          <div className="setup-grid">
            <SetupRow icon={<Icon.dns />} label="DNS host" ok={!!s.connect?.detected?.kind && !s.connect?.detected?.error}
              value={s.dnsHost?.detected ?? 'Not detected'} detail={s.connect?.detected?.error ?? (s.dnsHost ? `From the nameservers · ${LINK_TEXT[s.dnsHost.link] ?? s.dnsHost.link}` : '')} />
            <SetupRow icon={<Icon.globe />} label="Registrar" ok={s.registrar.status === 'found' || s.registrar.status === 'kept'}
              value={s.registrar.value ?? 'Unknown'} detail={s.registrar.status === 'found' ? 'From the registry (RDAP)' : s.registrar.status === 'kept' ? 'As entered' : s.registrar.message ?? ''} />
            <SetupRow icon={<Icon.server />} label="Mail provider" ok={!!s.provider.id} value={s.provider.name ?? (s.provider.status === 'choose' ? 'Choose one' : 'None yet')} detail={s.provider.message}>
              {s.provider.status === 'choose' && <div className="row wrap" style={{ marginTop: 6 }}>{s.provider.candidates!.map((c) => <button key={c.id} className="btn sm" disabled={busy} onClick={() => choose(c.id)}>{c.name}</button>)}</div>}
            </SetupRow>
          </div>
          {s.connect && <>
            <div className="section-title" style={{ margin: '6px 0 0' }}>Add these DNS records</div>
            <ConnectPanel o={s.connect} reload={recheck} />
          </>}
        </>}
      </Modal>
    );
  }

  return (
    <Modal open={open} onClose={close} title="Add domain" footer={<><button className="btn" onClick={close}>Cancel</button><button className="btn primary" disabled={busy || !v.name.trim()} onClick={submit}>{busy ? 'Detecting…' : 'Add domain'}</button></>}>
      <Field label="Domain name" hint="e.g. example.com. The DNS host, registrar and mail provider are detected automatically.">
        <input className="input" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} onKeyDown={(e) => { if (e.key === 'Enter' && v.name.trim() && !busy) submit(); }} autoFocus placeholder="example.com" />
      </Field>
      {busy && <SetupProgress />}
      <div><button type="button" className="link small" onClick={() => setMore(!more)}>{more ? 'Hide options' : 'More options'}</button></div>
      {more && <div className="grid g-2">
        <Field label="Mail provider" hint="Leave on automatic unless you know better."><select className="select" value={v.providerId} onChange={(e) => setV({ ...v, providerId: e.target.value })}><option value="">Automatic</option>{providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
        <Field label="Mailbox capacity" hint="Defaults to the provider's per-domain maximum."><input className="input" type="number" min={0} value={v.mailboxCapacity} onChange={(e) => setV({ ...v, mailboxCapacity: e.target.value })} /></Field>
        <Field label="Notes"><textarea className="textarea" rows={2} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} style={{ fontFamily: 'inherit' }} /></Field>
      </div>}
      <Notice tone="plain">Adding a domain never changes its DNS. Next you'll see the exact records to add.</Notice>
    </Modal>
  );
}

const STEPS = ['Reading nameservers', 'Asking the registry', 'Matching MX to your providers', 'Working out the records'];
/** Detection steps, revealed one after another with GSAP while the request runs. */
function SetupProgress() {
  const ref = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    const items = ref.current?.querySelectorAll('.setup-step');
    if (!items?.length) return;
    if (reducedMotion()) { gsap.set(items, { opacity: 1 }); return; }
    const tl = gsap.timeline();
    tl.fromTo(items, { opacity: 0, x: -6 }, { opacity: 1, x: 0, duration: 0.3, stagger: 0.55, ease: 'power2.out' });
    return () => { tl.kill(); };
  }, []);
  return <div className="setup-progress" ref={ref}>{STEPS.map((t) => <div key={t} className="setup-step"><span className="spinner-dot" />{t}…</div>)}</div>;
}

function SetupRow({ icon, label, value, detail, ok, children }: { icon: ReactNode; label: string; value: string; detail: string; ok: boolean; children?: ReactNode }) {
  return (
    <div className={`setup-row ${ok ? 'ok' : 'warn'}`}>
      <div className="setup-ic">{icon}</div>
      <div style={{ minWidth: 0 }}>
        <div className="muted small">{label}</div>
        <div style={{ fontWeight: 600 }}>{value}</div>
        {detail && <div className="muted small">{detail}</div>}
        {children}
      </div>
    </div>
  );
}

function ImportDomains({ open, onClose, providers, onDone }: { open: boolean; onClose: () => void; providers: any[]; onDone: () => void }) {
  const [csv, setCsv] = useState('');
  const [providerId, setProviderId] = useState('');
  const [res, setRes] = useState<any>(null);
  const { run, busy } = useAction();
  const close = () => { setRes(null); setCsv(''); onClose(); };
  return (
    <Modal open={open} onClose={close} wide title="Import domains from CSV" footer={<><button className="btn" onClick={close}>Close</button><button className="btn primary" disabled={busy || !csv} onClick={() => run(() => api('/api/domains/import', { method: 'POST', body: { csv, providerId: providerId || null } }), (r: any) => `${r.summary.created} domains imported${r.autoSetup?.ran ? `; DNS host, registrar and provider detected for ${r.autoSetup.ran}` : r.autoSetup?.skipped ? '; use Detect & link all on the DNS page to detect their DNS hosts' : ''}`).then((r) => { if (r) { setRes(r); onDone(); } })}>Import</button></>}>
      <Notice>Only <span className="mono">domain</span> is required. Optional: <span className="mono">registrar, provider, mailbox_capacity, dkim_selector, notes</span>. For imports of up to 25 domains the DNS host, registrar and provider are detected automatically. Duplicates and invalid names are reported, not imported.</Notice>
      <Field label="Default provider (when the row has no provider column)"><select className="select" value={providerId} onChange={(e) => setProviderId(e.target.value)}><option value="">— none —</option>{providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
      <CsvInput value={csv} onChange={setCsv} placeholder={'domain\nexample.com\nexample.org'} />
      {res && <ImportResults res={res} />}
    </Modal>
  );
}

function DomainDrawer({ id, onClose, providers, onChanged }: { id: string | null; onClose: () => void; providers: any[]; onChanged: () => void }) {
  const me = useMe();
  const { data: d, reload } = useQuery<any>(id ? `/api/domains/${id}` : null);
  const { run, busy } = useAction();
  const [edit, setEdit] = useState<any>(null);
  const check = () => run(() => api(`/api/domains/${id}/dns-check`, { method: 'POST' }), (r: any) => `DNS checked: readiness ${r.score}/100`).then(() => { reload(); onChanged(); });
  const save = () => run(() => api(`/api/domains/${id}`, { method: 'PATCH', body: edit }), 'Domain updated').then((r) => { if (r) { setEdit(null); reload(); onChanged(); } });
  const records = Object.fromEntries((d?.dns_records ?? []).map((r: any) => [r.record_type, r]));
  return (
    <Drawer open={!!id} onClose={onClose} title={d?.name ?? '…'} subtitle={d && <span className="row"><Pill value={d.status} /> <span>Provisioning: <Pill value={d.provisioning_status} /></span></span>}
      actions={d && can(me, 'operator') && <button className="btn sm" disabled={busy} onClick={check}>{busy ? <span className="spinner" /> : <Icon.refresh />}Run DNS check</button>}>
      {d && <>
        <div className="row" style={{ gap: 18 }}>
          <ScoreRing score={d.readiness_score} />
          <div className="small">
            <div style={{ fontWeight: 600, fontSize: 13 }}>DNS readiness score</div>
            <div className="muted">{d.last_dns_run?.summary?.breakdown?.map((b: any) => `${b.type.toUpperCase()} ${b.points}/${b.max}`).join(' · ') ?? 'Not checked yet'}</div>
            <div className="muted" style={{ marginTop: 4, maxWidth: 460 }}>{d.last_dns_run?.summary?.disclaimer ?? 'Readiness covers DNS authentication only. It does not guarantee deliverability.'}</div>
          </div>
        </div>

        <div className="section-title">DNS authentication</div>
        {(['mx', 'spf', 'dkim', 'dmarc'] as const).map((t) => {
          const r = records[t];
          return (
            <div className="dns-rec" key={t}>
              <div className="row"><b>{t.toUpperCase()}</b><Pill value={r?.status ?? 'unknown'} /><span className="spacer" /><span className="muted small">{r ? fmtAgo(r.checked_at) : 'not checked'}</span></div>
              {r && <div className="stack" style={{ gap: 8, marginTop: 10 }}>
                <div><div className="muted small">Expected</div><code className="code">{r.expected ?? 'Provider-specific: set the expected values on the provider'}</code></div>
                <div><div className="muted small">Detected</div>{r.actual.length ? r.actual.map((a: string, i: number) => <code key={i} className="code" style={{ marginTop: 4 }}>{a}</code>) : <code className="code">none</code>}</div>
                {r.issues.length > 0 && <ul style={{ margin: 0, paddingLeft: 18 }} className="small">{r.issues.map((i: string, k: number) => <li key={k}>{i}</li>)}</ul>}
                {r.recommendation && <Notice tone={r.status === 'fail' ? 'bad' : 'warn'}><b>Recommended (manual) change:</b> {r.recommendation}</Notice>}
              </div>}
            </div>
          );
        })}
        <Notice tone="plain">DNS records only change when you apply them yourself at your DNS provider, or when an admin approves a plan under DNS automation below. Run the check again afterwards. Propagation can take minutes to hours.</Notice>

        <div className="section-title">DNS automation (Cloudflare)</div>
        <DnsAutomation domain={d} onChanged={() => { reload(); onChanged(); }} />

        <div className="section-title">DKIM keys (own MTA)</div>
        <DkimKeys domain={d} onChanged={() => { reload(); onChanged(); }} />

        <div className="section-title">Details</div>
        {!edit ? <>
          <dl className="kv">
            <dt>Provider</dt><dd>{d.provider_name ?? '—'} {d.provider_kind && <span className="tag">{d.provider_kind}</span>}</dd>
            <dt>Registrar</dt><dd>{d.registrar ?? '—'}</dd>
            <dt>DNS provider</dt><dd>{d.dns_provider ?? '—'}</dd>
            <dt>Mailboxes</dt><dd>{d.mailbox_count} of {d.mailbox_capacity} ({d.active_mailbox_count} active)</dd>
            <dt>DKIM selector</dt><dd className="mono">{d.dkim_selector ?? '— (provider default)'}</dd>
            <dt>DNS verified</dt><dd>{fmtDate(d.dns_verified_at)}</dd>
            <dt>Created</dt><dd>{fmtDate(d.created_at)}</dd>
            <dt>Notes</dt><dd>{d.notes ?? '—'}</dd>
          </dl>
          {can(me, 'operator') && <div className="row" style={{ marginTop: 14 }}>
            <button className="btn sm" onClick={() => setEdit({ providerId: d.provider_id, mailboxCapacity: d.mailbox_capacity, dkimSelector: d.dkim_selector ?? '', registrar: d.registrar, dnsProvider: d.dns_provider, notes: d.notes })}>Edit</button>
            {can(me, 'admin') && (d.status === 'suspended'
              ? <button className="btn sm" onClick={() => run(() => api(`/api/domains/${id}`, { method: 'PATCH', body: { status: 'pending' } }), 'Domain resumed').then(() => { reload(); onChanged(); })}>Resume</button>
              : <button className="btn sm danger" onClick={() => run(() => api(`/api/domains/${id}`, { method: 'PATCH', body: { status: 'suspended' } }), 'Domain suspended').then(() => { reload(); onChanged(); })}>Suspend</button>)}
          </div>}
        </> : (
          <div className="stack">
            <div className="grid g-2">
              <Field label="Provider"><select className="select" value={edit.providerId ?? ''} onChange={(e) => setEdit({ ...edit, providerId: e.target.value || null })}><option value="">— unassigned —</option>{providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
              <Field label="Mailbox capacity"><input className="input" type="number" value={edit.mailboxCapacity} onChange={(e) => setEdit({ ...edit, mailboxCapacity: Number(e.target.value) })} /></Field>
              <Field label="DKIM selector"><input className="input" value={edit.dkimSelector} onChange={(e) => setEdit({ ...edit, dkimSelector: e.target.value })} /></Field>
              <Field label="Registrar"><input className="input" value={edit.registrar ?? ''} onChange={(e) => setEdit({ ...edit, registrar: e.target.value })} /></Field>
            </div>
            <Field label="Notes"><textarea className="textarea" rows={2} style={{ fontFamily: 'inherit' }} value={edit.notes ?? ''} onChange={(e) => setEdit({ ...edit, notes: e.target.value })} /></Field>
            <div className="row"><button className="btn primary sm" disabled={busy} onClick={save}>Save</button><button className="btn sm" onClick={() => setEdit(null)}>Cancel</button></div>
          </div>
        )}
      </>}
    </Drawer>
  );
}
