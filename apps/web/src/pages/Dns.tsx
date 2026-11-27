import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../api';
import { gsap, reducedMotion, usePageEnter, useRowsIn } from '../anim';
import { can, useMe } from '../App';
import { DkimKeys, DnsAutomation } from './domainDns';
import { Drawer, Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, Skeleton, useAction, useQuery, useToast } from '../ui';

type Overview = Array<{
  id: string; name: string; dns_provider: string | null; dns_detected_kind: string | null; dns_detected_label: string | null; dns_detected_at: string | null;
  nameservers: string[] | null; dns_account_id: string | null; dns_account_name: string | null; allow_writes: boolean | null; dc_status: string | null; dc_provider: string | null;
  mx_status: string; spf_status: string; dkim_status: string; dmarc_status: string; readiness_score: number | null; provider_name: string | null;
}>;

const MODE_LABEL: Record<string, { label: string; tone: string }> = {
  api: { label: 'API', tone: 'ok' }, domain_connect: { label: 'Domain Connect', tone: 'info' }, manual: { label: 'Copy-paste', tone: 'neutral' },
};

function connection(d: Overview[number]) {
  if (d.dns_account_id) return { mode: 'api', text: d.dns_account_name ?? 'API', writes: !!d.allow_writes };
  if (d.dc_status === 'found') return { mode: 'domain_connect', text: d.dc_provider ?? 'Domain Connect' };
  return { mode: 'manual', text: d.dns_detected_at ? 'Records to paste' : 'Not detected yet' };
}

