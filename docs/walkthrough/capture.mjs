// Drives headless Chrome over CDP and captures each panel scene at 2x pixel density (sharp text).
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const OUT = process.argv[2];
const PW = fs.readFileSync(process.argv[3], 'utf8').trim();
const ONLY = process.argv[4] ? process.argv[4].split(',') : null;
const BASE = 'http://localhost:5180';
const CHROME = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const PROFILE = path.join(path.dirname(OUT), 'chrome-profile');
fs.mkdirSync(OUT, { recursive: true });

const chrome = spawn(CHROME, ['--headless=new', '--remote-debugging-port=9333', `--user-data-dir=${PROFILE}`, '--hide-scrollbars', '--no-first-run', '--disable-extensions', 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let ver;
for (let i = 0; i < 50 && !ver; i++) { await sleep(200); ver = await fetch('http://127.0.0.1:9333/json/list').then((r) => r.json()).catch(() => null); }
const page = ver.find((t) => t.type === 'page');
const ws = new WebSocket(page.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r, { once: true }));
let seq = 0; const pending = new Map();
ws.addEventListener('message', (e) => { const m = JSON.parse(e.data); if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); } });
const send = (method, params = {}) => new Promise((res, rej) => { const id = ++seq; pending.set(id, (m) => m.error ? rej(new Error(method + ': ' + m.error.message)) : res(m.result)); ws.send(JSON.stringify({ id, method, params })); });
const js = async (expr) => { const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true }); if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description ?? 'eval failed'); return r.result.value; };

await send('Page.enable'); await send('Runtime.enable');
await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 736, deviceScaleFactor: 2, mobile: false });
await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: 'dark' }] });

const go = async (p) => { await send('Page.navigate', { url: BASE + p }); await sleep(2800); };
const shot = async (name) => {
  if (ONLY && !ONLY.includes(name)) return;
  const { data } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
  fs.writeFileSync(path.join(OUT, name + '.png'), Buffer.from(data, 'base64'));
  console.log('shot', name);
};
const helpers = `
  window.__click = (text, sel = 'button, a, summary, [role=tab], tr.clickable') => {
    const el = [...document.querySelectorAll(sel)].find((e) => e.textContent.trim().includes(text) && e.offsetParent !== null);
    if (!el) throw new Error('not found: ' + text); el.click(); return true; };
  window.__set = (el, v) => { const proto = el.tagName === 'SELECT' ? HTMLSelectElement.prototype : el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, v); el.dispatchEvent(new Event(el.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true })); };
`;
const h = async () => js(helpers);
const click = async (t, sel) => { await h(); await js(`__click(${JSON.stringify(t)}${sel ? ',' + JSON.stringify(sel) : ''})`); await sleep(1400); };
const scroll = async (y) => { await js(`(document.querySelector('main, .main, .content') || document.scrollingElement).scrollTo(0, ${y}); window.scrollTo(0, ${y})`); await sleep(900); };

// 1. Sign in (email only typed; the password never appears)
await go('/');
await h(); await js(`__set(document.querySelector('input[type=email], input'), 'ui-check@dev.test')`); await sleep(500);
await shot('01-login');
await js(`fetch('/api/auth/login', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ email: 'ui-check@dev.test', password: ${JSON.stringify(PW)} }) }).then((r) => r.status)`);

await go('/'); await shot('02-dashboard'); await scroll(700); await shot('03-dashboard-2');
await go('/golive'); await shot('04-golive'); await scroll(900); await shot('05-golive-2');
await go('/domains'); await shot('06-domains');
await click('Add domain'); await shot('07-add-domain');
await h(); await js(`__set(document.querySelector('.modal input'), 'discord.com')`); await sleep(400);
await js(`[...document.querySelectorAll('.modal button.primary')].pop().click()`); await sleep(9000);
await shot('08-add-domain-detected');
await go('/dns'); await shot('09-dns');
await click('Detect & link all'); await sleep(6000); await shot('10-dns-detect');
await go('/dns'); await click('sandbox-one', 'tr.clickable'); await sleep(2500); await shot('11-dns-drawer');
await go('/mailboxes'); await shot('12-mailboxes');
await click('@', 'tr.clickable'); await sleep(1500); await shot('13-mailbox-detail');
await go('/mailboxes'); await click('Export', 'summary'); await shot('14-export-menu');
await go('/mailboxes'); await click('Send to tool'); await shot('15-send-to-tool');
await go('/provisioning'); await shot('16-provisioning');
await go('/providers'); await shot('17-providers');
await click('Add provider'); await h();
await js(`__set([...document.querySelectorAll('.modal select')].find((s) => [...s.options].some((o) => o.value === 'maildoso')), 'maildoso')`); await sleep(1200);
await shot('18-add-provider-maildoso');
await go('/reputation'); await shot('19-reputation');
await go('/campaigns'); await shot('20-campaigns');
await go('/pilot'); await shot('21-pilot');
await go('/suppressions'); await shot('22-suppressions');
await go('/activity'); await shot('23-activity');
await go('/settings'); await shot('24-settings'); await scroll(1100); await shot('25-settings-2');
await go('/'); await click('Light'); await sleep(800); await shot('26-light');
await click('Dark'); // restore the saved theme

ws.close(); chrome.kill();
console.log('done');
