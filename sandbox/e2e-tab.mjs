// End-to-end test of the member tab against the sandbox stack, after e2e.mjs.
// Plays the part of the website Worker: setting a phone up with an emailed code,
// the starting credit, buying (once, however often the button is sent), stock,
// undo, running out of money, Givebutter top-ups matched and unmatched, and
// forgetting a phone.
//
//   node e2e-tab.mjs
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const GB = process.env.GB_URL || 'http://localhost:8090';
const KEY = process.env.ONBOARDING_API_KEY || 'sandbox-key-sandbox-key-sandbox-key';
const ts = Date.now();

async function api(action, body = {}) {
  const url = `${DOLI}/custom/onboarding/public/api.php?action=${action}`;
  const init = { method: 'POST', headers: { 'content-type': 'application/json', 'X-Onboarding-Key': KEY }, body: JSON.stringify(body) };
  let r;
  try {
    r = await fetch(url, init);
  } catch (e) {
    if (e.cause?.code !== 'UND_ERR_SOCKET') throw e;
    r = await fetch(url, init); // Apache closed an idle connection; send it again
  }
  const text = await r.text();
  let json;
  try { json = JSON.parse(text); } catch { throw new Error(`${action}: HTTP ${r.status}, not JSON: ${text.slice(0, 600)}`); }
  return { status: r.status, ...json };
}
const tick = (...args) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim().split('\n').pop();
const tab = (...args) => tick('tab', ...args);
const money = (s) => Number(s);

async function mails(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return (r.messages || []).map((m) => m.Subject);
}
async function codeFor(addr) {
  for (let i = 0; i < 20; i++) {
    const s = (await mails(addr)).find((x) => x.startsWith('Member tab code: '));
    if (s) return s.slice('Member tab code: '.length);
    await new Promise((r) => setTimeout(r, 250));
  }
  throw new Error(`no code mailed to ${addr}`);
}
async function pay(email, amount, extra = {}) {
  const r = await fetch(`${GB}/control/pay`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ email, amount, frequency: 'once', campaign: CAMPAIGN, first_name: 'Tab', last_name: 'Payer', ...extra }) });
  return r.json();
}
const step = (name) => console.log(`\n== ${name}`);

const CAMPAIGN = `TAB${ts}`;
const WH = `TABWH${String(ts).slice(-6)}`;
const alice = `tab-alice-${ts}@example.test`;
const bob = `tab-bob-${ts}@example.test`;
const stranger = `tab-stranger-${ts}@example.test`;

step('setup: products, stock, settings, members');
console.log(tab('setup', WH, CAMPAIGN));
const soda = tab('product', `SODA${ts}`, 'Soda', '1.25', '1');
const water = tab('product', `WATER${ts}`, 'Water', '0.75', '1');
tab('product', `SECRET${ts}`, 'Not on the tab', '2', '0');
tab('restock', soda, '10');
const sodaSlug = `soda${ts}`;
const aliceId = Number(tick('purchase', 'member', alice, 'CGW-81', 'Alice', `Tab${ts}`));
const bobId = Number(tick('purchase', 'member', bob, 'CGW-82', 'Bob', `Tab${ts}`));
assert.ok(aliceId > 0 && bobId > 0);

step('every active member gets the starting credit once');
console.log(tab('welcome'));
assert.equal(money(tab('balance', String(aliceId))), 5);
assert.match(tab('welcome'), /given to 0 members/);
assert.equal(money(tab('balance', String(aliceId))), 5);

step('an unknown browser is refused');
let r = await api('tabstate', { token: 'f'.repeat(64) });
assert.equal(r.ok, false);
assert.equal(r.error, 'device');
r = await api('tabbuy', { token: 'nonsense', product: sodaSlug, nonce: randomUUID() });
assert.equal(r.error, 'device');

