<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * The approve and reject links in purchase request emails. No login: each link is
 * signed for one request, one person and one action (see OnboardingPurchase::link).
 * Opening a link only shows the request, because mail scanners open links on their
 * own; it is decided only when the button is pressed. The button carries a token with the
 * time the page was shown: a press without it, or straight after the page loaded (a
 * scanner pressing buttons), shows the page again and decides nothing. After a press the
 * browser is sent back to the link (so reloading does not press again), and the page says
 * what is true now: whoever approved sees that they approved, even after a double press.
 *
 *   GET  .../custom/onboarding/public/purchase.php?p=REQUEST&e=EMAIL&a=approve|reject&k=SIGNATURE[&r=RESULT]
 *   POST the same plus t=TOKEN, from the button; answered with a redirect to the GET
 *   GET  ...&a=view&n=1&k=SIGNATURE   one attached receipt, for the person the link was made for
 */

if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}

$res = 0;
foreach (array('../../main.inc.php', '../../../main.inc.php', '../../../../main.inc.php') as $path) {
	if (!$res && file_exists(__DIR__.'/'.$path)) {
		$res = @include __DIR__.'/'.$path;
	}
}
if (!$res) {
	http_response_code(500);
	die('Include of main fails');
}

dol_include_once('/onboarding/class/purchase.class.php');

/**
 * @param string $title Heading
 * @param string $html Body, already escaped
 * @param int $code HTTP status
 * @return never
 */
