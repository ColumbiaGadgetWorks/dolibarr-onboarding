# dolibarr-onboarding

A Dolibarr module for Columbia Gadget Works. It is the record behind the website's
membership signup: who has signed the waiver and the agreement, who has uploaded an ID,
who is paying dues through Givebutter, and which badge each member holds.

The website half lives in
[ColumbiaGadgetWorks/website](https://github.com/ColumbiaGadgetWorks/website) (`src/join.js`
and the page at `/membership/join/`).

## What it does

1. **Signup.** The website collects name, email, Discord username and two notification
   choices. The module creates a Dolibarr **contact** and emails a link to come back to.
2. **Paperwork.** The applicant draws a signature under the waiver and the agreement and
   uploads a photo of their ID. Each signed document is stored as a PDF with the drawn
   signature, the date, the IP address and the exact version of the text shown. Ticks appear
   on the contact card. When all three are done the contact also becomes a **non-member**:
   a draft member in Dolibarr, waiting to pay. From then on the signed waiver and agreement and the ID
   photo are also copied onto the member card, under **Attached files and documents**
   (`onboarding-signed-waiver-<version>.pdf`, `onboarding-signed-agreement-<version>.pdf`,
   `onboarding-id-photo.jpg`; the version is the one signed, so someone who signs a newer
   version keeps the older copy too). Anyone who can read member cards can open them there. A copy
   is made again only when the file changes, so one deleted from the member card stays
   deleted; the originals stay in the module's own folder. The daily job copies them for
   members linked later and for everyone who signed up before this was added.
3. **Dues.** The applicant pays through Givebutter. When Givebutter reports the payment the
   non-member is validated into a **member** and a subscription is recorded for the period
   paid. Standard or Supporter is decided by the amount.
4. **Missed dues.** If a plan is cancelled or fails, or dues simply run out, reminder emails go
   out on a schedule you set. After a grace period the member is terminated in Dolibarr
   (a non-member again) and the membership team is told to turn the badge off.
5. **Badges.** The member card carries the member code (badge label), the credential, whether
   door access is on, how dues are paid, and a dues-waived-until date. The module does not
   talk to the door system.

Members, Onboarding in the left menu lists everyone with their stage, with filters such as
"Paying, no active badge" and "Not paying, badge still active", and an "Email link" button
that sends someone a link to finish their paperwork online.

