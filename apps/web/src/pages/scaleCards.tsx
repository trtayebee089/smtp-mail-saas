import { useState } from 'react';
import { ADDRESS_FORMATS } from '../addressFormat';
import { api } from '../api';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, useAction, useQuery } from '../ui';

/** Provisioning → bulk allocation across domains. */
export function BulkAllocationCard({ onApplied }: { onApplied: () => void }) {
  const me = useMe();
  const [text, setText] = useState('');
  const [pattern, setPattern] = useState('first.last');
  const [maxPerDomain, setMax] = useState('');
  const [includeNotReady, setInc] = useState(false);
  const [plan, setPlan] = useState<any>(null);
  const { run, busy } = useAction();
  const identities = text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean).map((l) => {
    const parts = l.split(/[\s,]+/).filter(Boolean);
    return parts.length === 1 ? { localPart: parts[0] } : { firstName: parts[0], lastName: parts.slice(1).join(' ') };
  });
  const body = { identities, pattern, maxPerDomain: maxPerDomain ? Number(maxPerDomain) : undefined, includeNotReady };
  if (!can(me, 'operator')) return null;
  return (
    <div className="card" data-stagger>
      <div className="card-h"><Icon.list /><h3>Bulk allocation across domains</h3><span className="spacer" /><span className="muted small">for large rollouts</span></div>
      <div className="card-b stack">
        <Notice tone="plain">Paste real sender identities. The planner spreads them over domains whose provider can create mailboxes and that have free capacity, emptiest first, skipping addresses that already exist. Domains whose DNS isn't ready are excluded unless you include them. Applying creates one normal batch per domain.</Notice>
        <div className="grid g-2">
          <textarea className="textarea" rows={7} value={text} onChange={(e) => { setText(e.target.value); setPlan(null); }} placeholder={'Anna Lee\nMark Turner\n…'} />
          <div className="stack">
            <Field label="Address format"><select className="select" value={pattern} onChange={(e) => { setPattern(e.target.value); setPlan(null); }}>{ADDRESS_FORMATS.map((f) => <option key={f.value} value={f.value}>{f.value} ({f.example})</option>)}</select></Field>
            <Field label="Max new mailboxes per domain (optional)"><input className="input" type="number" min={1} value={maxPerDomain} onChange={(e) => { setMax(e.target.value); setPlan(null); }} /></Field>
            <label className="check"><input type="checkbox" checked={includeNotReady} onChange={(e) => { setInc(e.target.checked); setPlan(null); }} />Include domains whose DNS is not ready yet</label>
          </div>
        </div>
        <div className="row"><span className="muted small">{identities.length} identities</span><span className="spacer" />
          <button className="btn sm" disabled={busy || !identities.length} onClick={() => run(() => api<any>('/api/provisioning/allocation/plan', { method: 'POST', body })).then((p) => p && setPlan(p))}><Icon.search />Preview plan</button>
          <button className="btn sm primary" disabled={busy || !plan?.summary.allocated} onClick={() => confirm(`Queue ${plan.summary.allocated} mailboxes over ${plan.summary.domainsUsed} domains?`) && run(() => api<any>('/api/provisioning/allocation/apply', { method: 'POST', body: { ...body, confirm: true, label: 'Bulk allocation' } }), (r: any) => `${r.batches.length} batches created`).then((r) => { if (r) { setPlan(null); setText(''); onApplied(); } })}><Icon.rocket />Apply plan</button></div>
        {plan && <>
          <div className="row wrap"><span className="pill ok">{plan.summary.allocated} allocated</span><span className="pill">{plan.summary.domainsUsed} domains</span>{plan.summary.unallocated > 0 && <span className="pill bad">{plan.summary.unallocated} unallocated</span>}<span className="muted small">{plan.summary.freeSlots} free slots available</span></div>
          <div className="card table-wrap" style={{ maxHeight: 260, overflowY: 'auto' }}><table className="t"><thead><tr><th>Domain</th><th>New</th><th>Addresses</th></tr></thead>
            <tbody>{plan.allocation.map((a: any) => <tr key={a.domainId}><td>{a.domain}</td><td>{a.mailboxes.length} / {a.freeBefore}</td><td className="mono small">{a.mailboxes.map((m: any) => m.localPart).join(', ')}</td></tr>)}</tbody></table></div>
          {plan.unallocated.length > 0 && <Notice tone="warn">Not allocated: {plan.unallocated.slice(0, 10).map((u: any) => `${u.identity.firstName ?? u.identity.localPart ?? '?'} (${u.reason})`).join('; ')}{plan.unallocated.length > 10 ? ' …' : ''}</Notice>}
          {plan.excluded.length > 0 && <details className="small"><summary className="muted">{plan.excluded.length} domain(s) excluded</summary>{plan.excluded.slice(0, 50).map((e: any) => <div key={e.domain}>{e.domain}: {e.reason}</div>)}</details>}
        </>}
      </div>
    </div>
  );
}
