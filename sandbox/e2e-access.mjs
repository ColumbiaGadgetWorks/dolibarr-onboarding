// Access requests, phase 1: the setting that keeps it all hidden while off, the
// four tables and two member fields, the Access services catalogue page (new,
// edit, refused input, delete), granting and taking away through the fake
// provisioner (pause, resume, remove, a failure), and the log.
//
//   node e2e-access.mjs
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const stamp = Date.now();
const tick = (...args) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim();
const last = (out) => out.split('\n').pop();
const ac = (...args) => JSON.parse(last(tick('access', ...args)));
const pu = (...args) => last(tick('purchase', ...args));
const step = (name) => console.log(`\n== ${name}`);
const flag = (on) => pu('const', 'ONBOARDING_ACCESS', on ? '1' : '0');

// A staff session in Dolibarr, kept by hand: fetch has no cookie jar.
const jar = {};
function keep(r) {
  for (const c of r.headers.getSetCookie()) {
    const kv = c.split(';')[0];
    const i = kv.indexOf('=');
    jar[kv.slice(0, i)] = kv.slice(i + 1);
  }
}
const cookie = () => Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ');
async function get(path) {
  const r = await fetch(`${DOLI}${path}`, { headers: { cookie: cookie() }, redirect: 'manual' });
  keep(r);
  return { status: r.status, text: await r.text(), location: r.headers.get('location') };
}
async function post(path, form) {
  const r = await fetch(`${DOLI}${path}`, { method: 'POST', headers: { cookie: cookie(), 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(form), redirect: 'manual' });
  keep(r);
  const out = { status: r.status, text: await r.text(), location: r.headers.get('location') };
  if (out.status === 302 && out.location) {
    return get(out.location.replace(/^https?:\/\/[^/]+/, ''));
  }
  return out;
}
const tokenOf = (html) => {
  const m = html.match(/name="token" value="([^"]+)"/);
  assert.ok(m, 'the page has a form token');
  return m[1];
};
const PAGE = '/custom/onboarding/access-services.php';
const LOG = '/custom/onboarding/access-log.php';
// Members, Onboarding and the CGW top menu both list the module's pages.
const MENUS = ['/custom/onboarding/applicants.php?mainmenu=members&leftmenu=onboarding', '/custom/onboarding/home.php?mainmenu=cgw'];
// Submits the catalogue form, with a token from a fresh render of the page.
async function save(fields, id = 0) {
  const token = tokenOf((await get(`${PAGE}?action=edit${id ? `&id=${id}` : ''}`)).text);
  return post(PAGE, { token, action: 'save', id: String(id), mode: 'request', approvals_needed: '1', active: '1', ...fields });
}
async function remove(id) {
  const token = tokenOf((await get(`${PAGE}?action=edit&id=${id}`)).text);
  return post(PAGE, { token, action: 'delete', id: String(id) });
}
const service = (ref) => ac('services').find((s) => s.ref === ref);