function onboarding_purchase_page($title, $html, $code = 200)
{
	global $db;
	http_response_code($code);
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex');
	header('Referrer-Policy: no-referrer');
	$org = dol_escape_htmltag(getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Dolibarr'));
	print '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
	print '<meta name="robots" content="noindex"><title>'.dol_escape_htmltag($title).' - '.$org.'</title>';
	print '<style>body{font-family:system-ui,sans-serif;max-width:36rem;margin:3rem auto;padding:0 1rem;line-height:1.5;color:#222}';
	print 'h1{font-size:1.4rem}.meta{color:#555}dl{display:grid;grid-template-columns:8rem 1fr;gap:.2rem 1rem}dt{color:#555}dd{margin:0}';
	print 'button{font-size:1.05rem;padding:.6rem 1.4rem;border:0;border-radius:6px;color:#fff;cursor:pointer}.go{background:#2d6a4f}.no{background:#9b2226}';
	print '.ok{color:#2d6a4f;font-weight:600}</style></head><body>';
	print '<p class="meta">'.$org.'</p><h1>'.dol_escape_htmltag($title).'</h1>'.$html.'</body></html>';
	$db->close();
	exit;
}

$id = (int) GETPOST('p', 'int');
$email = OnboardingService::cleanEmail(GETPOST('e', 'alphanohtml'));
$act = GETPOST('a', 'aZ09');
$key = GETPOST('k', 'alphanohtml');
$n = (int) GETPOST('n', 'int');
$purchase = new OnboardingPurchase($db);

if (!isModEnabled('onboarding') || !$purchase->verify($id, $email, $act, $key, $n)) {
	onboarding_purchase_page('Link not valid', '<p>This link is not valid. Ask the treasurer to send it again.</p>', 403);
}
$row = $purchase->fetch($id);
if (!$row || $row->status == 'draft') {
	onboarding_purchase_page('Request not found', '<p>This request no longer exists.</p>', 404);
}

if ($act == 'view') {
	$path = $purchase->filePath($row, $n);
	if ($path === '') {
		onboarding_purchase_page('Not found', '<p>That receipt is not there.</p>', 404);
	}
	$types = array('pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'application/octet-stream');
	$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
	header('Content-Type: '.(isset($types[$ext]) ? $types[$ext] : 'application/octet-stream'));
	header('Content-Disposition: inline; filename="'.$row->ref.'-receipt-'.$n.'.'.$ext.'"');
	header('Cache-Control: private, no-store');
	header('X-Content-Type-Options: nosniff');
	readfile($path);
	exit;
}

$member = $purchase->memberById((int) $row->fk_adherent);
$who = $member ? trim($member->firstname.' '.$member->lastname) : 'A member';
$facts = '<dl><dt>Request</dt><dd>'.dol_escape_htmltag($row->ref).'</dd>';
$facts .= '<dt>From</dt><dd>'.dol_escape_htmltag($who).'</dd>';
$facts .= '<dt>Zone</dt><dd>'.dol_escape_htmltag($row->zone).' (available now '.dol_escape_htmltag(OnboardingPurchase::money($purchase->available($row->zone))).')</dd>';
$facts .= '<dt>Amount</dt><dd><strong>'.dol_escape_htmltag(OnboardingPurchase::money($row->amount)).'</strong>'.($row->kind == 'purchase' ? ' (estimate: tax, shipping and fees may be added)' : '').'</dd>';
$facts .= '<dt>Kind</dt><dd>'.dol_escape_htmltag(OnboardingPurchase::KINDS[$row->kind]).'</dd>';
if ($row->kind == 'purchase') {
	$lines = array();
	foreach ($purchase->items($row) as $it) {
		$lines[] = dol_escape_htmltag(OnboardingPurchase::money($it['price'])).' &nbsp;'.dol_escape_htmltag($it['link']);
	}
	$facts .= '<dt>Items</dt><dd>'.implode('<br>', $lines).'</dd>';
} else {
	$facts .= '<dt>Bought at</dt><dd>'.dol_escape_htmltag($row->vendor).' on '.dol_escape_htmltag($row->purchase_date).'</dd>';
}
$facts .= '<dt>What and why</dt><dd>'.nl2br(dol_escape_htmltag($row->description)).'</dd>';
$links = array();
foreach ($purchase->files($row) as $i => $name) {
	$links[] = '<a href="'.dol_escape_htmltag($purchase->link($row->rowid, $email, 'view', $i + 1)).'">receipt '.($i + 1).'</a>';
}
$facts .= '<dt>Receipts</dt><dd>'.($links ? implode(', ', $links) : 'none').'</dd>';
$facts .= '<dt>Needs</dt><dd>'.dol_escape_htmltag($purchase->needsText($row)).'</dd>';
$have = array();
foreach ($purchase->approvalsOf($row) as $a) {
	$have[] = dol_escape_htmltag($a['name'].' ('.$a['role'].')');
}
if ($have) {
	$facts .= '<dt>Approved by</dt><dd>'.implode(', ', $have).'</dd>';
}
$facts .= '</dl>';

$again = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$check = $purchase->checkFormToken($id, $email, $act, GETPOST('t', 'alphanohtml'));
	if ($check == 'ok') {
		$result = $purchase->decide($id, $email, $act, $act == 'reject' ? (string) GETPOST('reason', 'restricthtml') : '');
		// Back to the link, so a reload shows the result instead of pressing again.
		header('Location: '.preg_replace('#^https?://[^/]+#', '', $purchase->link($id, $email, $act)).'&r='.rawurlencode($result), true, 303);
		$db->close();
		exit;
	}
	// No token or pressed the moment the page loaded: shown again below, nothing decided.
	$again = $check == 'fast' ? 'Please press the button again.' : 'Please use the button on this page.';
	$row = $purchase->fetch($id);
}

// What is true now, whatever was pressed before: never "nothing changed" to whoever's
// decision it was.
$said = GETPOST('r', 'aZ09');
$ref = dol_escape_htmltag($row->ref);
$mine = $purchase->approvalBy($row, $email);
$names = array();
foreach ($purchase->approvalsOf($row) as $a) {
	$names[] = $a['name'];
}
$byWhom = $names ? ' (approved by '.dol_escape_htmltag(implode(', ', $names)).')' : '';
$next = $row->kind == 'purchase' ? 'order it' : 'pay the member back';
$after = array('approved' => 'approved', 'paid' => ($row->kind == 'purchase' ? 'approved and ordered' : 'approved and paid back'), 'rejected' => 'rejected', 'cancelled' => 'withdrawn');
$now = isset($after[$row->status]) ? $after[$row->status] : dol_escape_htmltag($row->status);
$note = trim((string) $row->decided_note) !== '' ? ' '.dol_escape_htmltag(rtrim($row->decided_note, '.')).'.' : '';

if ($act == 'approve' && $mine) {
	$when = dol_escape_htmltag(dol_print_date((int) $mine['at'], 'dayhour', 'tzuserrel'));
	if (in_array($row->status, array('approved', 'paid'), true)) {
		$text = $said == 'approved' ? 'Thank you. '.$ref.' is fully approved. The treasurer has been told to '.$next.'.' : 'Thank you. You approved '.$ref.' on '.$when.', and it is fully approved'.($row->status == 'paid' ? ' and done' : '; the treasurer has been told to '.$next).'.';
		onboarding_purchase_page('Approved', '<p class="ok">'.$text.'</p>'.$facts);
	}
	if ($row->status == 'pending') {
		$text = $said == 'done' ? 'Thank you. Your approval is recorded.' : 'You already approved this one, on '.$when.'.';
		onboarding_purchase_page('Approval recorded', '<p class="ok">'.$text.' It needs '.dol_escape_htmltag($purchase->needsText($row)).', so it is waiting for the others.</p>'.$facts);
	}
	onboarding_purchase_page('Already decided', '<p>You approved '.$ref.' on '.$when.', but it was then '.$now.'.'.$note.'</p>'.$facts);
}
if ($act == 'reject' && $row->status == 'rejected' && OnboardingService::cleanEmail((string) $row->decided_by) === $email) {
	onboarding_purchase_page('Rejected', '<p>'.$ref.' was rejected and the member was told.</p>'.$facts);
}
if ($row->status != 'pending') {
	onboarding_purchase_page('Already decided', '<p>'.$ref.' is already '.$now.($row->status == 'rejected' || $row->status == 'cancelled' ? '.'.$note : $byWhom.'.').' Nothing changed.</p>'.$facts);
}
$allowed = false;
foreach ($purchase->approvers($row) as $a) {
	$allowed = $allowed || $a['email'] === $email;
}
if (!$allowed) {
	onboarding_purchase_page('Not allowed', '<p>You are not one of the people who may decide this request (any more).</p>'.$facts, 403);
}
$yes = $act == 'approve';
$form = '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" onsubmit="var b=this.querySelector(\'button\');b.disabled=true;b.textContent=\'Saving...\';">';
$form .= '<input type="hidden" name="p" value="'.((int) $id).'"><input type="hidden" name="e" value="'.dol_escape_htmltag($email).'"><input type="hidden" name="a" value="'.dol_escape_htmltag($act).'"><input type="hidden" name="k" value="'.dol_escape_htmltag($key).'">';
$form .= '<input type="hidden" name="t" value="'.dol_escape_htmltag($purchase->formToken($id, $email, $act)).'">';
if (!$yes) {
	$form .= '<p><label for="reason">Why not? The member sees this in their email.</label><br><textarea id="reason" name="reason" rows="4" maxlength="1000" style="width:100%;font:inherit">'.dol_escape_htmltag((string) GETPOST('reason', 'restricthtml')).'</textarea></p>';
}
$form .= '<button type="submit" class="'.($yes ? 'go' : 'no').'">'.($yes ? 'Approve' : 'Reject').' '.$ref.'</button></form>';
onboarding_purchase_page(($yes ? 'Approve' : 'Reject').' this request?', $facts.($again !== '' ? '<p><strong>'.dol_escape_htmltag($again).'</strong></p>' : '').$form);
