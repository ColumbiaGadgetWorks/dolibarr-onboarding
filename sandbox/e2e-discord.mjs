// Discord approvals: with an approvals channel set, the people asked to decide a
// purchase request or a held email are asked in Discord too (through the website,
// played here by the fake at /api/discord/notify), and a button press comes back
// through api.php?action=discorddecide. Alerts go to one Alerts thread.
//
//   node e2e-discord.mjs   (after e2e.mjs and e2e-purchase.mjs; it turns Discord off again at the end)
import { execFileSync } from 'node:child_process';
import { deflateSync, crc32 } from 'node:zlib';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const MOCK = process.env.MOCK_URL || 'http://localhost:8090';
const KEY = process.env.ONBOARDING_API_KEY || 'sandbox-key-sandbox-key-sandbox-key';
const ts = Date.now();
const CHANNEL = '123456789012345678';
const TESS_ID = '111111111111111111';
const ROY_ID = '222222222222222222';
const DEE_ID = '333333333333333333';

const tick = (...args) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim();
const pu = (...args) => tick('purchase', ...args).split('\n').pop();
const dc = (...args) => tick('discord', ...args).split('\n').pop();
const setConst = (k, v) => pu('const', k, v);
const step = (name) => console.log(`\n== ${name}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function api(action, body = {}) {
  const url = `${DOLI}/custom/onboarding/public/api.php?action=${action}`;
  const init = { method: 'POST', headers: { 'content-type': 'application/json', 'X-Onboarding-Key': KEY }, body: JSON.stringify(body) };
  let r;
  try {
    r = await fetch(url, init);
  } catch (e) {
    if (e.cause?.code !== 'UND_ERR_SOCKET') throw e;
    r = await fetch(url, init);
  }
  const text = await r.text();
  try { return { status: r.status, ...JSON.parse(text) }; } catch { throw new Error(`${action}: HTTP ${r.status}, not JSON: ${text.slice(0, 600)}`); }
}
const control = async (body) => (await fetch(`${MOCK}/control/discord`, body ? { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) } : {})).json();
const calls = async (type) => (await control()).calls.filter((c) => !type || c.type === type);
const decide = (token, user, action, reason = '') => api('discorddecide', { token, user, action, reason });
async function subjects(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}`)).json();
  return (r.messages || []).map((m) => m.Subject);
}
async function waitFor(fn, what) {
  for (let i = 0; i < 20; i++) {
    const v = await fn();
    if (v) return v;
    await sleep(250);
  }
  throw new Error(`timed out waiting for ${what}`);
}

function png(size = 32) {
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type), data]);
    const out = Buffer.alloc(body.length + 8);
    out.writeUInt32BE(data.length, 0);
    body.copy(out, 4);
    out.writeUInt32BE(crc32(body), body.length + 4);
    return out;
  };
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(size, 0); ihdr.writeUInt32BE(size, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((size * 3 + 1) * size);
  for (let i = 0; i < raw.length; i++) raw[i] = i % (size * 3 + 1) === 0 ? 0 : Math.floor(Math.random() * 256);
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}

const day = (offset) => new Date(Date.now() + offset * 86400e3).toISOString().slice(0, 10);
const tess = `dc-treasurer-${ts}@example.test`; // treasurer, on Discord by user id
const roy = `dc-boss-${ts}@example.test`; // Woodworking boss who files; on Discord by handle
const other = `dc-plain-${ts}@example.test`;
const websiteWas = dc('const', 'ONBOARDING_WEBSITE_URL');

async function file(amount, what) {
  const r = await api('purchase', {
    email: roy, pin: '87', zone: 'Woodworking', kind: 'reimburse', amount, vendor: 'Hardware Store',
    purchase_date: day(-1), description: what, pay_method: 'venmo', pay_handle: '@roy', ack_tax: true, ip: '198.51.100.81',
  });
  assert.equal(r.ok, true, `filed: ${JSON.stringify(r)}`);
  assert.equal((await api('purchasefile', { id: r.id, token: r.token, data: png().toString('base64') })).ok, true);
  assert.equal((await api('purchasefinish', { id: r.id, token: r.token })).ok, true);
  return r.id;
}
const askFor = async (id, userId) => waitFor(async () => (await calls('ask')).find((c) => c.card.url.includes(`p=${id}&`) && c.person.user_id === userId), `ask for request ${id}`);