A Givebutter dues payment is matched to a signup (by plan, contact or email) or, failing
that, to a member already in Dolibarr (by email, then by a first and last name only one
member has), so members added before the signup form keep their dues up to date too. A
payment already on the member's card, such as one recorded by the CGWManagement dues import,
is not recorded again; if the import recorded it as a calendar month (paid 28 September:
1 to 30 September), the period is lengthened to the day before Givebutter charges again, so
the member does not look expired, or get a "dues need attention" email, for four weeks. The
daily job does this for payments matched earlier too, and clears payment problems that were
flagged before the dues really ran out. Members, Onboarding, Unmatched payments lists the payments that
matched nobody: choose the member (one is pre-selected when the payer's name or email
contains a single member's last name) and their later payments match by their Givebutter
contact. The hourly sync and the **Match again** button retry every unmatched payment.

Every Givebutter payment is also entered on the Givebutter bank account (ref `GIVEBUTTER`,
set on the setup page) as soon as the webhook or the hourly sync sees it, whether or not it
matches anyone: the payment, and Givebutter's fee on its own line. Dues are linked to the
member and their subscription, as the PayPal sync does. Training fees, tab top-ups and
payments to any other campaign (donations) are miscellaneous payments on their accounting
account (4300, 2500 member tab credit, 4100), and the fee on 6300; the setup page can change
these. The amounts are the ones Givebutter's export shows, and the daily reconciling reads
them from Givebutter to tick the entries off (see Reconcile bank accounts). An entry already on the account with the
same amount a few days either side (typed in, uploaded, or from the dues import) is used
instead of a second one. Payouts to the bank are not entered here: the bank statement enters
them as transfers from the Givebutter account. **Catch up** on the setup page (with a
preview first) enters the payments since a chosen day that are not on the account yet, for
when the sync was off. A refund is entered when the hourly sync sees it: the payment back
out on the same accounting account (Givebutter keeps its fee, so the fee line stays). A
refunded member's dues or tab top-up is emailed to the alerts address, as the membership or
the tab may need changing; a partial refund, whose amount Givebutter does not give, is
emailed for a person to enter.

## Email updates

The website's "Get updates by email" box sends each address here. It becomes a Dolibarr
**contact** tagged **Email updates** (the tag name is on the setup page), with both notify
fields ticked; an existing contact with that address just gets the tag. Someone who ticks
either notify box during the membership signup gets the tag too, and stays on the list even
if they never finish joining. Signing up on the website again takes the address off
Dolibarr's unsubscribe list, since it is a fresh request.

To send an update: Tools, EMailing, New emailing. Write it, then under Recipients add
**Contacts** with the contact tag filter set to **Email updates**. Put `__UNSUBSCRIBE__` in
the message so people can opt out; Dolibarr skips unsubscribed addresses on every later
emailing. Dolibarr needs an outgoing mail server (Setup, Emails) to send.

**Import email list** on the setup page takes an old list: the website's subscriber CSV, or
a subscriber export from an old site. Paste it, press Check to preview, then Import. Only an
`email` column is needed; a name and a signup date are kept when present. Addresses that
unsubscribed are skipped, and running it twice adds nobody twice.

This needs the **Tags/Categories** module, which is now enabled along with this one. On an
existing install, enable Tags/Categories by hand (and EMailing, to send).

## Install

This is a Dolibarr module, not a container. It lives inside the Dolibarr you already run.

1. Put this repository at `htdocs/custom/onboarding` (the folder must be named `onboarding`).
   With the official Docker image, from the Docker host:

   ```bash
   docker exec dolibarr sh -c 'cd /var/www/html/custom && curl -sL https://github.com/ColumbiaGadgetWorks/dolibarr-onboarding/archive/refs/heads/main.tar.gz | tar xz && rm -rf onboarding && mv dolibarr-onboarding-main onboarding && chown -R www-data:www-data onboarding'
   ```

   Replace the first `dolibarr` with your container's name. After this first install, update
   with **Update from GitHub** at the top of the module's setup page instead: it downloads the
   newest version, keeps a backup of the installed one (in the documents folder,
   `onboarding/updates`, the last three), puts it in place, removes files the new version no
   longer has, and turns the module off and on so the new version sets itself up. Settings
   are kept. It needs the module folder to belong to the web server, which the command above
   does; the setup page says so when it cannot write there. `/var/www/html/custom` must be a mapped volume, or the module disappears
   when the container is updated.
2. In Dolibarr: Home, Setup, Modules, enable **Member onboarding**. Also enable **Scheduled
   jobs** and make sure Dolibarr's cron runs, or reminders are never sent.
3. Open the module's setup page (the gear icon):
   - Fill in the join page address, membership team email, Givebutter API key, campaign code
     and dues payment page, then Save.
   - Press **Connect Givebutter**. That creates the webhook in Givebutter and points it at
     this Dolibarr, so payments and cancelled plans are reported within seconds. Dolibarr must
     be reachable from the internet for this. Without it the hourly sync still works.
   - The waiver and agreement start with placeholder wording. Replace them when the real
     text is ready; people who signed the old wording keep a copy of what they signed.
4. **Import existing members** (button on the setup page): paste the member roster, press
   Check to preview, then Import. A person whose member record already exists (for example
   one created by the CGWManagement import scripts) is linked, not duplicated, and whatever
   is already on their card is kept.
5. Give the membership team the three permissions under Users and Groups.
6. On the website Worker, set the secrets `DOLIBARR_URL` (Dolibarr's public address) and
   `DOLIBARR_API_KEY` (the "Key for the website" on the setup page). If that public address
   is not Dolibarr's own (for example a tunnel hostname that Bot Fight Mode leaves alone),
   also enter it as "This Dolibarr's public address" on the setup page, so the hint there
   and the Givebutter webhook use it.

The website's Worker runs on Cloudflare's network, so it reaches Dolibarr at its public
address. The key it uses can drive a signup and nothing else; it cannot read the member list.

## Sandbox

`sandbox/` is a complete throwaway copy of the system: Dolibarr with this module, a fake
Givebutter, a mail catcher, and the real website. No real money, members or email.

```bash
cd sandbox && docker compose up -d
```

The first start takes a few minutes. Then:

| Address | What |
|---|---|
| http://localhost:8787/membership/join/ | The website's join page |
| http://localhost:8080 | Dolibarr, login `admin` / `admin` |
| http://localhost:8090 | Fake Givebutter: charge again, fail, cancel or resume a plan |
| http://localhost:8025 | Every email the system sent |
| http://localhost:8091/control | Fake authentik for access requests (address `http://authentik:9000`, token `sandbox-authentik-token`) |

On another machine such as Unraid, set `SANDBOX_HOST` to that machine's address first so
links in emails and the pay button point at it. To test a website branch, set `WEBSITE_REF`
to the branch name (a tag or commit SHA works too; CI pins it to a website commit, see `WEBSITE_PIN` in `.github/workflows/test.yml`). Scheduled jobs do not run by themselves in the sandbox; use the command
below or the buttons on the module's setup page.

To watch reminders without waiting days, pretend time has passed:

```bash
docker compose exec -u www-data dolibarr php /var/www/html/custom/onboarding/sandbox/tick.php daily 8
```

`daily 8` runs the reminder job as if it were 8 days from now. `sync` pulls from the fake
Givebutter. `dump someone@example.test` prints what Dolibarr holds for a person.
`deadlines 20` runs the deadline reminders as if it were 20 days from now.

```bash
docker compose down -v
```

throws the sandbox away.

## Tests

`.github/workflows/test.yml` lints the PHP and runs the e2e scripts against the sandbox on
every push, in three groups side by side, each on its own sandbox: `sandbox/e2e-group.sh`
lists the groups, runs one of them (`bash e2e-group.sh money`) or all of them in order
(`bash e2e-group.sh`), and fails while a new e2e script is in no group. On pushes and pull
requests the sandbox runs the Dolibarr release the TrueNAS runs (`.github/scan-images.txt`);
the weekly run adds `latest` and 19.0.4. `sandbox/e2e.mjs` runs first in each group: signup, drawn signatures, payment, duplicate webhooks, a missed webhook caught by
the sync, cancellation, reminders, lapse, rejoining, cleanup of abandoned signups, the
Connect Givebutter button, the legacy import, and the deadline reminders (weekly reminders,
escalation, the mark-complete link, next year's copy). `sandbox/e2e-training.mjs` walks training bookings: a tool and trainer, new, non-member, member and under-18 trainees, signing, holds, payments matched after Givebutter's fee, the trainer's and trainee's email buttons, refunds, no-shows, unconfirmed sessions, closed days, free trainings, a group class, the masked lookup and a new waiver version. `sandbox/e2e-vote.mjs` runs a member vote from the officers' email links: notice, running for seats, floor nominations, opening at the meeting, the 30-day and full-member rules, the secret ballot, resending a ballot, counting with quorum, two-thirds and a tiebreak, GitHub tagging and posting (on a fake GitHub), a practice vote and the reminder schedule. `sandbox/e2e-filing.mjs` runs a yearly filing from the treasurer's email links: the start day, weekly reminders, uploads sorted by month, a reconciled month, marking a report none, All uploaded, the 990-N values and gross receipts, the board's escalation, the questions box, and both filings done. `sandbox/e2e-reconcile.mjs` reconciles a bank export with junk above the columns, a card export with the signs reversed, PayPal-style payments with fees, OFX, refused files, a person's decisions, and the PayPal account from the fake PayPal. `sandbox/e2e-spot.mjs` runs on-the-spot trainings: the trainer's link (only for a trainer trained on the tool), the refusals, a trainee saying no, three at most, someone new signing and paying, a member at the member price, the trainer recording it or saying it did not happen, and a request expiring. `sandbox/e2e-plaid.mjs` connects a bank on a fake Plaid, feeds its accounts, reads transactions into reconciling (matched, pending, taken back), handles the bank wanting the login again, and disconnects. `sandbox/e2e-security.mjs` disables the logins of an officer who loses the tag and a member whose membership ends (after a warning, and not when put right in time), deletes bank data past 7 years, and runs the yearly access review from its email to its done link. `sandbox/e2e-access.mjs` checks access requests stay hidden while off, then edits the Access services catalogue through its page (new, edit, refused input, delete), gives and takes a service through the fake provisioner (pause, resume, remove, a failure) and reads the log. `sandbox/e2e-authentik.mjs` runs the authentik provisioner against a fake authentik (`sandbox/mock-authentik.js`): the connection check, adding once, pause, resume and remove, finding someone again by the stored id, invitations for someone with no account (reused, then one carrying two groups, never logged, then signing up), `cgw-admin`/`cgw-board` and unlisted groups refused before any call, authentik's 403, a retryable 503, a refused token, the member card's Access tab, and the keys' rotate-by dates and weekly reminders. `sandbox/e2e-access-requests.mjs` asks for access through the request page (a link only to a member card, the same answer for any email, the limits), approves by email link (opening decides nothing), with two approvals, by an administrator and on Discord, rejects with a reason, refuses deciding your own request and a lapsed member asking, withdraws, retries a grant that failed, imports a group's members, and runs the nightly check: dry run, warn, renew in time, the circuit breaker, pause, resume on renewal, removal after 90 days, a stale sync, and automatic and role services. `sandbox/e2e-givebutter-bank.mjs` enters Givebutter payments on a bank account: dues linked to the member and subscription, a fee the payer covered, a donation, a training fee and a tab top-up on their accounts, no double entries from the webhook and the sync, an entry typed in by hand used instead of a new one, the catch-up (preview, claiming older entries, entering what was missed), a Givebutter export that only ticks them off, a refund and a partial refund, and the daily Givebutter reconciling (payments, the refund and typed-in interest; a payout into the wallet is not a line). CI also checks that the staff pages render
and runs a signup through the real website.

## Training

Tools that need training before solo use, who trains them and when, the people booked,
and every training recorded. People book and pay on the website's **/training/book/**
page (ColumbiaGadgetWorks/website); everything is kept here.

### Tools, trainers and times

Members, Onboarding, **Training tools**, **New tool**: name, id (e.g. `3d-printers`, used
in the website's links), zone, fee, member discount (50% by default), trainer's share
(empty: the setup page's), seats per class, length, the machines it covers, the wiki page
with the training documents, and the website page. Then **add trainers**: a current member
trained on the tool, with a weekly time (Thursday 17:00). Each time is one session people
can book; holding one gives the member the tag **Trainer: <tool>**. Enabling the module
creates 3D printers as a sample ($10, $5 for members, Digital Fab); add its trainer there.

**Closed days** on the same page: nobody can book them. The website adds the days its
calendar shows "Open Hack Night cancelled". Closing a day with bookings asks those people
to pick a new date.

Every change is numbered and sent to the website (setting **Website**), which keeps its own
copy so its pages work while Dolibarr is down, and fetches it every 15 minutes in case a
push was lost. The page shows the version the website last reported; **Send to the website
now** sends the catalog and the lookup copy again. A website an hour behind emails the
alerts address.

### Booking, step by step

1. On the website the trainee types their email (Turnstile). Dolibarr answers member (a
   validated member card: member price; lapsed members are terminated by the dues job), non-member, or
   new, and what is left to sign. Nothing else about the person leaves Dolibarr.
2. Someone new gives a name and becomes a **non-member**: a contact plus a draft member
   card, marked "training only" on the onboarding list, never chased for dues.
3. Paperwork: everyone needs the **waiver**; members also the **membership agreement**.
   Missing ones are signed online from a link emailed to that address. The waiver asks for
   a date of birth; under 18 a parent or guardian signs (name, relationship, optional
   email, recorded on the PDF); under the minimum age (12) nobody can sign online. Members
   imported without signature dates sign the first time they book, or staff enter the date
   of a paper copy on their card.
4. They pick the tool, trainer and time (from 48 hours to 6 weeks ahead, not full, not a
   closed day, not a time the trainer already gives on another tool), tick "I agree" to
   the cancel and refund rules, and the seat is held for 30 minutes while they pay.
5. Givebutter opens with the price, name and email filled in. **The training campaign
   has no checkout questions**: the booking (`TR-0042`) carries the tool, zone, trainer
   and time, and the payment is matched to it by email and amount. The Givebutter id is
   saved on the booking. A payment that arrives after the hold still matches within a day
   if the seat is free; otherwise the trainee is asked to pick a new date.
6. The trainee gets a confirmation with **Need to cancel training? Click here** (works
   until 2 hours before: a new date, or a full refund). The trainer gets **I'll be there /
   I can't make it**, a reminder a day later, and if they have not confirmed 24 hours
   before, the session is cancelled. Whenever the trainer or the shop cancels, the trainee
   chooses **Reschedule** (free), **Refund** or **Other** (a comment to the secretary).
7. Day of: reminders to both. At the end of the session the trainer is asked, again an
   hour and a day later: **showed up, and I performed the training** / **did not show up,
   do not mark them as trained** / **Other** (a comment to the secretary). Two days on with
   no answer, the trainee is asked and can say **My trainer didn't show up**.
8. Trained: the training is recorded, the trainee is tagged **Trained: <tool>** and
   emailed, and what arrived **after Givebutter's fee** is split: the trainer's share to
   their credit, the rest to the zone. A first no-show gets one free new date within 60
   days; a second keeps the fee (split as usual) and records no training.

Every email link is signed for one booking and one person, and opening it changes
nothing until a button is pressed. The links open on the website
(`https://columbiagadgetworks.org/training/link/?…`), which passes the click to
`public/booking.php` with the website key and shows the answer inside the site; set
"Email buttons on the website" to 0 to link to Dolibarr directly. Both addresses keep
working, so links already sent never break.

Payments are matched within seconds: Givebutter's webhook brings them, and while a trainee
waits on the booking page Dolibarr also asks Givebutter for the last hour's payments (at
most every 20 seconds), as does the 15-minute job whenever a booking waits for payment. The
setup page shows when the last webhook arrived and the last one refused; when payments keep
being found by asking instead, the alerts address is emailed with what to check. Refunds are made by the treasurer in Givebutter (its API
cannot refund), then **Mark refunded** on the booking. Every time above is a setting
(Training bookings on the setup page), and every email's wording can be replaced with
`ONBOARDING_MAIL_BK_<NAME>_SUBJECT` / `_BODY` (names in `class/booking.class.php`, `mails()`).

Members, Onboarding, **Trainings** lists bookings that need someone (comments, refunds to
make, people still to pick a date, sessions the trainer has not answered), upcoming
sessions, payments that matched no booking (link them to the booking), and every training
recorded with how (paid, no fee, imported, training class).

### On the spot

A trainer with someone in front of them, ready to train now:

1. On the website's booking page the trainer presses **I'm a trainer: train someone now** and
   types their own email. If they are a current member with a training time on a tool and
   trained on it themselves, Dolibarr emails them a link that works for 2 hours (the page
   says the same whoever typed what).
2. On that page they pick the tool and type the trainee's email, and press **Send the request
   to the trainee**. Refused: their own email, someone already trained on the tool, someone
   with a booking or request already open for it, or a fourth request while three are waiting.
3. The trainee gets **Did you ask for this training?** with **Yes** and **No**. No cancels it,
   and the secretary and the trainer are told. Yes takes them to the booking page: a name if
   they are new (they become a non-member), the waiver (and the membership agreement for a
   member), then Givebutter at the member or non-member price.
4. A request not paid within 4 hours of being sent expires, and the trainer is told. The
   form, the email and the payment page all say when.
5. Once paid, the trainee hears so and the trainer gets **was trained** / **did not happen**
   (the trainee picks a date or asks for a refund) / **Other**, reminded an hour and a day
   later. Trained is recorded like any booking: the record, the **Trained** tag, and the split.

Members, Onboarding, Trainings lists them under **On the spot** (the last 30 days, and any
still open), marked "on the spot" wherever they appear.

### Free trainings and tool training classes

Dolibarr only, for the board (permission "Record free trainings and create tool training
classes"); the secretary manages them and gets every request.

- **Mark trained (no fee)** on the Trainings page: email (and a name, for someone new, who
  becomes a non-member), tool, trainer, date, reason. No money moves.
- **Import a list** of people already trained: one email per line, or email, first name,
  last name. Check first, then Import.
- **Tool training classes** (Members, Onboarding, Tool training classes; called Group
  classes before 0.23.0): tool, trainer, date, seats. Not the same as **Free classes**,
  which the public signs up for on the website. The
  class gets a code (`PRINT-7K2Q`), a sign-in link and a QR code to show or print. The
  code works from 30 minutes before to 3 hours after the class. Attendees sign in on their
  phones at /training/class/; new people become non-members and sign the waiver there (a
  guardian for a minor). After the class the trainer gets the list and confirms who was
  trained with one button (or the class marks people trained at sign-in, if chosen). No
  phone or no internet: staff add people from the class page, ticking "paper waiver
  signed" for a paper copy.

### Records and the lookup

Each member and contact card has a **Training** tab: trained on, may train, trainings
given and credit, bookings. Member cards also get **Trained on** and **Trainings given**
fields, which can be shown and filtered on the member list (and the Trained / Trainer tags).

The website's **/training/** page answers "What am I trained on?" with the email and name
masked (`a******4@gmail.com`, `A*** B***`) and the tools; an unknown email and one with no
trainings get the same answer. Dolibarr also sends the website the masked answer whenever a
training is recorded, so the lookup works while Dolibarr is down.

### Training fees and credit

Zone budgets and trainer credit are entries in the module's own ledger, not Dolibarr bank
accounts. The money itself arrives in one place (the Givebutter payout); a bank account per
zone or per trainer would not match any real statement. Each balance is the sum of its
entries, all listed on Training accounts. When a trainer's credit reaches $50 (setting), a
**dues credit** opens under Members, Onboarding, **Training accounts** and the membership
team is emailed. Approving takes $50 off their credit and names the Givebutter dues payment
to refund; refund it in the Givebutter dashboard, then press **Mark refunded**; the trainer
is emailed. **Void** on a training (refunded, or entered by mistake) reverses its shares and
removes the tag if nothing else covers that tool.

Payments for the old pay-after-training registrations (`action=trainingstart`) are still
recorded straight away, so a website not yet updated keeps working.

### Zone budgets and purchases

The zones are the setup page's **Zones** plus any in the training catalog. On
Training accounts, **Add budget** puts money into one zone or every zone at once,
noting which account it came from (a Dolibarr bank account when the Banks module
is on). Each zone row records a **Purchase** (or an adjustment) with what was
bought. Only people with the permission "Add zone budgets and record purchases"
see these forms, so purchasing can stay with one person; every entry shows who
entered it.

### Purchase requests

Zone bosses and the board ask to spend from a zone's budget, or from the **General fund**,
on the website's **/budget** page. The form makes them pick the zone the money is for, and
that zone's budget pays. Anyone on the board (whoever holds a board role tag, see below) can
file for any zone or the General fund; a zone boss can file for any zone but not the General
fund; every other member is turned away. A reimbursement goes to whoever filed it, so a
Metalworking boss who bought clamps for Woodworking files for Woodworking and is paid back
from Woodworking's budget. The General fund has no budget to check, and paying from it spends
no zone's budget.
Two kinds of request, and only two:

- **Reimburse me**: already bought. At least one receipt (PDF, JPG, PNG, WEBP or HEIC, up
  to 5 files of 5 MB) is required, the purchase must be within 60 days (setting), and the
  member says how to be paid (Venmo or check).
- **Request for purchase**: the treasurer buys it. It lists up to 10 items, each a web link
  and its price; the request's amount is their total. The prices are an **estimate**: tax,
  shipping and other fees may be added, and the final amount from the order receipt is what
  the zone's budget pays.

The member proves who they are with the email on their member card and the two digits of
their `member_code`. `CGW-05`, `05` and `140405` all mean 05. Only validated members who are
paid up (or waived through today) get in, and every wrong way in gets the same answer, so the
form cannot be used to find out who is a member. Two digits is a weak secret, so failures are
counted: five wrong tries lock an email for 24 hours, even for the right code; 20 from one
address in an hour, or 100 across the whole form, shut it for an hour. A member whose card has
no `member_code` cannot use the form.

Who decides, from a signed link in their email (no Dolibarr login; opening the link only
shows the request, a button decides):

- The **treasurer**, always, so it can be ordered or paid back.
- The **president** too, for anything over **$100** (setting) or over the zone's budget.
- The **zone's boss** too, when someone who is not its boss filed it (another zone's boss, or
  someone on the board). A zone with no boss skips this.
- Nobody ever approves their own request: when the treasurer or the president files, another
  director takes their place, and the same when nobody holds the tag. The treasurer and the
  president must be different people; the zone boss may also be one of them.

A rejection asks the approver why, and the member gets the reason in their email.

Only the button counts. The page carries a signed token with the time it was shown, and a
press without it, or within 2 seconds of the page loading (setting
`ONBOARDING_PURCHASE_MIN_SECONDS`), shows the page again instead of deciding: mail scanners
that open links, or even press their buttons, cannot decide a request. After the press the
browser is sent back to the link, so reloading never presses again. The page then says what is
true now: a second press, a double tap or a page reloaded mid-way still shows **Approved,
thank you** to whoever approved it. "Already decided" is only shown to someone whose decision
did not count, and it names the outcome and who made it. Two presses at the same moment, from
the email and from Discord say, count once.

**Venmo reimbursements.** When a reimbursement to be paid by Venmo is fully approved, whoever
holds the `venmo-account-holder` tag gets an email (whom to pay, the amount, their Venmo
`@handle`, the request) and a task in the **Venmo reimbursements** project, assigned to the
Dolibarr login linked to their member card and due in 3 days, with reminders every 2 days.
**Mark reimbursed** (or cancelling the request) closes the task. Nobody holding the tag, a
holder without a login, or a request without a handle: an alert to the alerts address (or
Discord), and the treasurer is emailed as before and can pay it.

**Roles are tags on member cards**, so nobody is hard-coded. Open a member, go to the
Tags/Categories tab and tick the role: `president`, `vice-president`, `secretary`, `treasurer`
or `director` for the board, and `<zone>-boss` for a zone, in lower case with hyphens
(`woodworking-boss`, `digital-fab-boss`, `crafting-boss`). The module reads who holds each tag
every time, taking their email and member code from their card, so when a job changes hands you
move the tag and everything follows: the new person gets the approval emails and may file, the
old one stops. Several people may hold a role. The setup page lists every role tag with who
holds it right now, flags a holder with no member code, and has a **Create the role tags**
button (enabling the module also creates them). Only validated members count. A zone with no
boss needs no boss's approval. The board is everyone tagged with a board role. A request still
waiting for approval has a **Resend to approvers** button on the Purchase requests page: it emails
the approval links again to everyone who still has to approve, as tagged today, so a request filed
before a zone boss changed reaches the new boss (who approved already is not asked again). When a request
is approved the treasurer is emailed links to its receipts (or its items). Approved requests
wait under Members, Onboarding, **Purchase requests**, where the treasurer checks the receipts
and presses **Mark reimbursed** after paying the member back, or orders the items, attaches the
order receipt, types the **final amount** (tax, shipping and fees included) and presses **Mark
ordered**, choosing the account it was paid from. That puts the money (for an order, the final
amount, not the estimate) out of that Dolibarr bank account (a bank line linked to the member)
and out of the zone's budget, both naming the request; the order receipt is kept with the
request. Until then an approved or waiting request counts as
**committed**, so the page shows `available = added - spent - committed`.

The website asks for `budget` (totals per zone: no names, no transactions; `training` is the
part of what was put in that came from training fees, voided trainings left out), then files a
request in three calls so receipts travel one at a time: `purchase` (checks the member,
returns a draft), `purchasefile` for each receipt, `purchasefinish`. Turnstile and a per-IP
limit are the website's. Unfinished drafts are removed after two days.

## Member tab

Prepaid credit for sodas, water and materials at the shop. A member taps an NFC tag with
their phone (or scans the QR code next to it). The tag holds a link to the website's tab pages,
for example `https://tab.columbiagadgetworks.org/p/soda`; the page shows the product, its price and
the member's balance, and a **Buy** button. Nothing is installed on the phone.

- **Setting a phone up.** The first tap asks for the email on the member card. An active
  member is emailed a six-digit code (subject `Member tab code: 123456`, so it shows in the
  notification). Typed in, it makes that browser known: it keeps a random token in a cookie for
  a year and Dolibarr keeps only its SHA-256. A code works for 15 minutes and 5 tries, and a
  member is sent at most 5 an hour. The answer is the same for an email that is on no member
  card. `/balance` lists the phones set up, and each can be forgotten there.
- **Money.** The module's own ledger, like the zone budgets: a balance is the sum of the
  member's entries. Every active member starts with **$5** (setup page, Member tab, Starting
  credit), new members as soon as they are active. Members add money on the Givebutter
  **top-up campaign**: a payment there goes on the tab of the member with the payer's email,
  and they are emailed the new balance. One that matches nobody waits under Members,
  Onboarding, **Member tabs** (the membership team is emailed) for someone to assign it; the
  hourly sync tries those again. Staff with "Adjust member tabs" record cash put in the box,
  refunds and mistakes there.
- **Buying.** A purchase needs the money on the tab (or the overdraft set up). The buy page
  sends an id with the button, so a double tap or a reload buys once. **Undo** works from the
  phone for two minutes. A member whose membership ended keeps their balance but cannot buy.
- **What is for sale.** Every product tagged **Member tab** (Products, the product, Tags) that is
  on sale. Its link is `/p/` and the product ref in lower case, so give products short refs
  (SODA, WATER, PLY-3MM) and change prices on the product: the tags never change. With a
  warehouse set, each purchase takes the product out of stock there and an undo puts it back,
  so Dolibarr's stock alerts say what to reorder.
- **Member tabs** (Members, Onboarding) lists the link to write on each tag, including the
  kiosk's `/balance`, `/add` (sends to the top-up page) and `/setup`; the totals per month;
  unmatched top-ups; every balance; and the latest entries.

Permissions: "See member tab balances and purchases" and "Adjust member tabs and assign
Givebutter top-ups". The website calls `tabcode`, `tabverify`, `tabstate`, `tabbuy`, `tabundo`
and `tabforget`; Turnstile and per-IP limits are the website's.

## Waiver and agreement versions

The wording people sign lives in GitHub, in the website repository
(`content/legal/waiver.md`, `content/legal/agreement.md`, shown at /legal/). Set
**Liability waiver from** and **Membership agreement from** on the setup page to their raw
addresses (`https://raw.githubusercontent.com/ColumbiaGadgetWorks/website/main/content/legal/waiver.md`).
**Copy your current wording into those files first**: once the address is set, the file's
wording is what people sign.

Dolibarr reads them nightly and on **Check GitHub now**, and keeps every version (a hash of
the text) with its date and source. People sign the newest one; each signature records its
version, and the words of every version stay in Dolibarr, so later changes in GitHub never
change what someone signed. The website gets the wording from Dolibarr, never straight from
GitHub, so what a person reads is exactly the version recorded. Someone who signed an older
version can still book a training. Without the addresses, the wording on the setup page is
used, as before.

## Alerts

Problems between Dolibarr, the website and Givebutter are emailed to **Alerts go to** on the
setup page (empty: whoever holds the `secretary` tag), at most once an hour for the same
problem and once more when it clears: the website not checking in for 30 minutes (it fetches
the catalog every 15, so silence means it cannot reach Dolibarr), the website not accepting
updates, the hourly Givebutter sync failing, the training booking job failing, the waiver or
agreement unreadable in GitHub. When the website reaches Dolibarr again after an outage it
reports how long it lasted, and Dolibarr emails that too. The website sends no email itself.

### Updating to 0.7

1. Update the module and disable and enable **Member onboarding** once (new tables, fields,
   permissions, and the 15-minute job "Onboarding: training bookings").
2. Give the Board user group "Record free trainings and create tool training classes", the secretary
   the training permissions and "Edit training tools", and check someone holds `secretary`.
3. On the setup page set **Website** (`https://columbiagadgetworks.org`) and **Alerts go to**.
4. Training tools: add Adam to 3D printers, Thursdays 17:00.
5. In Givebutter, remove the zone, trainer and tool questions from the training campaign.
6. Deploy the website branch with the booking page, then press **Send to the website now**.
7. When the waiver and agreement files hold your wording, set their GitHub addresses.

## Free classes

Free classes people sign up for on the website's **/classes/** page. Onboarding, **Free classes**
(under CGW and under Members) lists them; it needs the permission "Make and manage free classes" (give it
to the classes lead and the officers) or an administrator.

**New free class** asks which kind:

- **Monthly OCA class**: one date of the monthly City of Columbia series (first Tuesday,
  6 to 8 PM), already a repeating event on the Google Calendar. Pick the date from the list
  the calendar gives. Saving writes the class's name, description and sign-up link onto
  **that one date** only; the rest of the series is left alone, and the time stays as the
  series has it. The City's credit ("Financial assistance for this program has been
  provided by the City of Columbia Office of Cultural Affairs.") is added by itself.
- **Extra class**: any date and time. It gets an event of its own on the calendar.

Then a name, a description, the class size and the instructor (a member card). The website
calendar and Discord read the Google Calendar, so they follow within the hour. Changing a
class writes it again; moving an extra class emails the people signed up. The daily job puts
back any class whose event was changed or removed by hand on the calendar (editing the whole
series in Google can wipe changes to single dates), and the class's page has **Write it
again**.

**Signing up** on the website takes a name, an email and an "email me about CGW events" tick.
The email is matched to a member card or contact (shown on the class's page); someone new
becomes a contact; the tick adds them to email updates the same way as the signup box. The
page never says whether an email is known. Sign-ups stay open until the class ends, so
latecomers can still sign up at the door. Seats are counted one at a time, so a full class
takes nobody more; signing up again with the same email keeps the one seat. Everyone gets a
confirmation with a link to give up their seat, which frees it for someone else.

The day before, everyone signed up gets a reminder, and the instructor and whoever made the
class get the list. Afterwards, tick who came on the class's page. **Cancel the class**
takes it off the calendar (for a monthly class, only that date) and emails everyone signed
up, with the reason if one is typed.

### Setting up Google Calendar (once)

The module edits the calendar through a small Google Apps Script that runs as the
calendar's own account (columbiagadgetworks@gmail.com), so no Google Cloud project, service
account or key file is needed. The script is `google/calendar-bridge.gs` in this module.

1. Signed in as columbiagadgetworks@gmail.com, open the Apps Script project that holds the
   Open Hack Night holiday script (script.google.com), and paste `google/calendar-bridge.gs`
   at the end. It uses that script's `CALENDAR_ID`. (In a new project, add a
   `const CALENDAR_ID = 'columbiagadgetworks@gmail.com';` line.)
2. **Services** (the + next to Services, on the left), **Google Calendar API**, **Add**. Keep
   the identifier `Calendar`.
3. **Project Settings** (the gear), **Script properties**, **Add script property**: name
   `DOLIBARR_SECRET`, value a long random string (at least 20 characters; a password
   manager's generator is fine). Save.
4. **Deploy**, **New deployment**, type **Web app**. Execute as: **Me**. Who has access:
   **Anyone**. **Deploy**, then allow access to the calendar when Google asks. Copy the **Web
   app URL** (it ends in `/exec`). Opening it in a browser says "The Dolibarr calendar bridge
   is running."
5. On the setup page, **Free classes**: paste the URL into **Calendar script address** and
   the same secret into **Calendar script secret**, save, then pick the **Monthly class
   series** from the list and save again.

"Anyone" means anyone with the address can call the script, but it does nothing without
the secret, and with it can only read and change events on that one calendar. To change
the secret, change it in both places. After editing the script's code, use **Deploy,
Manage deployments**, the pencil, **Version: New version**, **Deploy**: the URL stays the
same. The holiday script's `install()` removes timers only, so it does not touch the web
app.

## Member votes

Bylaw changes and the board election at the annual meeting (bylaws section 4; the steps are in
`policies/how-we-decide.md` in the bylaws repository). Nobody logs in: the Secretary and the
President work the vote from buttons in their emails, and every voter gets a personal ballot
link. Their links open `public/vote.php` inside the website at `/voting/link/`, and each works
only while its holder still has the `secretary` or `president` tag.

| When | What happens |
|---|---|
| 60 days before the meeting | The vote for the second Thursday of April is made, with one question per board seat (and, the first time, the question to ratify the bylaws). The officers get its panel link to add bylaw questions and the pull request members discuss them on |
| 21, 16 and 14 days before | Emails to the officers: **Send notice**. The notice goes to every full member who will have been a member for 30 days by the meeting, with a **Run for a board seat** button. Dolibarr refuses it less than 14 or more than 60 days before |
| 7 days before | **Send reminder**: the candidates so far and the discussion link |
| The meeting day, 5 pm | **Open voting**, pressed during the meeting after floor nominations. Dolibarr tags the pull request's latest commit `ballot/<date>`, takes the roll, and emails each voter their ballot |
| 6 days after | **Remind non-voters** |
| 8 days after | Voting closes by itself. The result (eligible voters, ballots, quorum, totals, outcome) is emailed to the officers and posted on the pull request, or as an issue in the governance repository |

- **Who votes**: validated members of the full member types (Standard and Supporter unless set
  otherwise) who joined at least 30 days before voting opens. Joining is their first subscription,
  else the date they were validated.
- **Candidates**: full members, 18 or older (from the birth date on the card, else they tick a box),
  one seat each. A seat with one candidate is Yes, No or Abstain; with none it is reported vacant.
- **Counting**: quorum is 10% of the roll, at least 5 ballots; abstentions count toward quorum but
  not as votes cast. Bylaw questions need two-thirds (or a majority, if set). A tie goes to the
  President as buttons in an email; to the Secretary when the President is tied; by lot when both are.
  At the first annual meeting the election counts only if the bylaws are ratified.
- **Secret ballot**: there is no table of ballots. Casting marks the member voted, with a date only,
  and adds one to each chosen answer in the same transaction. The totals stay hidden until voting closes.
- **Lost ballot email**: the website's `/voting/` page asks for the email and the last two digits of
  the member number (from `member_code`, else the member id) and emails the link again, at most every
  10 minutes, with the same answer whether or not the email can vote.
- **Practice vote**: Members, Onboarding, Member votes, **Start a practice vote**. The board members
  are the voters, the date rules are skipped, and nothing goes to GitHub. While **Only these people,
  for now** is set, only the board members it lists are voters and officers of a practice vote:
  nobody else is emailed or asked on Discord, so it can be tried out quietly.
- **GitHub**: set a fine-grained token on the setup page (Member votes), for the governance repository,
  with Contents, Issues and Pull requests set to Read and write. Dolibarr warns a month before it expires.

### Updating to 0.8

1. Update the module and disable and enable **Member onboarding** once (new tables and the
   Member votes permission; the votes run in the existing 15-minute job).
2. Give the board user group "See member votes". Check someone holds `secretary` and `president`.
3. On the setup page, under Member votes, paste the GitHub token. Check the full member types and seats.
4. Deploy the website branch with the `/voting/` pages.
5. In January, start a practice vote with the board.

## CGW home page

The top menu **CGW** opens a home page for the makerspace: what needs attention, member and
dues counts, recent dues payments, upcoming trainings,
deadlines, quick links and the bank balances. Each person only sees the sections they may
see.

What it shows is a YAML layout on the setup page (CGW home page); the comments at the top
of it explain every option (sections of attention, numbers, a list, links, or any Dolibarr
home widget, half or full width). Mistakes are named, with their line, when it is saved and
on the page. It starts as the recommended layout in `home.default.yaml`; **Reset homepage**
(top of the setup page, and a CGW home page button) goes back to it, and an unchanged layout follows
improvements to the default.

The CGW top menu's left side has the CGW home page, Dolibarr's Setup, Admin Tools and Users
& Groups (as under Home), Members, Contributions and Members types, and every onboarding
page, which stay under CGW when opened from there.

In the layout, a link to `update` (`- Update module: update`, in the recommended Quick links)
is a green **Update from GitHub** button for admins, naming the newer version when GitHub
has one.

**Make it everyone's home page** (same place) makes it the page everyone lands on after
logging in, including people who had picked their own landing page; **Stop opening it after
login** goes back to Dolibarr's home page.

## PayPal sync

With a PayPal **Client ID** and **Secret** on the setup page (PayPal sync), the hourly job
also asks PayPal's Transaction search API for new transactions. Each subscription payment
(PayPal code T0002; others are left alone) is matched to a member: whoever earlier payments
from the same PayPal account went to, else by email, else by a first and last name only one
member has. It is recorded on their card as a subscription from the payment date for the
months it pays (its amount over **PayPal monthly dues**, default 40), with the payment and
PayPal's fee on the bank account with ref PAYPAL, linked to the member. A payment already on
the card, from the CGWManagement dues import or the yearly statement, is not recorded again.
A lapsed member who pays again is a member again. Payments that match nobody wait under
Members, Onboarding, Unmatched payments; once one is assigned, later payments from that
PayPal account match on their own. **Sync PayPal now** on the setup page runs it at once.

PayPal members then get the same reminders and lapse as Givebutter members: the daily job
judges them by what was paid (a month, or the months paid for, from their newest payment),
sends the reminders (a PayPal wording, editable on the setup page), and ends the membership
after the grace period, all through email approval when it is on. They are judged only while
the PayPal sync has run within the last day, so a broken sync never looks like everyone
stopped paying. A failing sync (wrong credentials, Transaction search not switched on) is
emailed to the alerts address and shown under Needs attention. Check, cash and scholarship
members are still kept up by hand.

To set it up: at developer.paypal.com, log in with CGW's PayPal Business account, Apps &
Credentials, **Live**, create an app, tick **Transaction search** in its features (PayPal can
take a few hours to switch it on), and paste its Client ID and Secret on the setup page.

## Reconcile bank accounts

Reconciling is checking every entry in Dolibarr against the account's own record (the
statement), so the books are known to be right. Members, Onboarding (and Banks), **Reconcile
bank accounts** does the matching:

- **PayPal** is read from PayPal through the PayPal sync's connection, from the oldest
  unreconciled entry on, by the button and by the daily job. The account's ref must be
  `PAYPAL`.
- **Givebutter** is read from Givebutter's API the same way (button **Reconcile with
  Givebutter now**, and the daily job): each payment at its full amount with its fee, each
  refund. Givebutter's payouts are not read: each one only moves a payment into the
  Givebutter wallet. Money reaches the bank as a transfer from the wallet, which the bank's
  statement enters, and it is reconciled here once the bank's side is.
  Wallet interest is only on Givebutter's monthly statement: type it on the Givebutter
  account with "interest" in the label (accounting account 4910 Interest income), and the
  daily job reconciles it. No Givebutter upload is needed.
- **Venmo** is read from Venmo's payment and transfer emails every hour, once the Venmo email
  script is set up (Venmo emails, below). Its fees are worked out; the statement CSV is uploaded
  once a year, as the check.
- **Every other account**: upload the monthly statement PDF, or the transactions as
  downloaded from online banking, CSV, Excel, OFX or QFX (Central Bank's Activity export, the US Bank card's download, Givebutter's
  Transactions and Payouts exports, Venmo's statement CSV). Lines above the column names are
  skipped; withdrawals and deposits columns, a single amount column, or PayPal's Gross, Fee
  and Net are all understood. In a statement PDF, dated lines with an amount at the end are
  signed by the section they are in (Deposits, Checks, Withdrawals and other charges,
  Purchases, Payments and credits), checks listed two to a line are read, the year comes from
  the statement period and the ending balance is checked. Checked against three years of
  Central Bank statements. A scanned statement has no text to read. A card export that shows purchases as positive is turned
  around. The same file uploaded twice is read once.

Each statement line is matched to an unreconciled entry of the same account with the same
amount, up to 5 days apart (setup page, Reconciling), the closest first. A payment shown with
its fee matches either a full-amount entry plus a fee entry, or one entry for what was left
after the fee. Matched entries are reconciled with the month (`YYYYMM`) as statement number.
More is matched without anyone: entries typed as one total for many lines (a month of $1
Venmo sodas and their fees, card purchases recorded as the payment that paid them) are matched
to the lines from the 45 days before them that add up to them exactly; and the other half of a
transfer between our own accounts (a Givebutter payout, a card payment) is reconciled once the
side on the other account's statement is. Where an export gives what actually arrived (PayPal's
Net, Givebutter's Payout), the fee is the difference, so no fee line appears where nothing was
taken. An entry no statement shows that has a twin (the same amount a few days away, matched)
is offered as a double entry: **Fix the double entry** keeps the copy linked to the member or
payment and deletes the other. The PayPal sync uses a PayPal entry the treasurer already typed in
(the same amount, three days either side, linked to nothing) instead of adding a second one.

**Rules** (setup page, Reconciling) enter the lines nobody entered: a line that matches no
entry and fits a rule becomes a miscellaneous payment on the rule's accounting account (so
Transfer in accounting books it there), or a transfer between our accounts, and is reconciled.
The built-in rules file processing fees (6300), bank service charges (6310), Secretary of State
charges (6600), soda sales on Venmo (4900), Givebutter dues, class fees and donations (4000,
4300, 4100), PayPal's transfers to the bank, and PayPal, Givebutter and Venmo deposits at
Central Bank as transfers. Each account lists what the rules entered in the last 120 days, with
**Undo** (the entry is deleted and the line waits for a person; no rule takes it again). A rule
is one line, `[account] in: words => 6310 Bank fees` or `[account] out: words => transfer
CENTRAL`; the account and in/out are optional, the first rule that fits wins. Card purchases,
checks and deposits fit no built-in rule: they wait for a person, or a rule you add. Every upload
can be undone: what it reconciled goes back to unreconciled.

Some lines need nobody and are set aside, with a count shown: lines dated before the
account's first entry in Dolibarr (an export reaching back years before the books started),
the same transaction from a second upload (the CSV and the PDF of one month), and lines whose
entry was reconciled earlier by hand. A Givebutter fee the donor chose to cover is not a fee.
Uploading the same file again reads its unmatched lines afresh. What is left is listed per
account, each line with a few words on why it found nothing (the same amount further away, a
different amount that day, or nothing like it at all), with tick boxes to add or leave out many
at once:

- **On the statement, not in Dolibarr**: Add to Dolibarr (makes the entry and reconciles
  it; give it a category or link it afterwards), match it to an entry by hand (for a typo in
  the amount), or Leave out.
- **In Dolibarr, not on the statement** (for days a statement covers): open it to fix or
  delete it, or Reconcile anyway.
- When the statement gives balances (a PDF, or an export with a balance column), it is set
  against Dolibarr: the balance it starts from, money in, money out and the balance it ends
  on, each with the difference. A difference at the start means the opening balance or an
  earlier month is off; in money in or out, entries missing or entered twice. An upload's
  unmatched lines can be forgotten (a wrong file, or the wrong account).

The count is on Needs attention as "Bank lines to check". Cash accounts are never reconciled.

## Bank feeds (Plaid)

With Plaid, the bank and card accounts send their transactions to Dolibarr every hour,
so no statements need uploading. Banks (or CGW), **Bank feeds (Plaid)**:

- **Connect a bank** opens Plaid's own window, where the bank login is typed (Dolibarr never
  sees it). Dolibarr keeps the access Plaid gives back, encrypted, and lists the login's
  accounts. Administrators only.
- Choose which Dolibarr account each one **feeds** (an account whose name or last four digits
  fit is chosen for you) and Save. Accounts left "not fed" are not read.
- Every hour, and on **Read now**, new posted transactions go to Reconcile bank accounts
  exactly like an uploaded export: matched to the entries, entered by the rules, or listed
  for a person. Pending ones wait until they post; one the bank takes back is removed from
  the list. Plaid gives up to two years back on the first read; lines before the account's
  first Dolibarr entry are set aside as usual.
- Each account shows its balance at the bank against Dolibarr's, and the difference (a card's
  balance owed shows as negative, as in Dolibarr).
