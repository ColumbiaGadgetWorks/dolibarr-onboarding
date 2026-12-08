// ---------------------------------------------------------------------------
// Venmo emails to Dolibarr. Venmo has no API, but it emails every payment.
// This script runs in the Google account that gets those emails. Every hour it
// reads Venmo's payment emails for the organization's Venmo profile (and
// nothing else) and posts a report of the payments to Dolibarr, which puts
// them on the Venmo account as statement lines to reconcile.
//
// What it reads and sends:
//   - It only searches for mail from venmo@venmo.com that mentions the
//     organization's Venmo handle (VENMO_HANDLE, default columbiagadgetworks).
//   - It only uses an email that Gmail confirmed really came from Venmo
//     (DMARC or DKIM pass for venmo.com) and that says "Sent to @handle" or
//     "Sent from @handle". Personal Venmo payments name the person's own
//     handle, so they are never sent.
//   - From each payment it sends the Venmo transaction id, the date, the
//     amount, in or out, the other person's name and the payment's note.
//   - With VENMO_BANK set (the last 4 digits of the organization's bank
//     account), it also reads Venmo's "Standard transfer initiated" emails and
//     sends only those to that account: the transfer id, date, amount and the
//     bank's name. Transfers to any other account (personal ones) are never
//     sent. Nothing else from the mailbox leaves it.
//   - It can only read mail, not send, change or delete it (gmail.readonly).
//
// Set up once (see the module's README, Venmo emails):
//   1. At script.google.com, signed in to the account that gets Venmo's
//      emails: New project. Name it "Venmo to Dolibarr". Replace Code.gs with
//      this file.
//   2. Project Settings (gear): tick "Show appsscript.json manifest file in
//      editor". Back in the Editor, replace appsscript.json with
//      google/venmo-email.appsscript.json from this module.
//   3. Project Settings > Script properties > Add script property:
//        DOLIBARR_URL    = the address shown on Dolibarr's setup page, Venmo
//                          emails (ends /custom/onboarding/public/venmo.php)
//        DOLIBARR_SECRET = the same long random string as the setup page's
//                          "Venmo email script secret"
//        VENMO_HANDLE    = only if the organization's Venmo handle is not
//                          columbiagadgetworks
//        VENMO_BANK      = the last 4 digits of the organization's bank
//                          account Venmo transfers to (as Venmo's transfer
//                          emails show it), to send those transfers too
//   4. Editor: choose the function setup and Run. Allow access when Google
//      asks (read email, connect to an external service, run on a timer).
//      It makes the hourly timer and sends the first report.
//   5. Optional: choose venmoBackfill and Run, to send the last 60 days
//      (BACKFILL_DAYS script property to change that).
// Executions (left) shows every run and its result. If a run fails, Google
// emails you; Dolibarr also alerts when reports stop for two days.
// ---------------------------------------------------------------------------

const VENMO_DEFAULT_HANDLE = 'columbiagadgetworks';
const VENMO_SENT_KEEP = 300;
const VENMO_CHUNK = 200;

/** Run once: the hourly timer, then a first report. */
function setup() {
  ScriptApp.getProjectTriggers()
    .filter((t) => t.getHandlerFunction() === 'venmoToDolibarr')
    .forEach((t) => ScriptApp.deleteTrigger(t));
  ScriptApp.newTrigger('venmoToDolibarr').timeBased().everyHours(1).create();
  venmoToDolibarr();
}

/** Hourly: the last three days of Venmo emails. */
function venmoToDolibarr() {
  venmoRun(3);
}

/** By hand: further back (BACKFILL_DAYS, default 60). Dolibarr skips what it already has. */
function venmoBackfill() {
  const days = Number(PropertiesService.getScriptProperties().getProperty('BACKFILL_DAYS') || 60);
  venmoRun(Math.min(Math.max(days, 1), 730));
}

