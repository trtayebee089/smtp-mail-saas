import { useRef, useState } from 'react';
import { qs, type Paged } from '../api';
import { usePageEnter, useRowsIn } from '../anim';
import { Empty, fmtDate, Pager, useQuery, PageHero, Icon } from '../ui';

export default function Activity() {
  const ref = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLTableSectionElement>(null);
  const [f, setF] = useState({ page: 1, action: '', actor: '' });
  const list = useQuery<Paged<any>>(`/api/audit-logs${qs({ ...f, pageSize: 50 })}`, { poll: 15000 });
  usePageEnter(ref);
  useRowsIn(body, list.data?.page + ':' + f.action + f.actor);
  return (
    <div className="page stack" ref={ref}>
      <PageHero icon={<Icon.list size={20} />} title="Who did what, and when" text="Every sensitive action is recorded here. Passwords and keys are never written to the log." />
      <div className="card" data-stagger>
        <div className="toolbar">
          <select className="select" value={f.action} onChange={(e) => setF({ ...f, action: e.target.value, page: 1 })}>
            <option value="">All actions</option>
            {['auth', 'domain', 'mailbox', 'provisioning', 'provider', 'suppression', 'user', 'api_token'].map((a) => <option key={a} value={a}>{a}.*</option>)}
          </select>
          <input className="input" placeholder="Actor" value={f.actor} onChange={(e) => setF({ ...f, actor: e.target.value, page: 1 })} />
          <span className="spacer" /><span className="muted small">Secrets are redacted before audit entries are written.</span>
        </div>
        <div className="table-wrap"><table className="t"><thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Target</th><th>Details</th><th>IP</th></tr></thead>
          <tbody ref={body}>{list.data?.items.map((l) => (
            <tr key={l.id}><td className="nowrap muted">{fmtDate(l.created_at)}</td><td>{l.actor_label}</td><td><span className="tag mono">{l.action}</span></td>
              <td className="small muted">{l.target_type ? `${l.target_type}${l.target_id ? ` · ${String(l.target_id).slice(0, 8)}` : ''}` : '—'}</td>
              <td className="mono small" style={{ maxWidth: 460, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={JSON.stringify(l.metadata)}>{Object.keys(l.metadata).length ? JSON.stringify(l.metadata) : ''}</td>
              <td className="muted small">{l.ip ?? ''}</td></tr>
          ))}</tbody></table>
          {list.data && !list.data.items.length && <Empty title="No activity yet" />}
        </div>
        {list.data && <Pager page={f.page} pageSize={50} total={list.data.total} onPage={(p) => setF({ ...f, page: p })} />}
      </div>
    </div>
  );
}
