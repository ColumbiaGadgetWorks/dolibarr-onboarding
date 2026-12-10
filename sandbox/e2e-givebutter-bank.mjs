// Givebutter money on the Givebutter bank account: every payment (dues,
// donation, training fee, tab top-up) and its fee entered once as it arrives,
// an entry somebody typed in used instead of a second one, a catch-up after the
// sync was off, and Givebutter's export then only ticking the entries off.
//
//   node e2e-givebutter-bank.mjs   (after e2e.mjs; uses its own bank account and puts the settings back)
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';

const MOCK = process.env.MOCK_URL || 'http://localhost:8090';
const tick = (args, input) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8', input }).trim();
const last = (out) => out.split('\n').pop();
const json = (...args) => JSON.parse(last(tick(args)));
const setConst = (k, v) => tick(['purchase', 'const', k, v]);
const getConst = (k) => last(tick(['gbbank', 'get', k]));
const step = (name) => console.log(`\n== ${name}`);
const pay = async (body) => (await fetch(`${MOCK}/control/pay`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) })).json();
const stamp = Date.now();
const REF = `GB${String(stamp).slice(-8)}`;
const kept = Object.fromEntries(['ONBOARDING_GB_BANK_ACCOUNT', 'ONBOARDING_TRAINING_CAMPAIGN_CODE', 'ONBOARDING_TAB_CAMPAIGN_CODE'].map((k) => [k, getConst(k)]));
const entries = () => json('gbbank', 'entries', REF);
const entry = (id) => entries().find((e) => e.id === Number(id));
// Database ids come back as text; null stays null (no fee line).
const tx = (id) => {
  const r = json('gbbank', 'tx', id);
  if (!r) return r;
  for (const k of ['fk_bank', 'fk_bank_fee']) r[k] = r[k] == null ? null : Number(r[k]);
  return r;
};