function venmoRun(days) {
  const props = PropertiesService.getScriptProperties();
  const url = props.getProperty('DOLIBARR_URL') || '';
  const secret = props.getProperty('DOLIBARR_SECRET') || '';
  const handle = (props.getProperty('VENMO_HANDLE') || VENMO_DEFAULT_HANDLE).trim().replace(/^@/, '');
  const bank = (props.getProperty('VENMO_BANK') || '').trim();
  if (!/^https:\/\/[^\s]+\/venmo\.php$/.test(url) || secret.length < 20 || !/^[A-Za-z0-9_-]{3,40}$/.test(handle) || (bank && !/^\d{4}$/.test(bank))) {
    throw new Error('Set the script properties DOLIBARR_URL (https://..../venmo.php) and DOLIBARR_SECRET (20 or more characters) first; VENMO_BANK, if set, is 4 digits.');
  }
  const sent = JSON.parse(props.getProperty('SENT') || '[]');
  const known = {};
  sent.forEach((id) => { known[id] = true; });

  // Only Venmo's mail that names the organization's handle (and, with VENMO_BANK, its transfer emails) is even listed.
  const q = 'from:venmo@venmo.com ' + (bank ? '("@' + handle + '" OR subject:transfer)' : '"@' + handle + '"') + ' newer_than:' + days + 'd';
  const ids = [];
  let pageToken;
  do {
    const r = Gmail.Users.Messages.list('me', { q: q, maxResults: 100, pageToken: pageToken });
    (r.messages || []).forEach((m) => ids.push(m.id));
    pageToken = r.nextPageToken;
  } while (pageToken && ids.length < 3000);

  const counts = { checked: 0, other: 0, card: 0, pending: 0, unread: 0, forged: 0 };
  const payments = [];
  const seen = {};
  ids.forEach((id) => {
    const msg = Gmail.Users.Messages.get('me', id, { format: 'full' });
    counts.checked++;
    const headers = (msg.payload && msg.payload.headers) || [];
    if (!venmoAuthentic(headers)) {
      counts.forged++;
      return;
    }
    const fallback = Utilities.formatDate(new Date(Number(msg.internalDate)), Session.getScriptTimeZone(), 'yyyy-MM-dd');
    const subject = venmoHeader(headers, 'Subject');
    const r = /transfer/i.test(subject) ? venmoParseTransfer(subject, venmoBody(msg.payload), bank, fallback) : venmoParse(subject, venmoBody(msg.payload), handle, fallback);
    if (r.skip) {
      counts[r.skip]++;
      return;
    }
    if (known[r.payment.id] || seen[r.payment.id]) {
      return;
    }
    seen[r.payment.id] = true;
    payments.push(r.payment);
  });

  // Sent even when there is nothing new: Dolibarr alerts when the reports stop.
  const chunks = [];
  for (let i = 0; i < payments.length; i += VENMO_CHUNK) {
    chunks.push(payments.slice(i, i + VENMO_CHUNK));
  }
  if (!chunks.length) {
    chunks.push([]);
  }
  chunks.forEach((chunk) => {
    const result = venmoPost(url, secret, Object.assign({ payments: chunk }, counts));
    chunk.forEach((p) => sent.push(p.id));
    props.setProperty('SENT', JSON.stringify(sent.slice(-VENMO_SENT_KEEP)));
    console.log(result);
  });
  console.log('Checked ' + counts.checked + ' Venmo emails: ' + payments.length + ' new payments sent; skipped ' + JSON.stringify(counts));
}

/** Gmail's own check that Venmo sent it: DMARC or DKIM pass for venmo.com, and From venmo@venmo.com. */
function venmoAuthentic(headers) {
  const from = venmoHeader(headers, 'From');
  const addr = (from.match(/<([^>]+)>/) || [null, from])[1].trim().toLowerCase();
  if (addr !== 'venmo@venmo.com') {
    return false;
  }
  const ours = headers.filter((h) => /^authentication-results$/i.test(h.name) && /^\s*mx\.google\.com\s*;/i.test(h.value));
  if (!ours.length) {
    return false;
  }
  const v = ours[0].value;
  return /dmarc=pass[^;]*header\.from=venmo\.com/i.test(v) || /dkim=pass[^;]*header\.(?:i=@|d=)venmo\.com\b/i.test(v);
}

function venmoHeader(headers, name) {
  const h = headers.find((x) => x.name.toLowerCase() === name.toLowerCase());
  return h ? String(h.value) : '';
}

