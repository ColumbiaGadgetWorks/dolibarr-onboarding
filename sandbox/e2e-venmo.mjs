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
const xfer = (bank, subject = 'Your Venmo Standard transfer has been initiated') => gs.venmoParseTransfer(subject, 'Standard transfer initiated Initiated on Sunday, September 13, 2026 Transfer Amount $1,074.04 Transfer transaction ID 20245819018 Estimated arrival Wednesday, September 16, 2026 Destination TEST BANK OF BOONE COUNTY ····9999 You can see the status of your bank transfers', bank, '2026-01-02');
assert.deepEqual(JSON.parse(JSON.stringify(xfer('9999'))), { payment: { id: '20245819018', date: '2026-09-13', kind: 'transfer', amount: -1074.04, name: 'TEST BANK OF BOONE COUNTY ending 9999', note: '' } });
assert.equal(xfer('1234').skip, 'other', 'a transfer to another account (a personal one) is never sent');
assert.equal(xfer('').skip, 'other', 'no VENMO_BANK: no transfers');
assert.equal(xfer('9999', 'Your Venmo Instant transfer has been initiated').skip, 'unread', 'an instant transfer (its fee is not in the email): left to the statement');
assert.equal(gs.venmoHtmlText('<td>Destination BANK &middot;&middot;9999</td>'), 'Destination BANK ··9999');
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
  const go = () => fetch(URL_, { method, headers: { 'content-type': 'application/json', 'X-Venmo-Time': String(time), 'X-Venmo-Signature': sig }, body: method === 'POST' ? raw : undefined });
  let r;
  try {
    r = await go();
  } catch (e) {
    // Apache closes an idle keep-alive connection after 5 s; when the ticks between two
    // sends take about that long, the reused connection is closed as the request goes out.
    if (e?.cause?.code !== 'UND_ERR_SOCKET') throw e;
    r = await go();
  }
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
  assert.deepEqual(open(vmo), [-25], 'the lathe matched its entry, the soda and both worked-out fees were entered by the rules');
  const ruled = json('reconcile', 'rules', vmo);
  assert.deepEqual(ruled.map((r) => r.accountancy_code).sort(), ['4900', '6300', '6300']);
  assert.match(ruled.find((r) => r.accountancy_code === '4900').label, /to Columbia Gadget Works - Payment from Pat Example/, 'the emoji is left out, the rest kept');
  const fees = sql(`SELECT ROUND(amount, 2) FROM llx_onboarding_stmt WHERE fk_account = ${Number(vmo)} AND kind = 'fee' ORDER BY amount`).split('\n');
  assert.deepEqual(fees, ['-7.70', '-0.11'], "Venmo's fee worked out: 1.9% + 0.10, rounded down ($400.00 pays 7.70, $1.00 pays 0.11)");
  assert.equal(Number(json('reconcile', 'lines', vmo).find((l) => l.rowid === lathe).rappro), 1);

  step('the same payments sent again are not kept twice');
  assert.match((await send(report)).result, /0 new payments/);
  assert.deepEqual(open(vmo), [-25]);
  assert.match((await send({ payments: [], unread: 2, forged: 1 })).result, /2 Venmo emails the script could not read.*1 emails claiming/);

  step('a transfer to the bank, from its email');
  assert.match((await send({ payments: [{ id: `9${stamp}`, date: day(-1), kind: 'transfer', amount: -50, name: 'Test Bank ending 9999', note: '' }] })).result, /1 new payments and transfers/);
  assert.deepEqual(open(vmo), [-50, -25]);

  step('the statement, uploaded once a year, adds only fee differences and what the emails missed');
  const csv = ['Account Statement - (@columbiagadgetworks)', 'Account Activity',
    ',ID,Datetime,Type,Status,Note,From,To,Amount (total),Amount (tip),Amount (fee)',
    // Venmo's own export quotes its ids inside the cell ("""id"""); an Excel save writes ="id".
    `,"""${id(1)}""",${day(-2)}T15:00:00,Payment,Complete,to Columbia Gadget Works,Pat Example,Columbia Gadget Works,+ $1.00,,- $0.12`,
    `,="${id(3)}",${day(-1)}T15:00:00,Payment,Complete,Filament,Columbia Gadget Works,Lee Vendor,- $25.00,,`,
    `,${id(5)},${day(-1)}T16:00:00,Payment,Complete,Tool sale,Alex Buyer,Columbia Gadget Works,+ $5.00,,`,
    // The statement gives a transfer another id than its email: found by amount and date.
    `,${id(6)},${day(-1)}T17:00:00,Standard Transfer,Issued,,Columbia Gadget Works,,- $50.00,,`,
    `,${id(7)},${day(-1)}T18:00:00,Standard Transfer,Issued,,Columbia Gadget Works,,- $30.00,,`].join('\n');
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo.csv'], csv), /5 transactions read/);
  assert.deepEqual(open(vmo), [-50, -30, -25, 5], 'new: the tool sale and the $30 transfer no email gave; the filament and the $50 transfer are not there twice');
  const fees2 = json('reconcile', 'rules', vmo).filter((r) => r.accountancy_code === '6300');
  assert.equal(fees2.length, 3, 'the soda\'s fee was 0.12, not the worked-out 0.11: only the difference is added');
  assert.ok(fees2.some((r) => /difference from the worked-out fee/.test(r.label)), JSON.stringify(fees2));
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo.csv'], csv), /5 transactions read/);
  assert.deepEqual(open(vmo), [-50, -30, -25, 5], 'the same statement uploaded again adds nothing');
  assert.equal(json('reconcile', 'rules', vmo).filter((r) => r.accountancy_code === '6300').length, 3, 'nor another fee');
  assert.match((await send({ payments: [{ id: `8${stamp}`, date: day(0), kind: 'transfer', amount: -30, name: 'Test Bank ending 9999', note: '' }] })).result, /0 new payments/, 'a transfer the statement gave first is not kept again from its email');
  assert.deepEqual(open(vmo), [-50, -30, -25, 5]);

  step("Venmo's current statement layout: balances from its summary row, card-paid payments left out");
  const HDR = 'Transaction ID,Date,Time (UTC),Type,Status,Note,From,To,Amount (total),Amount (tip),Amount (tax),Amount (net),Amount (fee),Tax Rate,Tax Exempt,Funding Source,Destination,Beginning Balance,Ending Balance,Statement Period Venmo Fees,Terminal Location,Year to Date Venmo Fees,Disclaimer';
  const us = (d) => d.slice(5, 7) + '/' + d.slice(8, 10) + '/' + d.slice(0, 4);
  const csv2 = [HDR,
    `"""${id(10)}""",${us(day(-6))},20:18:15,Payment,Complete,\u{1F4B8} to Columbia Gadget Works,Pat Example,Columbia Gadget Works,+ $1.00,0,0,$0.89,$0.11,0,FALSE,(None),Venmo balance,0,0,0,Venmo,0,(None)`,
    `"""${id(11)}""",${us(day(-6))},22:02:56,Payment,Complete,Test,Columbia Gadget Works,Card Friend,- $1.00,0,0,0,0,0,FALSE,Mastercard *5857,(None),0,0,0,Venmo,0,(None)`,
    ',,,,,,,,,,,,,,,,,$3.11,$4.00,$0.11,,$0.11,"In case of errors\n   (multi-line disclaimer)\n"',
    'Account Statement - (@columbiagadgetworks) ,,,,,,,,,,,,,,,,,,,,,,'].join('\n');
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo-new.csv'], csv2), /1 transactions read/, 'the card-paid payment never touched the Venmo balance');
  assert.equal(sql(`SELECT CONCAT(ROUND(begin_balance, 2), ' ', ROUND(end_balance, 2), ' ', end_date) FROM llx_onboarding_stmt_file WHERE fk_account = ${Number(vmo)} AND original = 'venmo-new.csv'`), `3.11 4.00 ${day(-6)}`.replace(/ \S+$/, () => {
    // A calendar month: its end, or the last payment while the month is not over.
    const d = new Date(day(-6) + 'T12:00:00Z');
    const end = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).toISOString().slice(0, 10);
    return ' ' + (end < day(0) ? end : day(-6));
  }));
  assert.equal(sql(`SELECT begin_date FROM llx_onboarding_stmt_file WHERE fk_account = ${Number(vmo)} AND original = 'venmo-new.csv'`), new Date(Date.parse(day(-6).slice(0, 8) + '01T12:00:00Z') - 86400e3).toISOString().slice(0, 10), 'the day before the month starts');

  step('a second $1 soda a few days after one from a statement is a payment of its own');
  assert.match((await send({ payments: [{ id: id(12), date: day(-2), kind: 'in', amount: 1, name: 'Pat Example', note: '\u{1F4B8} to Columbia Gadget Works' }] })).result, /1 new payments/);
  assert.deepEqual(sql(`SELECT status FROM llx_onboarding_stmt WHERE fk_account = ${Number(vmo)} AND ref = '${id(12)}' ORDER BY kind`).split('\n'), ['added', 'added'], 'it and its fee are entered, not set aside as copies of the earlier $1');

  step("a statement line already read from the emails stays on the statement, set aside, so its totals are whole");
  const row12 = `"""${id(12)}""",${us(day(-2))},19:00:00,Payment,Complete,\u{1F4B8} to Columbia Gadget Works,Pat Example,Columbia Gadget Works,+ $1.00,0,0,$0.89,$0.11,0,FALSE,(None),Venmo balance,0,0,0,Venmo,0,(None)`;
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo-dec.csv'], [HDR, row12, ',,,,,,,,,,,,,,,,,$4.00,$4.89,$0.11,,$0.22,'].join('\n')), /1 transactions read/);
  const decFile = sql(`SELECT rowid FROM llx_onboarding_stmt_file WHERE fk_account = ${Number(vmo)} AND original = 'venmo-dec.csv'`);
  assert.equal(sql(`SELECT GROUP_CONCAT(CONCAT(kind, ' ', status, ' ', note) ORDER BY kind) FROM llx_onboarding_stmt WHERE fk_file = ${decFile}`), 'fee ignored email,main ignored email');
  assert.equal(sql(`SELECT ROUND(SUM(amount), 2) FROM llx_onboarding_stmt WHERE fk_file = ${decFile}`), '0.89', 'the payment and the fee the emails worked out');
  assert.equal(open(vmo).filter((a) => a === 1 || a === -0.11).length, 0, 'nothing entered twice');

  step('a statement read again leaves out the lines its new reading no longer has');
  const sale = line(vmo, -6, 7, 'Tool sale typed by hand');
  const row13 = `"""${id(13)}""",${us(day(-6))},21:00:00,Payment,Complete,Tool sale,Alex Buyer,Columbia Gadget Works,+ $7.00,0,0,$7.00,0,0,FALSE,(None),Venmo balance,0,0,0,Venmo,0,(None)`;
  const lines2 = csv2.split('\n');
  tick(['reconcile', 'upload', vmo, 'venmo-new.csv'], [lines2[0], lines2[1], row13, ...lines2.slice(2)].join('\n'));
  assert.equal(sql(`SELECT status FROM llx_onboarding_stmt WHERE ref = '${id(13)}'`), 'matched');
  assert.match(tick(['reconcile', 'upload', vmo, 'venmo-new.csv'], csv2), /1 transactions read/);
  assert.equal(sql(`SELECT COUNT(*) FROM llx_onboarding_stmt WHERE ref = '${id(13)}'`), '0', 'gone from the statement');
  assert.equal(sql(`SELECT COUNT(*) FROM llx_onboarding_stmt_file WHERE fk_account = ${Number(vmo)} AND original = 'venmo-new.csv'`), '1', 'still one record of the statement');
  assert.equal(Number(json('reconcile', 'lines', vmo).find((l) => l.rowid === sale).rappro), 1, 'the entry it matched stays, for a person');

  step('payments that have entries of their own are never taken into an entry typed as one total');
  const sodas = [line(vmo, -20, 1, 'Soda typed alone'), line(vmo, -19, 1, 'Soda typed alone')];
  sql(`UPDATE llx_bank SET rappro = 1, num_releve = 'hand' WHERE rowid IN (${sodas.map(Number).join(',')})`);
  const total = line(vmo, -18, 2, 'Venmo sales typed as one total');
  const soda = (n, d) => `"""${id(n)}""",${us(day(d))},18:00:00,Payment,Complete,Soda,Pat Example,Columbia Gadget Works,+ $1.00,0,0,$1.00,0,0,FALSE,(None),Venmo balance,0,0,0,Venmo,0,(None)`;
  tick(['reconcile', 'upload', vmo, 'venmo-sodas.csv'], [HDR, soda(20, -20), soda(21, -19)].join('\n'));
  assert.equal(sql(`SELECT GROUP_CONCAT(note ORDER BY rowid) FROM llx_onboarding_stmt WHERE ref IN ('${id(20)}', '${id(21)}')`), 'already,already', 'matched to their own entries');
  assert.equal(Number(json('reconcile', 'lines', vmo).find((l) => l.rowid === total).rappro), 0, 'the total waits for its own payment');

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