try {
  step('log in to Dolibarr as admin');
  const login = await get('/index.php');
  await post('/index.php?mainmenu=home', { token: tokenOf(login.text), actionlogin: 'login', loginfunction: 'loginfunction', username: 'admin', password: 'admin' });
  assert.match((await get('/custom/onboarding/applicants.php')).text, /Onboarding/, 'logged in');

  step('the module made the four tables and the two member fields');
  assert.deepEqual(ac('tables'), { service: true, request: true, grant: true, log: true });
  const fields = ac('fields');
  assert.match(String(fields.github_username), /ONBOARDING_ACCESS/, 'GitHub username: shown only while access requests are on');
  assert.match(String(fields.tailscale_login), /ONBOARDING_ACCESS/, 'Tailscale login: likewise');

  step('off (the default): no menu entry, the pages refuse, nothing is given');
  flag(false);
  for (const where of MENUS) {
    assert.ok(!(await get(where)).text.includes('access-services.php'), `no menu entry on ${where}`);
  }
  assert.match((await get(PAGE)).text, /Access requests are turned off/);
  assert.match((await get(LOG)).text, /Access requests are turned off/);
  const off = ac('grant', '1', 'anything');
  assert.equal(off.ok, false);
  assert.equal(off.message, 'Access requests are turned off.');
  const setup = (await get('/custom/onboarding/admin/setup.php')).text;
  assert.match(setup, /name="ONBOARDING_ACCESS" value="off"/, 'the setup page shows it off');

  step('on: the menu entry and the catalogue page');
  flag(true);
  for (const where of MENUS) {
    assert.ok((await get(where)).text.includes('access-services.php'), `menu entry on ${where}`);
  }
  const page = await get(PAGE);
  assert.equal(page.status, 200);
  assert.match(page.text, /Access services/);

  step('a new service, through the page');
  const ref = `e2e-wiki-${stamp % 100000}`;
  let r = await save({ ref, label: `Wiki ${stamp}`, description: 'The wiki and member apps', targets: `[{"type":"fake","group":"g-${stamp}"}]`, approver_roles: 'security, treasurer', requires: '["membership"]' });
  assert.match(r.text, /Saved\./);
  let s = service(ref);
  assert.ok(s, 'stored');
  assert.equal(s.label, `Wiki ${stamp}`);
  assert.equal(s.mode, 'request');
  assert.deepEqual(JSON.parse(s.targets), [{ type: 'fake', group: `g-${stamp}` }]);
  assert.equal(s.approver_roles, 'security,treasurer');
  assert.deepEqual(JSON.parse(s.requires), ['membership']);
  assert.equal(Number(s.protected), 0);
  assert.equal(Number(s.active), 1);
  assert.ok(r.text.includes(`data-ref="${ref}"`), 'listed on the page');

  step('editing it: changed fields are saved and logged');
  r = await save({ ref, label: `Wiki and apps ${stamp}`, targets: s.targets, approver_roles: 'security', approvals_needed: '2', requires: '["membership", "training:laser"]', protected: '1' }, s.rowid);
  assert.match(r.text, /Saved\./);
  s = service(ref);
  assert.equal(s.label, `Wiki and apps ${stamp}`);
  assert.equal(Number(s.approvals_needed), 2);
  assert.equal(s.approver_roles, 'security');
  assert.equal(Number(s.protected), 1);
  const changed = ac('log').find((l) => l.action === 'service' && Number(l.fk_service) === Number(s.rowid) && l.detail.startsWith('Changed'));
  assert.ok(changed, 'the change is in the log');
  assert.match(changed.detail, /label: Wiki .* → Wiki and apps/);
  assert.match(changed.detail, /approvals_needed: 1 → 2/);
  assert.equal(changed.actor, 'admin');

  step('refused: bad JSON, an unknown type, an admin group, a used id, no approvers');
  const refused = async (fields, text) => {
    const out = await save({ label: 'Refused', ...fields });
    assert.ok(out.text.includes(text), `refused with "${text}"`);
  };
  await refused({ ref: `e2e-bad-${stamp % 100000}`, targets: '[{"type":"fake",' }, 'Targets must be a JSON list');
  await refused({ ref: `e2e-bad-${stamp % 100000}`, targets: '[{"type":"ldap","group":"x"}]' }, 'type must be one of');
  await refused({ ref: `e2e-bad-${stamp % 100000}`, targets: '[{"type":"authentik","group":"cgw-admin"}]', approver_roles: 'security' }, 'cgw-admin is never given through access requests');
  await refused({ ref, targets: '[]', approver_roles: 'security' }, 'Another service already has the id');
  await refused({ ref: `e2e-bad-${stamp % 100000}`, targets: '[]', approver_roles: '' }, 'needs approver roles');
  await refused({ ref: `e2e-bad-${stamp % 100000}`, targets: '[]', approver_roles: 'security', requires: '["paid"]' }, 'each entry is membership, role:');
  assert.equal(service(`e2e-bad-${stamp % 100000}`), undefined, 'nothing stored');

  step('a service nobody has used can be deleted');
  const spare = `e2e-spare-${stamp % 100000}`;
  await save({ ref: spare, label: 'Spare', targets: '[]', mode: 'auto', approvals_needed: '0' });
  const spareId = service(spare).rowid;
  r = await remove(spareId);
  assert.match(r.text, /Deleted\./);
  assert.equal(service(spare), undefined);
  assert.ok(ac('log').some((l) => l.action === 'service' && l.detail === `Deleted ${spare}: Spare`), 'and it is logged');

  step('the fake provisioner gives the service, once');
  const email = `access-${stamp}@example.org`;
  const member = pu('member', email, `ACC${stamp % 100000}`, 'Ada', `Access${stamp}`);
  const target = `fake:g-${stamp}`;
  let g = ac('grant', member, ref);
  assert.equal(g.ok, true, g.message);
  assert.equal(g.results[target], 'grant');
  assert.equal(ac('fake')[`g-${stamp}`][email], 'present');
  let grants = ac('grants', member);
  assert.equal(grants.length, 1);
  assert.equal(grants[0].status, 'active');
  assert.equal(grants[0].target, target);
  assert.equal(grants[0].external_id, `fake-${member}`);
  g = ac('grant', member, ref);
  assert.equal(g.ok, true, 'giving again is fine');
  assert.equal(ac('grants', member).length, 1, 'and still one row');

  step('paused, given back (resume), then removed');
  g = ac('revoke', member, ref, 'pause', 'lapse');
  assert.equal(g.results[target], 'pause');
  grants = ac('grants', member);
  assert.equal(grants[0].status, 'paused');
  assert.equal(grants[0].pause_reason, 'lapse');
  assert.ok(grants[0].paused_at);
  assert.equal(ac('fake')[`g-${stamp}`][email], 'paused');
  assert.equal(ac('revoke', member, ref, 'pause').results[target], 'nothing to take away', 'pausing twice does nothing');
  g = ac('grant', member, ref);
  assert.equal(g.results[target], 'resume');
  grants = ac('grants', member);
  assert.equal(grants[0].status, 'active');
  assert.equal(grants[0].pause_reason, null);
  g = ac('revoke', member, ref, 'remove');
  assert.equal(g.results[target], 'revoke');
  assert.equal(ac('grants', member)[0].status, 'revoked');
  assert.equal(ac('fake')[`g-${stamp}`][email], undefined, 'gone from the fake group');

  step('a failure is kept on the grant and logged; a service in use cannot be deleted');
  const flaky = `e2e-flaky-${stamp % 100000}`;
  await save({ ref: flaky, label: 'Flaky', targets: `[{"type":"fake","group":"f-${stamp}","fail":"retryable"}]`, approver_roles: 'security' });
  g = ac('grant', member, flaky);
  assert.equal(g.ok, false);
  assert.match(g.results[`fake:f-${stamp}`], /^error: Fake: try again later/);
  const failed = ac('grants', member).find((x) => x.service_ref === flaky);
  assert.equal(failed.status, 'error');
  assert.equal(Number(failed.attempts), 1);
  assert.equal(failed.last_error, 'Fake: try again later');
  ac('grant', member, flaky);
  assert.equal(Number(ac('grants', member).find((x) => x.service_ref === flaky).attempts), 2, 'each try counts');
  r = await remove(service(ref).rowid);
  assert.match(r.text, /has been given to someone, so it is kept/);
  assert.ok(service(ref), 'still there');

  step('a service not in use is not given');
  const sFlaky = service(flaky);
  await save({ ref: flaky, label: 'Flaky', targets: sFlaky.targets, approver_roles: 'security', active: '' }, sFlaky.rowid);
  assert.equal(Number(service(flaky).active), 0);
  assert.match(ac('grant', member, flaky).message, /is not in use/);

  step('the log has every step for the member, newest first');
  const log = ac('log', member);
  assert.deepEqual(log.map((l) => l.action).reverse(), ['grant', 'grant', 'pause', 'resume', 'revoke', 'error', 'error']);
  assert.ok(log.every((l) => l.actor === 'admin'));
  assert.match(log.find((l) => l.action === 'pause').detail, /paused in g-.* \(lapse\)/);
  assert.match(log.find((l) => l.action === 'error').detail, /\(will try again\)$/);

  step('the log page shows them');
  const logPage = await get(`${LOG}?member=${member}`);
  assert.equal(logPage.status, 200);
  assert.match(logPage.text, /Access log/);
  assert.ok(logPage.text.includes(`Access${stamp}`), 'the member');
  assert.match(logPage.text, /paused in g-/);
  const byService = await get(`${LOG}?service=${service(ref).rowid}&what=service`);
  assert.match(byService.text, /Changed e2e-wiki-/);
  assert.ok(!byService.text.includes('paused in g-'), 'filtered to catalogue changes');
  assert.doesNotMatch(logPage.text + byService.text, /Fatal error|<b>Warning<\/b>|Deprecated<\/b>/);

  console.log('\nAll access request checks passed');
} finally {
  flag(false);
}
