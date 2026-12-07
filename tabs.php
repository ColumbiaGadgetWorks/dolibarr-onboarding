<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Member tabs: what is for sale and the links for its NFC tags, every member's
 * balance, top-ups that matched no member, corrections, and the latest entries.
 */

$res = 0;
foreach (array('../main.inc.php', '../../main.inc.php', '../../../main.inc.php') as $path) {
	if (!$res && file_exists(__DIR__.'/'.$path)) {
		$res = @include __DIR__.'/'.$path;
	}
}
if (!$res) {
	die('Include of main fails');
}

dol_include_once('/onboarding/class/tab.class.php');

if (!isModEnabled('onboarding') || !$user->hasRight('onboarding', 'tab', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('onboarding', 'tab', 'write');
$tab = new OnboardingTab($db);

$action = GETPOST('action', 'aZ09');
if ($canwrite && in_array($action, array('assign', 'adjust', 'retry'), true)) {
	if ($action == 'assign') {
		$ok = $tab->assign((int) GETPOST('row', 'int'), (int) GETPOST('member', 'int'));
		$msg = $ok ? 'Assigned. The member was emailed their new balance.' : 'Error: choose a member; the top-up may already be assigned.';
	} elseif ($action == 'adjust') {
		$msg = $tab->adjust((int) GETPOST('member', 'int'), (float) price2num(GETPOST('amount', 'alpha')), GETPOST('note', 'alphanohtml'), $user);
	} else {
		$msg = ucfirst(substr($tab->retryUnmatched(), 5)).'.';
	}
	setEventMessages($msg, null, strpos($msg, 'Error') === 0 ? 'errors' : 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

$only = (int) GETPOST('member', 'int');
$base = rtrim(getDolGlobalString('ONBOARDING_TAB_URL', 'https://tab.columbiagadgetworks.org'), '/');

$members = array();
$res = $db->query("SELECT rowid, firstname, lastname, email FROM ".$db->prefix()."adherent WHERE statut = 1 AND entity IN (".getEntity('adherent').") ORDER BY lastname, firstname");
while ($res && ($o = $db->fetch_object($res))) {
	$members[(int) $o->rowid] = trim($o->firstname.' '.$o->lastname).' <'.$o->email.'>';
}
$memberSelect = function ($name) use ($members) {
	$s = '<select name="'.$name.'" required><option value="">Member...</option>';
	foreach ($members as $id => $label) {
		$s .= '<option value="'.$id.'">'.dol_escape_htmltag($label).'</option>';
	}
	return $s.'</select>';
};
$token = '<input type="hidden" name="token" value="'.newToken().'">';

llxHeader('', 'Member tabs');
print load_fiche_titre('Member tabs', '', 'members');
print '<p class="opacitymedium">Members tap a tag by the fridge or a bin with their phone, or scan its QR code, and buy with the money on their tab. Money goes on the tab through the Givebutter top-up campaign (Onboarding setup, Member tab), the starting credit ('.dol_escape_htmltag(OnboardingTab::money(OnboardingTab::welcomeAmount())).') and corrections here. A purchase can be undone from the phone for two minutes.</p>';

// What is for sale, and the links to write on the tags.
$products = $tab->products();
print load_fiche_titre('Tags to write', '', '');
print '<p class="opacitymedium">Write each link on an NFC tag (NFC Tools, Write, Add a record, URL), lock the tag, and print the same link as a QR code next to it. To sell something new: create the product with a short ref (SODA, WATER, PLY-3MM) and its price, tick On sale, and give it the tag <strong>'.dol_escape_htmltag(OnboardingTab::tagLabel()).'</strong>. Change prices on the product; the tags never change.</p>';
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><td>Tag</td><td>Link</td><td class="right">Price</td></tr>';
foreach (array('Check my balance' => '/balance', 'Add funds to my balance' => '/add', 'Set up my account' => '/setup') as $what => $path) {
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($what).'</td><td><code>'.dol_escape_htmltag($base.$path).'</code></td><td></td></tr>';
}
foreach ($products as $pr) {
	print '<tr class="oddeven"><td><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$pr['id'].'">'.dol_escape_htmltag($pr['label']).'</a></td>';
	print '<td><code>'.dol_escape_htmltag($base.'/p/'.$pr['slug']).'</code>'.(preg_match('/^[a-z0-9_-]+$/', $pr['slug']) ? '' : ' <span class="error">Give this product a ref of letters, digits and hyphens only.</span>').'</td>';
	print '<td class="right">'.price($pr['price']).'</td></tr>';
}
if (!$products) {
	print '<tr><td colspan="3"><span class="opacitymedium">'.(isModEnabled('product') && isModEnabled('categorie') ? 'No products have the tag '.dol_escape_htmltag(OnboardingTab::tagLabel()).' and are on sale yet.' : 'Turn on the Products and Tags/Categories modules.').'</span></td></tr>';
}
print '</table></div>';
if (getDolGlobalString('ONBOARDING_TAB_WAREHOUSE') !== '' && !$tab->warehouse()) {
	print '<p class="error">The warehouse '.dol_escape_htmltag(getDolGlobalString('ONBOARDING_TAB_WAREHOUSE')).' set on the setup page was not found (or the Stocks module is off), so stock is not being taken out.</p>';
}

// Totals.
$accounts = $tab->accounts();
$owed = 0.0;
foreach ($accounts as $a) {
	$owed += (float) $a->balance;
}
print load_fiche_titre('Totals', '', '');
print '<p>Members hold <strong>'.price($owed).'</strong> on their tabs in all.</p>';
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><td>Month</td><td class="right">Added (Givebutter)</td><td class="right">Starting credit</td><td class="right">Sold</td><td class="right">Corrections</td></tr>';
$months = $tab->monthTotals();
foreach ($months as $ym => $k) {
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($ym).'</td><td class="right">'.price($k['topup']).'</td><td class="right">'.price($k['welcome']).'</td><td class="right">'.price(-($k['buy'] + $k['undo'])).'</td><td class="right">'.price($k['adjust']).'</td></tr>';
}
if (!$months) {
	print '<tr><td colspan="5"><span class="opacitymedium">Nothing yet.</span></td></tr>';
}
print '</table></div>';

// Top-ups that matched no member.
$unmatched = $tab->unmatched();
print load_fiche_titre('Top-ups that matched no member', $canwrite ? '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block">'.$token.'<input type="hidden" name="action" value="retry"><button type="submit" class="button smallpaddingimp">Match again</button></form>' : '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><td>When</td><td>Paid by</td><td class="right">Amount</td><td></td></tr>';
foreach ($unmatched as $u) {
	print '<tr class="oddeven"><td>'.dol_print_date($db->jdate($u->datec), 'dayhour').'</td><td>'.dol_escape_htmltag(trim($u->note.' <'.$u->email.'>')).'</td><td class="right">'.price($u->amount).'</td><td class="right">';
	if ($canwrite) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">'.$token.'<input type="hidden" name="action" value="assign"><input type="hidden" name="row" value="'.((int) $u->rowid).'">'.$memberSelect('member').' <button type="submit" class="button smallpaddingimp">Assign</button></form>';
	}
	print '</td></tr>';
}
if (!$unmatched) {
	print '<tr><td colspan="4"><span class="opacitymedium">None. A top-up whose email is on no member card shows here, and the membership team is emailed.</span></td></tr>';
}
print '</table></div>';

// A correction.
if ($canwrite) {
	print load_fiche_titre('Add or take off money', '', '');
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">'.$token.'<input type="hidden" name="action" value="adjust">';
	print $memberSelect('member').' <input type="text" name="amount" size="7" inputmode="decimal" placeholder="10.00 or -2.50" required> <input type="text" name="note" size="40" maxlength="255" placeholder="Why: cash in the box, refund, mistake" required> <button type="submit" class="button smallpaddingimp">Record</button></form>';
}

// Balances.
print load_fiche_titre('Balances', '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><td>Member</td><td>Phones set up</td><td>Last entry</td><td class="right">Balance</td></tr>';
foreach ($accounts as $a) {
	print '<tr class="oddeven"><td><a href="'.$_SERVER['PHP_SELF'].'?member='.((int) $a->fk_adherent).'">'.dol_escape_htmltag(trim($a->firstname.' '.$a->lastname)).'</a>'.((int) $a->statut != 1 ? ' <span class="opacitymedium small">(not an active member)</span>' : '').'</td>';
	print '<td>'.((int) $a->devices).'</td><td>'.dol_print_date($db->jdate($a->last), 'dayhour').'</td><td class="right">'.price($a->balance).'</td></tr>';
}
if (!$accounts) {
	print '<tr><td colspan="4"><span class="opacitymedium">No tabs yet.</span></td></tr>';
}
print '</table></div>';

// Entries.
$title = 'Latest entries';
if ($only > 0) {
	$m = $tab->memberById($only);
	$title = 'Entries for '.($m ? trim($m->firstname.' '.$m->lastname) : 'member '.$only).', balance '.OnboardingTab::money($tab->balance($only));
}
print load_fiche_titre(dol_escape_htmltag($title), $only > 0 ? '<a href="'.$_SERVER['PHP_SELF'].'">Everyone</a>' : '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><td>When</td><td>Member</td><td>What</td><td>Detail</td><td class="right">Amount</td></tr>';
$n = 0;
foreach ($tab->recent($only > 0 ? 500 : 100, $only) as $r) {
	$n++;
	$who = $r->fk_adherent > 0 ? '<a href="'.DOL_URL_ROOT.'/adherents/card.php?rowid='.((int) $r->fk_adherent).'">'.dol_escape_htmltag(trim($r->firstname.' '.$r->lastname)).'</a>' : '<span class="opacitymedium">'.dol_escape_htmltag((string) $r->email).'</span>';
	$detail = (string) $r->label;
	if ($r->kind == 'adjust' && $r->by_login) {
		$detail .= ' (by '.$r->by_login.')';
	}
	print '<tr class="oddeven"><td>'.dol_print_date($db->jdate($r->datec), 'dayhour').'</td><td>'.$who.'</td><td>'.dol_escape_htmltag(isset(OnboardingTab::KINDS[$r->kind]) ? OnboardingTab::KINDS[$r->kind] : $r->kind).'</td><td>'.dol_escape_htmltag($detail).'</td><td class="right">'.price($r->amount).'</td></tr>';
}
if (!$n) {
	print '<tr><td colspan="5"><span class="opacitymedium">Nothing yet.</span></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
