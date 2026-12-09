<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Access requests: the log of every step (catalogue changes, requests,
 * approvals, grants, pauses, errors), newest first. Rows are never changed or
 * deleted. Only while access requests are turned on, and only for administrators.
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

dol_include_once('/onboarding/class/access.class.php');

if (!isModEnabled('onboarding') || !$user->admin || !OnboardingAccess::enabled()) {
	accessforbidden(OnboardingAccess::enabled() ? '' : 'Access requests are turned off (Onboarding setup, Access requests).');
}
$ac = new OnboardingAccess($db);
$filter = array(
	'fk_service' => (int) GETPOST('service', 'int'),
	'fk_adherent' => (int) GETPOST('member', 'int'),
	'action' => GETPOST('what', 'aZ09'),
);
$page = max(0, (int) GETPOST('page', 'int'));
$per = 100;
$rows = $ac->logRows($filter, $per + 1, $page * $per);
$more = count($rows) > $per;
$rows = array_slice($rows, 0, $per);

llxHeader('', 'Access log');
print load_fiche_titre('Access log', '<a class="butAction" href="'.dol_buildpath('/onboarding/access-services.php', 1).'">Access services</a>', 'members');
print '<p class="opacitymedium">Every step, newest first. Nothing here is ever changed or deleted.</p>';

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="marginbottomonly">';
print '<select name="service"><option value="0">Every service</option>';
foreach ($ac->services() as $s) {
	print '<option value="'.((int) $s->rowid).'"'.($filter['fk_service'] == $s->rowid ? ' selected' : '').'>'.dol_escape_htmltag($s->label).'</option>';
}
print '</select> <select name="what"><option value="">Every step</option>';
foreach (OnboardingAccess::LOG_ACTIONS as $a) {
	print '<option'.($filter['action'] === $a ? ' selected' : '').'>'.$a.'</option>';
}
print '</select>';
if ($filter['fk_adherent']) {
	print ' <input type="hidden" name="member" value="'.$filter['fk_adherent'].'"><span class="opacitymedium">one member only</span>';
}
print ' <button class="button smallpaddingimp" type="submit">Show</button></form>';

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>When</td><td>Step</td><td>Service</td><td>Member</td><td>By</td><td>What</td></tr>';
foreach ($rows as $l) {
	$who = trim($l->firstname.' '.$l->lastname);
	print '<tr class="oddeven" data-log="'.((int) $l->rowid).'"><td class="nowraponall">'.dol_print_date($db->jdate($l->datec), 'dayhour').'</td>';
	print '<td><span class="badge badge-status'.(in_array($l->action, array('error', 'drift'), true) ? '8' : (in_array($l->action, array('pause', 'revoke', 'warn', 'reject'), true) ? '1' : '4')).'">'.dol_escape_htmltag($l->action).'</span></td>';
	print '<td>'.($l->fk_service ? ($l->service_ref !== null ? dol_escape_htmltag($l->service_label).' <span class="opacitymedium small">'.dol_escape_htmltag($l->service_ref).'</span>' : '<span class="opacitymedium">deleted #'.((int) $l->fk_service).'</span>') : '').'</td>';
	print '<td>'.($l->fk_adherent ? '<a href="'.DOL_URL_ROOT.'/adherents/card.php?rowid='.((int) $l->fk_adherent).'">'.dol_escape_htmltag($who !== '' ? $who : (string) $l->email).'</a>' : '').'</td>';
	print '<td>'.dol_escape_htmltag($l->actor).'</td><td>'.dol_escape_htmltag($l->detail).'</td></tr>';
}
if (!$rows) {
	print '<tr><td colspan="6"><span class="opacitymedium">Nothing yet.</span></td></tr>';
}
print '</table></div>';
$q = function ($p) use ($filter) {
	return $_SERVER['PHP_SELF'].'?service='.$filter['fk_service'].'&member='.$filter['fk_adherent'].'&what='.urlencode((string) $filter['action']).'&page='.$p;
};
print '<div class="center">'.($page > 0 ? '<a class="button smallpaddingimp" href="'.$q($page - 1).'">Newer</a> ' : '').($more ? '<a class="button smallpaddingimp" href="'.$q($page + 1).'">Older</a>' : '').'</div>';

llxFooter();
$db->close();
