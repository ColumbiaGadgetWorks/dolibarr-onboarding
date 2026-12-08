// Venmo emails: the Apps Script's reading of Venmo's emails (on made-up
// emails shaped like Venmo's), then Dolibarr's side: signed reports only,
// payments become Venmo statement lines (matched, entered by the rules, never
// twice), the monthly statement afterwards adds only the fees and what the
// emails missed, and silence is noticed.
//
//   node e2e-venmo.mjs   (after e2e-reconcile.mjs)
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createHmac } from 'node:crypto';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const step = (name) => console.log(`\n== ${name}`);

// ---------------------------------------------------------------- the script
step('the script reads only the organization\'s Venmo payments');
const gs = vm.createContext({});
vm.runInContext(readFileSync(new URL('../google/venmo-email.gs', import.meta.url), 'utf8'), gs);
const parse = (subject, text) => gs.venmoParse(subject, text, 'columbiagadgetworks', '2026-01-02');
const footer = ' For any issues, including the recipient not receiving funds, please contact us at Help Center.';
const soda = parse('Pat Example paid you $1.00', 'Pat Example paid you $1.00 Pat Example paid you $1.00 Pat Example paid you $ 1. 00 \u{1F4B8} to Columbia Gadget Works See transaction Money credited to your Venmo account. Transaction details Date Nov 27, 2026 Transaction ID 1111222233334444555 Sent to @columbiagadgetworks' + footer);
assert.deepEqual(JSON.parse(JSON.stringify(soda)), { payment: { id: '1111222233334444555', date: '2026-11-27', kind: 'in', amount: 1, name: 'Pat Example', note: '\u{1F4B8} to Columbia Gadget Works' } });
const lathe = parse('Sam Sample paid your $1,400.00 request', 'Columbia Gadget Works paid you $1,400.00 Sam Sample paid you $ 1,400. 00 Lathe See transaction Money credited to your Venmo account. Transaction details Date May 1, 2026 Transaction ID 2222333344445555666 Sent to @columbiagadgetworks' + footer);
assert.equal(lathe.payment.amount, 1400);
assert.equal(lathe.payment.note, 'Lathe');
assert.equal(lathe.payment.date, '2026-05-01');
const out = parse('You paid Lee Vendor $25.00', 'You paid Lee Vendor $25.00 You paid Lee Vendor $ 25. 00 Filament See transaction Transaction details Date Sep 3, 2026 Status Completed Transaction ID 3333444455556666777 Payment Method Venmo balance Sent from @columbiagadgetworks' + footer);
assert.equal(out.payment.kind, 'out');
assert.equal(out.payment.amount, -25);
assert.equal(parse('You paid Lee Vendor $1.00', 'You paid Lee Vendor $ 1. 00 Test See transaction Date Sep 13, 2026 Status Completed Transaction ID 4444555566667777888 Payment Method Mastercard v-0000 Sent from @columbiagadgetworks').skip, 'card', 'paid by card: not the Venmo balance');
assert.equal(parse('You paid Columbia Gadget Works $1.00', 'You paid Columbia Gadget Works $ 1. 00 to Columbia Gadget Works See transaction Date Jul 10, 2026 Status Completed Transaction ID 5555666677778888999 Payment Method Venmo balance Sent from @Pat-Personal').skip, 'other', 'a personal payment to the organization');
assert.equal(parse('Pat Example paid you $20.00', 'Pat Example paid you $ 20. 00 Dinner See transaction Date Jul 1, 2026 Transaction ID 6666777788889999000 Sent to @Pat-Personal').skip, 'other', 'a personal payment');
assert.equal(parse('@columbiagadgetworks, your October 2026 statement is ready', 'Your statement for @columbiagadgetworks is ready.').skip, 'other');
assert.equal(parse('Pat Example paid you $1.00', 'Pat Example paid you $ 1. 00 soda See transaction Date Jul 1, 2026 Transaction ID 7777888899990000111 Sent to @columbiagadgetworks2').skip, 'other', 'a look-alike handle');
assert.equal(parse('Something new from Venmo', 'Pat paid $ 1. 00 See transaction Transaction ID 8888999900001111222 Sent to @columbiagadgetworks').skip, 'unread');
assert.equal(parse('Pat Example paid you $2.00', 'Pat Example paid you $ 1. 00 soda See transaction Transaction ID 8888999900001111333 Sent to @columbiagadgetworks').skip, 'unread', 'subject and email disagree');
assert.equal(parse('You paid Lee Vendor $5.00', 'You paid Lee Vendor $ 5. 00 x See transaction Status Pending Transaction ID 8888999900001111444 Payment Method Venmo balance Sent from @columbiagadgetworks').skip, 'pending');
assert.equal(gs.venmoHtmlText('<html><head><style>p{}</style></head><body><div>Pat paid you <span>$</span><span>1.</span><span>00</span></div><p>Tools &amp; more&nbsp;&#128184;</p></body></html>'), 'Pat paid you $ 1. 00\nTools & more \u{1F4B8}');
const hdr = (from, auth) => [{ name: 'From', value: from }, { name: 'Authentication-Results', value: auth }];
assert.equal(gs.venmoAuthentic(hdr('Venmo <venmo@venmo.com>', 'mx.google.com; dkim=pass header.i=@venmo.com header.s=s1; spf=pass; dmarc=pass (p=REJECT) header.from=venmo.com')), true);
assert.equal(gs.venmoAuthentic(hdr('Venmo <venmo@venmo.com>', 'mx.google.com; dkim=fail header.i=@venmo.com; spf=softfail; dmarc=fail header.from=venmo.com')), false, 'not confirmed by Gmail');
assert.equal(gs.venmoAuthentic(hdr('Venmo <venmo@venmo.com.evil.test>', 'mx.google.com; dmarc=pass header.from=venmo.com.evil.test')), false);

