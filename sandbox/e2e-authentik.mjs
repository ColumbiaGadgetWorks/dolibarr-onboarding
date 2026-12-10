// Access requests, phase 2: the authentik provisioner against the fake authentik
// (mock-authentik.js), the member card's Access tab, the setup page's connection
// check, and the keys' rotate-by dates and reminders.
//
//   node e2e-authentik.mjs
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const AK = process.env.AUTHENTIK_URL || 'http://localhost:8091';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const stamp = Date.now();
const short = stamp % 100000;
const tick = (...args) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim();
const last = (out) => out.split('\n').pop();
const ac = (...args) => JSON.parse(last(tick('access', ...args)));
const pu = (...args) => last(tick('purchase', ...args));
const step = (name) => console.log(`\n== ${name}`);
const konst = (name, value) => pu('const', name, value);

async function ak(body) {
  const r = await fetch(`${AK}/control`, body ? { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) } : {});
  return r.json();
}
const calls = async (re) => (await ak()).calls.filter((c) => re.test(`${c.method} ${c.path}`));
async function mailsTo(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return (r.messages || []).map((m) => m.Subject);
}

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
  const out = { status: r.status, text: await r.text(), location: r.headers.get('location') };
  if (out.status === 302 && out.location) return get(out.location.replace(/^https?:\/\/[^/]+/, ''));
  return out;
}
async function post(path, form) {
  const r = await fetch(`${DOLI}${path}`, { method: 'POST', headers: { cookie: cookie(), 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(form), redirect: 'manual' });
  keep(r);
  const out = { status: r.status, text: await r.text(), location: r.headers.get('location') };
  if (out.status === 302 && out.location) return get(out.location.replace(/^https?:\/\/[^/]+/, ''));
  return out;
}
const tokenOf = (html) => {
  const m = html.match(/name="token" value="([^"]+)"/);
  assert.ok(m, 'the page has a form token');
  return m[1];
};
const decode = (s) => s.replace(/&amp;/g, '&').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>');
const service = (ref) => ac('services').find((s) => s.ref === ref);
function newService(ref, group, extra = {}) {
  const r = ac('save', JSON.stringify({ ref, label: `${ref} ${stamp}`, mode: 'request', approvals_needed: 1, approver_roles: 'security', active: 1, targets: JSON.stringify([{ type: 'authentik', group }]), ...extra }));
  assert.equal(r.ok, true, r.error);
  return r.id;
}
const grantOf = (member, ref) => ac('grants', member).find((g) => g.service_ref === ref);
const MEMBER_PAGE = '/custom/onboarding/member-access.php';