export default function Dns() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLTableSectionElement>(null);
  const list = useQuery<Overview>('/api/dns/overview');
  const providers = useQuery<any>('/api/dns/providers');
  const [openId, setOpenId] = useState<string | null>(null);
  const [linkResult, setLinkResult] = useState<any>(null);
  const [filter, setFilter] = useState('');
  const { run, busy } = useAction();
  usePageEnter(ref, [!!list.data]);
  useRowsIn(body, list.data);

  const items = (list.data ?? []).filter((d) => !filter || d.name.includes(filter.toLowerCase()) || (d.dns_detected_label ?? '').toLowerCase().includes(filter.toLowerCase()));
  const counts = (list.data ?? []).reduce((acc, d) => { const m = connection(d).mode; acc[m] = (acc[m] ?? 0) + 1; return acc; }, {} as Record<string, number>);
  const undetected = (list.data ?? []).filter((d) => !d.dns_detected_at).length;

  const autoLink = () => run(() => api<any>('/api/dns/auto-link', { method: 'POST', body: {} }), (r: any) => `Checked ${r.results.length} domains: ${r.summary.linked ?? 0} linked`)
    .then((r) => { if (r) { setLinkResult(r); list.reload(); } });

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <div className="card dns-hero" data-stagger>
        <div className="card-b">
          <div className="dns-hero-row">
            <div className="stack" style={{ gap: 6, flex: 1, minWidth: 260 }}>
              <div className="dns-hero-title">Connect DNS without choosing a provider</div>
              <div className="muted small">Each domain's DNS host is read from its public nameservers. Domains at a provider with an API account are linked automatically and get reviewed change plans; others use Domain Connect (one click, approved at the DNS provider) or exact records to paste. Detection and linking only read: nothing is written without an approval.</div>
            </div>
            {can(me, 'operator') && <button className="btn primary" disabled={busy || !list.data?.length} onClick={autoLink}><Icon.zap />Detect &amp; link all</button>}
          </div>
          <div className="dns-modes">
            {(['api', 'domain_connect', 'manual'] as const).map((m) => (
              <div key={m} className="dns-mode"><span className={`dot ${MODE_LABEL[m].tone}`} /><b>{counts[m] ?? 0}</b><span className="muted small">{m === 'api' ? 'through an API account' : m === 'domain_connect' ? 'Domain Connect capable' : 'copy-paste records'}</span></div>
            ))}
            {undetected > 0 && <div className="dns-mode"><span className="dot neutral" /><b>{undetected}</b><span className="muted small">not detected yet</span></div>}
          </div>
          {providers.data && !providers.data.domainConnect.configured && <div className="muted small" style={{ marginTop: 10 }}>Domain Connect is not set up for this panel yet (see docs/DNS_CONNECT.md). Detection still shows which hosts support it.</div>}
        </div>
      </div>

      {linkResult && <AutoLinkResult r={linkResult} onClose={() => setLinkResult(null)} />}

      <div className="card" data-stagger>
        <div className="toolbar">
          <div className="row" style={{ position: 'relative' }}>
            <span style={{ position: 'absolute', left: 10, color: 'var(--muted)', display: 'flex' }}><Icon.search size={15} /></span>
            <input className="input" style={{ paddingLeft: 32, width: 240 }} placeholder="Search domain or DNS host" value={filter} onChange={(e) => setFilter(e.target.value)} />
          </div>
          <span className="spacer" /><span className="muted small">{items.length} domains</span>
        </div>
        <div className="table-wrap">
          <table className="t">
            <thead><tr><th>Domain</th><th>DNS host</th><th>Connection</th><th>MX</th><th>SPF</th><th>DKIM</th><th>DMARC</th><th>Readiness</th></tr></thead>
            <tbody ref={body}>
              {items.map((d) => {
                const c = connection(d);
                return (
                  <tr key={d.id} className="clickable" onClick={() => setOpenId(d.id)}>
                    <td><div style={{ fontWeight: 600 }}>{d.name}</div><div className="muted small">{d.provider_name ?? 'no mail provider'}</div></td>
                    <td>{d.dns_detected_label ?? <span className="muted">—</span>}<div className="muted small mono">{d.nameservers?.[0] ?? ''}</div></td>
                    <td><span className={`pill ${MODE_LABEL[c.mode].tone}`}>{MODE_LABEL[c.mode].label}</span> <span className="muted small">{c.text}{c.mode === 'api' && !c.writes ? ' · read-only' : ''}</span></td>
                    <td><Pill value={d.mx_status} /></td><td><Pill value={d.spf_status} /></td><td><Pill value={d.dkim_status} /></td><td><Pill value={d.dmarc_status} /></td>
                    <td className="nowrap">{d.readiness_score ?? '—'}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
          {list.loading && !list.data && <div className="card-b stack"><Skeleton /><Skeleton /><Skeleton /></div>}
          {!list.loading && !items.length && <Empty title="No domains">Add domains on the Domains page, then detect their DNS hosts here.</Empty>}
        </div>
      </div>

      {openId && <DnsDrawer domainId={openId} onClose={() => { setOpenId(null); list.reload(); }} />}
    </div>
  );
}

function AutoLinkResult({ r, onClose }: { r: any; onClose: () => void }) {
  const LABEL: Record<string, string> = { linked: 'linked', already_linked: 'already linked', no_account: 'needs an API account', not_found: 'zone not found', no_api: 'no API: use Domain Connect or paste', error: 'error' };
  const TONE: Record<string, string> = { linked: 'ok', already_linked: 'ok', no_account: 'warn', not_found: 'warn', no_api: 'neutral', error: 'bad' };
  return (
    <div className="card" data-stagger>
      <div className="card-h"><Icon.zap /><h3>Detection result</h3><span className="spacer" /><button className="btn sm ghost" onClick={onClose}><Icon.x />Close</button></div>
      <div className="card-b stack">
        <div className="row wrap">{Object.entries(r.summary).map(([k, v]) => <span key={k} className={`pill ${TONE[k]}`}>{String(v)} {LABEL[k] ?? k}</span>)}</div>
        <div className="table-wrap" style={{ maxHeight: 240, overflowY: 'auto' }}><table className="t"><tbody>
          {r.results.filter((x: any) => x.result !== 'linked' && x.result !== 'already_linked').slice(0, 200).map((x: any) => (
            <tr key={x.domainId}><td>{x.domain}</td><td className="muted small">{x.detected}</td><td className="small">{x.message}</td></tr>
          ))}
        </tbody></table></div>
      </div>
    </div>
  );
}

function CopyBtn({ text }: { text: string }) {
  const toast = useToast();
  return <button className="btn sm ghost" title="Copy" onClick={(e) => { e.stopPropagation(); navigator.clipboard?.writeText(text).then(() => toast('ok', 'Copied')).catch(() => toast('bad', 'Copy failed')); }}>Copy</button>;
}

function Seg({ value, onChange, options }: { value: string; onChange: (v: string) => void; options: Array<{ id: string; label: string; disabled?: boolean }> }) {
  const ref = useRef<HTMLDivElement>(null);
  const ind = useRef<HTMLSpanElement>(null);
  useLayoutEffect(() => {
    const btn = ref.current?.querySelector<HTMLButtonElement>(`[data-id="${value}"]`);
    if (!btn || !ind.current) return;
    const to = { x: btn.offsetLeft, width: btn.offsetWidth };
    if (reducedMotion()) gsap.set(ind.current, to); else gsap.to(ind.current, { ...to, duration: 0.35, ease: 'power3.out' });
  }, [value]);
  return (
    <div className="seg" ref={ref} role="tablist">
      <span className="seg-ind" ref={ind} />
      {options.map((o) => <button key={o.id} data-id={o.id} role="tab" aria-selected={value === o.id} disabled={o.disabled} className={value === o.id ? 'on' : ''} onClick={() => onChange(o.id)}>{o.label}</button>)}
    </div>
  );
}

function DnsDrawer({ domainId, onClose }: { domainId: string; onClose: () => void }) {
  const me = useMe();
  const [refreshKey, setRefreshKey] = useState(0);
  const ov = useQuery<any>(`/api/domains/${domainId}/dns/connect${refreshKey ? `?refresh=true&k=${refreshKey}` : ''}`);
  const domain = useQuery<any>(`/api/domains/${domainId}`);
  const [tab, setTab] = useState('connect');
  const o = ov.data;
  const linked = !!o?.api.linked;
  return (
    <Drawer open onClose={onClose} title={o?.domain.name ?? 'DNS'} subtitle={o ? <>DNS at <b>{o.detected.label ?? 'unknown'}</b>{o.detected.checkedAt ? ` · detected ${fmtAgo(o.detected.checkedAt)}` : ''}</> : 'Detecting…'}
      actions={can(me, 'operator') && <button className="btn sm" disabled={ov.loading} onClick={() => setRefreshKey((k) => k + 1)}><Icon.refresh />Re-detect</button>}>
      <div className="stack" style={{ gap: 14 }}>
        <Seg value={tab} onChange={setTab} options={[{ id: 'connect', label: 'Connect' }, { id: 'records', label: 'Records', disabled: !linked }, { id: 'plan', label: 'Plan & history', disabled: !linked }, { id: 'dkim', label: 'DKIM keys' }]} />
        {!o ? <div className="stack"><Skeleton h={60} /><Skeleton h={120} /></div>
          : tab === 'connect' ? <ConnectTab o={o} reload={() => { ov.reload(); domain.reload(); }} />
          : tab === 'records' ? <RecordsTab domainId={domainId} />
          : tab === 'plan' && domain.data ? <DnsAutomation domain={domain.data} onChanged={() => { domain.reload(); ov.reload(); }} />
          : tab === 'dkim' && domain.data ? <DkimKeys domain={domain.data} onChanged={() => { domain.reload(); ov.reload(); }} />
          : <Skeleton h={120} />}
      </div>
    </Drawer>
  );
}

function ConnectTab({ o, reload }: { o: any; reload: () => void }) {
  const me = useMe();
  const { run, busy } = useAction();
  const toast = useToast();
  const dc = o.domainConnect;
  const best = o.recommended as string;
  const startDc = () => run(() => api<any>(`/api/domains/${o.domain.id}/dns/domain-connect`, { method: 'POST' })).then((r) => {
    if (r?.url) { toast('ok', `Opening ${r.providerName}…`); window.location.assign(r.url); }
  });
  const linkTo = (accountId: string) => run(() => api(`/api/domains/${o.domain.id}/dns-link`, { method: 'POST', body: { accountId } }), 'Zone linked (read-only until writes are enabled)').then(reload);

  return (
    <div className="stack" style={{ gap: 12 }}>
      {o.upToDate ? <Notice tone="info">All required records are already visible in public DNS.</Notice>
        : <Notice tone="plain">{o.manual.missing} record{o.manual.missing === 1 ? '' : 's'} still missing in public DNS. Recommended route: <b>{MODE_LABEL[best].label}</b>.</Notice>}

      <div className={`dns-opt ${best === 'api' ? 'best' : ''}`}>
        <div className="row"><Icon.server /><b>Through the provider's API</b>{o.api.linked && <span className="pill ok">linked</span>}<span className="spacer" />{best === 'api' && <span className="pill accent">recommended</span>}</div>
        {o.api.linked ? <div className="muted small">Linked to <b>{o.api.linked.name}</b>{o.api.linked.allow_writes ? '' : ' (read-only: an owner must enable writes before changes are applied)'}. Use <b>Plan &amp; history</b> for the reviewed change plan, or <b>Records</b> to manage the zone.</div>
          : !o.detected.apiSupported ? <div className="muted small">{o.detected.label ?? 'This DNS host'} has no API adapter here. Use Domain Connect or the records below.</div>
          : o.api.candidates.length ? <div className="stack" style={{ gap: 6 }}><div className="muted small">Pick the {o.detected.label} account that holds this zone (lookup only, nothing is written):</div>
              <div className="row wrap">{o.api.candidates.map((a: any) => <button key={a.id} className="btn sm" disabled={busy || !can(me, 'admin')} onClick={() => linkTo(a.id)}>{a.name}</button>)}</div></div>
          : <div className="muted small">Add a {o.detected.label} API account under <Link to="/settings">Settings → DNS accounts</Link>, then run <b>Detect &amp; link all</b>.</div>}
      </div>

      <div className={`dns-opt ${best === 'domain_connect' ? 'best' : ''}`}>
        <div className="row"><Icon.zap /><b>Domain Connect</b><Pill value={dc.status === 'available' ? 'ok' : dc.status === 'error' ? 'failed' : 'disabled'} label={dc.status.replace('_', ' ')} /><span className="spacer" />{best === 'domain_connect' && <span className="pill accent">recommended</span>}</div>
        <div className="muted small">{dc.message}</div>
        {dc.status === 'available' && <>
          {o.skippedGroups.map((s: any) => <Notice key={s.group} tone="warn">{s.group.toUpperCase()}: {s.reason}</Notice>)}
          {can(me, 'admin') && <div><button className="btn sm primary" disabled={busy || !dc.groups?.length} onClick={startDc}><Icon.zap />Connect with {dc.providerName} ({dc.groups?.join(', ').toUpperCase()})</button></div>}
          <div className="muted small">You'll be sent to {dc.providerName}, which shows the exact changes and asks the domain owner to approve. SPF is merged into the existing record; existing MX and DMARC are never replaced.</div>
        </>}
      </div>

      <div className={`dns-opt ${best === 'manual' ? 'best' : ''}`}>
        <div className="row"><Icon.list /><b>Records to add by hand</b><span className="spacer" />{best === 'manual' && <span className="pill accent">recommended</span>}</div>
        <div className="muted small">Paste these at {o.detected.label ?? 'your DNS host'}. Use exactly one SPF record per domain.</div>
        <div className="table-wrap"><table className="t"><thead><tr><th>Type</th><th>Host</th><th>Value</th><th /></tr></thead><tbody>
          {o.manual.records.map((r: any, i: number) => (
            <tr key={i}>
              <td className="nowrap"><b>{r.type}</b>{r.priority !== undefined && <div className="muted small">prio {r.priority}</div>}</td>
              <td className="mono small">{r.host}</td>
              <td><code className="code">{r.value}</code>{r.note && <div className="muted small" style={{ marginTop: 4 }}>{r.note}</div>}</td>
              <td className="nowrap">{r.present ? <span className="pill ok">in DNS</span> : <span className="pill warn">missing</span>} {!r.present && !r.value.startsWith('(') && !r.value.startsWith('merge') && <CopyBtn text={r.value} />}</td>
            </tr>
          ))}
        </tbody></table></div>
      </div>
      <div className="muted small">Nameservers: <span className="mono">{o.detected.nameservers.join(', ') || '—'}</span></div>
    </div>
  );
}

type Rec = { id: string; type: string; name: string; content: string; priority?: number; ttl: number; editable: boolean; sensitive: boolean };

function RecordsTab({ domainId }: { domainId: string }) {
  const me = useMe();
  const z = useQuery<{ zone: string; providerKind: string; accountName: string; writesEnabled: boolean; records: Rec[] }>(`/api/domains/${domainId}/dns/records`);
  const [edit, setEdit] = useState<null | { rec?: Rec }>(null);
  const [del, setDel] = useState<Rec | null>(null);
  const [type, setType] = useState('');
  const body = useRef<HTMLTableSectionElement>(null);
  useRowsIn(body, z.data);
  if (z.error) return <Notice tone="bad">{z.error}</Notice>;
  if (!z.data) return <div className="stack"><Skeleton /><Skeleton /><Skeleton /></div>;
  const canWrite = can(me, 'admin') && z.data.writesEnabled;
  const recs = z.data.records.filter((r) => !type || r.type === type);
  const types = [...new Set(z.data.records.map((r) => r.type))];
  return (
    <div className="stack" style={{ gap: 10 }}>
      {!z.data.writesEnabled && <Notice tone="warn">{z.data.accountName} is read-only. An owner can enable writes under Settings → DNS accounts; every change still needs confirmation and is logged with a rollback.</Notice>}
      <div className="row">
        <select className="select" value={type} onChange={(e) => setType(e.target.value)}><option value="">All types ({z.data.records.length})</option>{types.map((t) => <option key={t}>{t}</option>)}</select>
        <span className="muted small">Live from {z.data.accountName}</span><span className="spacer" />
        <button className="btn sm" onClick={z.reload}><Icon.refresh />Reload</button>
        {canWrite && <button className="btn sm primary" onClick={() => setEdit({})}><Icon.plus />Add record</button>}
      </div>
      <div className="card table-wrap"><table className="t"><thead><tr><th>Type</th><th>Name</th><th>Value</th><th>TTL</th><th /></tr></thead>
        <tbody ref={body}>{recs.map((r) => (
          <tr key={r.id}>
            <td className="nowrap"><b>{r.type}</b>{r.sensitive && <div><span className="pill warn" title="Mail authentication record">mail auth</span></div>}</td>
            <td className="mono small">{r.name === z.data!.zone ? '@' : r.name.slice(0, -(z.data!.zone.length + 1))}</td>
            <td><code className="code">{r.priority !== undefined ? `${r.priority} ` : ''}{r.content.length > 200 ? `${r.content.slice(0, 197)}…` : r.content}</code></td>
            <td className="muted small">{r.ttl === 1 ? 'auto' : r.ttl}</td>
            <td className="nowrap">{canWrite && r.editable && <><button className="btn sm ghost" onClick={() => setEdit({ rec: r })}>Edit</button><button className="btn sm ghost danger-text" onClick={() => setDel(r)}>Delete</button></>}</td>
          </tr>
        ))}</tbody></table></div>
      {edit && <RecordModal domainId={domainId} zone={z.data.zone} rec={edit.rec} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); z.reload(); }} />}
      {del && <DeleteModal domainId={domainId} rec={del} onClose={() => setDel(null)} onDone={() => { setDel(null); z.reload(); }} />}
    </div>
  );
}