- When the bank wants the login again, the page shows "the bank wants the login again", Needs
  attention shows **Bank feeds to reconnect** and an alert is sent: press **Reconnect** and log
  in again in Plaid's window. **Disconnect** deletes the access at Plaid and in Dolibarr; what it
  already fed stays in the books.

Set up on the setup page, Bank feeds (Plaid): the Client ID and the secret (Plaid dashboard,
Developers, Keys), the environment (`sandbox` or `production`; each has its own secret) and,
for banks that log in on their own site (OAuth, e.g. US Bank), the redirect address
`https://<your Dolibarr>/custom/onboarding/plaid.php`, entered there and under Allowed
redirect URIs in the Plaid dashboard. Ask Plaid only for the Transactions product.

In the sandbox environment the test bank logs in with `user_good` / `pass_good`. Feed a test
Dolibarr account from it, never a real one, and disconnect when done.

**Moving to production.** Disconnect every sandbox login first (its access does not work in
production, and each hourly read would fail until it is gone). Then put the production secret
on the setup page, set the environment to `production`, and connect each real bank. Banks that
log in on their own site (US Bank) also need CGW's company profile and the OAuth registration
finished in the Plaid dashboard, which can take Plaid a few days per bank. Plaid covers banks
and cards, not Venmo or PayPal: PayPal has its own sync (above), Venmo its payment emails
(below) and statement CSV.