step('a code goes only to an active member; the answer is the same either way');
const unknown = await api('tabcode', { email: stranger, ip: '198.51.100.9' });
assert.equal(unknown.ok, true);
assert.match(unknown.ticket, /^[0-9a-f]{48}$/);
const asked = await api('tabcode', { email: alice.toUpperCase(), ip: '198.51.100.9' });
assert.equal(asked.ok, true);
assert.deepEqual(Object.keys(asked).sort(), Object.keys(unknown).sort());
const code = await codeFor(alice);
assert.match(code, /^\d{6}$/);
assert.equal((await mails(stranger)).length, 0);

step('a wrong code, a fake ticket, then the right code');
const wrong = code === '000000' ? '111111' : '000000';
r = await api('tabverify', { ticket: asked.ticket, code: wrong, label: 'Test phone' });
assert.equal(r.ok, false);
assert.equal(r.error, 'code');
r = await api('tabverify', { ticket: unknown.ticket, code, label: 'Test phone' });
assert.equal(r.error, 'code');
r = await api('tabverify', { ticket: asked.ticket, code: `${code.slice(0, 3)} ${code.slice(3)}`, label: 'iPhone Safari' });
assert.equal(r.ok, true, JSON.stringify(r));
assert.match(r.token, /^[0-9a-f]{64}$/);
assert.equal(r.firstname, 'Alice');
const token = r.token;
r = await api('tabverify', { ticket: asked.ticket, code, label: 'again' });
assert.equal(r.error, 'code', 'a code works once');

step('five wrong tries use a code up');
const asked2 = await api('tabcode', { email: alice });
await new Promise((res) => setTimeout(res, 300));
for (let i = 0; i < 5; i++) await api('tabverify', { ticket: asked2.ticket, code: '999999' === code ? '888888' : '999999' });
const code2 = (await mails(alice)).filter((s) => s.startsWith('Member tab code: ')).map((s) => s.slice(17));
r = await api('tabverify', { ticket: asked2.ticket, code: code2[0] });
assert.equal(r.error, 'code');

step('the product page: name, price, balance');
r = await api('tabstate', { token, product: sodaSlug.toUpperCase() });
assert.equal(r.ok, true);
assert.equal(r.firstname, 'Alice');
assert.equal(r.balance, 5);
assert.equal(r.active, true);
assert.equal(r.product.label, 'Soda');
assert.equal(r.product.price, 1.25);
assert.ok(r.topup_url.includes(CAMPAIGN));
assert.equal(r.devices.length, 1);
assert.equal(r.devices[0].this, true);
assert.equal(r.devices[0].label, 'iPhone Safari');
r = await api('tabstate', { token, product: `secret${ts}` });
assert.equal(r.product, null, 'a product without the tag is not on the tab');
r = await api('tabbuy', { token, product: `secret${ts}`, nonce: randomUUID() });
assert.equal(r.error, 'product');

step('buy: once, however often the same button is sent');
const nonce = randomUUID();
const [b1, b2] = await Promise.all([api('tabbuy', { token, product: sodaSlug, nonce }), api('tabbuy', { token, product: sodaSlug, nonce })]);
assert.equal(b1.ok, true, JSON.stringify(b1));
assert.equal(b2.ok, true, JSON.stringify(b2));
assert.equal(b1.id, b2.id);
assert.equal(money(tab('balance', String(aliceId))), 3.75);
const b3 = await api('tabbuy', { token, product: sodaSlug, nonce });
assert.equal(b3.repeat, true);
assert.equal(b3.balance, 3.75);
assert.equal(Number(tab('stock', soda)), 9, 'one soda out of stock');

step('undo puts the money and the soda back, once');
r = await api('tabstate', { token });
assert.equal(r.history[0].id, b1.id);
assert.equal(r.history[0].undoable, true);
r = await api('tabundo', { token, id: b1.id });
assert.equal(r.ok, true);
assert.equal(r.balance, 5);
r = await api('tabundo', { token, id: b1.id });
assert.equal(r.ok, true);
assert.equal(r.balance, 5);
assert.equal(Number(tab('stock', soda)), 10);
r = await api('tabstate', { token });
assert.equal(r.history.find((h) => h.id === b1.id).undone, true);

