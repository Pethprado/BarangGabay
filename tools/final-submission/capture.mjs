/** Capture the running, isolated demonstration with Chrome's DevTools protocol.
 * Node 22+; start Chrome headless on port 9223 with a NEW temporary profile.
 * This script logs into actual application accounts; it never fabricates UI.
 */
import fs from 'node:fs/promises';
import path from 'node:path';

const base = process.env.DEMO_URL || 'http://127.0.0.1:8088';
const output = path.resolve('docs/final-submission/screenshots');
const browser = process.env.CHROME_DEBUG_URL || 'http://127.0.0.1:9223';
const configPath = process.argv[2] || 'tools/final-submission/capture-config.json';
const config = JSON.parse(await fs.readFile(configPath, 'utf8'));
await fs.mkdir(output, { recursive: true });
const target = await (await fetch(`${browser}/json/new?about:blank`, { method: 'PUT' })).json();
const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
let seq = 0;
const pending = new Map();
const errors = [];
let documentStatus = null;
ws.onmessage = ({ data }) => {
  const message = JSON.parse(data);
  if (message.id) {
    const pair = pending.get(message.id);
    if (pair) { pending.delete(message.id); clearTimeout(pair.timer); message.error ? pair.reject(new Error(JSON.stringify(message.error))) : pair.resolve(message.result); }
  }
  if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.text);
  if (message.method === 'Network.responseReceived' && message.params.type === 'Document' && message.params.response.url.startsWith(base)) documentStatus = message.params.response.status;
};
function call(method, params = {}) {
  return new Promise((resolve, reject) => {
    const id = ++seq;
    const timer = setTimeout(() => { pending.delete(id); reject(new Error(`Timeout: ${method}`)); }, 30000);
    pending.set(id, { resolve, reject, timer });
    ws.send(JSON.stringify({ id, method, params }));
  });
}
async function js(expression) {
  const result = await call('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
  if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
  return result.result.value;
}
const delay = (ms) => new Promise(resolve => setTimeout(resolve, ms));
async function navigate(route) {
  documentStatus = null;
  await call('Page.navigate', { url: `${base}${route}` });
  for (let i = 0; i < 60; i++) {
    await delay(250);
    try { if (await js('document.readyState === "complete"')) break; } catch {}
  }
  await js('Promise.race([document.fonts.ready,new Promise(r=>setTimeout(r,2500))]).then(()=>true)');
  await delay(650);
  const info = await js('({url:location.href,title:document.title,text:document.body.innerText.slice(0,18000),width:innerWidth,scrollWidth:document.documentElement.scrollWidth,brokenImages:[...document.images].filter(i=>i.src && i.complete && !i.naturalWidth).map(i=>i.src)})');
  return { ...info, status: documentStatus };
}
await call('Page.enable');
await call('Runtime.enable');
await call('Network.enable');
await call('Emulation.setDeviceMetricsOverride', { width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false });
const results = config.append ? JSON.parse(await fs.readFile(path.join(output, '../capture-manifest.json'), 'utf8')).screenshots : [];
async function capture(item) {
  const info = await navigate(item.route);
  if (info.status !== 200) throw new Error(`HTTP ${info.status} at ${item.route}`);
  if (/Fatal error|Uncaught|Route handler not found|Database Connection Error|Something went wrong/i.test(info.text)) throw new Error(`Application error at ${item.route}`);
  if (item.role !== 'public' && new URL(info.url).pathname === '/login') throw new Error(`Unexpected login redirect at ${item.route}`);
  if (item.interaction) { await js(`(async () => { ${item.interaction} })()`); await delay(1500); }
  const image = await call('Page.captureScreenshot', { format: 'jpeg', quality: 88, captureBeyondViewport: false });
  const existing = config.replace ? results.findIndex(result => result.id === item.id) : -1;
  const filename = existing >= 0 ? path.basename(results[existing].file) : `${String(results.length + 1).padStart(2,'0')}-${item.id}.jpg`;
  await fs.writeFile(path.join(output, filename), Buffer.from(image.data, 'base64'));
  const record = { ...item, file: `screenshots/${filename}`, ...info, title: item.title, documentTitle: info.title, text: undefined, capturedAt: new Date().toISOString() };
  if (existing >= 0) results[existing] = record; else results.push(record);
  console.log(`${filename}: ${info.title}; broken images=${info.brokenImages.length}`);
}
try {
  for (const group of config.groups) {
    await call('Network.clearBrowserCookies');
    if (group.account) {
      await navigate(`/login${group.account.entry === 'resident' ? '' : '?as=' + group.account.entry}`);
      await js(`document.querySelector('[name="email"]').value=${JSON.stringify(group.account.email)}; document.querySelector('[name="password"]').value=${JSON.stringify(group.account.password)}; document.querySelector('[data-auth-form]').submit(); true`);
      await delay(1500);
      const url = await js('location.href');
      if (new URL(url).pathname === '/login') throw new Error(`Login failed for ${group.role}`);
    }
    for (const item of group.pages) await capture({ ...item, role: group.role });
  }
  await fs.writeFile(path.join(output, '../capture-manifest.json'), JSON.stringify({ base, viewport: { width: 1440, height: 1000 }, screenshots: results, browserErrors: errors }, null, 2) + '\n');
  console.log(`Saved ${results.length} screenshots.`);
} finally { ws.close(); }