Every Plaid call is logged with Plaid's `request_id`, and every Link session with its
`link_session_id` (Dolibarr's log, and the message when Plaid's window fails): give these to
Plaid's support when asking about a connection.

## Venmo emails

Venmo has no API, but it emails every payment. A Google Apps Script in the mailbox that gets
those emails reads Venmo's payment emails for the organization's Venmo profile every hour and
reports the payments to Dolibarr, which puts them on the Venmo account as statement lines:
matched to entries, entered by the rules (sodas), or left for a person, as with an upload.
Each payment is known by its Venmo transaction id: two payments with different ids are two
payments, however alike (a second $1 soda a few days after the first is never set aside as a
copy of it). Venmo's statement CSV, when uploaded, is matched to them by the same ids; its
summary row gives the month's beginning and ending balance, and a payment it shows paid with a
card or bank (not the Venmo balance) is left out.

- **What the script reads and sends.** It only lists mail from venmo@venmo.com that names the
  organization's handle (`@columbiagadgetworks`), and only uses an email Gmail confirmed came
  from Venmo (DMARC or DKIM) that says "Sent to" or "Sent from" that handle. Personal Venmo
  payments in the same mailbox name the person's own handle and are never sent. From each
  payment it sends the Venmo transaction id, date, amount, in or out, the other person's name
  and the note. With `VENMO_BANK` set (the last 4 digits of the organization's bank account), it
  also reads Venmo's "Standard transfer initiated" emails, and sends only the transfers to that
  account (id, date, amount, bank name); a transfer to any other account (a personal one) is
  never sent. Its Google permission is read-only mail (`gmail.readonly`), plus calling Dolibarr
  and running on a timer. Google's permission covers the whole mailbox; the code is what keeps
  it to Venmo's emails, and it is short enough to read (`google/venmo-email.gs`).
- **What it leaves out.** Payments from the organization's profile paid with a card or bank
  (they are not in the Venmo balance), pending ones, and Instant transfers (their fee is not in
  the email). Emails it cannot read are counted in the report.
- **Venmo's fee is worked out.** Its emails don't show it, but it is a formula: 1.9% + $0.10 on a
  payment received, rounded down to the cent (setup page, Venmo fee; it matched every fee on the
  2026 statements). Each payment's fee comes in with it, and the `Fee:` rule enters it.
- **Signed reports.** Each report is signed (HMAC-SHA256 of the time and body) with the secret
  on the setup page and must be at most 15 minutes old; anything else is refused. A payment
  already kept (by its Venmo id) is never kept twice.
- **The statement is a yearly check** (Reconcile bank accounts, the Venmo account: the year's
  statement CSVs). A line the emails already gave (same Venmo id and amount; a transfer, which
  Venmo's email gives another id, by amount and a date at most 3 days away) is not kept again.
  A fee that differs from the worked-out one adds only the difference ("Fee: difference from
  the worked-out fee", entered by the `Fee:` rule). Lines the emails missed come in as usual,
  and the year's ending balance shows whether anything is still missing. Upload a month sooner
  when the report says emails could not be read.
- **Transfers to the bank** come in as "Standard Transfer to ..." lines. A rule such as
  `[Venmo] out: Standard Transfer => transfer CENTRAL` enters each one as the transfer, and the
  bank's deposit then matches it.
- **Silence is noticed.** The script reports every hour, payments or not. Two days without a
  report: an alert, and Needs attention shows it.
- With the emails on, Venmo sodas no longer need typing in by the month: the soda rule enters
  each one as it arrives. Keep typing them by the month and they are matched as before, as long
  as the month's total is in Dolibarr before its sodas arrive; otherwise the rule enters them
  first and the typed total shows up as unmatched.

**Setting it up**

1. In Dolibarr, setup page, **Venmo emails**: type a long random string as the secret (for
   example from `[guid]::NewGuid()` twice in PowerShell, dashes removed) and Save. The page
   then shows the address for the script. It is on This Dolibarr's public address, which only
   lets `/custom/onboarding/public/` through. The Venmo account is the one with ref `VENMO`
   unless set there.
2. At [script.google.com](https://script.google.com), signed in to the Google account that
   gets Venmo's emails: **New project**, named Venmo to Dolibarr. Replace `Code.gs` with
   `google/venmo-email.gs`.
3. **Project Settings** (gear): tick **Show "appsscript.json" manifest file in editor**. In the
   editor, replace `appsscript.json` with `google/venmo-email.appsscript.json` (it turns on the
   Gmail service and asks for read-only mail).
4. **Project Settings, Script properties**: `DOLIBARR_URL` = the address from step 1,
   `DOLIBARR_SECRET` = the secret from step 1. `VENMO_BANK` = the last 4 digits of the
   bank account Venmo transfers to, as its transfer emails show it (`····1234`), to send those
   transfers too. `VENMO_HANDLE` only if the handle is not `columbiagadgetworks`.
5. In the editor, pick **setup** and **Run**; allow what Google asks. It makes the hourly timer
   and sends the first report; the setup page shows it under Venmo emails.
6. Optional: pick **venmoBackfill** and Run to send the last 60 days (`BACKFILL_DAYS` to change).

The script's **Executions** list shows each run. When a run fails Google emails the account
owner; "Dolibarr did not take the report: HTTP 403" with a Cloudflare page means Cloudflare's bot
protection stopped it: allow `/custom/onboarding/public/venmo.php` in a Cloudflare WAF skip rule.
After changing the script's code nothing else is needed (it is not a web app).

## Security and records

What the information security and records policy (`governance/policies/information-security.md`
in cgwmanagement) asks Dolibarr to do by itself:

- **Logins end with the role.** A Dolibarr login linked to a member card is disabled when the
  membership ends, and an administrator's when their member card no longer has an officer tag
  (`president`, `vice-president`, `secretary`, `treasurer`). The person and the security owner
  are emailed first; the login goes 3 days later unless it is put right (the membership
  renewed, the tag put back). The security owner then gets the list of other accounts to remove
  them from. Logins not linked to a member card (script accounts, the first administrator)
  are left alone, and the last working administrator is never disabled. Link each officer's
  user to their member card, or this does not cover them.
- **Old bank data goes.** Bank transactions read from the banks (statement lines, bank feeds)
  and uploaded statement files older than 7 years are deleted by the daily job. The Dolibarr
  bank entries (the books) stay.
- **Access review** (Members, Onboarding, Access review; administrators only): every login, its
  member card and officer tags, its last login and what the policy says about it, and the
  records past their retention time. Go through it each April for the yearly review.
- **Yearly access review.** On 1 April (setup page, Security) the security owner is emailed
  the review's steps with what Dolibarr knows now: every login and its state, the other
  accounts to check, and records past their retention time. They are reminded every 7 days
  until they press **Access review done**, behind their own link in the email (no login) or on
  the Access review page, which also lists each year's review and who did it. Needs attention
  shows it while it is open.
- **Monthly security check:** `.github/workflows/security-scan.yml` scans the images the CGW TrueNAS runs
  (`.github/scan-images.txt`) and this repository with Trivy on the 2nd of each month, and files
  an issue labelled `security` with the findings and the month's update checklist. Findings
  that were checked and do not apply are in `.github/trivyignore.yaml`, each limited to the
  file it was found in, with its reason and a review date. The issue lists them as accepted
  instead of counting them, and each counts again once its review date has passed.
- **Security checks emailed:** every day the daily job reads the open issues labelled `security`
  in this repository (public, so no token is needed) and emails the security owner when one
  appears, then every 7 days until it is closed. From day 14 the email is marked **Overdue**:
  the policy fixes critical and high findings within 14 days. Needs attention shows **Security
  checks open**, urgent once one is overdue. When GitHub cannot be read nothing changes, and
  after three days the alerts address is told. The scan also assigns its issue to the security
  owner's GitHub login (repository variable `SECURITY_OWNER_GITHUB`).

Set on the setup page, Security: the security owner's email (empty: whoever holds the
`security` tag, or with nobody tagged, the secretary), removing logins on or off, the other
accounts to remove people from, the years bank data is kept, and the repository whose security
issues are read (`off` to stop).

## Yearly filings

CGW, **Yearly filings** runs the IRS return (Form 990-N while gross receipts stay under
$50,000) and the Missouri annual registration report from the treasurer's inbox. The fiscal
year comes from Setup, Company (fiscal year start month: June), the EIN from professional ID
1 and the charter number from professional ID 2; the setup page (Yearly filings) can
override each.

1. **Statements.** 15 days after the year ends (mid June), the daily job opens the year and
   emails whoever holds the `treasurer` tag (else the `president`) a link to a page that needs
   no login. It lists each money account's statements for the twelve months, and the yearly
   reports on the setup page (Givebutter's transactions report, any 1099-K, Venmo, the cash
   box). Files named with their month (`2025-06.pdf`, `June 2025.pdf`) are sorted by
   themselves; others ask which month. A month already reconciled in Dolibarr's bank module
   counts without a statement, and an account or report that does not apply can be marked
   none. The treasurer presses **All uploaded** when done (with a reason, if anything is
   still missing). Reminded every 7 days until then.
2. **Filing.** That sends a second email with everything to type into the IRS e-Postcard
   (EIN, tax year dates, legal name, address, principal officer, website, the $50,000
   answer) and the link to file it. It also gives Dolibarr's estimate of gross receipts with
   where it comes from: money in on the accounts, Givebutter dues and training fees, leaving
   out transfers between our own accounts and payouts of money already counted, or the books'
   income accounts once Accounting is used. It gives the three-year average that decides
   990-N or 990-EZ, and the officers for the Missouri report with its link. Buttons on the
   page: **IRS return filed** and **State report filed**. For a 990-N year, "Gross receipts
   were $50,000 or less" is ticked, and no amount is asked; untick it to give the form and
   the amount reported (kept for next year's three-year average). Upload the IRS's
   confirmation (its acceptance email as a PDF, or a screenshot of the submitted page) to keep
   it with the year's records. Reminded every 7 days until
   both are pressed.
3. **The board.** 30 and 7 days before the IRS due date (15 October), and on it, the rest of
   the board (president, vice president, secretary, directors) is emailed where it stands,
   each with their own link to the page. The same happens before the state due date (27
   October). When both are filed, the treasurer and the board get a short summary.

A **question** box on the page emails the president. Every email goes through email
approval like any other. Needs attention shows the open year, urgent within two weeks of a
due date. A year that ended before this existed shows as "not tracked": start it, or record
it as filed outside Dolibarr (dates and gross receipts) on Yearly filings. The statements
are kept under `onboarding/filing/<year>/` in Dolibarr's documents. Members, Onboarding has
the same page; give board members the right "See yearly tax filings".

### Updating to 0.18

Update from GitHub. On-the-spot trainings need the website's booking page with the trainer
button (ColumbiaGadgetWorks/website); without it, nothing changes.

### Updating to 0.17

Update from GitHub. The yearly access review now comes from the module on 1 April; delete
any "Access review" task made for it in Projects. To send the first one now, use **Send this
year's review now** on the Access review page.

### Updating to 0.16

Update from GitHub. Then tag the security owner's member card `security` (Brad for now; with
nobody tagged, the secretary gets the security emails), or enter an email on the setup page,
Security. Open Access review and make sure each officer's login shows
their member card and officer tag: a login with none is left alone, and an administrator
linked to a card without an officer tag is warned and disabled 3 days later.

### Updating to 0.15

Update from GitHub (it turns the module off and on, which adds the tables). For bank feeds,
enter the Plaid keys on the setup page, then follow Bank feeds (Plaid) above. Statement
uploads keep working for accounts that are not fed.

### Updating to 0.14

Update from GitHub (it turns the module off and on, which adds the tables). Reconcile
bank accounts is new too: press **Reconcile with PayPal now** there, then upload each other
account's export, oldest month first. Then, on CGW,
Yearly filings, record FY2026 as filed (990-N filed August 2026, Missouri report 29 August
2026) so it is not shown as "not tracked". Check Setup, Company has the address, fiscal
year start month June, and the EIN and charter number as professional IDs 1 and 2. Make sure
the treasurer's member card has the `treasurer` tag.

### Updating to 0.13

Update the module with the command above one last time (it adds **Update from GitHub**),
then disable and enable **Member onboarding**, so the CGW left menu appears. From then on,
use **Update from GitHub** on the setup page.

### Updating to 0.12

Update the module, then disable and enable **Member onboarding** once, so the top menu
**CGW** appears.

### Updating to 0.10

Update the module, then disable and enable **Member onboarding** once (the new table for
PayPal payments). From 0.11 the daily job also puts back end dates that 0.8.2 to 0.10 held
at "tomorrow" for PayPal and Legacy members.

## Needs attention

Members, Onboarding, **Needs attention** lists everything flagged for someone to check, with
a count and a link to where it is dealt with: emails waiting for approval, problems Dolibarr
emailed about that have not cleared (website, Givebutter, votes), scheduled jobs that failed
or are over two hours late (Dolibarr's scheduler has stopped), unmatched dues payments, dues
payment problems, badges to turn on or off, purchase requests to decide or pay, training
bookings that need someone, trainer dues credits, overdue deadline tasks, and the yearly tax
filings. Each line only
shows for people who may act on it. The same list, without the empty lines, is the **Needs
attention** box on Dolibarr's home page; it is added to the home page when the module is
enabled, and can be added or removed with the home page's box picker.

## Email approval

With an **Approver** set on the setup page (Email approval), every email Dolibarr sends to
anyone not on the **Never held for** list waits for that person. That covers this module's
emails and Dolibarr's own (password resets, mass emailings, anything sent through Dolibarr's
mail class), using Dolibarr's `sendMail` hook. The approver gets a copy of each, with its
attachments, and three buttons:

- **Approve**: send this one, exactly as written.
- **Approve, and always allow this kind**: send it, and from now on send this kind without
  asking.
- **Reject**: never send it.

A kind is where the email comes from in the code plus the fixed start of its subject, for
example `OnboardingService::lapse | your columbia gadget works membership has ended`, so
allowing one kind never lets another through. A mass emailing is one kind per mailing and is
approved once for all its recipients. An email with any recipient not on the exempt list is
held whole. The approver is always exempt. The buttons open a page that shows the email and
waits for a press, so mail scanners opening links do nothing.

Members, Onboarding, **Email approval** (admins) lists what is waiting, with the same
buttons; the kinds, where **Always allow** can be turned off again; and what was decided
lately. The daily job emails the approver a list of anything waiting more than a day and
deletes decided emails after 90 days. A rejected email is simply not sent; whatever caused
it (a lapse, a booking) has still happened. Emptying **Approver** turns it all off.

The code that sends an email is told it was sent when it is held, so nothing else changes:
held emails just arrive later. Time-sensitive ones (password resets, signup links, booking
confirmations, trainer reminders) arrive only once approved, so approve those quickly or
allow their kinds.

### Updating to 0.9

Update the module, then disable and enable **Member onboarding** once: the hook that holds
emails, the two new tables and the home page box are only set up when the module is enabled. Then set
**Approver** and **Never held for** on the setup page.

## Discord approvals

With an **Approvals channel ID** set on the setup page (Discord approvals), approvals and
alerts also go to Discord, through the website's bot:

- Everyone asked to decide a **purchase request** (the treasurer, the president, a zone
  boss) or a **held email** (the email approver) gets a private thread in that channel that
  only they can see (and the server's admins). It holds the details, the receipts or the
  email's attachments, and the buttons: Approve and Reject (with an optional reason, sent to
  the member) for a purchase request; Approve, "Approve, always allow this kind" and Reject
  for an email. Only the person asked can press them. Once it is decided, by Discord or by
  the email link, the message says what happened and the buttons go.
- **Alerts** (see Alerts) go to one private thread, Alerts, with the people alerts go to.
- **Trainers**: "Will you be there?" (I'll be there / I can't make it, which asks for an
  optional word to the trainees first), "Another booking" and the day's list (I can't make
  it any more), and after a session "How did it go?" (Showed up, I trained them / Did not
  show up / Other, with a comment for the secretary). A tool training class's list comes
  with "Everyone listed was trained" and a list to pick who was (up to 25 people).
- **Free classes**: the instructor's (and the class maker's) list the day before, with
  "Everyone came" and a list to pick who came, answered after the class starts; it closes 3
  days after the class.
- **Deadline reminders** and their escalations, with **Mark complete**.
- **The yearly access review**, with the whole checklist attached and **Access review done**.
- **Yearly filings**: the treasurer's (and the board's, near the due date) steps, with a
  button to their own filing page; uploads and "filed" stay on that page.

