import { useState } from 'react';
import { api } from '../api';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Notice, Pill, useAction, useQuery } from '../ui';

const RISK: Record<string, string> = { low: 'ok', medium: 'warning', high: 'failed' };

/** DNS automation panel inside the domain drawer: link → plan → approve → apply → history/rollback. */
export function DnsAutomation({ domain, onChanged }: { domain: any; onChanged: () => void }) {
  const me = useMe();
  const accounts = useQuery<any[]>('/api/dns-accounts');
  const history = useQuery<any[]>(`/api/domains/${domain.id}/dns-history`);
  const [plan, setPlan] = useState<any>(null);
  const [approved, setApproved] = useState<Set<string>>(new Set());
  const [link, setLink] = useState({ accountId: '', dmarcRua: '' });
  const { run, busy } = useAction();
  const loadPlan = () => run(() => api<any>(`/api/domains/${domain.id}/dns-plan`)).then((p) => { if (p) { setPlan(p); setApproved(new Set()); } });

  if (!domain.dns_account_id) {
    return (
      <div className="stack">
        <Notice tone="plain">Link this domain to a Cloudflare account to get a reviewed change plan (MX, SPF merge, DMARC, DKIM). Linking only reads the zone; nothing is written.</Notice>
        {accounts.data?.length ? (can(me, 'admin') && <div className="grid g-2">
          <Field label="DNS account"><select className="select" value={link.accountId} onChange={(e) => setLink({ ...link, accountId: e.target.value })}><option value="">Select…</option>{accounts.data.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select></Field>
          <Field label="DMARC report address (optional)"><input className="input" value={link.dmarcRua} onChange={(e) => setLink({ ...link, dmarcRua: e.target.value })} placeholder={`dmarc@${domain.name}`} /></Field>
          <div><button className="btn sm primary" disabled={busy || !link.accountId} onClick={() => run(() => api(`/api/domains/${domain.id}/dns-link`, { method: 'POST', body: { accountId: link.accountId, dmarcRua: link.dmarcRua || null } }), 'Zone linked').then(onChanged)}>Link zone</button></div>
        </div>) : <div className="muted small">No DNS accounts yet. An admin can add one under Settings → DNS accounts.</div>}
      </div>
    );
  }
  return (
    <div className="stack">
      <div className="row"><span className="muted small">Zone <span className="mono">{domain.dns_zone_id}</span></span><span className="spacer" />
        {can(me, 'operator') && <button className="btn sm" disabled={busy} onClick={loadPlan}><Icon.search />Plan changes</button>}</div>
      {plan && <>
        {!plan.writesEnabled && <Notice tone="warn">Writes are disabled for this DNS account. You can review the plan; an owner must enable writes (Settings → DNS accounts) before anything can be applied.</Notice>}
        {plan.warnings.map((w: string, i: number) => <Notice key={i} tone="warn">{w}</Notice>)}
        {plan.changes.length ? <div className="card table-wrap"><table className="t"><thead><tr><th className="w-check" /><th>Change</th><th>Record</th><th>Risk</th></tr></thead>
          <tbody>{plan.changes.map((c: any) => (
            <tr key={c.id}>
              <td><input type="checkbox" checked={approved.has(c.id)} disabled={!can(me, 'admin')} onChange={() => setApproved((s) => { const n = new Set(s); n.has(c.id) ? n.delete(c.id) : n.add(c.id); return n; })} /></td>
              <td><b>{c.action} {c.type}</b><div className="muted small">{c.reason}</div></td>
              <td className="small"><div className="mono">{c.name}{c.priority ? ` (prio ${c.priority})` : ''}</div>
                {c.previous && <code className="code" style={{ marginTop: 4, textDecoration: 'line-through', opacity: 0.7 }}>{c.previous}</code>}
                <code className="code" style={{ marginTop: 4 }}>{c.content.length > 160 ? c.content.slice(0, 157) + '…' : c.content}</code></td>
              <td><Pill value={RISK[c.risk]} label={c.risk} /></td>
            </tr>
          ))}</tbody></table></div> : <Notice tone="info">The zone already matches the desired records. Nothing to change.</Notice>}
        {plan.changes.length > 0 && can(me, 'admin') && <div className="row">
          <span className="muted small">{approved.size} of {plan.changes.length} approved. Records are never deleted, and existing DMARC/DKIM are never overwritten.</span><span className="spacer" />
          <button className="btn sm primary" disabled={busy || !approved.size || !plan.writesEnabled} onClick={() => confirm(`Write ${approved.size} DNS change(s) to Cloudflare now?`) && run(() => api<any>(`/api/domains/${domain.id}/dns-apply`, { method: 'POST', body: { changeIds: [...approved], confirm: true } }),
            (r: any) => r.results.map((x: any) => x.status).join(', ')).then(() => { history.reload(); loadPlan(); onChanged(); })}>Apply approved changes</button>
        </div>}
      </>}
      <div className="section-title" style={{ margin: '8px 0 0' }}>Change history</div>
      {history.data?.length ? <div className="card table-wrap"><table className="t"><thead><tr><th>When</th><th>Change</th><th>Status</th><th /></tr></thead>
        <tbody>{history.data.map((h) => (
          <tr key={h.id}><td className="muted nowrap small">{fmtAgo(h.created_at)}<div>{h.applied_by}</div></td>
            <td className="small"><b>{h.action} {h.record_type}</b> <span className="mono">{h.record_name}</span>{h.new_content && <div className="mono muted">{String(h.new_content).slice(0, 90)}</div>}{h.error && <div style={{ color: 'var(--bad)' }}>{h.error}</div>}</td>
            <td><Pill value={h.status === 'applied' ? 'ok' : h.status === 'failed' ? 'failed' : 'disabled'} label={h.status.replace('_', ' ')} /></td>
            <td>{can(me, 'admin') && h.status === 'applied' && ['create', 'update'].includes(h.action) && <button className="btn sm ghost" onClick={() => confirm('Roll back this change in Cloudflare?') && run(() => api(`/api/dns-changes/${h.id}/rollback`, { method: 'POST', body: { confirm: true } }), 'Rolled back').then(() => { history.reload(); setPlan(null); })}>Roll back</button>}</td></tr>
        ))}</tbody></table></div> : <div className="muted small">No changes made through automation yet.</div>}
    </div>
  );
}

export function DkimKeys({ domain, onChanged }: { domain: any; onChanged: () => void }) {
  const me = useMe();
  const keys = useQuery<any[]>(`/api/domains/${domain.id}/dkim`);
  const [selector, setSelector] = useState('');
  const { run, busy } = useAction();
  return (
    <div className="stack">
      <Notice tone="plain">Only for domains signed by our own MTA. Keys are RSA-2048, and private keys stay encrypted in the vault; export them on the mail server with <span className="mono">npm run dkim:export</span>. For Maildoso domains, use Maildoso's own DKIM.</Notice>
      {keys.data?.length ? keys.data.map((k) => (
        <div key={k.id} className="dns-rec">
          <div className="row"><b className="mono">{k.selector}._domainkey</b><Pill value={k.status === 'active' ? 'ok' : 'disabled'} label={k.status} /><span className="muted small">{k.bits}-bit · {fmtAgo(k.created_at)}</span><span className="spacer" />
            {can(me, 'admin') && k.status === 'active' && <button className="btn sm ghost" onClick={() => confirm('Retire this key? Make sure the MTA already signs with a newer selector.') && run(() => api(`/api/dkim/${k.id}/retire`, { method: 'POST' }), 'Key retired').then(keys.reload)}>Retire</button>}</div>
          <code className="code" style={{ marginTop: 8 }}>{k.public_txt}</code>
        </div>
      )) : <Empty title="No DKIM keys" />}
      {can(me, 'admin') && <div className="row"><input className="input" placeholder="selector (default miYYYYMM)" value={selector} onChange={(e) => setSelector(e.target.value)} style={{ maxWidth: 260 }} />
        <button className="btn sm" disabled={busy} onClick={() => run(() => api(`/api/domains/${domain.id}/dkim`, { method: 'POST', body: selector ? { selector } : {} }), 'DKIM key generated. Plan DNS to publish it').then(() => { setSelector(''); keys.reload(); onChanged(); })}><Icon.key />Generate key</button></div>}
    </div>
  );
}
