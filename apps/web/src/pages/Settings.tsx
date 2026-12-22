import { useRef, useState } from 'react';
import { api } from '../api';
import { usePageEnter } from '../anim';
import { can, useMe } from '../App';
import { DnsAccountsCard, ToolAccountsCard } from './accountCards';
import { Field, fmtAgo, Icon, Modal, Notice, Pill, useAction, useQuery, PageHero } from '../ui';

export default function Settings() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const sys = useQuery<any>('/api/system');
  const users = useQuery<any[]>(can(me, 'admin') ? '/api/users' : null);
  const tokens = useQuery<any[]>(can(me, 'admin') ? '/api/api-tokens' : null);
  const [newUser, setNewUser] = useState<any>(null);
  const [newToken, setNewToken] = useState<any>(null);
  const [shownToken, setShownToken] = useState<string | null>(null);
  const { run, busy } = useAction();
  usePageEnter(ref, [!!sys.data]);
  const roles = me.role === 'owner' ? ['viewer', 'operator', 'admin', 'owner'] : ['viewer', 'operator'];

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <PageHero icon={<Icon.gear size={20} />} title="Team and system settings" text="Manage who can sign in, API tokens and the tools this panel is connected to." />
      <div className="grid g-2">
        <div className="card" data-stagger>
          <div className="card-h"><Icon.gear /><h3>System configuration</h3><span className="spacer" /><span className="muted small">read-only · set via environment</span></div>
          <div className="card-b">{sys.data && <dl className="kv">
            <dt>Provisioning</dt><dd>concurrency {sys.data.provisioning.concurrency} · {sys.data.provisioning.ratePerMinute}/min · {sys.data.provisioning.maxAttempts} attempts · async timeout {sys.data.provisioning.asyncTimeoutMinutes} min</dd>
            <dt>Required DNS for Active</dt><dd>{sys.data.requiredDnsChecks.map((c: string) => c.toUpperCase()).join(', ')}</dd>
            <dt>SMTP probe</dt><dd>connect {sys.data.smtp.connectTimeoutMs} ms · auth {sys.data.smtp.authTimeoutMs} ms · {sys.data.smtp.testConcurrency} parallel tests</dd>
            <dt>DNS checks</dt><dd>resolvers {sys.data.dns.resolvers.join(', ')} · every {sys.data.dns.intervalMinutes} min</dd>
            <dt>Test recipients</dt><dd>{sys.data.authorizedTestRecipients} authorized</dd>
          </dl>}</div>
        </div>
        <div className="card" data-stagger>
          <div className="card-h"><Icon.shield /><h3>Security model</h3></div>
          <div className="card-b small stack" style={{ gap: 6 }}>
            <div>• SMTP passwords and provider secrets are encrypted with AES-256-GCM, bound to their row. The encryption keys can be rotated without downtime.</div>
            <div>• Sessions use httpOnly, SameSite=Strict cookies plus a CSRF token on every write.</div>
            <div>• Roles: viewer (read), operator (provision, test, pause), admin (providers, secrets, disable, users), owner (admins).</div>
            <div>• Every sensitive operation is written to the activity log with secrets redacted.</div>
          </div>
        </div>
      </div>

      {can(me, 'admin') && <>
        <div className="card" data-stagger>
          <div className="card-h"><h3>Administrators</h3><span className="spacer" /><button className="btn sm primary" onClick={() => setNewUser({ email: '', name: '', role: 'operator', password: '' })}><Icon.plus />Add user</button></div>
          <div className="table-wrap"><table className="t"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last login</th><th /></tr></thead>
            <tbody>{users.data?.map((u) => (
              <tr key={u.id}><td>{u.name}</td><td className="mono">{u.email}</td><td><span className="tag">{u.role}</span></td><td><Pill value={u.disabled_at ? 'disabled' : 'active'} /></td><td className="muted">{fmtAgo(u.last_login_at)}</td>
                <td>{u.id !== me.id && (me.role === 'owner' || !['admin', 'owner'].includes(u.role)) && <button className="btn sm ghost" onClick={() => run(() => api(`/api/users/${u.id}`, { method: 'PATCH', body: { disabled: !u.disabled_at } }), u.disabled_at ? 'User enabled' : 'User disabled').then(users.reload)}>{u.disabled_at ? 'Enable' : 'Disable'}</button>}</td></tr>
            ))}</tbody></table></div>
        </div>

        <DnsAccountsCard />
        <ToolAccountsCard />

        <div className="card" data-stagger>
          <div className="card-h"><Icon.key /><h3>API tokens (internal campaign tools)</h3><span className="spacer" /><button className="btn sm primary" onClick={() => setNewToken({ name: '', role: 'operator' })}><Icon.plus />Create token</button></div>
          <div className="table-wrap"><table className="t"><thead><tr><th>Name</th><th>Prefix</th><th>Role</th><th>Last used</th><th>Status</th><th /></tr></thead>
            <tbody>{tokens.data?.map((t) => (
              <tr key={t.id}><td>{t.name}</td><td className="mono">{t.token_prefix}…</td><td><span className="tag">{t.role}</span></td><td className="muted">{fmtAgo(t.last_used_at)}</td><td><Pill value={t.revoked_at ? 'disabled' : 'active'} label={t.revoked_at ? 'revoked' : 'active'} /></td>
                <td>{!t.revoked_at && <button className="btn sm danger" onClick={() => confirm(`Revoke ${t.name}?`) && run(() => api(`/api/api-tokens/${t.id}`, { method: 'DELETE' }), 'Token revoked').then(tokens.reload)}>Revoke</button>}</td></tr>
            ))}</tbody></table></div>
          <div className="card-b"><Notice tone="plain">Send tokens as <span className="mono">Authorization: Bearer mi_…</span>. Bearer requests skip CSRF but follow the token's role. Only a SHA-256 hash is stored.</Notice></div>
        </div>
      </>}

      <Modal open={!!newUser} onClose={() => setNewUser(null)} title="Add administrator" footer={<><button className="btn" onClick={() => setNewUser(null)}>Cancel</button><button className="btn primary" disabled={busy} onClick={() => run(() => api('/api/users', { method: 'POST', body: newUser }), 'User created').then((r) => { if (r) { setNewUser(null); users.reload(); } })}>Create</button></>}>
        {newUser && <div className="grid g-2">
          <Field label="Name"><input className="input" value={newUser.name} onChange={(e) => setNewUser({ ...newUser, name: e.target.value })} /></Field>
          <Field label="Email"><input className="input" type="email" value={newUser.email} onChange={(e) => setNewUser({ ...newUser, email: e.target.value })} /></Field>
          <Field label="Role"><select className="select" value={newUser.role} onChange={(e) => setNewUser({ ...newUser, role: e.target.value })}>{roles.map((r) => <option key={r}>{r}</option>)}</select></Field>
          <Field label="Initial password" hint="At least 12 characters"><input className="input" type="password" autoComplete="new-password" value={newUser.password} onChange={(e) => setNewUser({ ...newUser, password: e.target.value })} /></Field>
        </div>}
      </Modal>
      <Modal open={!!newToken} onClose={() => setNewToken(null)} title="Create API token" footer={<><button className="btn" onClick={() => setNewToken(null)}>Cancel</button><button className="btn primary" disabled={busy || !newToken?.name} onClick={() => run(() => api<any>('/api/api-tokens', { method: 'POST', body: newToken })).then((r) => { if (r) { setShownToken(r.token); setNewToken(null); tokens.reload(); } })}>Create</button></>}>
        {newToken && <div className="grid g-2">
          <Field label="Name"><input className="input" value={newToken.name} onChange={(e) => setNewToken({ ...newToken, name: e.target.value })} placeholder="campaign-runner" /></Field>
          <Field label="Role"><select className="select" value={newToken.role} onChange={(e) => setNewToken({ ...newToken, role: e.target.value })}>{(me.role === 'owner' ? ['viewer', 'operator', 'admin'] : ['viewer', 'operator']).map((r) => <option key={r}>{r}</option>)}</select></Field>
        </div>}
      </Modal>
      <Modal open={!!shownToken} onClose={() => setShownToken(null)} title="Token created" footer={<button className="btn primary" onClick={() => setShownToken(null)}>I have stored it</button>}>
        <Notice tone="warn">This token is shown only once. Store it in your secrets manager now.</Notice>
        <code className="code">{shownToken}</code>
        <button className="btn sm" onClick={() => navigator.clipboard?.writeText(shownToken ?? '')}>Copy</button>
      </Modal>
    </div>
  );
}
