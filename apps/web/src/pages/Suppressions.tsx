import { useRef, useState } from 'react';
import { api, qs, type Paged } from '../api';
import { usePageEnter, useRowsIn } from '../anim';
import { can, useMe } from '../App';
import { CsvInput, Empty, Field, fmtDate, Icon, Modal, Notice, Pager, Pill, useAction, useQuery } from '../ui';

export default function Suppressions() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLTableSectionElement>(null);
  const [f, setF] = useState({ page: 1, search: '', reason: '' });
  const list = useQuery<Paged<any>>(`/api/suppressions${qs({ ...f, pageSize: 50 })}`);
  const [adding, setAdding] = useState(false);
  const [text, setText] = useState('');
  const [reason, setReason] = useState('manual');
  const [importing, setImporting] = useState(false);
  const [csv, setCsv] = useState('');
  const { run, busy } = useAction();
  usePageEnter(ref);
  useRowsIn(body, list.data);
  return (
    <div className="page stack" ref={ref}>
      <Notice tone="plain">A recipient who unsubscribed, hard-bounced or complained is never sent another campaign message. The sending engine (Milestone 2) checks this list before every send, and the internal API exposes <span className="mono">POST /api/suppressions/check</span> now.</Notice>
      <div className="card" data-stagger>
        <div className="toolbar">
          <input className="input" style={{ width: 240 }} placeholder="Search email" value={f.search} onChange={(e) => setF({ ...f, search: e.target.value, page: 1 })} />
          <select className="select" value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value, page: 1 })}><option value="">All reasons</option>{['unsubscribe', 'hard_bounce', 'complaint', 'manual'].map((r) => <option key={r}>{r}</option>)}</select>
          <span className="spacer" />
          <a className="btn" href="/api/suppressions/export.csv"><Icon.download />Export</a>
          {can(me, 'operator') && <><button className="btn" onClick={() => setImporting(true)}><Icon.upload />Import</button><button className="btn primary" onClick={() => setAdding(true)}><Icon.plus />Add</button></>}
        </div>
        <div className="table-wrap"><table className="t"><thead><tr><th>Email</th><th>Reason</th><th>Source</th><th>Added</th>{can(me, 'admin') && <th />}</tr></thead>
          <tbody ref={body}>{list.data?.items.map((s) => (
            <tr key={s.id}><td className="mono">{s.email}</td><td><Pill value={s.reason === 'manual' ? 'pending' : 'failed'} label={s.reason.replace('_', ' ')} /></td><td className="muted">{s.source}</td><td className="muted">{fmtDate(s.created_at)}</td>
              {can(me, 'admin') && <td><button className="btn sm ghost" onClick={() => { const j = prompt('Removing a suppression is exceptional and audited. Justification (min 10 chars):'); if (j) run(() => api(`/api/suppressions/${s.id}`, { method: 'DELETE', body: { justification: j } }), 'Removed').then(list.reload); }}>Remove</button></td>}</tr>
          ))}</tbody></table>
          {list.data && !list.data.items.length && <Empty title="Suppression list is empty" />}
        </div>
        {list.data && <Pager page={f.page} pageSize={50} total={list.data.total} onPage={(p) => setF({ ...f, page: p })} />}
      </div>
      <Modal open={adding} onClose={() => setAdding(false)} title="Add suppressions" footer={<><button className="btn" onClick={() => setAdding(false)}>Cancel</button><button className="btn primary" disabled={busy || !text.trim()} onClick={() => run(() => api('/api/suppressions', { method: 'POST', body: { entries: text.split(/[\s,;]+/).filter(Boolean).map((email) => ({ email, reason })) } }), (r: any) => `${r.added} added, ${r.existing} already present, ${r.invalid} invalid`).then((r) => { if (r) { setText(''); setAdding(false); list.reload(); } })}>Add</button></>}>
        <Field label="Reason"><select className="select" value={reason} onChange={(e) => setReason(e.target.value)}>{['manual', 'unsubscribe', 'hard_bounce', 'complaint'].map((r) => <option key={r}>{r}</option>)}</select></Field>
        <Field label="Email addresses" hint="One per line, or comma separated"><textarea className="textarea" rows={8} value={text} onChange={(e) => setText(e.target.value)} /></Field>
      </Modal>
      <Modal open={importing} onClose={() => setImporting(false)} title="Import suppressions" footer={<><button className="btn" onClick={() => setImporting(false)}>Cancel</button><button className="btn primary" disabled={busy || !csv} onClick={() => run(() => api('/api/suppressions/import', { method: 'POST', body: { csv } }), (r: any) => `${r.added} added, ${r.existing} existing, ${r.invalid} invalid`).then((r) => { if (r) { setCsv(''); setImporting(false); list.reload(); } })}>Import</button></>}>
        <Notice>Columns: <span className="mono">email, reason, source</span>. Reason is one of unsubscribe, hard_bounce, complaint or manual.</Notice>
        <CsvInput value={csv} onChange={setCsv} placeholder={'email,reason\nperson@example.com,unsubscribe'} />
      </Modal>
    </div>
  );
}