const AUTH = (t: string, name: string, content: string) => t === 'MX' || /\._domainkey\./.test(name) || /^v=spf1/i.test(content) || /^_dmarc/.test(name);

function RecordModal({ domainId, zone, rec, onClose, onSaved }: { domainId: string; zone: string; rec?: Rec; onClose: () => void; onSaved: () => void }) {
  const rel = rec ? (rec.name === zone ? '@' : rec.name.slice(0, -(zone.length + 1))) : '';
  const [v, setV] = useState({ type: rec?.type ?? 'TXT', name: rel, content: rec?.content ?? '', priority: rec?.priority ?? 10, ttl: rec && rec.ttl > 1 ? rec.ttl : '' as number | '' });
  const [ack, setAck] = useState(false);
  const { run, busy } = useAction();
  const sensitive = AUTH(v.type, v.name.includes('.') ? v.name : `${v.name}.${zone}`, v.content) || !!rec?.sensitive;
  const body = { type: v.type, name: v.name || '@', content: v.content, ...(v.type === 'MX' ? { priority: Number(v.priority) } : {}), ...(v.ttl ? { ttl: Number(v.ttl) } : {}), confirmSensitive: sensitive ? ack : undefined };
  const save = () => run(() => rec ? api(`/api/domains/${domainId}/dns/records/${encodeURIComponent(rec.id)}`, { method: 'PUT', body }) : api(`/api/domains/${domainId}/dns/records`, { method: 'POST', body }),
    rec ? 'Record updated (logged, can be rolled back)' : 'Record created (logged, can be rolled back)').then((r) => r && onSaved());
  return (
    <Modal open onClose={onClose} title={rec ? `Edit ${rec.type} record` : 'Add DNS record'} footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn primary" disabled={busy || !v.content || (sensitive && !ack)} onClick={save}>{rec ? 'Save change' : 'Create record'}</button></>}>
      <div className="grid g-2">
        <Field label="Type"><select className="select" value={v.type} disabled={!!rec} onChange={(e) => setV({ ...v, type: e.target.value })}>{['A', 'AAAA', 'CNAME', 'MX', 'TXT'].map((t) => <option key={t}>{t}</option>)}</select></Field>
        <Field label="Name" hint={`@ for ${zone}, or a label like mail`}><input className="input mono" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} placeholder="@" /></Field>
      </div>
      <Field label={v.type === 'TXT' ? 'Value' : v.type === 'MX' || v.type === 'CNAME' ? 'Target host' : 'IP address'}>
        {v.type === 'TXT' ? <textarea className="textarea mono" rows={3} value={v.content} onChange={(e) => setV({ ...v, content: e.target.value })} /> : <input className="input mono" value={v.content} onChange={(e) => setV({ ...v, content: e.target.value })} />}
      </Field>
      <div className="grid g-2">
        {v.type === 'MX' && <Field label="Priority"><input className="input" type="number" min={0} max={65535} value={v.priority} onChange={(e) => setV({ ...v, priority: Number(e.target.value) })} /></Field>}
        <Field label="TTL (seconds)" hint="Empty = provider default"><input className="input" type="number" min={1} max={86400} value={v.ttl} onChange={(e) => setV({ ...v, ttl: e.target.value ? Number(e.target.value) : '' })} /></Field>
      </div>
      {rec && <div className="muted small">Before: <code className="code">{rec.priority !== undefined ? `${rec.priority} ` : ''}{rec.content}</code></div>}
      {sensitive && <label className="check dns-ack"><input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} />This is a mail-authentication record (MX, SPF, DKIM or DMARC). I understand a mistake can stop mail for the whole domain.</label>}
      <Notice tone="plain">The panel refuses a second SPF or DMARC record and CNAME clashes. The previous value is logged so the change can be rolled back from Plan &amp; history.</Notice>
    </Modal>
  );
}

