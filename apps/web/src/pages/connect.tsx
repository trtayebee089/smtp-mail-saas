import { Link } from 'react-router-dom';
import { api } from '../api';
import { can, useMe } from '../App';
import { Icon, Notice, Pill, useAction, useToast } from '../ui';

/** How a domain's DNS gets its records: shared by the DNS page drawer and the Add domain dialog. */
export const MODE_LABEL: Record<string, { label: string; tone: string }> = {
  api: { label: 'API', tone: 'ok' }, domain_connect: { label: 'Domain Connect', tone: 'info' }, manual: { label: 'Copy-paste', tone: 'neutral' },
};

export function CopyBtn({ text }: { text: string }) {
  const toast = useToast();
  return <button className="btn sm ghost" title="Copy" onClick={(e) => { e.stopPropagation(); navigator.clipboard?.writeText(text).then(() => toast('ok', 'Copied')).catch(() => toast('bad', 'Copy failed')); }}>Copy</button>;
}

/** The three routes for one domain (API, Domain Connect, copy-paste records), from GET /api/domains/:id/dns/connect. */
export function ConnectPanel({ o, reload }: { o: any; reload: () => void }) {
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