step('too late to undo after two minutes');
const late = await api('tabbuy', { token, product: `water${ts}`, nonce: randomUUID(), qty: 2 });
assert.equal(late.amount, 1.5);
assert.equal(late.balance, 3.5);
tab('age', String(late.id), '200');
r = await api('tabundo', { token, id: late.id });
assert.equal(r.error, 'late');

step('not enough money');
r = await api('tabbuy', { token, product: sodaSlug, nonce: randomUUID(), qty: 3 });
assert.equal(r.ok, false);
assert.equal(r.error, 'funds');
assert.equal(r.balance, 3.5);
assert.equal(r.price, 3.75);
assert.equal(money(tab('balance', String(aliceId))), 3.5);

step('a Givebutter top-up, with its webhook sent twice and the sync');
await pay(alice, 20, { fee: 0.9 });
let bal = 0;
for (let i = 0; i < 20 && bal !== 23.5; i++) { bal = money(tab('balance', String(aliceId))); if (bal !== 23.5) await new Promise((res) => setTimeout(res, 250)); }
assert.equal(bal, 23.5);
await fetch(`${GB}/control/resend`, { method: 'POST' });
console.log(tick('sync'));
assert.equal(money(tab('balance', String(aliceId))), 23.5);
assert.ok((await mails(alice)).some((s) => s === 'Added $20.00 to your member tab'));
r = await api('tabbuy', { token, product: sodaSlug, nonce: randomUUID(), qty: 3 });
assert.equal(r.ok, true);
assert.equal(r.balance, 19.75);

step('a top-up from an email on no member card waits for staff');
const otherEmail = `tab-other-${ts}@example.test`;
await pay(otherEmail, 10, { silent: true });
console.log(tick('sync'));
const waiting = JSON.parse(tab('unmatched')).find((u) => u.email === otherEmail);
assert.ok(waiting, 'unmatched top-up listed');
assert.equal(tab('assign', String(waiting.rowid), String(bobId)), 'assigned');
assert.equal(money(tab('balance', String(bobId))), 15, 'starting credit plus the top-up');
assert.equal(tab('assign', String(waiting.rowid), String(aliceId)), 'refused', 'assigned once');

step('a correction by staff');
assert.match(tab('adjust', String(bobId), '-2.5', 'Took a water without tapping'), /Recorded -\$2\.50/);
assert.equal(money(tab('balance', String(bobId))), 12.5);

step('a member who is no longer active keeps their balance but cannot buy or set up a phone');
tab('status', String(aliceId), '0');
r = await api('tabstate', { token });
assert.equal(r.active, false);
assert.equal(r.balance, 19.75);
r = await api('tabbuy', { token, product: sodaSlug, nonce: randomUUID() });
assert.equal(r.error, 'inactive');
const before = (await mails(alice)).length;
await api('tabcode', { email: alice });
await new Promise((res) => setTimeout(res, 500));
assert.equal((await mails(alice)).length, before, 'no code for an inactive member');
tab('status', String(aliceId), '1');

step('codes are limited to five an hour');
const bobBefore = (await mails(bob)).filter((s) => s.startsWith('Member tab code')).length;
for (let i = 0; i < 7; i++) await api('tabcode', { email: bob });
await new Promise((res) => setTimeout(res, 800));
assert.equal((await mails(bob)).filter((s) => s.startsWith('Member tab code')).length - bobBefore, 5);

step('forget this phone');
r = await api('tabforget', { token });
assert.equal(r.ok, true);
r = await api('tabstate', { token });
assert.equal(r.error, 'device');

step('the daily job');
console.log(tab('daily'));

console.log('\nAll member tab checks passed.');