try {
  const accountId = Number(last(tick(['gbbank', 'account', REF])).match(/(\d+)$/)[1]);
  setConst('ONBOARDING_GB_BANK_ACCOUNT', REF);
  setConst('ONBOARDING_TRAINING_CAMPAIGN_CODE', 'GBTRAIN');
  setConst('ONBOARDING_TAB_CAMPAIGN_CODE', 'GBTAB');
  // The fake Givebutter lists every payment of the earlier tests: enter those first.
  tick(['sync']);

  step('a member\'s dues: the payment, linked to the member and the subscription, and Givebutter\'s fee');
  const annEmail = `gbb-ann-${stamp}@example.test`;
  tick(['purchase', 'member', annEmail, '', 'Ann', `Butter${stamp}`]);
  const dues = await pay({ email: annEmail, first_name: 'Ann', last_name: `Butter${stamp}`, amount: 53.17, fee: 1.83 });
  assert.match(dues.delivery.status, /applied/);
  let r = tx(dues.transaction.id);
  assert.equal(r.kind, 'dues');
  const duesLine = entry(r.fk_bank);
  assert.equal(duesLine.amount, 53.17);
  assert.equal(duesLine.ref, dues.transaction.id, 'the Givebutter transaction is the entry\'s number');
  assert.match(duesLine.label, new RegExp(`^Dues \\d{4}-\\d{2} Ann Butter${stamp}$`));
  assert.match(duesLine.links, /member/);
  assert.ok(duesLine.sub > 0, 'set on the subscription');
  const feeLine = entry(r.fk_bank_fee);
  assert.equal(feeLine.amount, -1.83);
  assert.equal(feeLine.code, '6300');

  step('a payer who covered the fee: the full amount and no fee line; an unknown payer still counts');
  const covered = await pay({ email: `gbb-nobody-${stamp}@example.test`, amount: 53.29, fee: 1.84, fee_covered: 1.84 });
  assert.match(covered.delivery.status, /unmatched/);
  r = tx(covered.transaction.id);
  assert.equal(entry(r.fk_bank).amount, 53.29);
  assert.equal(r.fk_bank_fee, null);
  assert.equal(entry(r.fk_bank).sub, 0, 'no subscription until someone is matched');

  step('a donation, a training fee and a tab top-up, each on its own accounting account');
  const gift = await pay({ email: `gbb-gift-${stamp}@example.test`, amount: 25.13, fee: 1.03, campaign: 'DONATE', frequency: 'once' });
  assert.match(gift.delivery.status, /ignored: campaign DONATE \(bank: entered \d+, fee \d+\)/);
  const training = await pay({ email: `gbb-trainee-${stamp}@example.test`, amount: 40.21, fee: 1.46, campaign: 'GBTRAIN', frequency: 'once' });
  const topup = await pay({ email: annEmail, amount: 20.07, fee: 0.88, campaign: 'GBTAB', frequency: 'once' });
  for (const [t, code, amount, fee] of [[gift, '4100', 25.13, -1.03], [training, '4300', 40.21, -1.46], [topup, '2500', 20.07, -0.88]]) {
    r = tx(t.transaction.id);
    assert.equal(entry(r.fk_bank).code, code, `${t.transaction.campaign_code} booked to ${code}`);
    assert.equal(entry(r.fk_bank).amount, amount);
    assert.equal(entry(r.fk_bank_fee).amount, fee);
  }

  step('the same payments seen again by webhook and by the hourly sync are not entered twice');
  const count = entries().length;
  await fetch(`${MOCK}/control/resend`, { method: 'POST' });
  tick(['sync']);
  assert.equal(entries().length, count);

  step('an entry somebody typed in is used instead of a second one');
  const typed = Number(last(tick(['gbbank', 'typed', REF, '1', '30', 'Gift typed in by hand'])));
  const handGift = await pay({ email: `gbb-hand-${stamp}@example.test`, amount: 30, campaign: 'DONATE', frequency: 'once', silent: true });
  tick(['sync']);
  r = tx(handGift.transaction.id);
  assert.equal(r.fk_bank, typed);
  assert.equal(r.note, 'matched an entry already there');
  assert.equal(entries().length, count + 1, 'only the typed entry');

  step('while the account is off nothing is entered; the catch-up enters it afterwards');
  setConst('ONBOARDING_GB_BANK_ACCOUNT', '-');
  const missed = await pay({ email: `gbb-missed-${stamp}@example.test`, amount: 15, fee: 0.74, campaign: 'DONATE', frequency: 'once', days_ago: 2 });
  assert.equal(tx(missed.transaction.id), null);
  // An older payment whose entry was uploaded back then: claimed, never entered again.
  const olderTyped = Number(last(tick(['gbbank', 'typed', REF, '9', '12', 'One Time Donation'])));
  const older = await pay({ email: `gbb-older-${stamp}@example.test`, amount: 12, campaign: 'DONATE', frequency: 'once', days_ago: 9, silent: true });
  setConst('ONBOARDING_GB_BANK_ACCOUNT', REF);
  const preview = json('gbbank', 'catchup', '5', 'dry');
  const row = (p, id) => p.rows.find((x) => x.id === id);
  assert.equal(row(preview, missed.transaction.id).what, 'would enter');
  assert.equal(row(preview, older.transaction.id).what, `would match entry ${olderTyped}`);
  assert.equal(row(preview, dues.transaction.id).what, 'already entered');
  assert.equal(tx(missed.transaction.id), null, 'a preview writes nothing');
  const done = json('gbbank', 'catchup', '5');
  assert.match(row(done, missed.transaction.id).what, /^bank: entered \d+, fee \d+$/);
  assert.equal(tx(older.transaction.id).fk_bank, olderTyped);
  assert.equal(row(json('gbbank', 'catchup', '5'), missed.transaction.id).what, 'already entered');

  step('Givebutter\'s export only ticks the entries off');
  const day = new Date().toISOString().slice(0, 10);
  const csv = ['Transaction Date (UTC),Description,Amount,Fee,Fee Covered,Payout',
    `${day},CGW Membership,53.17,1.83,0.00,51.34`,
    `${day},CGW Membership,53.29,1.84,1.84,53.29`,
    `${day},One Time Donation,25.13,1.03,0.00,24.10`,
    `${day},CGW Training Fee,40.21,1.46,0.00,38.75`,
    `${day},Tab top-up,20.07,0.88,0.00,19.19`].join('\n') + '\n';
  const before = entries().length;
  console.log(last(tick(['reconcile', 'upload', String(accountId), 'givebutter.csv'], csv)));
  assert.equal(entries().length, before, 'nothing new entered');
  const lines = json('reconcile', 'lines', String(accountId));
  const ours = [dues, covered, gift, training, topup].flatMap((t) => { const g = tx(t.transaction.id); return [g.fk_bank, g.fk_bank_fee].filter(Boolean); });
  for (const id of ours) {
    assert.equal(Number(lines.find((l) => Number(l.rowid) === Number(id)).rappro), 1, `entry ${id} reconciled`);
  }

  const control = async (what, body) => (await fetch(`${MOCK}/control/${what}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) })).json();

  step('a refund: the payment back out on the same accounting account, once; Givebutter keeps its fee');
  const back = await pay({ email: `gbb-back-${stamp}@example.test`, first_name: 'Rhea', last_name: `Back${stamp}`, amount: 41.37, fee: 1.12, campaign: 'DONATE', frequency: 'once' });
  r = tx(back.transaction.id);
  assert.ok(r.fk_bank > 0 && r.fk_bank_fee > 0, 'the payment and its fee are on the account');
  await control('refund', { id: back.transaction.id });
  tick(['sync']);
  r = tx(back.transaction.id);
  assert.ok(r.fk_bank_refund > 0, 'the refund is entered');
  const refundLine = entry(r.fk_bank_refund);
  assert.equal(refundLine.amount, -41.37);
  assert.equal(refundLine.code, '4100', 'on the donation account, as the payment');
  assert.match(refundLine.label, /^Refund: Donation Rhea/);
  assert.equal(entry(r.fk_bank_fee).amount, -1.12, 'the fee line stays');
  const afterRefund = entries().length;
  tick(['sync']);
  assert.equal(entries().length, afterRefund, 'the refund is not entered twice');

  step('a partial refund does not say how much: a person is told, nothing is entered');
  const part = await pay({ email: `gbb-part-${stamp}@example.test`, first_name: 'Pia', last_name: `Part${stamp}`, amount: 22.41, fee: 0.95, campaign: 'DONATE', frequency: 'once' });
  await control('refund', { id: part.transaction.id, partial: true });
  tick(['sync']);
  r = tx(part.transaction.id);
  assert.equal(r.fk_bank_refund, null);
  assert.equal(r.note, 'partial refund: told a person');

  step('the daily Givebutter reconciling: payments, the refund, a payout and typed-in interest ticked off');
  await control('payout', { amount: 87.65 });
  const transfer = Number(last(tick(['gbbank', 'typed', REF, '0', '-87.65', 'Transfer to Central (payout)'])));
  const interest = Number(last(tick(['gbbank', 'typed', REF, '0', '0.37', 'Givebutter wallet interest'])));
  const fed = last(tick(['gbbank', 'feed', REF]));
  console.log(fed);
  assert.match(fed, /^Givebutter: \d+ transactions and [1-9]\d* payouts read, [1-9]\d* entries reconciled/);
  const after = json('reconcile', 'lines', String(accountId));
  const ticked = (id) => Number(after.find((l) => Number(l.rowid) === Number(id)).rappro) === 1;
  const b = tx(back.transaction.id);
  for (const [what, id] of [['refunded payment', b.fk_bank], ['its fee', b.fk_bank_fee], ['the refund', b.fk_bank_refund], ['the payout', transfer], ['the interest', interest]]) {
    assert.ok(ticked(id), `${what} (entry ${id}) reconciled`);
  }
  console.log('\nGivebutter bank entries: all checks passed');
} finally {
  for (const [k, v] of Object.entries(kept)) setConst(k, v);
}