function DeleteModal({ domainId, rec, onClose, onDone }: { domainId: string; rec: Rec; onClose: () => void; onDone: () => void }) {
  const [typed, setTyped] = useState('');
  const [ack, setAck] = useState(false);
  const { run, busy } = useAction();
  const ok = typed.trim().toLowerCase().replace(/\.$/, '') === rec.name && (!rec.sensitive || ack);
  return (
    <Modal open onClose={onClose} title={`Delete ${rec.type} record`} footer={<><button className="btn" onClick={onClose}>Cancel</button>
      <button className="btn danger" disabled={busy || !ok} onClick={() => run(() => api(`/api/domains/${domainId}/dns/records/${encodeURIComponent(rec.id)}`, { method: 'DELETE', body: { name: typed.trim(), confirmSensitive: rec.sensitive ? ack : undefined } }), 'Record deleted (can be restored from Plan & history)').then((r) => r && onDone())}>Delete record</button></>}>
      <code className="code">{rec.type} {rec.name} {rec.priority !== undefined ? `${rec.priority} ` : ''}{rec.content}</code>
      <Field label={`Type ${rec.name} to confirm`}><input className="input mono" value={typed} onChange={(e) => setTyped(e.target.value)} autoFocus /></Field>
      {rec.sensitive && <label className="check dns-ack"><input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} />This record authenticates or routes mail. Deleting it can stop sending or receiving for the domain.</label>}
    </Modal>
  );
}