/** The email's text: its HTML part as plain text, else its plain text part. */
function venmoBody(payload) {
  const parts = [];
  const walk = (p) => {
    if (!p) {
      return;
    }
    parts.push(p);
    (p.parts || []).forEach(walk);
  };
  walk(payload);
  const pick = parts.find((p) => p.mimeType === 'text/html' && p.body && p.body.data) || parts.find((p) => p.mimeType === 'text/plain' && p.body && p.body.data);
  if (!pick) {
    return '';
  }
  const data = pick.body.data;
  let text;
  if (Array.isArray(data)) {
    text = Utilities.newBlob(data).getDataAsString('UTF-8');
  } else {
    const s = String(data);
    text = Utilities.newBlob(Utilities.base64DecodeWebSafe(s + '==='.slice((s.length + 3) % 4))).getDataAsString('UTF-8');
  }
  return pick.mimeType === 'text/html' ? venmoHtmlText(text) : text;
}

function venmoHtmlText(html) {
  return String(html)
    .replace(/<(style|script|head|title)[\s\S]*?<\/\1>/gi, ' ')
    .replace(/<br\s*\/?>|<\/(p|div|td|tr|h\d|li|table)>/gi, '\n')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;|&#160;/gi, ' ')
    .replace(/&middot;/gi, '·').replace(/&bull;/gi, '•')
    .replace(/&amp;/gi, '&').replace(/&lt;/gi, '<').replace(/&gt;/gi, '>').replace(/&quot;/gi, '"').replace(/&#39;|&apos;/gi, "'")
    .replace(/&#x([0-9a-f]+);/gi, (m, h) => String.fromCodePoint(parseInt(h, 16)))
    .replace(/&#(\d+);/g, (m, d) => String.fromCodePoint(Number(d)))
    .replace(/[ \t\r\f\v]+/g, ' ')
    .replace(/\s*\n\s*/g, '\n')
    .trim();
}

const VENMO_MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, oct: 10, nov: 11, dec: 12 };

/**
 * One Venmo email: { payment: {id, date, kind, amount, name, note} } for a payment to or
 * from the organization's profile, else { skip: why }:
 *   other   - not the organization's (a personal payment, a statement notice, ...)
 *   card    - paid from the organization's profile with a card or bank, not its Venmo balance
 *   pending - not completed
 *   unread  - the organization's, but not in a form this script knows (check the statement)
 */
function venmoParse(subject, text, handle, fallbackDate) {
  const t = String(text || '').replace(/\s+/g, ' ');
  const h = String(handle).replace(/^@/, '').replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const toUs = new RegExp('Sent to @' + h + '(?![A-Za-z0-9_-])', 'i').test(t);
  const fromUs = new RegExp('Sent from @' + h + '(?![A-Za-z0-9_-])', 'i').test(t);
  if (toUs === fromUs) {
    return { skip: 'other' };
  }
  const s = String(subject || '').replace(/\s+/g, ' ').trim();
  const money = '\\$([0-9][0-9,]*\\.[0-9]{2})';
  const forms = [
    ['in', new RegExp('^(.+?) paid you ' + money + '$')],
    ['in', new RegExp('^(.+?) paid your ' + money + ' request')],
    ['in', new RegExp('^(.+?) paid ' + money + ' to your Venmo account')],
    ['out', new RegExp('^You paid (.+?)\'s ' + money + ' request')],
    ['out', new RegExp('^You completed (.+?)\'s ' + money + ' request')],
    ['out', new RegExp('^You paid (.+?) ' + money + '$')],
  ];
  let kind = '';
  let name = '';
  let amount = '';
  for (const [k, re] of forms) {
    const m = s.match(re);
    if (m) {
      kind = k;
      name = m[1].trim();
      amount = m[2].replace(/,/g, '');
      break;
    }
  }
  if (!kind || (kind === 'in') !== toUs) {
    return { skip: 'unread' };
  }
  if (/Status:? (Pending|Failed|Cancell?ed|Declined|Refunded)/i.test(t)) {
    return { skip: 'pending' };
  }
  const method = t.match(/Payment Method:? (.+?)(?= Sent (?:from|to) @| Status| Transaction ID|$)/i);
  if (kind === 'out' && method && !/Venmo balance/i.test(method[1])) {
    return { skip: 'card' };
  }
  const id = t.match(/Transaction ID:? ?(\d{8,30})/i);
  if (!id) {
    return { skip: 'unread' };
  }
  // The note: what follows the amount, up to "See transaction". The amount is
  // shown as "$ 1. 00" in the email's own layout, so spaces are allowed in it.
  const before = t.split(/See transaction/i)[0];
  const amounts = [...before.matchAll(/\$ ?([0-9][0-9,]*) ?\. ?([0-9]{2})/g)];
  if (!amounts.length) {
    return { skip: 'unread' };
  }
  const lastAmount = amounts[amounts.length - 1];
  if (lastAmount[1].replace(/,/g, '') + '.' + lastAmount[2] !== amount) {
    return { skip: 'unread' };
  }
  const note = /See transaction/i.test(t) ? before.slice(lastAmount.index + lastAmount[0].length).trim().slice(0, 200) : '';
  let date = fallbackDate || '';
  const d = t.match(/Date:? ?([A-Z][a-z]{2})[a-z]*\.? (\d{1,2}),? (\d{4})/);
  if (d && VENMO_MONTHS[d[1].toLowerCase()]) {
    date = d[3] + '-' + ('0' + VENMO_MONTHS[d[1].toLowerCase()]).slice(-2) + '-' + ('0' + d[2]).slice(-2);
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
    return { skip: 'unread' };
  }
  const a = Number(amount);
  return { payment: { id: id[1], date: date, kind: kind, amount: kind === 'in' ? a : -a, name: name.slice(0, 100), note: note } };
}

/**
 * One Venmo transfer email: { payment: {id, date, kind: 'transfer', amount, name, note} } for a
 * Standard transfer to the organization's bank account (bank: its last 4 digits), else { skip }:
 *   other  - another account's transfer (a personal one), or not a transfer email
 *   unread - to the organization's account, but not a Standard transfer initiated, or not
 *            in a form this script knows (an Instant transfer, a failed one: check the statement)
 */
function venmoParseTransfer(subject, text, bank, fallbackDate) {
  const t = String(text || '').replace(/\s+/g, ' ');
  const dest = t.match(/Destination:? ?(.{2,60}?)\W*(\d{4})(?!\d)/i);
  if (!bank || !dest || dest[2] !== bank) {
    return { skip: 'other' };
  }
  const s = String(subject || '').replace(/\s+/g, ' ').trim();
  if (!/^Your Venmo Standard transfer has been initiated$/i.test(s)) {
    return { skip: 'unread' };
  }
  const amount = t.match(/Transfer Amount:? ?\$ ?([0-9][0-9,]*) ?\. ?([0-9]{2})/i);
  const id = t.match(/Transfer transaction ID:? ?(\d{8,30})/i);
  if (!amount || !id) {
    return { skip: 'unread' };
  }
  let date = fallbackDate || '';
  const d = t.match(/Initiated on:? ?(?:[A-Za-z]+,? )?([A-Z][a-z]{2})[a-z]*\.? (\d{1,2}),? (\d{4})/);
  if (d && VENMO_MONTHS[d[1].toLowerCase()]) {
    date = d[3] + '-' + ('0' + VENMO_MONTHS[d[1].toLowerCase()]).slice(-2) + '-' + ('0' + d[2]).slice(-2);
  }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
    return { skip: 'unread' };
  }
  const a = Number(amount[1].replace(/,/g, '') + '.' + amount[2]);
  return { payment: { id: id[1], date: date, kind: 'transfer', amount: -a, name: (dest[1].trim() + ' ending ' + dest[2]).slice(0, 100), note: '' } };
}

/** Sign and send one report. Non-ASCII is sent escaped, so the signed bytes are plain ASCII. */
function venmoPost(url, secret, report) {
  const body = JSON.stringify(report).replace(/[\u007f-￿]/g, (c) => '\\u' + ('000' + c.charCodeAt(0).toString(16)).slice(-4));
  const time = String(Math.floor(Date.now() / 1000));
  const sig = Utilities.computeHmacSha256Signature(time + '.' + body, secret, Utilities.Charset.UTF_8)
    .map((b) => ('0' + (b & 0xff).toString(16)).slice(-2)).join('');
  const r = UrlFetchApp.fetch(url, {
    method: 'post',
    contentType: 'application/json',
    payload: body,
    headers: { 'X-Venmo-Time': time, 'X-Venmo-Signature': sig },
    muteHttpExceptions: true,
    followRedirects: false,
  });
  const code = r.getResponseCode();
  let reply = {};
  try {
    reply = JSON.parse(r.getContentText());
  } catch (e) {
    reply = {};
  }
  if (code !== 200 || !reply.ok) {
    throw new Error('Dolibarr did not take the report: HTTP ' + code + ' ' + (reply.error || r.getContentText().slice(0, 200)));
  }
  return reply.result;
}
