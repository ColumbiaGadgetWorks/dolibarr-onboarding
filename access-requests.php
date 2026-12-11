<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Access requests: what members asked for, newest first, with Approve and Reject
 * for the ones still waiting. Only while access requests are turned on, and only for
 * administrators. A decision here counts as one approval, like an approver's.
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

dol_include_once('/onboarding/class/accessrequest.class.php');

if (!isModEnabled('onboarding') || !$user->admin || !OnboardingAccess::enabled()) {
	accessforbidden(OnboardingAccess::enabled() ? '' : 'Access requests are turned off (Onboarding setup, Access requests).');
}
$ar = new OnboardingAccessRequest($db);
$action = GETPOST('action', 'aZ09');
$status = GETPOST('status', 'aZ09');
if ($status !== '' && !in_array($status, OnboardingAccessRequest::STATUSES, true)) {
	$status = '';
}

if (in_array($action, array('approve', 'reject'), true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$id = (int) GETPOST('id', 'int');
	$r = $ar->decide($id, (string) $user->email, $action, (string) GETPOST('reason', 'restricthtml'), OnboardingAccess::actor($user), true);
	$says = array(
		'approved' => array('Approved and given (see the log for each target).', 'mesgs'),
		'done' => array('Approval recorded; it needs more.', 'mesgs'),
		'rejected' => array('Rejected; the member was told.', 'mesgs'),
		'already' => array('You had already approved it.', 'warnings'),
		'closed' => array('It was already decided or withdrawn.', 'warnings'),
		'self' => array('You cannot decide your own request.', 'errors'),
	);
	$row = $ar->fetch($id);
	if ($r == 'approved' && $row && $row->status == 'failed') {
		$says['approved'] = array('Approved, but giving it failed: see the log, then grant it from the member card\'s Access tab.', 'errors');
	}
	list($text, $kind) = isset($says[$r]) ? $says[$r] : array($r, 'warnings');
	setEventMessages($text, null, $kind);
	header('Location: '.$_SERVER['PHP_SELF'].($status !== '' ? '?status='.$status : ''));
	exit;
}

$rows = $ar->requests($status !== '' ? array('status' => $status) : array(), 300);

llxHeader('', 'Access requests');
print load_fiche_titre('Access requests', '<a class="butAction" href="'.dol_buildpath('/onboarding/access-services.php', 1).'">Access services</a><a class="butAction" href="'.dol_buildpath('/onboarding/access-log.php', 1).'">Access log</a>', 'members');
print '<p class="opacitymedium">Members ask on <a href="'.dol_escape_htmltag(OnboardingAccessRequest::page()).'" target="_blank" rel="noopener">the request page</a> (a link mailed to the email on their card). The approvers are asked on Discord or by email; you can decide here too.</p>';

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="marginbottomonly"><select name="status"><option value="">Every status</option>';
foreach (OnboardingAccessRequest::STATUSES as $s) {
	print '<option'.($status === $s ? ' selected' : '').'>'.$s.'</option>';
}
print '</select> <button class="button smallpaddingimp" type="submit">Show</button></form>';

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Request</td><td>When</td><td>Member</td><td>Service</td><td>Why</td><td>Status</td><td>Approved by</td><td></td></tr>';
foreach ($rows as $r) {
	$names = array();
	foreach (OnboardingAccessRequest::approvalsOf($r) as $a) {
		$names[] = $a['name'];
	}
	print '<tr class="oddeven" data-request="'.dol_escape_htmltag($r->ref).'" data-status="'.dol_escape_htmltag($r->status).'">';
	print '<td class="nowraponall">'.dol_escape_htmltag($r->ref).'</td><td class="nowraponall">'.dol_print_date($db->jdate($r->datec), 'dayhour').'</td>';
	print '<td><a href="'.DOL_URL_ROOT.'/adherents/card.php?id='.((int) $r->fk_adherent).'">'.dol_escape_htmltag(trim($r->firstname.' '.$r->lastname)).'</a></td>';
	print '<td>'.dol_escape_htmltag($r->service_label).'</td><td>'.dol_escape_htmltag(dol_trunc($r->reason, 120)).'</td>';
	print '<td>'.dol_escape_htmltag($r->status).($r->decided_by ? '<br><span class="opacitymedium">'.dol_escape_htmltag($r->decided_by).'</span>' : '').'</td>';
	print '<td>'.dol_escape_htmltag(implode(', ', $names)).'</td><td class="nowraponall">';
	if ($r->status == 'pending') {
		foreach (array('approve' => 'Approve', 'reject' => 'Reject') as $act => $label) {
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].($status !== '' ? '?status='.$status : '').'" class="inline-block"'.($act == 'reject' ? ' onsubmit="var w=prompt(\'Why not? The member sees this.\');if(w===null)return false;this.reason.value=w;"' : '').'>';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="'.$act.'"><input type="hidden" name="id" value="'.((int) $r->rowid).'"><input type="hidden" name="reason" value="">';
			print '<button type="submit" class="button smallpaddingimp'.($act == 'reject' ? ' button-cancel' : '').'">'.$label.'</button></form> ';
		}
	}
	print '</td></tr>';
}
if (!$rows) {
	print '<tr class="oddeven"><td colspan="8"><span class="opacitymedium">No requests.</span></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
