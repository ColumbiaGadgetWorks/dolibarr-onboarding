// Access requests, phases 3 to 6: a member asks on the request page (a link mailed
// to the email on their card), approvers decide by email link, on Discord or in
// Dolibarr, the grant follows; then the nightly check (dry run, warn, pause,
// resume, remove, the circuit breaker, stale syncs, automatic and role services),
// importing who is already in a group, and retrying a grant that failed.
// Uses the fake provisioner, so it needs no outside system.
//
//   node e2e-access-requests.mjs   (after e2e-discord.mjs; it leaves access requests off)
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const MOCK = process.env.MOCK_URL || 'http://localhost:8090';
const KEY = process.env.ONBOARDING_API_KEY || 'sandbox-key-sandbox-key-sandbox-key';
const stamp = Date.now();
const short = stamp % 100000;
// Unique per run: a Discord id an earlier member already has is not used (shared accounts).
const TOM_ID = `9${String(stamp).padStart(17, '0')}`;
const tick = (...args) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim();
const last = (out) => out.split('\n').pop();
const ac = (...args) => JSON.parse(last(tick('access', ...args.map(String))));
const pu = (...args) => last(tick('purchase', ...args.map(String)));
const dc = (...args) => last(tick('discord', ...args.map(String)));
const konst = (name, value) => pu('const', name, value);
const readConst = (name) => dc('const', name);
const step = (name) => console.log(`\n== ${name}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const PAGE = '/custom/onboarding/public/access.php';

async function mails(addr, re) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return (r.messages || []).filter((m) => !re || re.test(m.Subject));
}
async function mailText(addr, re) {
  for (let i = 0; i < 20; i++) {
    const m = (await mails(addr, re))[0];
    if (m) return (await (await fetch(`${MAIL}/api/v1/message/${m.ID}`)).json()).Text.replace(/\s+/g, ' '); // lines are wrapped
    await sleep(250);
  }
  throw new Error(`no mail to ${addr} matching ${re}`);
}
async function api(action, body = {}) {
  const r = await fetch(`${DOLI}/custom/onboarding/public/api.php?action=${action}`, { method: 'POST', headers: { 'content-type': 'application/json', 'X-Onboarding-Key': KEY }, body: JSON.stringify(body) });
  return { status: r.status, ...(await r.json()) };
}

// Cookies kept by hand (fetch has no jar): the staff session for the admin pages.
const jar = {};
function keep(r) {
  for (const c of r.headers.getSetCookie()) {
    const kv = c.split(';')[0];
    const i = kv.indexOf('=');
    jar[kv.slice(0, i)] = kv.slice(i + 1);
  }
}
const cookie = () => Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ');
const local = (url) => url.replace(/^https?:\/\/[^/]+/, '');
async function get(path, withCookie = true) {
  const r = await fetch(`${DOLI}${local(path)}`, { headers: withCookie ? { cookie: cookie() } : {}, redirect: 'manual' });
  if (withCookie) keep(r);
  const out = { status: r.status, text: await r.text(), location: r.headers.get('location') };
  if ([302, 303].includes(out.status) && out.location) return get(out.location, withCookie);
  return out;
}
async function post(path, form, withCookie = true) {
  const r = await fetch(`${DOLI}${local(path)}`, { method: 'POST', headers: { ...(withCookie ? { cookie: cookie() } : {}), 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(form), redirect: 'manual' });
  if (withCookie) keep(r);
  const out = { status: r.status, text: await r.text(), location: r.headers.get('location') };
  if ([302, 303].includes(out.status) && out.location) return get(out.location, withCookie);
  return out;
}
const decode = (s) => s.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>');
// The hidden fields of the form that holds a marker (a service id, a button value).
function formWith(html, marker) {
  const forms = html.split('<form').slice(1).map((f) => f.split('</form>')[0]);
  const f = forms.find((x) => x.includes(marker));
  assert.ok(f, `a form with ${marker}`);
  const out = {};
  for (const m of f.matchAll(/<input type="hidden" name="([^"]+)" value="([^"]*)"/g)) out[m[1]] = decode(m[2]);
  return out;
}

const service = (ref) => ac('services').find((s) => s.ref === ref);
function newService(ref, extra = {}) {
  const r = ac('save', JSON.stringify({ ref, label: `${ref} ${short}`, mode: 'request', approvals_needed: 1, approver_roles: 'security', requires: '["membership"]', active: 1, targets: JSON.stringify([{ type: 'fake', group: ref }]), ...extra }));
  assert.equal(r.ok, true, r.error);
  return r.id;
}
const statusOf = (member, ref) => ac('grants', member).filter((g) => g.service_ref === ref).map((g) => g.status);
const requestOf = (member, ref) => ac('requests', member).find((r) => r.service_ref === ref);
const nightly = (days = 0, force = '') => ac('nightly', days, force);

const saved = {};
for (const k of ['ONBOARDING_SECURITY_EMAIL', 'ONBOARDING_GB_LAST_SYNC', 'ONBOARDING_PAYPAL_SYNCED_THROUGH', 'ONBOARDING_PURCHASE_MIN_SECONDS', 'ONBOARDING_WEBSITE_URL', 'ONBOARDING_DISCORD_CHANNEL', 'ONBOARDING_DISCORD_EMAIL_TOO', 'ONBOARDING_ACCESS_LIVE', 'ONBOARDING_ACCESS_FAKE']) saved[k] = readConst(k);
const mine = [];

try {
  step('members: Ann asks, Sam and Tom approve (security role), Lee has lapsed');
  const email = (n) => `ar-${n}-${stamp}@example.org`;
  const ann = Number(pu('member', email('ann'), `ARA${short}`, 'Ann', `Asker${stamp}`));
  const sam = Number(pu('member', email('sam'), `ARS${short}`, 'Sam', `Security${stamp}`));
  const tom = Number(pu('member', email('tom'), `ART${short}`, 'Tom', `Second${stamp}`));
  const lee = Number(pu('member', email('lee'), `ARL${short}`, 'Lee', `Lapsed${stamp}`));
  assert.equal(pu('tag', email('sam'), 'security'), '1');
  assert.equal(pu('tag', email('tom'), 'security'), '1');
  ac('datefin', lee, -40);
  konst('ONBOARDING_ACCESS', '1');
  konst('ONBOARDING_ACCESS_LIVE', '0');
  konst('ONBOARDING_SECURITY_EMAIL', email('sam'));
  konst('ONBOARDING_PURCHASE_MIN_SECONDS', '0');
  // The payment syncs count as up to date for the whole test, clock moved forward or not.
  konst('ONBOARDING_GB_LAST_SYNC', '4102444800');
  konst('ONBOARDING_PAYPAL_SYNCED_THROUGH', '4102444800');
  const A = `ara${short}`;
  const B = `arb${short}`;
  mine.push(newService(A), newService(B, { approvals_needed: 2 }));

  step('the request page: the same answer for any email; a link only to a member card');
  let page = await get(PAGE, false);
  assert.match(page.text, /Send me a link/);
  let sent = await post(PAGE, { ...formWith(page.text, 'name="t"'), email: email('ann').toUpperCase() }, false);
  assert.match(sent.text, /If that email is on a member card, a link is on its way/);
  const nobody = `ar-nobody-${stamp}@example.org`;
  sent = await post(PAGE, { ...formWith(page.text, 'name="t"'), email: nobody }, false);
  assert.match(sent.text, /If that email is on a member card, a link is on its way/, 'no hint who is a member');
  const linkMail = await mailText(email('ann'), /Your link to ask for access/);
  const memberLink = linkMail.match(/https?:\/\/\S+public\/access\.php\?m=\S+/)[0];
  assert.equal((await mails(nobody)).length, 0, 'nothing is mailed to an email on no card');
  for (let i = 0; i < 2; i++) assert.equal(ac('link', nobody, '10.9.9.9').ok, true);
  assert.equal(ac('link', nobody, '10.9.9.9').error, 'slow', 'three links a day per email');
  assert.equal((await get(memberLink.replace(/k=[0-9a-f]+/, 'k=00'), false)).status, 403, 'a changed link is refused');

  step('Ann\'s page: what she may ask for; she asks for A');
  page = await get(memberLink, false);
  assert.match(page.text, new RegExp(`data-service="${A}" data-state="can"`));
  const sid = String(service(A).rowid);
  const asked = await post(PAGE, { ...formWith(page.text, `name="service" value="${sid}"`), reason: 'To print parts for the robot club' }, false);
  assert.match(asked.text, /Asked: AR-\d+/);
  assert.match(asked.text, new RegExp(`data-service="${A}" data-state="pending"`));
  const reqA = requestOf(ann, A);
  assert.equal(reqA.status, 'pending');
  assert.equal(ac('submit', ann, A, 'again please').error, 'pending', 'one open request per service');

  step('Tom approves A by the link in his email: opening it decides nothing, the button does');
  const tomMail = await mailText(email('tom'), new RegExp(reqA.ref));
  assert.match(tomMail, /To print parts for the robot club/);
  const approve = tomMail.match(/Approve: (\S+)/)[1];
  const shown = await get(approve, false);
  assert.match(shown.text, /Approve this request\?/);
  assert.equal(requestOf(ann, A).status, 'pending', 'opening the link decided nothing');
  const pressedNoToken = await post(approve, { r: String(reqA.rowid) }, false);
  assert.match(pressedNoToken.text, /Please use the button on this page/, 'a press without the page is not a decision');
  assert.equal(requestOf(ann, A).status, 'pending');
  const done = await post(PAGE, formWith(shown.text, 'name="t"'), false);
  assert.match(done.text, /That was the last approval needed/);
  assert.equal(requestOf(ann, A).status, 'granted');
  assert.deepEqual(statusOf(ann, A), ['active']);
  assert.match(await mailText(email('ann'), new RegExp(`${reqA.ref}: approved`)), /you have it now/);
  page = await get(memberLink, false);
  assert.match(page.text, new RegExp(`data-service="${A}" data-state="have"`));
  assert.equal(ac('log', ann).filter((l) => l.fk_request == reqA.rowid).map((l) => l.action).sort().join(','), 'approve,grant,request');

  step('B needs two approvals; nobody decides their own request; a lapsed member cannot ask');
  let r = ac('submit', ann, B, 'Second service');
  assert.equal(r.ok, true, r.message);
  const reqB = requestOf(ann, B);
  assert.equal(ac('decide', reqB.rowid, email('sam'), 'approve'), 'done');
  assert.equal(ac('decide', reqB.rowid, email('sam'), 'approve'), 'already');
  assert.deepEqual(statusOf(ann, B), [], 'not given after one of two');
  assert.equal(ac('decide', reqB.rowid, email('ann'), 'approve'), 'self');
  assert.equal(ac('decide', reqB.rowid, email('lee'), 'approve'), 'not-approver');
  assert.equal(ac('decide', reqB.rowid, email('tom'), 'approve'), 'approved');
  assert.deepEqual(statusOf(ann, B), ['active']);
  assert.equal(ac('catalogue', lee).find((c) => c.ref === A).state, 'cannot');
  assert.equal(ac('submit', lee, A, 'please').error, 'cannot');
  // Sam asks for A: Sam is not among its approvers, Tom is.
  assert.deepEqual(ac('approvers', A, email('sam')).includes(email('sam')), false);
  r = ac('submit', sam, A, 'For the audit');
  assert.equal(r.ok, true, r.message);
  const reqS = requestOf(sam, A);
  assert.equal(ac('decide', reqS.rowid, email('sam'), 'approve'), 'self');
  assert.equal(ac('decide', reqS.rowid, email('tom'), 'reject', 'Not this month'), 'rejected');
  assert.equal(requestOf(sam, A).status, 'rejected');
  assert.match(await mailText(email('sam'), new RegExp(`${reqS.ref}: not approved`)), /Not this month/);
  assert.equal(ac('decide', reqS.rowid, email('tom'), 'approve'), 'closed', 'decided is decided');

  step('withdraw: the member takes a request back from their page');
  const C = `arc${short}`;
  mine.push(newService(C));
  assert.equal(ac('submit', ann, C, 'maybe').ok, true);
  page = await get(memberLink, false);
  await post(PAGE, formWith(page.text, 'name="do" value="cancel"'), false);
  assert.equal(requestOf(ann, C).status, 'cancelled');

  step('Discord: Tom is asked there, presses Approve, it is given');
  const D = `ard${short}`;
  mine.push(newService(D));
  assert.equal(dc('set', email('tom'), 'discord_id', TOM_ID), 'ok');
  konst('ONBOARDING_WEBSITE_URL', 'http://givebutter:8090');
  konst('ONBOARDING_DISCORD_CHANNEL', '123456789012345678');
  konst('ONBOARDING_DISCORD_EMAIL_TOO', '0');
  assert.equal(ac('submit', ann, D, 'Discord route').ok, true);
  const reqD = requestOf(ann, D);
  let ask;
  for (let i = 0; i < 20 && !ask; i++) {
    const calls = (await (await fetch(`${MOCK}/control/discord`)).json()).calls;
    ask = calls.find((c) => c.type === 'ask' && c.person?.user_id === TOM_ID && c.card?.title?.includes(reqD.ref));
    if (!ask) await sleep(250);
  }
  assert.ok(ask, 'Tom was asked on Discord');
  assert.deepEqual(ask.card.buttons.map((b) => b.action), ['approve', 'reject']);
  assert.equal((await mails(email('tom'), new RegExp(reqD.ref))).length, 0, 'not by email too');
  const pressed = await api('discorddecide', { token: ask.token, user: TOM_ID, action: 'approve' });
  assert.equal(pressed.ok, true, JSON.stringify(pressed));
  assert.match(pressed.text, /last approval needed/);
  assert.deepEqual(statusOf(ann, D), ['active']);
  konst('ONBOARDING_DISCORD_CHANNEL', '');

  step('a grant that fails is retried: approved in Dolibarr by an administrator, the fake down, then up');
  const login = await get('/index.php');
  await post('/index.php?mainmenu=home', { token: login.text.match(/name="token" value="([^"]+)"/)[1], actionlogin: 'login', loginfunction: 'loginfunction', username: 'admin', password: 'admin' });
  const E = `are${short}`;
  const eid = newService(E, { targets: JSON.stringify([{ type: 'fake', group: E, fail: 'retryable' }]) });
  mine.push(eid);
  assert.equal(ac('submit', ann, E, 'Will fail first').ok, true);
  const reqE = requestOf(ann, E);
  let admin = await get('/custom/onboarding/access-requests.php');
  assert.match(admin.text, new RegExp(`data-request="${reqE.ref}" data-status="pending"`));
  admin = await post('/custom/onboarding/access-requests.php', { ...formWith(admin.text, `name="id" value="${reqE.rowid}"`), action: 'approve' });
  assert.match(admin.text, /giving it failed/);
  assert.equal(requestOf(ann, E).status, 'failed');
  assert.deepEqual(statusOf(ann, E), ['error']);
  assert.match(await mailText(email('ann'), new RegExp(`${reqE.ref}: approved, not done yet`)), /An administrator has been told/);
  ac('retry');
  assert.deepEqual(statusOf(ann, E), ['error'], 'still down: still in error');
  assert.equal(ac('save', JSON.stringify({ ...service(E), targets: JSON.stringify([{ type: 'fake', group: E }]) }), eid).ok, true);
  assert.match(ac('retry'), /[1-9]\d* fixed/);
  assert.equal(requestOf(ann, E).status, 'granted');
  assert.deepEqual(statusOf(ann, E), ['active']);
  assert.ok((await mails(email('ann'), new RegExp(`${reqE.ref}: done`))).length === 1);

  step('import: who is already in a group gets a grant row; nothing changes outside');
  const F = `arf${short}`;
  mine.push(newService(F));
  ac('prov', 'fake', F, 'grant', tom);
  const fake = JSON.parse(readConst('ONBOARDING_ACCESS_FAKE'));
  fake[F][`ar-stranger-${stamp}@example.org`] = 'present';
  konst('ONBOARDING_ACCESS_FAKE', JSON.stringify(fake));
  let imp = ac('import');
  assert.ok(imp.added.includes(`${F} fake:${F}: ${email('tom')}`), JSON.stringify(imp));
  assert.ok(imp.unmatched.includes(`fake:${F}: ar-stranger-${stamp}@example.org`));
  assert.deepEqual(statusOf(tom, F), [], 'a preview records nothing');
  ac('import', 'go');
  assert.deepEqual(statusOf(tom, F), ['active']);
  imp = ac('import');
  assert.ok(!imp.added.some((a) => a.startsWith(`${F} `)), 'imported once');

  step('the nightly check, dry run: tells the security owner, changes nothing');
  const lapsed = [lee];
  for (const n of ['lia', 'lou', 'lyn']) {
    const id = Number(pu('member', email(n), `AR${n.toUpperCase()}${short}`, n, `Lapsing${stamp}`));
    assert.equal(ac('grant', id, A).ok, true);
    lapsed.push(id);
  }
  assert.equal(ac('grant', lee, A).ok, true);
  for (const id of lapsed) ac('datefin', id, -40);
  let n = nightly();
  assert.match(n.summary, /^access \(dry run\): .*\b4 warn/, n.summary);
  for (const id of lapsed) assert.deepEqual(statusOf(id, A), ['active'], 'dry run: nothing changed');
  assert.match(await mailText(email('sam'), /Access check \(dry run\)/), new RegExp(`Warn Lee Lapsed${stamp}.*Your membership dues are not paid up`));

  step('live: warned now, paused 3 days later, but more than 3 at once trips the breaker');
  konst('ONBOARDING_ACCESS_LIVE', '1');
  n = nightly();
  assert.match(n.summary, /^access: .*\b4 warn/, n.summary);
  for (const id of lapsed) assert.deepEqual(statusOf(id, A), ['warned']);
  assert.match(await mailText(email('lee'), /will be paused/), /in 3 days/);
  ac('datefin', lapsed[3], 365); // Lyn renews in time
  n = nightly(1);
  assert.match(n.summary, /1 unwarn/);
  assert.deepEqual(statusOf(lapsed[3], A), ['active']);
  ac('datefin', lapsed[3], -40);
  nightly(1); // Lyn lapses again: warned on day 1
  n = nightly(4);
  assert.match(n.summary, /stopped by the limit/, n.summary);
  assert.equal(n.report.stopped !== '', true);
  for (const id of lapsed) assert.deepEqual(statusOf(id, A), ['warned'], 'the breaker paused nobody');
  n = nightly(4, 'force');
  assert.match(n.summary, /4 pause/, n.summary);
  for (const id of lapsed) assert.deepEqual(statusOf(id, A), ['paused']);
  assert.match(await mailText(email('lee'), /is paused/), /comes back by itself/);

  step('renewal brings it back; 90 days paused removes it; an out-of-date sync warns nobody');
  ac('datefin', lee, 365);
  n = nightly(5);
  assert.match(n.summary, /1 resume/, n.summary);
  assert.deepEqual(statusOf(lee, A), ['active']);
  assert.match(await mailText(email('lee'), /is back/), /Thank you for renewing/);
  n = nightly(100, 'force');
  assert.match(n.summary, /3 remove/, n.summary);
  for (const id of lapsed.slice(1)) assert.deepEqual(statusOf(id, A), ['revoked']);
  ac('datefin', lee, -40);
  const gbKey = readConst('ONBOARDING_GB_API_KEY');
  konst('ONBOARDING_GB_API_KEY', gbKey || 'sandbox-gb-key');
  konst('ONBOARDING_GB_LAST_SYNC', '1');
  const plan = ac('plan');
  assert.match(plan.skipped, /Givebutter sync is out of date/);
  assert.ok(!plan.actions.some((a) => a.member === lee && a.do === 'warn'), 'nobody warned on a stale sync');
  konst('ONBOARDING_GB_API_KEY', gbKey);
  konst('ONBOARDING_GB_LAST_SYNC', '4102444800');

  step('automatic and role services: given to whoever qualifies, the role one taken with the role');
  const G = `arg${short}`;
  mine.push(newService(G, { mode: 'role', requires: '["role:security"]', approver_roles: '' }));
  for (let i = 0; i < 20 && !statusOf(tom, G).length; i++) nightly();
  assert.deepEqual(statusOf(tom, G), ['active'], 'Tom holds the role: given');
  assert.equal(pu('untag', email('tom'), 'security'), '1');
  n = nightly();
  assert.deepEqual(statusOf(tom, G), ['revoked'], 'the role went: so did the service');
  const H = `arh${short}`;
  mine.push(newService(H, { mode: 'auto', approver_roles: '' }));
  for (let i = 0; i < 20 && !statusOf(ann, H).length; i++) nightly();
  assert.deepEqual(statusOf(ann, H), ['active'], 'automatic: every paying member');
  assert.deepEqual(statusOf(lee, H), [], 'not a lapsed one');

  step('the services page shows the last night; with access requests off the page is closed');
  const svcPage = await get('/custom/onboarding/access-services.php');
  assert.match(svcPage.text, /Nightly check/);
  assert.match(svcPage.text, /data-report/);
  konst('ONBOARDING_ACCESS', '0');
  assert.equal((await get(PAGE, false)).status, 503);
  assert.match(nightly().summary, /^access: off/);
  console.log('\nAll access request checks passed.');
} finally {
  for (const id of mine) ac('save', JSON.stringify({ ...ac('services').find((s) => Number(s.rowid) === id), active: 0 }), id);
  for (const [k, v] of Object.entries(saved)) konst(k, v);
  konst('ONBOARDING_ACCESS', '0');
}