// ---------------------------------------------------------------- Dolibarr
const DOLI = process.env.DOLIBARR_URL || 'http://localhost:8080';
const URL_ = `${DOLI}/custom/onboarding/public/venmo.php`;
const SECRET = 'sandbox-venmo-secret-0123456789';
const stamp = Date.now();
const tick = (args, input) => execFileSync('docker', ['compose', 'exec', '-T', '-u', 'www-data', 'dolibarr', 'php', '/var/www/html/custom/onboarding/sandbox/tick.php', ...args], { encoding: 'utf8', input }).trim();
const last = (o) => o.split('\n').pop();
const json = (...args) => JSON.parse(last(tick(args)));
const sql = (q) => execFileSync('docker', ['compose', 'exec', '-T', 'db', 'mariadb', '-N', '-udolidbuser', '-pdolidbpass', 'dolidb', '-e', q], { encoding: 'utf8' }).trim();
const setConst = (k, v) => tick(['purchase', 'const', k, v]);
const day = (n) => new Date(Date.now() + n * 86400e3).toISOString().slice(0, 10);
function account(label) {
  const id = last(tick(['purchase', 'bank', label]));
  sql(`UPDATE llx_bank_account SET rappro = 1 WHERE rowid = ${Number(id)}`);
  return id;
}
const line = (acc, n, amount, label) => last(tick(['filing', 'line', acc, day(n), String(amount), label]));
const open = (acc) => json('reconcile', 'open', acc).map((r) => Number(r.amount)).sort((a, b) => a - b);
// As the script sends it: non-ASCII escaped, signed over "time.body".
const ascii = (o) => JSON.stringify(o).replace(/[\u007f-￿]/g, (c) => '\\u' + ('000' + c.charCodeAt(0).toString(16)).slice(-4));
async function send(report, { secret = SECRET, time = Math.floor(Date.now() / 1000), method = 'POST', body } = {}) {
  const raw = body ?? ascii(report);
  const sig = createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex');
  const r = await fetch(URL_, { method, headers: { 'content-type': 'application/json', 'X-Venmo-Time': String(time), 'X-Venmo-Signature': sig }, body: method === 'POST' ? raw : undefined });
  return { status: r.status, ...(await r.json()) };
}