try {
  step('setup: Discord on, the fake website, two members on Discord');
  await control({ reset: true, users: { 'roy.boss': ROY_ID } });
  pu('member', tess, 'CGW-86', 'Tess', `Disc${ts}`);
  pu('member', roy, 'CGW-87', 'Roy', `Disc${ts}`);
  pu('member', other, 'CGW-88', 'Pat', `Disc${ts}`);
  pu('tag', tess, 'treasurer');
  pu('tag', roy, 'woodworking-boss');
  pu('budget', 'Woodworking', '500');
  assert.equal(dc('set', tess, 'discord_id', TESS_ID), 'ok');
  assert.equal(dc('set', roy, 'discord_handle', '@Roy.Boss'), 'ok');
  setConst('ONBOARDING_WEBSITE_URL', 'http://givebutter:8090');
  setConst('ONBOARDING_DISCORD_CHANNEL', CHANNEL);
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '');

  step('a purchase request asks the treasurer in their own thread, with the receipt; email too');
  const id1 = await file(30, 'Glue for the bench');
  const a1 = await askFor(id1, TESS_ID);
  assert.equal(a1.key, KEY, 'the website key goes along');
  assert.equal(a1.channel, CHANNEL);
  assert.deepEqual(a1.person, { user_id: TESS_ID, username: '' });
  assert.match(a1.token, /^[0-9a-f]{32}$/);
  assert.match(a1.card.title, /^Please decide: PR.* \$30\.00 from Woodworking$/);
  assert.match(a1.card.description, /Glue for the bench/);
  assert.deepEqual(a1.card.buttons.map((b) => b.action), ['approve', 'reject']);
  assert.equal(a1.card.buttons[1].reason, 1, 'reject asks why');
  assert.ok(a1.card.fields.some((f) => f.name === 'You are asked as' && /treasurer/.test(f.value)));
  assert.equal(a1.files.length, 1, 'the receipt is attached');
  assert.equal(a1.files[0].mime, 'image/png');
  assert.equal(Buffer.from(a1.files[0].data, 'base64').subarray(1, 4).toString(), 'PNG');
  assert.ok((await subjects(tess)).some((s) => s.startsWith('Please decide:')), 'emailed as well while "Also email" is on');

  step('only the person asked can press; a wrong token or button is refused');
  assert.equal((await decide(a1.token, ROY_ID, 'approve')).status, 403);
  assert.equal((await decide('ab'.repeat(16), TESS_ID, 'approve')).status, 404);
  assert.equal((await decide(a1.token, TESS_ID, 'always')).status, 400, 'no "always" on a purchase request');
  assert.equal(JSON.parse(pu('show', String(id1))).status, 'pending', 'nothing changed');

  step('Approve on Discord approves it, once, even when pressed twice at the same time');
  const both = await Promise.all([decide(a1.token, TESS_ID, 'approve'), decide(a1.token, TESS_ID, 'approve')]);
  const d1 = both.find((d) => /^Approved/.test(d.text || ''));
  assert.ok(d1, JSON.stringify(both));
  assert.equal(d1.ok, true, JSON.stringify(d1));
  const second = both.find((d) => d !== d1);
  assert.equal(second.ok, true, JSON.stringify(second));
  assert.match(second.text, /^Already (settled|being handled)/, 'the second press does nothing');
  assert.equal(JSON.parse(pu('show', String(id1))).status, 'approved');
  assert.equal((await subjects(roy)).filter((s) => s.endsWith(': approved')).length, 1, 'the member is told once');
  assert.match((await decide(a1.token, TESS_ID, 'approve')).text, /^Already settled/);
  const rows1 = JSON.parse(dc('rows', 'purchase', String(id1)));
  assert.equal(rows1.length, 1);
  assert.equal(rows1[0].status, 'done');

  step('Reject with a reason: the member gets the reason');
  const id2 = await file(25, 'Fancy sandpaper');
  const a2 = await askFor(id2, TESS_ID);
  const d2 = await decide(a2.token, TESS_ID, 'reject', 'We have plenty');
  assert.match(d2.text, /^Rejected/);
  assert.equal(JSON.parse(pu('show', String(id2))).status, 'rejected');
  assert.ok((await subjects(roy)).some((s) => s.endsWith(': not approved')));

  step('"Also email" off: someone reached on Discord is not emailed; approving by email clears the Discord buttons');
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '0');
  const before = (await subjects(tess)).length;
  const id3 = await file(20, 'Wood screws');
  const a3 = await askFor(id3, TESS_ID);
  await sleep(300);
  assert.equal((await subjects(tess)).length, before, 'no email to the treasurer on Discord');
  const link = pu('link', String(id3), tess, 'approve').replace(/^https?:\/\/[^/]+/, DOLI);
  const [base, query] = link.split('?');
  // Open the page, then press its button: a post without the page's token decides nothing.
  setConst('ONBOARDING_PURCHASE_MIN_SECONDS', '0');
  const token = (await (await fetch(link)).text()).match(/name="t" value="([^"]+)"/)?.[1];
  assert.ok(token, 'the page has the approve button');
  const page = await fetch(base, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: `${query}&t=${encodeURIComponent(token)}` });
  assert.equal(page.status, 200);
  assert.equal(JSON.parse(pu('show', String(id3))).status, 'approved');
  const closed = (await calls('close')).flatMap((c) => c.items);
  assert.ok(closed.some((i) => /^Approved/.test(i.text)), `the Discord message is updated: ${JSON.stringify(closed)}`);
  assert.equal((await decide(a3.token, TESS_ID, 'reject')).text.startsWith('Already settled'), true);

  step('a reminder replaces the open question; cancelling closes it');
  const id4 = await file(15, 'Tape');
  const a4 = await askFor(id4, TESS_ID);
  assert.match(pu('resend', String(id4)), /on Discord/);
  const asks4 = (await calls('ask')).filter((c) => c.card.url.includes(`p=${id4}&`));
  assert.equal(asks4.length, 2, 'asked again');
  assert.match(asks4[1].card.title, /^Reminder/);
  assert.notEqual(asks4[1].token, a4.token);
  assert.equal((await decide(a4.token, TESS_ID, 'approve')).text.startsWith('Already settled'), true, 'the old buttons no longer work');
  assert.match(pu('cancel', String(id4)), /cancelled/);
  assert.ok(JSON.parse(dc('rows', 'purchase', String(id4))).every((r) => r.status === 'done'));
  assert.equal(JSON.parse(pu('show', String(id4))).status, 'cancelled');

  step('Discord down: the person is emailed even with "Also email" off');
  await control({ fail: true });
  const before6 = (await subjects(tess)).length;
  await file(10, 'Pencils');
  await waitFor(async () => (await subjects(tess)).length > before6, 'the email');
  await control({ fail: false });

  step('found by Discord handle: the id is kept on the member card');
  tick('purchase', 'untag', roy, 'woodworking-boss');
  pu('tag', roy, 'treasurer');
  pu('tag', other, 'woodworking-boss');
  const r5 = await api('purchase', {
    email: other, pin: '88', zone: 'Woodworking', kind: 'reimburse', amount: 12, vendor: 'Shop',
    purchase_date: day(-1), description: 'Brushes', pay_method: 'venmo', pay_handle: '@pat', ack_tax: true, ip: '198.51.100.82',
  });
  assert.equal(r5.ok, true, JSON.stringify(r5));
  await api('purchasefile', { id: r5.id, token: r5.token, data: png().toString('base64') });
  await api('purchasefinish', { id: r5.id, token: r5.token });
  const a5 = await waitFor(async () => (await calls('ask')).find((c) => c.card.url.includes(`p=${r5.id}&`) && c.person.username === 'Roy.Boss'), 'ask by handle');
  assert.equal(a5.person.user_id, '');
  assert.equal(dc('get', roy), ROY_ID, 'the id Discord found is on the card');
  assert.equal((await decide(a5.token, ROY_ID, 'approve')).ok, true);
  pu('untag', roy, 'treasurer');

  step('a held email asks the approver on Discord, with its attachment; Approve sends it');
  setConst('ONBOARDING_MAILGATE_APPROVER', tess);
  const dee = `dc-dee-${ts}@example.test`;
  assert.equal(tick('mailgate', 'send', dee, `Discord held ${ts}`), 'true');
  const m1 = await waitFor(async () => (await calls('ask')).find((c) => c.card.title.includes(`Discord held ${ts}`)), 'the email approval ask');
  assert.deepEqual(m1.card.buttons.map((b) => b.action), ['approve', 'always', 'reject']);
  assert.deepEqual(m1.files.map((f) => f.name), ['note.txt']);
  assert.match(m1.card.description, /Sent by Dolibarr itself/);
  assert.deepEqual(await subjects(dee), []);
  const md = await decide(m1.token, TESS_ID, 'approve');
  assert.match(md.text, /Approved and sent/);
  assert.deepEqual(await subjects(dee), [`Discord held ${ts}`]);
  setConst('ONBOARDING_MAILGATE_APPROVER', '');

  step('alerts go to one Alerts thread, kept for the next alert');
  setConst('ONBOARDING_ALERT_EMAIL', tess);
  const beforeAlert = (await subjects(tess)).length;
  dc('alert', `dctest${ts}`, 'Website not reaching Dolibarr', 'Check the tunnel.');
  const al = (await calls('alert')).at(-1);
  assert.equal(al.thread_id, '');
  assert.deepEqual(al.people, [{ email: tess, user_id: TESS_ID, username: '' }]);
  assert.match(al.title, /Website not reaching Dolibarr/);
  assert.equal(dc('const', 'ONBOARDING_DISCORD_ALERT_THREAD'), '777000111');
  dc('clear', `dctest${ts}`, 'The website reaches Dolibarr again');
  const cl = (await calls('alert')).at(-1);
  assert.equal(cl.thread_id, '777000111', 'the same thread');
  assert.match(cl.title, /^Fixed/);
  assert.equal((await subjects(tess)).length, beforeAlert, 'no alert emails while Discord takes them and "Also email" is off');

  step('"Send me a test": one question to one person; its buttons change nothing');
  const t1 = JSON.parse(dc('test', tess));
  assert.equal(t1.ok, true, JSON.stringify(t1));
  const ta = (await calls('ask')).at(-1);
  assert.equal(ta.card.title, 'Test from Dolibarr');
  assert.deepEqual(ta.person, { user_id: TESS_ID, username: '' });
  assert.equal(JSON.parse(dc('test', tess)).ok, true, 'a second test');
  const tb = (await calls('ask')).at(-1);
  assert.match((await decide(ta.token, TESS_ID, 'approve')).text, /^Already settled/, 'the first test was replaced');
  assert.match((await decide(tb.token, TESS_ID, 'reject', 'just checking')).text, /^The test worked: you pressed Reject and wrote "just checking"/);
  assert.equal((await decide(tb.token, ROY_ID, 'approve')).status, 403);

  step('"Only these people, for now": everyone else is left to email');
  setConst('ONBOARDING_DISCORD_ONLY', roy);
  const asksBefore = (await calls('ask')).length;
  assert.match(JSON.parse(dc('test', tess)).text, /not in "Only these people/);
  dc('alert', `dconly${ts}`, 'Only Roy', 'Tess is not on the list.');
  assert.equal((await calls('ask')).length, asksBefore, 'Tess is not asked');
  assert.equal((await calls('alert')).at(-1).title, cl.title, 'nor alerted on Discord');
  assert.ok((await subjects(tess)).some((s) => s.includes('Only Roy')), 'she is emailed instead');
  assert.equal(JSON.parse(dc('test', roy)).ok, true, 'Roy, on the list, still is');
  setConst('ONBOARDING_DISCORD_ONLY', '');

  step('a deadline reminder asks on Discord with "Mark complete"; pressing it completes the task');
  const ids = JSON.parse(tick('deadline', 'setup', String(ts)).split('\n').pop());
  const deadl = `treasurer-${ts}@example.test`; // the Dolibarr user's email, on a member card too
  pu('member', deadl, 'CGW-89', 'Dee', `Line${ts}`);
  assert.equal(dc('set', deadl, 'discord_id', DEE_ID), 'ok');
  const taskId = tick('deadline', 'task', JSON.stringify({ project: ids.project, label: `Discord task ${ts}`, description: 'Renew the insurance.', start: 0, due: 10, remind_every: 7, assign: [ids.treasurer] })).split('\n').pop();
  const beforeTask = (await subjects(deadl)).length;
  assert.match(tick('deadlines').split('\n').pop(), /[1-9]\d* reminders/);
  const tk = await waitFor(async () => (await calls('ask')).find((c) => c.card.title.includes(`Discord task ${ts}`)), 'the task ask');
  assert.deepEqual(tk.person, { user_id: DEE_ID, username: '' });
  assert.deepEqual(tk.card.buttons.map((b) => b.action), ['complete']);
  assert.match(tk.card.description, /Renew the insurance/);
  assert.ok(!/https?:\/\//.test(tk.card.description), `the links are buttons, not text: ${tk.card.description}`);
  assert.equal((await subjects(deadl)).length, beforeTask, 'not emailed: on Discord, and "Also email" is off');
  assert.match((await decide(tk.token, DEE_ID, 'complete')).text, /^Marked complete/);
  assert.equal(Number(JSON.parse(tick('deadline', 'show', taskId).split('\n').pop())[0].progress), 100);
  assert.match((await decide(tk.token, DEE_ID, 'complete')).text, /^Already settled/);

  step('the yearly access review asks on Discord, the checklist attached; "done" records it');
  setConst('ONBOARDING_SECURITY_EMAIL', deadl);
  const sentYear = tick('security', 'yearly', '800', 'now').split('\n').pop().match(/^access review: (\d{4}) sent$/);
  assert.ok(sentYear, 'sent');
  const year = sentYear[1];
  const rv = await waitFor(async () => (await calls('ask')).find((c) => c.card.title === `Yearly access review ${year}`), 'the review ask');
  assert.deepEqual(rv.card.buttons.map((b) => b.action), ['done']);
  assert.match(rv.card.description + (rv.files[0] ? Buffer.from(rv.files[0].data, 'base64').toString() : ''), /Dolibarr logins/);
  assert.equal((await decide(rv.token, ROY_ID, 'done')).status, 403, 'only the person asked');
  assert.match((await decide(rv.token, DEE_ID, 'done')).text, /access review is done/);
  assert.match(JSON.parse(tick('security', 'reviews').split('\n').pop())[year].by, /\(Discord\)/);
  setConst('ONBOARDING_SECURITY_EMAIL', '');
} finally {
  setConst('ONBOARDING_SECURITY_EMAIL', '');
  setConst('ONBOARDING_DISCORD_ONLY', '');
  setConst('ONBOARDING_DISCORD_CHANNEL', '');
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '');
  setConst('ONBOARDING_DISCORD_ALERT_THREAD', '');
  setConst('ONBOARDING_MAILGATE_APPROVER', '');
  setConst('ONBOARDING_ALERT_EMAIL', '');
  setConst('ONBOARDING_WEBSITE_URL', websiteWas);
  for (const [who, role] of [[tess, 'treasurer'], [roy, 'woodworking-boss'], [roy, 'treasurer'], [other, 'woodworking-boss']]) {
    try { tick('purchase', 'untag', who, role); } catch { /* not tagged */ }
  }
}

step('Discord off: nothing more goes to the website');
const n = (await calls()).length;
dc('alert', `dcoff${ts}`, 'Discord is off', 'Only email.');
assert.equal((await calls()).length, n);

console.log('\nDISCORD APPROVALS PASSED');