A question settled some other way (the email's link, a page in Dolibarr, the session
passing) loses its buttons within 15 minutes, with what happened. Emails to trainees, class
attendees and other members stay email.

Who is who: **Discord user ID** on the member card (right-click the person in Discord, Copy
User ID; needs Developer Mode). When it is empty, the website looks up their **Discord
handle** in the server the first time and the ID is kept on the card. The setup page lists
everyone who may be asked and whether Discord can reach them.

One Discord account, one member card: when an earlier active card already has the same user
ID or handle (case and a leading `@` ignored), the later card is reached by email only, so
nobody gets two ballots. The setup page shows it as "Same Discord account as …".

**Send me a test on Discord** (under "Who is asked on Discord") asks only the person pressing
it, found by the email on their Dolibarr user, with buttons that change nothing. **Only these
people, for now** limits Discord to the emails listed, so it can be tried out quietly;
everyone else keeps getting email.

**Also email**: 1 (the default) emails people as before, as well as Discord. 0 emails only
the people Discord cannot reach. Anything Discord does not take (the website or Discord is
down, the person is not in the server) goes by email.

The website does the Discord side (`/api/discord/notify`, and the button presses come back
through `api.php?action=discorddecide`); see the website's README for the bot's
permissions. The channel itself should let members read but not send messages or create
threads; the bot needs View, Send Messages, Create Private Threads, Send Messages in Threads,
Manage Threads, Embed Links and Attach Files there.

