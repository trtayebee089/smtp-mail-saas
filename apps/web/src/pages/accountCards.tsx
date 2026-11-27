import { useState } from 'react';
import { api } from '../api';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, useAction, useQuery } from '../ui';

type Catalog = { api: Array<{ kind: string; label: string; liveTested: boolean; fields: Array<{ key: string; label: string; hint?: string }> }> };

/** Settings → DNS accounts (Cloudflare, GoDaddy, DigitalOcean, Porkbun). Writes stay off until an owner turns them on. */
export function DnsAccountsCard() {
  const me = useMe();
  const list = useQuery<any[]>('/api/dns-accounts');
  const cat = useQuery<Catalog>('/api/dns/providers');
  const [adding, setAdding] = useState(false);
  const [v, setV] = useState<{ name: string; kind: string; credentials: Record<string, string> }>({ name: '', kind: 'cloudflare', credentials: {} });
  const { run, busy } = useAction();
  const kinds = cat.data?.api ?? [];
  const kind = kinds.find((k) => k.kind === v.kind);
  const label = (k: string) => kinds.find((x) => x.kind === k)?.label ?? k;
  const complete = !!v.name && !!kind && kind.fields.every((f) => (v.credentials[f.key] ?? '').trim().length >= 8);
  const add = () => run(() => api('/api/dns-accounts', { method: 'POST', body: v }), 'Account added (read-only)')
    .then((r) => { if (r) { setV({ name: '', kind: v.kind, credentials: {} }); setAdding(false); list.reload(); } });
  const enable = (a: any) => confirm(`Allow approved DNS changes to be written to this ${label(a.kind)} account? Every change still needs explicit approval and is logged.`)
    && run(() => api(`/api/dns-accounts/${a.id}/writes`, { method: 'POST', body: { allow: true } }), 'DNS writes enabled').then(list.reload);
  return (
    <div className="card" data-stagger>
      <div className="card-h"><Icon.globe /><h3>DNS accounts</h3><span className="spacer" /><span className="muted small">used by DNS → Detect &amp; link</span>
        {can(me, 'admin') && <button className="btn sm primary" onClick={() => setAdding(true)}><Icon.plus />Add account</button>}</div>
      {list.data?.length ? <div className="table-wrap"><table className="t"><thead><tr><th>Name</th><th>Provider</th><th>Credentials</th><th>Domains</th><th>Writes</th><th /></tr></thead>
        <tbody>{list.data.map((a) => (
          <tr key={a.id}><td>{a.name}</td><td>{label(a.kind)}</td>
            <td className="small">{a.last_verified_at ? <Pill value={a.last_verify_ok ? 'ok' : 'failed'} label={a.last_verify_ok ? 'verified' : 'invalid'} /> : <span className="muted">not verified</span>} <span className="muted">{a.last_verify_message ?? ''} {a.last_verified_at ? fmtAgo(a.last_verified_at) : ''}</span></td>
            <td>{a.domains}</td>
            <td><Pill value={a.allow_writes ? 'warning' : 'disabled'} label={a.allow_writes ? 'enabled' : 'read-only'} /></td>
            <td className="nowrap">
              {can(me, 'operator') && <button className="btn sm" disabled={busy} onClick={() => run(() => api<any>(`/api/dns-accounts/${a.id}/verify`, { method: 'POST' }), (r: any) => r.ok ? `Credentials accepted: ${r.status}` : `Check failed: ${r.error}`).then(list.reload)}><Icon.zap />Verify</button>}
              {a.allow_writes && can(me, 'admin') && <button className="btn sm ghost" onClick={() => run(() => api(`/api/dns-accounts/${a.id}/writes`, { method: 'POST', body: { allow: false } }), 'DNS writes disabled').then(list.reload)}>Disable writes</button>}
              {!a.allow_writes && me.role === 'owner' && <button className="btn sm danger" onClick={() => enable(a)}>Enable writes</button>}
            </td></tr>
        ))}</tbody></table></div> : <Empty title="No DNS accounts">Add an API account for each DNS host you use. Domains are matched to accounts automatically from their nameservers.</Empty>}
      <Modal open={adding} onClose={() => setAdding(false)} title="Add DNS account" footer={<><button className="btn" onClick={() => setAdding(false)}>Cancel</button><button className="btn primary" disabled={busy || !complete} onClick={add}>Add</button></>}>
        <Field label="DNS provider"><select className="select" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value, credentials: {} })}>{kinds.map((k) => <option key={k.kind} value={k.kind}>{k.label}</option>)}</select></Field>
        <Field label="Name"><input className="input" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} placeholder={`${kind?.label ?? 'Provider'}: sending domains`} /></Field>
        {kind?.fields.map((f) => (
          <Field key={f.key} label={f.label} hint={`${f.hint ? `${f.hint}. ` : ''}Encrypted and write-only.`}>
            <input className="input" type="password" autoComplete="off" value={v.credentials[f.key] ?? ''} onChange={(e) => setV({ ...v, credentials: { ...v.credentials, [f.key]: e.target.value } })} />
          </Field>
        ))}
        {kind && !kind.liveTested && <Notice tone="warn">The {kind.label} adapter follows the provider's API documentation and is covered by tests, but has not run against a real account yet. Use Verify first and review the first plan carefully.</Notice>}
        <Notice>New accounts start read-only. Linking and plans only read; an owner must enable writes before any change is applied.</Notice>
      </Modal>
    </div>
  );
}