const vmo = account(`Venmo E${stamp}`);
try {
  step('refused until a secret is set, and without the right signature');
  setConst('ONBOARDING_VENMO_SECRET', '');
  assert.equal((await send({ payments: [] })).status, 503);
  setConst('ONBOARDING_VENMO_SECRET', SECRET);
  setConst('ONBOARDING_VENMO_ACCOUNT', `Venmo E${stamp}`);
  setConst('ONBOARDING_RECONCILE_RULES', `Fee: => 6300 Processing fees\n[Venmo E] in: to Columbia Gadget Works => 4900 Other income (soda)`);
  line(vmo, -30, 0.01, 'Opening balance');
  const lathe = line(vmo, -1, 400, 'Lathe sale');
  assert.equal((await send({ payments: [] }, { secret: 'wrong-secret-wrong-secret' })).status, 401);
  assert.equal((await send({ payments: [] }, { time: Math.floor(Date.now() / 1000) - 3600 })).status, 401, 'an old report is refused');
  assert.equal((await send({ payments: [] }, { method: 'GET' })).status, 405);

  step('payments become Venmo statement lines: matched, entered by the rules, or left to check');
  const id = (n) => `${stamp}${n}`;
  const report = {
    payments: [
      { id: id(1), date: day(-2), kind: 'in', amount: 1, name: 'Pat Example', note: '\u{1F4B8} to Columbia Gadget Works' },
      { id: id(2), date: day(-1), kind: 'in', amount: 400, name: 'Sam Sample', note: 'Lathe' },
      { id: id(3), date: day(-1), kind: 'out', amount: -25, name: 'Lee Vendor', note: 'Filament' },
      { id: id(4), date: day(-1), kind: 'in', amount: -5, name: 'Wrong sign', note: '' },
    ],
    checked: 9, other: 4, card: 0, pending: 0, unread: 0, forged: 0,
  };
  const r1 = await send(report);
  assert.equal(r1.status, 200, JSON.stringify(r1));
  assert.match(r1.result, /3 new payments/);
  assert.match(r1.result, /1 left out/);
  assert.deepEqual(open(vmo), [-25], 'the lathe matched its entry, the soda was entered by the rule');
  const ruled = json('reconcile', 'rules', vmo);
  assert.deepEqual(ruled.map((r) => r.accountancy_code), ['4900']);
  assert.match(ruled[0].label, /to Columbia Gadget Works - Payment from Pat Example/, 'the emoji is left out, the rest kept');
  assert.equal(Number(json('reconcile', 'lines', vmo).find((l) => l.rowid === lathe).rappro), 1);

  step('the same payments sent again are not kept twice');
  assert.match((await send(report)).result, /0 new payments/);
  assert.deepEqual(open(vmo), [-25]);
  assert.match((await send({ payments: [], unread: 2, forged: 1 })).result, /2 Venmo emails the script could not read.*1 emails claiming/);

  step('the monthly statement afterwards adds only the fees and what the emails missed');
  const csv = ['Account Statement - (@columbiagadgetworks)', 'Account Activity',
    ',ID,Datetime,Type,Status,Note,From,To,Amount (total),Amount (tip),Amount (fee)',
    // Venmo's own export quotes its ids inside the cell ("""id"""); an Excel save writes ="id".
    `,"""${id(1)}""",${day(-2)}T15:00:00,Payment,Complete,to Columbia Gadget Works,Pat Example,Columbia Gadget Works,+ $1.00,,- $0.12`,
    `,="${id(3)}",${day(-1)}T15:00:00,Payment,Complete,Filament,Columbia Gadget Works,Lee Vendor,- $25.00,,`,
    `,${id(5)},${day(-1)}T16:00:00,Payment,Complete,Tool sale,Alex Buyer,Columbia Gadget Works,+ $5.00,,`].join('\n');
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo.csv'], csv), /3 transactions read/);
  assert.deepEqual(open(vmo), [-25, 5], 'only the tool sale is new; the filament is not there twice');
  assert.deepEqual(json('reconcile', 'rules', vmo).map((r) => r.accountancy_code).sort(), ['4900', '6300'], 'the soda\'s fee was entered by its rule');
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo.csv'], csv), /3 transactions read/);
  assert.deepEqual(open(vmo), [-25, 5], 'the same statement uploaded again adds nothing');
  assert.deepEqual(json('reconcile', 'rules', vmo).length, 2, 'nor a second fee');

  step('silence is noticed');
  assert.match(tick(['venmo', 'daily']), /last report/);
  tick(['venmo', 'age', '3']);
  assert.match(tick(['venmo', 'daily']), /silent for 3 days/);
  assert.match((await send({ payments: [] })).result, /0 new payments/);
  assert.match(tick(['venmo', 'daily']), /last report/);
  console.log('\nVENMO OK');
} finally {
  setConst('ONBOARDING_VENMO_SECRET', '');
  setConst('ONBOARDING_VENMO_ACCOUNT', '');
  setConst('ONBOARDING_RECONCILE_RULES', '');
}