### Member votes on Discord

With a **Voting channel ID** set as well, member votes (see Member votes) run on Discord:

- Each voter Discord can reach gets **one private thread** in the voting channel for the whole
  vote: the notice (with **Run for a board seat**, the same page as the email's link), the
  reminder the week before, and the ballot with a **Vote** button. Members Discord cannot
  reach get the emails as before; "Also email" decides whether the others get them too.
- **Vote** opens the ballot on screens only the voter sees: one question at a time, with the
  candidates' statements and a link to the proposed text, then a page to check the answers
  before **Cast my ballot**. Nothing is stored until it is cast, and then exactly as from the
  email ballot: the roll records the day they voted, the answers only add to the counts. The
  thread only ever says that they voted. A member can vote from either place, once.
- The notice, each bylaw question (with a public thread to discuss it, in place of a pull
  request), the opening and the result are **posted in the channel**, mentioning no one.
  Never for a practice vote, and not while **Only these people, for now** is set. With the
  GitHub token set, the result is posted on GitHub as well.
- The Secretary and the President get the vote's messages in their own thread in the
  **approvals** channel, each with the steps that can be taken now as buttons (Send notice,
  Send reminder, Open voting, Remind non-voters, and Close for a practice vote) and a link to
  the vote panel, where questions and candidates are edited. Send notice and Open voting ask
  to confirm. A tiebreak comes as a list of the tied candidates to pick the winner from.
- Ballots on Discord go out with the 15-minute job, at most 40 a run (5 when the vote panel
  is open), so a large roll takes a few runs; emails go out as before.
- When only a member role may see the voting channel, set **Voter role ID** to that role. The
  website then checks each voter has the role before making their thread; a voter without it
  (or no longer in the server) is emailed instead, so nobody gets a ballot they cannot open.

### Updating to 0.38.5

Update the module from the setup page. If the voting channel is for one role only (members),
put that role's ID in **Voter role ID** (Discord approvals). The website's Worker must have
the matching change (it answers `no-role`); an older Worker ignores the setting.

### Updating to 0.34

Update the module from the setup page (it turns itself off and on, which loads its new style
sheet). The CGW home page changes:

- Quick links come right after Needs attention, in groups (Members, Money, Reminders and
  setup), each with an icon; Members is now **List members**. A button whose page someone may
  not open is left out for them.
- Needs attention shows tiles like the numbers, urgent ones first with a red edge.
- Dues is now **Money**, with approved purchases not yet paid and purchases paid this month.
- Upcoming trainings and Deadlines are left out when empty (`empty: show` keeps a list).
- A half-width section stays half wide when it is alone on its row (Bank accounts).

A layout saved on the setup page keeps its own sections; **Reset homepage** takes the new ones.

New setting **Hide top menus** (CGW home page section): top menu codes to hide for everyone,
e.g. `billing` for Billing | Payment, whose Invoices and Taxes modules must stay on for
Accounting.

### Updating to 0.35

Update the module from the setup page. The CGW home page changes:

- It is dark by default. The **Light** / **Dark** toggle at its top right switches it for
  that person only (a user setting, kept across devices); the rest of Dolibarr is unchanged.
- **Reset homepage** (Quick links, Reminders and setup; admins) puts the layout back to the
  CGW default, or says it already is. The setup page's button has the same name and is now
  always shown.
- The setup button is now **CGW setup**.
- When the CGW home page is the landing page, the site's own address (`/`) opens it at any
  time, not only right after logging in. The **Home** top menu still opens Dolibarr's own home
  page. (This uses a new hook, so the Update must turn the module off and on, as it does.)

0.35.1 makes the labels under the numbers easier to read in dark mode.

A layout saved on the setup page keeps its own buttons: add `- Reset homepage: reset`, or press
Reset homepage on the setup page to take the new default.

### Updating to 0.33

Nothing to do in Dolibarr. Make the voting channel (members may view it and send messages in
threads, not send messages in the channel), give the bot there the approvals channel's
permissions plus **Create Public Threads**, and set **Voting channel ID**.

### Updating to 0.32

Nothing to do: the new questions use the same table and settings. While **Only these
people, for now** lists anyone, nobody else is asked on Discord.

### Updating to 0.29

Update the module, then disable and enable **Member onboarding** once: the new table and
the **Discord user ID** member field are only set up when the module is enabled. Then set
**Approvals channel ID** on the setup page.

## Access requests

Members ask for access to CGW services (authentik groups first; later GitHub teams,
Vaultwarden and Tailscale), decided by the role-tag holders, and lose it again when their
membership lapses. Everything is behind the setting **Access requests** (setup page), **off** by
default. While it is off nothing new shows and nothing runs.

Turned on, administrators get **Members → Onboarding → Access services**:

- The catalogue: each service has an id, a name, a mode (on request, automatic, or follows a
  role), its targets (a JSON list such as `[{"type":"authentik","group":"cgw-member"}]`; one
  approval gives them all), approver roles and how many approvals it needs, what a member
  needs to ask (`membership`, `role:<tag>`, `training:<tool id>`), Protected (never taken away
  automatically) and In use. The authentik groups `cgw-admin` and `cgw-board` are refused.
  A service nobody has asked for or been given can be deleted; otherwise untick In use.
- **Log**: every catalogue change, grant, pause, resume, removal and error, newest first.
  Rows are never changed or deleted.

Member cards get **GitHub username** and **Tailscale login** fields, shown only while the
setting is on.

Grants go through a provisioner per target type (`class/provisioner/`, the
`OnboardingProvisioner` interface): `authentik` (below) and the sandbox's fake one.

Member cards get an **Access** tab (administrators): each service in use, what the member
holds of it, and **Grant**, **Pause**, **Remove** and **Check** by hand. Every step goes to the
log.

### authentik groups

A target `{"type":"authentik","group":"cgw-dolibarr"}` puts the member in that authentik group
and takes them out again, through authentik's API with the token of the service account
`svc-dolibarr-access` (setup page, Access requests: **authentik address** and **authentik
token**).

- The person is found by the email on their member card (case ignored), else by the authentik
  account id stored when it was first given. Two accounts with the same email, a turned-off
  account or a service account are refused, for a person to sort out in authentik.
- No account: a single-use invitation to the sign-up flow (`cgw-invite`, valid 7 days) is
  made with their email and the group in `fixed_data` (`email`, `cgw_group`, `name`), so
  signing up gives the access. The grant shows as **invited**; Grant again after they sign up
  turns it active. An open invitation is reused, not doubled. The link is shown once to whoever
  pressed Grant, to send themselves; it is never written to the log.
- Pause and Remove both take the person out of the group (authentik has no paused membership).
  The account itself is never changed: the token cannot, so turning an account off stays a
  step done by hand in authentik.
- Only the groups in **authentik groups Dolibarr may change** are touched (default
  `cgw-dolibarr`, `cgw-vaultwarden`, `cgw-litellm`), and never `cgw-admin` or `cgw-board`,
  whatever that setting says. The service account's role in authentik limits it the same way.
- A timeout, a 429 or a 5xx is kept on the grant as a retryable error; anything else (the token
  refused, a missing group) needs a person.
- **Check the authentik connection** (setup page, Keys Dolibarr holds) reads who the token is
  and whether the groups and the sign-up flow exist, and changes nothing. It also works while
  Access requests is off, so the token can be tried first.

### Members asking, approvers deciding

- The request page is `/custom/onboarding/public/access.php` on the Dolibarr address (no login;
  link it from the website). A member types their email; if it is on a member card, a link is
  mailed to that address. It works for 24 hours. The page answers the same for any email, and
  allows 3 links a day per email and 10 an hour per address. The website can ask for the link
  too (`api.php?action=accesslink`, `{email, ip}`), behind its own Turnstile.
- The link shows the services **on request** that are in use, which ones the member may ask for
  (what the service requires: paid-up membership, a role tag, a training), and what they
  already hold or asked for. They say why and press **Ask for it**, or withdraw a request.
- The approvers are the members holding one of the service's **approver roles**, else the
  security owners (setup, Security). Nobody decides their own request. Each approver is asked
  on Discord when they are on it (Approve, Reject with a reason), else by email with Approve
  and Reject links; opening a link decides nothing, its button does. Administrators can decide
  on **Members → Onboarding → Access services → Requests** too.
- One rejection ends it, and the member gets the reason. Once enough have approved (the
  service's approvals needed, at most the number of approvers) every target is given and the
  member is told, with the sign-up link when they had no authentik account yet.
- A grant that fails (authentik down) is tried again every 15 minutes, 5 times, then the
  administrators are alerted; the member gets an email once it works.

### The nightly check

A step of the daily job. For every grant:

- A member who stops meeting a service's requirements (dues unpaid past the 30-day grace, the
  same setting as the dues reminders) is warned by email, and paused 3 days later unless they
  renewed. Paused for a lapse, it comes back by itself the night after they renew. Paused by an
  administrator, it does not.
- Paused for more than 90 days (not by an administrator): removed.
- Invited: active once the account exists.
- **Automatic** services are given to every member who meets their requirements (25 a night at
  most), with the sign-up link mailed to anyone without an account. **Follows a role** services
  (requires `role:<tag>`) are given with the role and removed, without a warning, when the tag
  is taken away.
- Protected services are never paused or removed.

It starts as a **dry run**: it changes nothing and emails the security owners what it would do
(only when that changes), together with any authentik group whose members differ from the
grants (drift, only ever reported). Turn on **Nightly access check acts** in setup once those
emails look right. Even then it stops, alerts and changes nothing if more than 3 pauses or
removals (or more than 15% of the active grants) would happen in one night; an administrator
can then run it past the limit once from **Access services → Nightly check**. While the
Givebutter or PayPal sync is more than two days old nobody is warned or paused.

**Import who is already in the groups** (same place) records as grants the people already in
each service's groups, so the nightly check knows them; it shows what it would record first,
and lists group members on no member card. Nothing changes in authentik.

### Keys Dolibarr holds

While Access requests is on, the setup page lists every key it holds (the authentik token,
the website key, Givebutter, PayPal, Plaid, the Venmo and calendar script secrets, the GitHub
token for votes) with the day it was put in and a **Rotate by** date. Saving a new key sets both
(rotate by a year later); the date can be changed there, and an empty date means no reminder.
From 14 days before the date the daily job emails the security owner, once a week, until a new
key is saved. Keys put in before 0.39 show "not noted" until replaced or given a date.

### Updating to 0.40.1

Update the module from the setup page. Nothing to set: a practice vote now goes only to the
board members in **Only these people, for now** while that is set.

### Updating to 0.40

Update the module from the setup page. Nothing changes until **Access requests** is on. To start:

1. Make the services in **Access services** (for example `cgw-member`, automatic, requires
   `["membership"]`), and press **Import who is already in the groups**, then **Record them**.
2. Turn **Access requests** on, leaving **Nightly access check acts** off, and link the request
   page from the website.
3. Read the dry-run emails for a couple of weeks, then turn **Nightly access check acts** on.

### Updating to 0.39

Update the module from the setup page (it turns itself off and on, which adds the Access tab
to member cards). Then, with **Access requests** still off:

1. Setup page, Access requests: **authentik address** `https://auth.comogadget.casa`,
   **authentik token** the `svc-dolibarr-access` API token. Save.
2. **Check the authentik connection** (under Keys Dolibarr holds): it should say connected as
   `svc-dolibarr-access`, all three groups found, and invitations going to `cgw-invite`.
3. Delete the token file the account was set up with.

### Updating to 0.36

Update the module from the setup page (it turns itself off and on, which creates the four
`llx_onboarding_access_*` tables and the two member fields). Leave **Access requests** off.

## Deadline reminders

Any Dolibarr project task can nag the people assigned to it until it is done. Use it for board
deadlines: the 990-N, the Missouri annual registration, the insurance renewal.

Projects, **Deadline reminders** lists every task with a reminder set, when the next reminder
and the escalation go out, and who is assigned. **Send due reminders now** does today's work
straight away; otherwise the daily scheduled job does it.

To set one up, create a project (for example "Board deadlines") and in it a task:

- **Start date**: the first reminder goes out on this day. **End date**: the due date.
- **Assigned to**: the people who get the reminders. Their user card needs an email address.
- **Remind assignees every (days)**: 7 for weekly. Reminders keep going, past the due date
  too, until the task is at 100%.
- **Escalate this many days before due** and **Escalation group**: if the task is still open
  that close to the due date, everyone in the group (for example a "Board" user group) gets
  one email. People assigned to the task are left out; they already get the reminders.
- **Repeat every year**: when the task is done, a copy for next year is made with the same
  people and settings, dates one year later.

Every reminder has a **mark complete** link. It works without logging in to Dolibarr, is
signed for that one task and person, and asks for a button press before changing anything,
so a mail scanner opening the link does nothing. Setting the task to 100% in Dolibarr works
too.

Example: taxes due 1 January, can start 1 December. Start 1 Dec, end 1 Jan, assigned to the
treasurer, remind every 7 days, escalate 14 days before due to the Board group, repeat every
year. The treasurer hears on 1, 8, 15, 22 and 29 December until it is done; the rest of the
board hears once, on 18 December, if it is not.

Updating from 0.4: the module now needs the **Projects** module (it is switched on with this
one). Disable and enable **Member onboarding** once so the task fields, the table and the
scheduled job are created.

## Fields on the member card

The module and the CGWManagement scripts (`dolibarr/scripts/bootstrap.py`) share one set of
extra fields on members. The module creates the ones it uses when it is enabled; the scripts
create those plus a few of their own (home zone, orientation date, storage bin). The names
must stay identical in both places.

| Field | Type | Set by |
|---|---|---|
| `member_code` | text, unique | import, staff. The badge label, e.g. CGW-13. |
| `credential_id` | text | import, staff. A fob serial, keypad slot, or an old physical key. |
| `access_enabled` | yes/no | import, staff. Mirrors the door system; the module only reports it. |
| `waiver_date`, `agreement_date` | date | the module, when the applicant signs online; staff for a paper copy. |
| `id_verified` | yes/no | the module on upload, or the import (`license` column). |
| `discord_handle` | text | the module from the signup form. |
| `payment_channel` | Givebutter / PayPal / Check / Cash / Venmo / None | the module (Givebutter) or staff. Only Givebutter members are chased for dues. |
| `payment_state` | none / active / past_due / cancelled / lapsed | the module. |
| `dues_waived_until` | date | staff. Scholarships and board-approved pauses. |
| `notify_events`, `notify_news` | yes/no | the module from the signup form. |
| `trained_on`, `trainings_given` | text, number | the module, after each training. Read-only; only this module uses them. |
| `discord_id` | text | staff, or the module when the website finds the person by `discord_handle` (see Discord approvals). Only this module uses it. |
| `github_username`, `tailscale_login` | text | staff. For access requests (shown only while they are on). Only this module uses them. |

`discord_handle`, `waiver_date`, `agreement_date`, `id_verified`, `payment_state` and the two
notify flags are also mirrored onto the contact the module creates at signup.

Installs made before October 2026 had these as `onb_*` fields. Enabling the module (or
re-enabling it) moves the data across and removes the old fields.

## How Givebutter is matched

Givebutter documents prefilling the checkout with an amount and a frequency only. The join
page also passes the name and email in case the form picks them up, but a payment is matched
to an applicant by the email actually typed at checkout. The join page tells the
applicant which address to use. Once a payment has matched, the Givebutter contact and plan
ids are remembered and used from then on. Only payments to the configured campaign count,
and a recurring plan only affects membership after it has paid dues at least once, so a
member's separate monthly donation cannot cancel their membership.

## License

GPL-3.0-or-later, the same as Dolibarr.