const TOOL: Record<string, string> = { instantly: 'Instantly', smartlead: 'Smartlead' };

/** Settings → Sending tools (Instantly, Smartlead). API keys are encrypted; mailboxes are sent from the Mailboxes page. */
export function ToolAccountsCard() {
  const me = useMe();
  const list = useQuery<any[]>('/api/tool-accounts');
  const [adding, setAdding] = useState(false);
  const [v, setV] = useState({ kind: 'instantly', name: '', apiKey: '' });
  const { run, busy } = useAction();
  const add = () => run(() => api('/api/tool-accounts', { method: 'POST', body: v }), 'Tool added')
    .then((r) => { if (r) { setV({ kind: v.kind, name: '', apiKey: '' }); setAdding(false); list.reload(); } });
  return (
    <div className="card" data-stagger>
      <div className="card-h"><Icon.send /><h3>Sending tools</h3><span className="spacer" /><span className="muted small">Instantly · Smartlead</span>
        {can(me, 'admin') && <button className="btn sm primary" onClick={() => setAdding(true)}><Icon.plus />Add tool</button>}</div>
      {list.data?.length ? <div className="table-wrap"><table className="t"><thead><tr><th>Name</th><th>Tool</th><th>API key</th><th>Mailboxes sent</th><th /></tr></thead>
        <tbody>{list.data.map((a) => (
          <tr key={a.id}><td>{a.name}</td><td>{TOOL[a.kind]}</td>
            <td className="small">{a.last_verified_at ? <Pill value={a.last_verify_ok ? 'ok' : 'failed'} label={a.last_verify_ok ? 'verified' : 'invalid'} /> : <span className="muted">not verified</span>} <span className="muted">{a.last_verify_ok === false ? a.last_verify_message : ''} {a.last_verified_at ? fmtAgo(a.last_verified_at) : ''}</span></td>
            <td>{a.mailboxes}</td>
            <td className="nowrap">
              {can(me, 'operator') && <button className="btn sm" disabled={busy} onClick={() => run(() => api<any>(`/api/tool-accounts/${a.id}/verify`, { method: 'POST' }), (r: any) => r.ok ? 'API key accepted' : `Check failed: ${r.error}`).then(list.reload)}><Icon.zap />Verify</button>}
              {can(me, 'admin') && <button className="btn sm ghost" onClick={() => confirm(`Remove ${a.name}? Its API key is deleted here; mailboxes already in ${TOOL[a.kind]} stay there.`) && run(() => api(`/api/tool-accounts/${a.id}`, { method: 'DELETE' }), 'Tool removed').then(list.reload)}>Remove</button>}
            </td></tr>
        ))}</tbody></table></div> : <Empty title="No sending tools">Add an Instantly or Smartlead API key to send verified mailboxes to them directly, with no passwords in any file.</Empty>}
      <Modal open={adding} onClose={() => setAdding(false)} title="Add sending tool" footer={<><button className="btn" onClick={() => setAdding(false)}>Cancel</button><button className="btn primary" disabled={busy || !v.name || v.apiKey.length < 10} onClick={add}>Add</button></>}>
        <Field label="Tool"><select className="select" value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value })}><option value="instantly">Instantly</option><option value="smartlead">Smartlead</option></select></Field>
        <Field label="Name"><input className="input" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} placeholder={`${TOOL[v.kind]} workspace`} /></Field>
        <Field label="API key" hint={v.kind === 'instantly' ? 'API v2 key with scopes accounts:read and accounts:create. Encrypted and write-only.' : 'Account API key from Smartlead settings. Encrypted and write-only.'}>
          <input className="input" type="password" autoComplete="off" value={v.apiKey} onChange={(e) => setV({ ...v, apiKey: e.target.value })} />
        </Field>
        <Notice>Only mailboxes whose login has been verified are sent. The tool's own warm-up is left off; the daily limit sent along is this panel's.</Notice>
      </Modal>
    </div>
  );
}