try {
  step('log in to Dolibarr as admin; access requests on, pointed at the fake authentik');
  const login = await get('/index.php');
  await post('/index.php?mainmenu=home', { token: tokenOf(login.text), actionlogin: 'login', loginfunction: 'loginfunction', username: 'admin', password: 'admin' });
  await ak({ reset: true });
  konst('ONBOARDING_ACCESS', '1');
  konst('ONBOARDING_AUTHENTIK_URL', 'http://authentik:9000');
  konst('ONBOARDING_AUTHENTIK_TOKEN', 'sandbox-authentik-token');
  konst('ONBOARDING_AUTHENTIK_GROUPS', '');
  konst('ONBOARDING_AUTHENTIK_INVITE_FLOW', '');

  step('the connection check: who the token is, the groups and the sign-up flow');
  let t = ac('authentiktest');
  assert.equal(t.ok, true, t.lines.join(' '));
  assert.deepEqual(t.lines, ['Connected as svc-dolibarr-access.', 'Group cgw-dolibarr: found.', 'Group cgw-vaultwarden: found.', 'Group cgw-litellm: found.', 'Invitations go to the flow cgw-invite.']);
  const setup = await get('/custom/onboarding/admin/setup.php');
  const href = decode(setup.text.match(/href="([^"]*action=authentiktest[^"]*)"/)[1]);
  const checked = await get(href.replace(/^https?:\/\/[^/]+/, ''));
  assert.match(checked.text, /Connected as svc-dolibarr-access/, 'the setup page button shows the answer');
  assert.match(setup.text, /Keys Dolibarr holds/);
  assert.ok(setup.text.includes('name="rotate_ONBOARDING_AUTHENTIK_TOKEN"'), 'the authentik token has a rotate-by date');
  assert.ok(!setup.text.includes('sandbox-authentik-token'), 'the token is never shown');
  assert.match(setup.text, /name="ONBOARDING_AUTHENTIK_TOKEN" value="" [^>]*placeholder="Saved\./, 'the token field is a secret field');

  step('someone with an authentik account (email in other case): added to the group, once');
  const adaEmail = `ak-ada-${stamp}@example.org`;
  await ak({ users: [{ username: `ada${short}`, email: `AK-Ada-${stamp}@Example.org`, name: 'Ada' }] });
  const ada = pu('member', adaEmail, `AKA${short}`, 'Ada', `Authentik${stamp}`);
  const dolibarrRef = `e2e-ak-doli-${short}`;
  newService(dolibarrRef, 'cgw-dolibarr');
  let g = ac('grant', ada, dolibarrRef);
  assert.equal(g.ok, true, g.message);
  assert.equal(g.results['authentik:cgw-dolibarr'], 'grant');
  assert.deepEqual((await ak()).groups['cgw-dolibarr'], [`ada${short}`]);
  const adaPk = String((await ak()).users.find((u) => u.username === `ada${short}`).pk);
  let row = grantOf(ada, dolibarrRef);
  assert.equal(row.status, 'active');
  assert.equal(row.external_id, adaPk, 'the authentik pk is kept on the grant');
  await ak({ clearCalls: true });
  g = ac('grant', ada, dolibarrRef);
  assert.equal(g.ok, true);
  assert.equal((await calls(/add_user/)).length, 0, 'granting again does not call add_user');
  assert.match(ac('log', ada)[0].detail, /was already in cgw-dolibarr/);
  assert.deepEqual(ac('check', ada, dolibarrRef).results, { 'authentik:cgw-dolibarr': 'present' });

  step('pause takes them out, grant gives it back (resume), remove takes it away');
  g = ac('revoke', ada, dolibarrRef, 'pause', 'lapse');
  assert.equal(g.results['authentik:cgw-dolibarr'], 'pause');
  assert.deepEqual((await ak()).groups['cgw-dolibarr'], []);
  assert.equal(grantOf(ada, dolibarrRef).status, 'paused');
  assert.deepEqual(ac('check', ada, dolibarrRef).results, { 'authentik:cgw-dolibarr': 'absent' });
  g = ac('grant', ada, dolibarrRef);
  assert.equal(g.results['authentik:cgw-dolibarr'], 'resume');
  assert.deepEqual((await ak()).groups['cgw-dolibarr'], [`ada${short}`]);

  step('their email changed in authentik: found again by the stored pk');
  await ak({ edit: { username: `ada${short}`, email: `ada-new-${stamp}@example.org` } });
  assert.deepEqual(ac('check', ada, dolibarrRef).results, { 'authentik:cgw-dolibarr': 'present' });
  g = ac('revoke', ada, dolibarrRef, 'remove');
  assert.equal(g.results['authentik:cgw-dolibarr'], 'revoke');
  assert.equal(grantOf(ada, dolibarrRef).status, 'revoked');
  assert.deepEqual((await ak()).groups['cgw-dolibarr'], []);
  assert.match(ac('log', ada)[0].detail, /took ada\d+ out of cgw-dolibarr/);

  step('members() lists a group by email, for drift');
  await ak({ users: [{ username: `m1${short}`, email: `M1-${stamp}@example.org`, groups: ['cgw-litellm'] }, { username: `m2${short}`, email: '', groups: ['cgw-litellm'] }] });
  assert.deepEqual(ac('prov', 'authentik', 'cgw-litellm', 'members').sort(), [`m1-${stamp}@example.org`, `m2${short}`].sort());

  step('no account: a single-use invitation with the email and group; never logged');
  const bobEmail = `ak-bob-${stamp}@example.org`;
  const bob = pu('member', bobEmail, `AKB${short}`, 'Bob', `Invitee${stamp}`);
  g = ac('grant', bob, dolibarrRef);
  assert.equal(g.ok, true, g.message);
  assert.equal(g.results['authentik:cgw-dolibarr'], 'invite');
  let inv = (await ak()).invitations;
  assert.equal(inv.length, 1);
  assert.equal(inv[0].name.startsWith(`dolibarr-m${bob}-`), true);
  assert.deepEqual(inv[0].fixed_data, { email: bobEmail, cgw_group: 'cgw-dolibarr', name: `Bob Invitee${stamp}` });
  assert.equal(inv[0].single_use, true);
  const days = (Date.parse(inv[0].expires) - Date.now()) / 86400e3;
  assert.ok(days > 6.9 && days < 7.1, `valid 7 days (${days})`);
  assert.equal(inv[0].flow, (await ak()).flows[0].pk, 'to the cgw-invite flow');
  assert.equal(g.links['authentik:cgw-dolibarr'], `http://authentik:9000/if/flow/cgw-invite/?itoken=${inv[0].pk}`);
  assert.equal(grantOf(bob, dolibarrRef).status, 'invited');
  assert.equal(ac('log', bob)[0].action, 'invite');
  assert.ok(!JSON.stringify(ac('log', bob)).includes(inv[0].pk), 'the invitation link is not in the log');
  g = ac('grant', bob, dolibarrRef);
  assert.equal((await ak()).invitations.length, 1, 'granting again reuses the open invitation');
  assert.equal(g.links['authentik:cgw-dolibarr'], `http://authentik:9000/if/flow/cgw-invite/?itoken=${inv[0].pk}`);

  step('a second group while invited: one new invitation carrying both');
  const llmRef = `e2e-ak-llm-${short}`;
  newService(llmRef, 'cgw-litellm');
  g = ac('grant', bob, llmRef);
  assert.equal(g.results['authentik:cgw-litellm'], 'invite');
  inv = (await ak()).invitations;
  assert.equal(inv.length, 2);
  const newest = inv.find((i) => i.fixed_data.cgw_group.includes('cgw-litellm'));
  assert.equal(newest.fixed_data.cgw_group, 'cgw-litellm,cgw-dolibarr');

  step('pausing while invited warns that the invitation still gives the group');
  g = ac('revoke', bob, llmRef, 'pause', 'admin');
  assert.equal(g.ok, true);
  assert.match(ac('log', bob)[0].detail, /has no authentik account; the invitation dolibarr-m\d+-\d+ \(until .*\) would still add them to cgw-litellm/);

  step('after signing up, granting again finds the account');
  await ak({ enroll: { invitation: newest.pk, username: `bob${short}` } });
  g = ac('grant', bob, dolibarrRef);
  assert.equal(g.results['authentik:cgw-dolibarr'], 'grant');
  assert.equal(grantOf(bob, dolibarrRef).status, 'active');
  assert.match(ac('log', bob)[0].detail, /bob\d+ was already in cgw-dolibarr/);

  step('refused before any call: cgw-admin and cgw-board, and groups not on the setting');
  await ak({ clearCalls: true });
  for (const group of ['cgw-admin', 'cgw-board', 'CGW-Board']) {
    for (const op of ['grant', 'revoke']) {
      const r = ac('prov', 'authentik', group, op, ada);
      assert.equal(r.ok, false);
      assert.match(r.message, /is never given or taken away through access requests/);
    }
  }
  konst('ONBOARDING_AUTHENTIK_GROUPS', 'cgw-dolibarr, cgw-board, cgw-admin');
  assert.match(ac('prov', 'authentik', 'cgw-board', 'grant', ada).message, /never given/, 'even when listed on the setting');
  konst('ONBOARDING_AUTHENTIK_GROUPS', '');
  const memberRef = `e2e-ak-member-${short}`;
  newService(memberRef, 'cgw-member');
  g = ac('grant', ada, memberRef);
  assert.equal(g.ok, false);
  assert.match(g.results['authentik:cgw-member'], /cgw-member is not one of the groups Dolibarr may change/);
  assert.equal((await ak()).calls.length, 0, 'authentik was not called');

  step('authentik refusing (403) and failing (503, retryable); a bad token (401)');
  konst('ONBOARDING_AUTHENTIK_GROUPS', 'cgw-dolibarr,cgw-member');
  await ak({ edit: { username: `ada${short}`, email: adaEmail } });
  g = ac('grant', ada, memberRef);
  assert.match(g.results['authentik:cgw-member'], /authentik answered 403: You do not have permission/);
  assert.doesNotMatch(ac('log', ada)[0].detail, /will try again/, 'not retryable');
  konst('ONBOARDING_AUTHENTIK_GROUPS', '');
  await ak({ fail: { status: 503, times: 1 } });
  g = ac('grant', ada, dolibarrRef);
  assert.equal(g.ok, false);
  assert.match(ac('log', ada)[0].detail, /authentik answered 503.*\(will try again\)$/);
  assert.equal(grantOf(ada, dolibarrRef).status, 'error');
  konst('ONBOARDING_AUTHENTIK_TOKEN', 'wrong-token');
  t = ac('authentiktest');
  assert.equal(t.ok, false);
  assert.match(t.lines[0], /authentik answered 401.*the token was refused/);
  assert.ok(!JSON.stringify(t).includes('wrong-token'), 'the token is not repeated');
  konst('ONBOARDING_AUTHENTIK_TOKEN', 'sandbox-authentik-token');
  g = ac('grant', ada, dolibarrRef);
  assert.equal(g.ok, true, 'works again');
  assert.equal(grantOf(ada, dolibarrRef).status, 'active');

  step('the member card Access tab: grant with an invitation link shown once, check');
  const carol = pu('member', `ak-carol-${stamp}@example.org`, `AKC${short}`, 'Carol', `Card${stamp}`);
  let page = await get(`${MEMBER_PAGE}?id=${carol}`);
  assert.equal(page.status, 200);
  assert.ok(page.text.includes(`data-service="${dolibarrRef}"`), 'the service is listed');
  page = await post(`${MEMBER_PAGE}?id=${carol}`, { token: tokenOf(page.text), action: 'grant', service: String(service(dolibarrRef).rowid) });
  const link = page.text.match(/data-invite-link="authentik:cgw-dolibarr"/) && decode(page.text.match(/value="([^"]*itoken=[^"]*)"/)[1]);
  const carolInv = (await ak()).invitations.find((i) => i.fixed_data.email === `ak-carol-${stamp}@example.org`);
  assert.equal(link, `http://authentik:9000/if/flow/cgw-invite/?itoken=${carolInv.pk}`, 'the link is shown');
  assert.match(page.text, /invited/);
  page = await get(`${MEMBER_PAGE}?id=${carol}`);
  assert.ok(!page.text.includes('itoken='), 'and only once');
  page = await post(`${MEMBER_PAGE}?id=${carol}`, { token: tokenOf(page.text), action: 'check', service: String(service(dolibarrRef).rowid) });
  assert.match(page.text, /authentik:cgw-dolibarr: absent/);
  assert.doesNotMatch(page.text, /Fatal error|<b>Warning<\/b>|Deprecated<\/b>/);

  step('the tab is hidden and refused while access requests are off');
  konst('ONBOARDING_ACCESS', '0');
  const card = await get(`/adherents/card.php?rowid=${carol}`);
  assert.ok(!card.text.includes('member-access.php'), 'no Access tab');
  assert.match((await get(`${MEMBER_PAGE}?id=${carol}`)).text, /Access requests are turned off/);
  assert.equal(ac('grant', ada, dolibarrRef).message, 'Access requests are turned off.');
  konst('ONBOARDING_ACCESS', '1');
  assert.ok((await get(`/adherents/card.php?rowid=${carol}`)).text.includes('member-access.php'), 'the Access tab shows when on');

  step('keys: a new key gets a date and a rotate-by a year later');
  konst('ONBOARDING_KEY_DATES', '');
  const owner = `keys-${stamp}@example.org`;
  konst('ONBOARDING_SECURITY_EMAIL', owner);
  let k = ac('keysaved', 'ONBOARDING_AUTHENTIK_TOKEN');
  let r = k.rows.find((x) => x.name === 'ONBOARDING_AUTHENTIK_TOKEN');
  assert.equal(r.held, true);
  assert.ok(r.set > 0);
  assert.ok(r.days >= 364 && r.days <= 366, `a year (${r.days})`);
  assert.equal(k.rows.find((x) => x.name === 'ONBOARDING_GB_API_KEY').rotate, '', 'keys put in before have no date');
  assert.equal(ac('keyrotate', 'ONBOARDING_AUTHENTIK_TOKEN', 'not-a-date'), false);
  assert.equal(ac('keyrotate', 'NOT_A_KEY', '2030-01-01'), false);

  step('the security owner is reminded from 14 days before, once a week');
  assert.equal(ac('remind'), 'key rotation: nothing due');
  const soon = new Date(Date.now() + 10 * 86400e3).toISOString().slice(0, 10);
  assert.equal(ac('keyrotate', 'ONBOARDING_AUTHENTIK_TOKEN', soon), true);
  assert.equal(ac('remind'), 'key rotation: reminded about 1');
  assert.ok((await mailsTo(owner)).some((s) => s.startsWith('Rotate the authentik token by')), 'emailed');
  assert.equal(ac('remind', '1'), 'key rotation: nothing due', 'not again the next day');
  assert.equal(ac('remind', '7'), 'key rotation: reminded about 1', 'again a week later');
  const shown = await get('/custom/onboarding/admin/setup.php');
  assert.ok(shown.text.includes(`name="rotate_ONBOARDING_AUTHENTIK_TOKEN" value="${soon}"`), 'the date on the setup page');
  assert.match(shown.text, /due in \d+ days/);
  ac('keysaved', 'ONBOARDING_AUTHENTIK_TOKEN');
  assert.equal(ac('remind'), 'key rotation: nothing due', 'a new key stops the reminders');
  konst('ONBOARDING_ACCESS', '0');
  assert.equal(ac('remind'), 'key rotation: access requests off');

  console.log('\nAll authentik provisioner checks passed');
} finally {
  konst('ONBOARDING_ACCESS', '0');
  konst('ONBOARDING_AUTHENTIK_GROUPS', '');
}
