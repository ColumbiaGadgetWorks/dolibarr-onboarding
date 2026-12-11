// Member votes on Discord: with a voting channel set, each voter Discord can reach
// gets one private thread for the vote (notice, then ballot), fills the ballot in on
// screens the website draws from api.php?action=discordballot, and casts it with
// discorddecide; the officers get the vote's steps as buttons in the approvals
// channel; a real vote is posted in the voting channel, a practice vote is not.
// The website is played by the fake at /api/discord/notify.
//
//   node e2e-vote-discord.mjs   (after e2e.mjs; it turns Discord off again at the end)
import { composeExec } from './lib.mjs';
import assert from 'node:assert/strict';

const DOLI = process.env.DOLI_URL || 'http://localhost:8080';
const MAIL = process.env.MAIL_URL || 'http://localhost:8025';
const MOCK = process.env.MOCK_URL || 'http://localhost:8090';
const KEY = process.env.ONBOARDING_API_KEY || 'sandbox-key-sandbox-key-sandbox-key';
const ts = Date.now();
const CHANNEL = '123456789012345678';
const VCHANNEL = '123456789012345699';
const SEC_ID = '611111111111111111';
const PRES_ID = '622222222222222222';
const VIC_ID = '633333333333333333';

const tick = (...args) => composeExec(['-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8' }).trim().split('\n').pop();
const pu = (...args) => tick('purchase', ...args);
const dc = (...args) => tick('discord', ...args);
const vote = (...args) => tick('vote', ...args);
const setConst = (k, v) => pu('const', k, v);
const sql = (q) => composeExec(['db', 'mariadb', '-udolidbuser', '-pdolidbpass', 'dolidb', '-N', '-e', q], { encoding: 'utf8' }).trim();
const step = (name) => console.log(`\n== ${name}`);

async function api(action, body = {}) {
  const r = await fetch(`${DOLI}/custom/onboarding/public/api.php?action=${action}`, { method: 'POST', headers: { 'content-type': 'application/json', 'X-Onboarding-Key': KEY }, body: JSON.stringify(body) });
  const text = await r.text();
  try { return { status: r.status, ...JSON.parse(text) }; } catch { throw new Error(`${action}: HTTP ${r.status}, not JSON: ${text.slice(0, 600)}`); }
}
const control = async (body) => (await fetch(`${MOCK}/control/discord`, body ? { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) } : {})).json();
const calls = async (type) => (await control()).calls.filter((c) => !type || c.type === type);
const decide = (token, user, action, values = []) => api('discorddecide', { token, user, action, reason: '', values });
const lastAsk = async (user, channel, title) => {
  const a = (await calls('ask')).filter((c) => c.person.user_id === user && c.channel === channel && (!title || title.test(c.card.title))).at(-1);
  assert.ok(a, `no ask to ${user} in ${channel} matching ${title}`);
  return a;
};
async function subjects(addr) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:${addr}`)}&limit=200`)).json();
  return (r.messages || []).map((m) => m.Subject);
}
const local = (link) => link.replace(/^https?:\/\/[^/]+\/voting\/link\//, `${DOLI}/custom/onboarding/public/vote.php`).replace(/^https?:\/\/[^/]+(?=\/custom\/)/, DOLI);
async function castByLink(link, answer) {
  const html = await (await fetch(local(link))).text();
  const o = [...html.matchAll(/name="q\[(\d+)\]" value="(\d+)"[^>]*> ([^<]+)<\/label>/g)].find((m) => m[3].trim() === answer);
  assert.ok(o, `no answer "${answer}" on the ballot`);
  const [url, query] = local(link).split('?');
  const body = new URLSearchParams(query);
  body.set('do', 'cast');
  body.set('final', '1');
  body.set(`q[${o[1]}]`, o[2]);
  return (await fetch(url, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body })).text();
}

const sec = `dv-sec-${ts}@example.test`;
const pres = `dv-pres-${ts}@example.test`;
const vic = `dv-vic-${ts}@example.test`;
const dir = `dv-dir-${ts}@example.test`; // not on Discord: email only
const websiteWas = dc('const', 'ONBOARDING_WEBSITE_URL');
const n = ts % 100000;