/** Domain Connect sends the browser back here with ?state=…[&error=…]. Public DNS decides the outcome. */
export function ConnectReturn() {
  const [params] = useSearchParams();
  const nav = useNavigate();
  const [res, setRes] = useState<any>(null);
  const [err, setErr] = useState<string | null>(null);
  const done = useRef(false);
  useEffect(() => {
    if (done.current) return; done.current = true;
    const state = params.get('state');
    if (!state) { setErr('This page is opened by the DNS provider after a Domain Connect approval. No state was given.'); return; }
    api<any>('/api/domain-connect/complete', { method: 'POST', body: { state, error: params.get('error') } }).then(setRes).catch((e) => setErr(e.message));
  }, [params]);
  const tone = res?.status === 'verified' ? 'info' : res?.status === 'incomplete' ? 'warn' : 'bad';
  return (
    <div className="page stack" style={{ gap: 18, maxWidth: 720 }}>
      <div className="card"><div className="card-h"><Icon.zap /><h3>Domain Connect</h3></div>
        <div className="card-b stack">
          {!res && !err && <div className="stack"><Skeleton h={18} w={320} /><div className="muted small">Checking public DNS…</div></div>}
          {err && <Notice tone="bad">{err}</Notice>}
          {res && <><Notice tone={tone as any}>{res.message ?? res.status}</Notice>
            <div className="row"><button className="btn primary" onClick={() => nav('/dns')}>Back to DNS</button></div></>}
        </div>
      </div>
    </div>
  );
}