/** Mailboxes → send to Instantly / Smartlead: preview, confirm, then follow the run. */
export function SendToToolModal({ open, onClose, mailboxIds, providerId, providers }: { open: boolean; onClose: () => void; mailboxIds: string[]; providerId: string; providers: any[] }) {
  const me = useMe();
  const tools = useQuery<any[]>(open ? '/api/tool-accounts' : null);
  const [toolId, setToolId] = useState('');
  const [scope, setScope] = useState<'selected' | 'provider'>(mailboxIds.length ? 'selected' : 'provider');
  const [prov, setProv] = useState(providerId);
  const [preview, setPreview] = useState<any>(null);
  const [runId, setRunId] = useState<string | null>(null);
  const run$ = useQuery<any>(runId ? `/api/tool-push/${runId}` : null, { poll: runId ? 2000 : undefined });
  const { run, busy } = useAction();
  const body = { toolAccountId: toolId, ...(scope === 'selected' ? { mailboxIds } : { providerId: prov }) };
  const tool = tools.data?.find((t) => t.id === toolId);
  const reset = () => { setPreview(null); setRunId(null); };
  const r = run$.data;
  return (
    <Modal open={open} onClose={() => { reset(); onClose(); }} title="Send mailboxes to a sending tool" wide footer={<>
      <button className="btn" onClick={() => { reset(); onClose(); }}>{runId ? 'Close' : 'Cancel'}</button>
      {!runId && <button className="btn" disabled={busy || !toolId || (scope === 'provider' && !prov)} onClick={() => run(() => api<any>('/api/tool-push/preview', { method: 'POST', body })).then((p) => p && setPreview(p))}><Icon.eye />Preview</button>}
      {!runId && can(me, 'admin') && <button className="btn primary" disabled={busy || !preview?.summary.ready} onClick={() => confirm(`Send ${preview.summary.ready} mailbox(es) with their SMTP/IMAP logins to ${tool?.name}? Passwords go directly from the server to ${TOOL[tool?.kind]} over HTTPS.`)
        && run(() => api<any>('/api/tool-push', { method: 'POST', body: { ...body, confirm: true } }), (x: any) => x.mode === 'inline' ? 'Done' : `Queued ${x.queued} mailboxes`).then((x) => x && setRunId(x.runId))}><Icon.send />Send {preview?.summary.ready ?? ''}</button>}
    </>}>
      {tools.data && !tools.data.length && <Notice tone="warn">No sending tools yet. An admin can add an Instantly or Smartlead API key under Settings → Sending tools.</Notice>}
      {!runId && <>
        <div className="grid g-2">
          <Field label="Tool account"><select className="select" value={toolId} onChange={(e) => { setToolId(e.target.value); setPreview(null); }}><option value="">Select…</option>{tools.data?.map((t) => <option key={t.id} value={t.id}>{t.name} ({TOOL[t.kind]})</option>)}</select></Field>
          <Field label="Mailboxes">
            <div className="row">
              <select className="select" value={scope} onChange={(e) => { setScope(e.target.value as any); setPreview(null); }}>
                <option value="selected" disabled={!mailboxIds.length}>{mailboxIds.length} selected</option><option value="provider">All of a provider</option>
              </select>
              {scope === 'provider' && <select className="select" value={prov} onChange={(e) => { setProv(e.target.value); setPreview(null); }}><option value="">Provider…</option>{providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>}
            </div>
          </Field>
        </div>
        <Notice tone="plain">Logins are decrypted only on the server and sent straight to the tool's API; they never appear in a file, the browser or the logs. Only mailboxes with a verified login and a first and last name are sent; ones already sent to this account are skipped. The tool's warm-up stays off.</Notice>
        {preview && <>
          <div className="push-steps">
            <div className="push-stat"><b>{preview.summary.ready}</b><span className="muted small">ready to send</span></div>
            <div className="push-stat"><b>{preview.summary.already}</b><span className="muted small">already sent</span></div>
            <div className="push-stat"><b>{preview.summary.blocked}</b><span className="muted small">need attention</span></div>
          </div>
          {preview.items.some((i: any) => i.state === 'blocked') && <div className="table-wrap" style={{ maxHeight: 220, overflowY: 'auto' }}><table className="t"><tbody>
            {preview.items.filter((i: any) => i.state === 'blocked').slice(0, 300).map((i: any) => <tr key={i.id}><td className="small">{i.email}</td><td className="muted small">{i.reason}</td></tr>)}
          </tbody></table></div>}
        </>}
      </>}
      {runId && (r ? <>
        <div className="row"><Pill value={r.status === 'done' ? 'ok' : 'running'} label={r.status} /><span className="muted small">{r.account_name} · {r.total} mailboxes</span></div>
        <div className="push-steps">
          <div className="push-stat"><b>{r.items.filter((i: any) => i.status === 'pushed').length}</b><span className="muted small">added</span></div>
          <div className="push-stat"><b>{r.items.filter((i: any) => i.status === 'exists').length}</b><span className="muted small">already in the tool</span></div>
          <div className="push-stat"><b>{r.items.filter((i: any) => i.status === 'failed').length}</b><span className="muted small">failed</span></div>
          <div className="push-stat"><b>{r.items.filter((i: any) => i.status === 'pending').length}</b><span className="muted small">waiting</span></div>
        </div>
        {r.items.some((i: any) => i.error) && <div className="table-wrap" style={{ maxHeight: 220, overflowY: 'auto' }}><table className="t"><tbody>
          {r.items.filter((i: any) => i.error).map((i: any) => <tr key={i.email}><td className="small">{i.email}</td><td><Pill value={i.status === 'failed' ? 'failed' : 'ok'} label={i.status} /></td><td className="muted small">{i.error}</td></tr>)}
        </tbody></table></div>}
      </> : <div className="muted small">Starting…</div>)}
    </Modal>
  );
}