try {
  step('setup: the board, three of them on Discord; Discord and a voting channel on');
  await control({ reset: true });
  sql("DELETE cm FROM llx_categorie_member cm JOIN llx_categorie c ON c.rowid = cm.fk_categorie WHERE LOWER(c.label) IN ('president','secretary','vice-president','treasurer','director')");
  pu('member', sec, `DV${n}-1`, 'Sam', `Sec${ts}`);
  pu('member', pres, `DV${n}-2`, 'Pia', `Pres${ts}`);
  pu('member', vic, `DV${n}-3`, 'Vic', `Vice${ts}`);
  pu('member', dir, `DV${n}-4`, 'Dot', `Dir${ts}`);
  pu('tag', sec, 'secretary');
  pu('tag', pres, 'president');
  pu('tag', vic, 'vice-president');
  pu('tag', dir, 'director');
  assert.equal(dc('set', sec, 'discord_id', SEC_ID), 'ok');
  assert.equal(dc('set', pres, 'discord_id', PRES_ID), 'ok');
  assert.equal(dc('set', vic, 'discord_id', VIC_ID), 'ok');
  setConst('ONBOARDING_WEBSITE_URL', 'http://givebutter:8090');
  setConst('ONBOARDING_DISCORD_CHANNEL', CHANNEL);
  setConst('ONBOARDING_DISCORD_VOTE_CHANNEL', VCHANNEL);
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '');
  setConst('ONBOARDING_DISCORD_ONLY', '');

  step('one Discord account, one member card: a later card with the same ID or handle gets email');
  const dup = `dv-dup-${ts}@example.test`;
  const dup2 = `dv-dup2-${ts}@example.test`;
  pu('member', dup, `DV${n}-5`, 'Vic', `Twin${ts}`);
  pu('member', dup2, `DV${n}-6`, 'Vic', `Triplet${ts}`);
  assert.equal(dc('set', dup, 'discord_id', VIC_ID), 'ok');
  assert.equal(dc('set', vic, 'discord_handle', `vic${n}`), 'ok');
  assert.equal(dc('set', dup2, 'discord_handle', `@Vic${n}`), 'ok');
  assert.equal(dc('reach', vic), '1', 'the first card keeps Discord');
  assert.equal(dc('reach', dup), '0', 'same user ID: email only');
  assert.equal(dc('reach', dup2), '0', 'same handle (case and @ ignored): email only');
  // Out of the way: the rest of the test counts voters.
  dc('set', dup, 'discord_id', '');
  dc('set', dup2, 'discord_handle', '');
  dc('set', vic, 'discord_handle', '');
  sql(`UPDATE llx_adherent SET statut = 0 WHERE email IN ('${dup}', '${dup2}')`);

  step('the hidden ONBOARDING_DISCORD_URL goes only to the website host or a sandbox host');
  setConst('ONBOARDING_DISCORD_URL', 'https://attacker.example/api/discord/notify');
  assert.equal(dc('url'), 'http://givebutter:8090/api/discord/notify', 'an outside address is ignored');
  setConst('ONBOARDING_DISCORD_URL', 'http://mock-website:8090/api/discord/notify');
  assert.equal(dc('url'), 'http://mock-website:8090/api/discord/notify', 'a sandbox host (no dot) is used');
  setConst('ONBOARDING_DISCORD_URL', '');
  assert.equal(dc('url'), 'http://givebutter:8090/api/discord/notify');

  step('a practice vote: the officers get its steps as buttons in the approvals channel');
  const id = vote('create', '0.04', `Discord practice ${n}`, 'test');
  assert.ok(Number(id) > 0, `vote made: ${id}`);
  let a = await lastAsk(PRES_ID, CHANNEL, /^Set up the vote/);
  assert.equal(a.thread_name, `Vote: Discord practice ${n}`);
  assert.deepEqual(a.card.buttons.filter((b) => b.action).map((b) => b.action), ['notice']);
  assert.equal(a.card.buttons[0].reason, 1, 'Send notice asks to confirm');
  assert.ok(a.card.buttons.some((b) => b.label === 'Vote panel' && /w=panel/.test(b.url)), 'a link to the panel');
  await lastAsk(SEC_ID, CHANNEL, /^Set up the vote/);
  assert.equal((await lastAsk(VIC_ID, CHANNEL).catch(() => null)), null, 'only the officers');

  step('Send notice from Discord; the next message goes to the same thread with the next steps');
  assert.equal((await decide(a.token, SEC_ID, 'notice')).status, 403, 'only the person asked');
  let d = await decide(a.token, PRES_ID, 'notice');
  assert.equal(d.ok, true, JSON.stringify(d));
  assert.match(d.text, /going out to 4 members/);
  assert.equal(d.keep, true, 'the thread goes on');
  assert.match(d.message_id, /^\d+$/);
  a = await lastAsk(PRES_ID, CHANNEL);
  assert.match(a.card.description, /sent the notice to 4 members/);
  assert.deepEqual(a.card.buttons.filter((b) => b.action).map((b) => b.action), ['open'], 'a practice vote has no reminder step');
  const presThreads = sql(`SELECT DISTINCT thread_id FROM llx_onboarding_discord WHERE kind = 'vstep' AND fk_object = ${id} AND email = '${pres}'`).split('\n');
  assert.equal(presThreads.length, 1, `one thread for the officer: ${presThreads}`);
  assert.ok((await calls('close')).some((c) => c.items.some((i) => i.text === 'Replaced by the newer message below.' && i.keep === 1)), 'the Secretary\'s older card loses its buttons, the thread stays');
  assert.equal((await calls('post')).length, 0, 'a practice vote is not posted in the channel');

  step('the notices go out: a thread each in the voting channel, email for whoever is not on Discord');
  vote('run', '0');
  let v = await lastAsk(VIC_ID, VCHANNEL, /^Notice: /);
  assert.equal(v.card.buttons[0].label, 'Run for a board seat');
  assert.match(v.card.buttons[0].url, /w=run/);
  assert.match(v.card.description, /press Run for a board seat below/);
  assert.ok((await subjects(dir)).some((s) => s.startsWith('Notice: Discord practice')), 'emailed when not on Discord');
  assert.ok((await subjects(vic)).some((s) => s.startsWith('Notice: Discord practice')), 'emailed as well while "Also email" is on');

  step('Open voting needs no date for a practice vote; ballots go to the same threads');
  a = await lastAsk(SEC_ID, CHANNEL);
  d = await decide(a.token, SEC_ID, 'open');
  assert.equal(d.ok, true, JSON.stringify(d));
  assert.match(d.text, /Voting is open\. Ballots are going to 4 members \(on Discord/);
  vote('run', '0');
  const ballot = {};
  for (const [who, uid] of [['pres', PRES_ID], ['sec', SEC_ID], ['vic', VIC_ID]]) {
    ballot[who] = await lastAsk(uid, VCHANNEL, /^Your ballot: /);
    assert.deepEqual(ballot[who].card.buttons.map((b) => b.action), ['ballot']);
  }
  assert.match(ballot.vic.card.description, /nothing about your answers is posted in this thread/);
  const vicThreads = sql(`SELECT DISTINCT thread_id FROM llx_onboarding_discord WHERE kind = 'vote' AND fk_object = ${id} AND email = '${vic}'`).split('\n');
  assert.equal(vicThreads.length, 1, `notice and ballot in one thread: ${vicThreads}`);

  step('the ballot screens: only for the voter, nothing recorded until it is cast');
  assert.equal((await api('discordballot', { token: ballot.pres.token, user: VIC_ID })).status, 403);
  let b = await api('discordballot', { token: ballot.pres.token, user: PRES_ID });
  assert.equal(b.ok, true, JSON.stringify(b));
  assert.equal(b.questions.length, 1);
  assert.match(b.questions[0].title, /Practice question/);
  assert.deepEqual(b.questions[0].options.map((o) => o.value), ['0', '1', '2']);
  assert.deepEqual(b.questions[0].options.map((o) => o.label), ['Yes', 'No', 'Abstain']);
  assert.equal(JSON.parse(vote('show', id)).ballots, 0);

  step('cast on Discord: every question needs an answer; once only');
  d = await decide(ballot.pres.token, PRES_ID, 'cast', ['9']);
  assert.equal(d.ok, false);
  assert.match(d.text, /Answer every question/);
  d = await decide(ballot.pres.token, PRES_ID, 'cast', ['0']);
  assert.equal(d.ok, true, JSON.stringify(d));
  assert.match(d.text, /counted/);
  assert.equal(d.keep, true);
  assert.equal(d.message_id, sql(`SELECT message_id FROM llx_onboarding_discord WHERE token = '${ballot.pres.token}'`), 'the card the website then settles');
  d = await decide(ballot.pres.token, PRES_ID, 'cast', ['1']);
  assert.match(d.text, /^Already settled/);
  b = await api('discordballot', { token: ballot.pres.token, user: PRES_ID });
  assert.equal(b.ok, false, 'no ballot screens after voting');
  assert.equal(JSON.parse(vote('show', id)).ballots, 1);

  step('voting by the email link takes the Vote button off the Discord card');
  const html = await castByLink(vote('link', id, sec, 'ballot'), 'Yes');
  assert.match(html, /Your ballot was counted/);
  const secCard = sql(`SELECT message_id FROM llx_onboarding_discord WHERE token = '${ballot.sec.token}'`);
  assert.ok((await calls('close')).some((c) => c.items.some((i) => i.message_id === secCard && /You voted/.test(i.text) && i.keep === 1)), 'the card says they voted');
  d = await decide(ballot.sec.token, SEC_ID, 'cast', ['0']);
  assert.match(d.text, /^Already settled/, 'no second ballot from Discord');

  step('Close the practice vote from Discord: counted; the cards still open say so');
  a = await lastAsk(SEC_ID, CHANNEL);
  assert.ok(a.card.buttons.some((b) => b.action === 'close'));
  d = await decide(a.token, SEC_ID, 'close');
  assert.match(d.text, /Closed and counted/);
  const r = JSON.parse(vote('show', id));
  assert.equal(r.status, 'closed');
  assert.equal(r.ballots, 2);
  assert.deepEqual(r.questions[0].options.map((o) => o.votes), [2, 0, 0]);
  const vicCard = sql(`SELECT message_id FROM llx_onboarding_discord WHERE token = '${ballot.vic.token}'`);
  assert.ok((await calls('close')).some((c) => c.items.some((i) => i.message_id === vicCard && i.text === 'Voting has closed.')));
  assert.equal((await calls('post')).length, 0, 'still nothing posted for a practice vote');

  step('a real vote: the notice and each bylaw question are posted in the voting channel');
  const type = sql(`SELECT fk_adherent_type FROM llx_adherent WHERE email = '${sec}'`);
  setConst('ONBOARDING_VOTE_TYPES', type);
  for (const e of [sec, pres, vic, dir]) vote('joined', e, '100');
  const rid = vote('create', '20', `Discord annual ${n}`);
  sql(`INSERT INTO llx_onboarding_vote_question (fk_vote, position, kind, title, url, threshold) VALUES (${rid}, 1, 'bylaw', 'Do you approve the dues change?', 'https://github.com/ColumbiaGadgetWorks/bylaws/blob/main/dues.md', 'majority')`);
  a = await lastAsk(SEC_ID, CHANNEL, new RegExp(`Discord annual ${n}`));
  d = await decide(a.token, SEC_ID, 'notice');
  assert.match(d.text, /posted in the voting channel on Discord/, JSON.stringify(d));
  const posts = await calls('post');
  assert.ok(posts.length >= 2 && posts.every((p) => p.channel === VCHANNEL));
  assert.match(posts[0].title, /^Notice: Discord annual/);
  assert.match(posts[0].text, /on Discord \(a private thread in the voting channel\) or by email/);
  const prop = posts.find((p) => /^Proposal: Do you approve the dues change\?/.test(p.title));
  assert.ok(prop, 'the bylaw question is posted');
  assert.equal(prop.thread_name, 'Discuss: Do you approve the dues change?');
  assert.match(prop.text, /majority/);
  a = await lastAsk(SEC_ID, CHANNEL, new RegExp(`Discord annual ${n}`));
  assert.deepEqual(a.card.buttons.filter((b) => b.action).map((b) => b.action), ['discussion', 'open']);
  d = await decide(a.token, SEC_ID, 'open');
  assert.equal(d.ok, false, 'not before the meeting day: the buttons stay');
  assert.match(d.text, /Voting opens during the meeting/);

  step('with "Only these people, for now" set, nothing is posted in the channel');
  await control({ reset: true });
  setConst('ONBOARDING_DISCORD_ONLY', sec);
  vote('meeting', rid, '0');
  a = await lastAsk(SEC_ID, CHANNEL, new RegExp(`Discord annual ${n}`)).catch(() => null);
  const token = a ? a.token : sql(`SELECT token FROM llx_onboarding_discord WHERE kind = 'vstep' AND fk_object = ${rid} AND email = '${sec}' AND status = 'open' ORDER BY rowid DESC LIMIT 1`);
  d = await decide(token, SEC_ID, 'open');
  assert.match(d.text, /Voting is open/, JSON.stringify(d));
  assert.equal((await calls('post')).length, 0);

  step('...and only the people on the list get a Discord ballot; the others are emailed');
  vote('run', '0');
  const asks = (await calls('ask')).filter((c) => c.channel === VCHANNEL);
  assert.ok(asks.some((c) => c.person.user_id === SEC_ID && /^Your ballot: /.test(c.card.title)), 'the Secretary, on the list, gets a ballot on Discord');
  assert.deepEqual(asks.filter((c) => c.person.user_id !== SEC_ID).map((c) => c.person.user_id), [], 'nobody off the list is asked on Discord');
  assert.ok((await subjects(vic)).some((s) => s.startsWith(`Your ballot: Discord annual ${n}`)), 'on Discord but not on the list: an email ballot');

  step('Voter role ID: only voters with the role get a thread in the voting channel, the rest are emailed');
  const ROLE = '644444444444444444';
  await control({ reset: true, roles: { [SEC_ID]: [ROLE] } });
  setConst('ONBOARDING_DISCORD_ONLY', '');
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '0');
  setConst('ONBOARDING_DISCORD_VOTE_ROLE', ROLE);
  const qid = vote('create', '0.04', `Discord role ${n}`, 'test');
  a = await lastAsk(SEC_ID, CHANNEL, new RegExp(`Discord role ${n}`));
  assert.equal(a.require_role, undefined, 'the officers\' steps in the approvals channel need no role');
  d = await decide(a.token, SEC_ID, 'notice');
  assert.equal(d.ok, true, JSON.stringify(d));
  vote('run', '0');
  const roleAsks = (await calls('ask')).filter((c) => c.channel === VCHANNEL && /^Notice: Discord role/.test(c.card.title));
  assert.ok(roleAsks.length >= 2 && roleAsks.every((c) => c.require_role === ROLE), `every voting-channel ask carries the role: ${JSON.stringify(roleAsks.map((c) => c.require_role))}`);
  assert.equal(sql(`SELECT COUNT(*) FROM llx_onboarding_discord WHERE kind = 'vote' AND fk_object = ${qid} AND email = '${sec}'`), '1', 'the Secretary, with the role, has a thread');
  assert.equal(sql(`SELECT COUNT(*) FROM llx_onboarding_discord WHERE kind = 'vote' AND fk_object = ${qid} AND email = '${vic}'`), '0', 'no thread without the role');
  assert.ok((await subjects(vic)).some((s) => s.startsWith(`Notice: Discord role ${n}`)), 'without the role: the notice by email');
  assert.ok(!(await subjects(sec)).some((s) => s.startsWith(`Notice: Discord role ${n}`)), 'with the role and "Also email" 0: Discord only');

  step('"Only these people, for now" and a practice vote: only the board members it lists hear of it');
  await control({ reset: true });
  setConst('ONBOARDING_DISCORD_VOTE_ROLE', '');
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '0');
  setConst('ONBOARDING_DISCORD_ONLY', pres);
  const oid = vote('create', '0.04', `Discord only ${n}`, 'test');
  a = await lastAsk(PRES_ID, CHANNEL, new RegExp(`Discord only ${n}`));
  assert.ok(a, 'the President, on the list, gets the steps in the approvals channel');
  assert.equal((await calls('ask')).filter((c) => c.person.user_id !== PRES_ID).length, 0, 'nobody else is asked on Discord');
  d = await decide(a.token, PRES_ID, 'notice');
  assert.equal(d.ok, true, JSON.stringify(d));
  vote('run', '0');
  assert.ok(await lastAsk(PRES_ID, VCHANNEL, new RegExp(`^Notice: Discord only ${n}`)), 'the President gets the notice in a thread');
  assert.equal((await calls('ask')).filter((c) => c.person.user_id !== PRES_ID).length, 0, 'still nobody else on Discord');
  assert.equal(sql(`SELECT COUNT(*) FROM llx_onboarding_vote_mail WHERE fk_vote = ${oid} AND email <> '${pres}'`), '0', 'the notice goes to nobody else');
  for (const who of [sec, vic, dir]) {
    assert.ok(!(await subjects(who)).some((s) => s.includes(`Discord only ${n}`)), `no email to ${who}`);
  }
  assert.equal((await calls('post')).length, 0, 'nothing posted in the channel');

  console.log('\nall Discord vote checks passed');
} finally {
  sql("DELETE FROM llx_onboarding_vote_mail WHERE fk_vote IN (SELECT rowid FROM llx_onboarding_vote WHERE label LIKE 'Discord %')");
  setConst('ONBOARDING_VOTE_TYPES', '');
  setConst('ONBOARDING_DISCORD_ONLY', '');
  setConst('ONBOARDING_DISCORD_VOTE_CHANNEL', '');
  setConst('ONBOARDING_DISCORD_VOTE_ROLE', '');
  setConst('ONBOARDING_DISCORD_EMAIL_TOO', '');
  setConst('ONBOARDING_DISCORD_CHANNEL', '');
  setConst('ONBOARDING_WEBSITE_URL', websiteWas);
}
