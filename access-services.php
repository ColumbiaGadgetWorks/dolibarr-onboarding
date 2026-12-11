<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Access requests: the catalogue of services members can be given (an authentik
 * group, a GitHub team...), who approves each, and what each needs. Only while
 * access requests are turned on (setup page), and only for administrators.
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
$action = GETPOST('action', 'aZ09');
$id = (int) GETPOST('id', 'int');

if ($action == 'save') {
	$in = array();
	foreach (array('ref', 'label', 'description', 'mode', 'approver_roles', 'approvals_needed') as $k) {
		$in[$k] = GETPOST($k, 'alphanohtml');
	}
	// JSON taken as typed (administrators only): it is checked and re-encoded before saving.
	foreach (array('targets', 'requires') as $k) {
		$in[$k] = (string) GETPOST($k, 'none');
	}
	$in['protected'] = GETPOST('protected', 'int');
	$in['active'] = GETPOST('active', 'int');
	$r = $ac->saveService($in, $user, $id);
	setEventMessages($r['ok'] ? 'Saved.' : $r['error'], null, $r['ok'] ? 'mesgs' : 'errors');
	if ($r['ok']) {
		header('Location: '.$_SERVER['PHP_SELF'].'?action=edit&id='.$r['id']);
		exit;
	}
	// Keep what was typed so it can be put right.
	$action = 'edit';
	$typed = (object) $in;
}
if ($action == 'delete') {
	$r = $ac->deleteService($id, $user);
	setEventMessages($r['ok'] ? 'Deleted.' : $r['error'], null, $r['ok'] ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF'].($r['ok'] ? '' : '?action=edit&id='.$id));
	exit;
}

// The nightly check (class/accessreconcile.class.php): import who already has access, run it now.
$imported = null;
if (in_array($action, array('import', 'importgo', 'runnow', 'runforce'), true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
	dol_include_once('/onboarding/class/accessreconcile.class.php');
	$rec = new OnboardingAccessReconcile($db);
	if ($action == 'import' || $action == 'importgo') {
		$imported = $rec->import($action == 'importgo', $user);
		if ($action == 'importgo') {
			setEventMessages('Imported '.count($imported['added']).' grants.', null, 'mesgs');
		}
	} else {
		setEventMessages($rec->run($action == 'runforce'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF'].'#nightly');
		exit;
	}
}

$hidden = '<input type="hidden" name="token" value="'.newToken().'">';
llxHeader('', 'Access services');
print load_fiche_titre('Access services', '<a class="butAction" href="'.dol_buildpath('/onboarding/access-requests.php', 1).'">Requests</a><a class="butAction" href="'.dol_buildpath('/onboarding/access-log.php', 1).'">Log</a><a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=edit">New service</a>', 'members');
print '<p class="opacitymedium">What members can be given access to, and how. Each service gives one or more targets (an authentik group, a GitHub team...) together, so one approval grants them all. Members ask for the services on request on <a href="'.dol_escape_htmltag(dol_buildpath('/onboarding/public/access.php', 2)).'" target="_blank" rel="noopener">the request page</a>.</p>';

$counts = array();
$resql = $db->query("SELECT fk_service, status, COUNT(*) AS n FROM ".$db->prefix()."onboarding_access_grant WHERE entity = ".((int) $conf->entity)." GROUP BY fk_service, status");
while ($resql && ($o = $db->fetch_object($resql))) {
	$counts[(int) $o->fk_service][$o->status] = (int) $o->n;
}

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Service</td><td>Mode</td><td>Targets</td><td>Approvers</td><td>Requires</td><td class="right">Holding it</td><td></td></tr>';
$services = $ac->services();
foreach ($services as $s) {
	$targets = array();
	foreach (OnboardingAccess::targetsOf($s) as $t) {
		$targets[] = dol_escape_htmltag(OnboardingAccess::targetKey($t));
	}
	$req = json_decode((string) $s->requires, true);
	$c = isset($counts[(int) $s->rowid]) ? $counts[(int) $s->rowid] : array();
	$holding = (isset($c['active']) ? $c['active'] : 0) + (isset($c['warned']) ? $c['warned'] : 0);
	print '<tr class="oddeven'.($s->active ? '' : ' opacitymedium').'" data-ref="'.dol_escape_htmltag($s->ref).'">';
	print '<td><strong>'.dol_escape_htmltag($s->label).'</strong> <span class="opacitymedium small">'.dol_escape_htmltag($s->ref).'</span>'.(!$s->active ? ' <span class="badge badge-status5">not in use</span>' : '').($s->protected ? ' <span class="badge badge-status1">protected</span>' : '').'</td>';
	print '<td>'.dol_escape_htmltag(isset(OnboardingAccess::MODES[$s->mode]) ? OnboardingAccess::MODES[$s->mode] : $s->mode).'</td>';
	print '<td>'.($targets ? implode('<br>', $targets) : '<span class="opacitymedium">none</span>').'</td>';
	print '<td>'.($s->approver_roles !== '' && $s->approver_roles !== null ? dol_escape_htmltag(str_replace(',', ', ', $s->approver_roles)).' <span class="opacitymedium">('.((int) $s->approvals_needed).' needed)</span>' : '<span class="opacitymedium">'.((int) $s->approvals_needed ? 'none set' : 'no approval').'</span>').'</td>';
	print '<td>'.(is_array($req) && $req ? dol_escape_htmltag(implode(', ', $req)) : '<span class="opacitymedium">nothing</span>').'</td>';
	print '<td class="right">'.$holding.(!empty($c['paused']) ? ' <span class="opacitymedium">+'.$c['paused'].' paused</span>' : '').(!empty($c['error']) ? ' <span class="badge badge-status8">'.$c['error'].' failed</span>' : '').'</td>';
	print '<td class="right nowraponall"><a class="button smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?action=edit&id='.((int) $s->rowid).'">Edit</a> <a class="button smallpaddingimp" href="'.dol_buildpath('/onboarding/access-log.php', 1).'?service='.((int) $s->rowid).'">Log</a></td></tr>';
}
if (!$services) {
	print '<tr><td colspan="7"><span class="opacitymedium">No services yet. Press New service.</span></td></tr>';
}
print '</table></div>';

// ---------------------------------------------------------------- the nightly check
dol_include_once('/onboarding/class/accessreconcile.class.php');
$rep = OnboardingAccessReconcile::report();
print '<br>'.load_fiche_titre('Nightly check', '', '');
print '<div id="nightly"><p class="opacitymedium">Every night it warns members who stopped meeting a service\'s requirements (dues unpaid past the '.OnboardingAccessReconcile::grace().'-day grace), pauses them '.OnboardingAccessReconcile::WARN_DAYS.' days later, resumes them when they renew, removes what was paused for '.OnboardingAccessReconcile::REMOVE_DAYS.' days, and gives the automatic and role services. '
	.(OnboardingAccessReconcile::live() ? '<strong>It acts.</strong>' : '<strong>Dry run</strong>: it changes nothing and emails the security owners what it would do (setup, Nightly access check acts).')
	.' It stops by itself if more than '.OnboardingAccessReconcile::BREAKER_MAX.' would be paused or removed at once.</p>';
if ($rep) {
	print '<p>Last run: '.dol_print_date((int) $rep['at'], 'dayhour', 'tzuserrel').($rep['live'] ? '' : ' (dry run)').'.'.($rep['stopped'] !== '' ? ' <span class="error">Stopped: '.dol_escape_htmltag($rep['stopped']).'</span>' : '').($rep['skipped'] !== '' ? ' '.dol_escape_htmltag($rep['skipped']) : '').'</p>';
	print '<pre class="small" data-report>'.dol_escape_htmltag(OnboardingAccessReconcile::describe($rep['actions'])).'</pre>';
	if (!empty($rep['drift'])) {
		print '<p>authentik groups that differ from the grants (only reported):</p><pre class="small" data-drift>'.dol_escape_htmltag('- '.implode("\n- ", $rep['drift'])).'</pre>';
	}
}
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'#nightly" class="inline-block">'.$hidden.'<button class="button smallpaddingimp" name="action" value="runnow">Run it now</button></form> ';
if ($rep && $rep['stopped'] !== '') {
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'#nightly" class="inline-block" onsubmit="return confirm(\'Pause and remove all of them now?\');">'.$hidden.'<button class="button smallpaddingimp butActionDelete" name="action" value="runforce">Run it past the limit, once</button></form> ';
}
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'#nightly" class="inline-block">'.$hidden.'<button class="button smallpaddingimp" name="action" value="import">Import who is already in the groups</button></form></div>';
if ($imported !== null) {
	print '<div class="info" data-import><p>'.($action == 'importgo' ? 'Imported' : 'Would import').' '.count($imported['added']).' (already recorded: '.((int) $imported['have']).').</p>';
	foreach (array('added' => 'To record', 'unmatched' => 'On no member card (left alone: match the email on a card, then import again)', 'errors' => 'Could not read') as $k => $label) {
		if ($imported[$k]) {
			print '<p>'.$label.':</p><pre class="small">'.dol_escape_htmltag(implode("\n", $imported[$k])).'</pre>';
		}
	}
	if ($action == 'import' && $imported['added']) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'#nightly">'.$hidden.'<button class="button smallpaddingimp" name="action" value="importgo">Record them</button></form>';
	}
	print '</div>';
}

if ($action == 'edit') {
	$s = isset($typed) ? $typed : ($id ? $ac->service($id) : null);
	if ($id && !$s) {
		print '<div class="error">No such service.</div>';
	} else {
		$v = function ($k, $default = '') use ($s) {
			return dol_escape_htmltag($s && isset($s->$k) ? (string) $s->$k : $default);
		};
		print '<br>'.load_fiche_titre($id ? 'Edit: '.$v('label') : 'New service', '', '');
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">'.$hidden.'<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.$id.'">';
		print '<table class="border centpercent">';
		$row = function ($label, $field, $help = '') {
			print '<tr><td class="titlefield">'.$label.'</td><td>'.$field.($help !== '' ? '<br><span class="opacitymedium small">'.$help.'</span>' : '').'</td></tr>';
		};
		$row('Name', '<input name="label" class="minwidth300" value="'.$v('label').'" required>', 'As members see it, e.g. Wiki and member apps.');
		$row('Id', '<input name="ref" class="minwidth200" value="'.$v('ref').'" required pattern="[a-z0-9][a-z0-9-]*">', 'Lowercase letters, digits and dashes, e.g. cgw-member. Never give it to another service.');
		$row('Description', '<textarea name="description" class="quatrevingtpercent" rows="2">'.$v('description').'</textarea>', 'What it gives, shown to members when they ask.');
		$msel = '<select name="mode">';
		foreach (OnboardingAccess::MODES as $k => $label) {
			$msel .= '<option value="'.$k.'"'.($v('mode', 'request') == $k ? ' selected' : '').'>'.$label.'</option>';
		}
		$row('Mode', $msel.'</select>', 'On request: members ask and the approvers decide. Automatic: every member who meets the requirements gets it. Follows a role: given and taken with a role tag.');
		$row('Targets', '<textarea name="targets" class="quatrevingtpercent" rows="3" spellcheck="false">'.$v('targets').'</textarea>', 'A JSON list of what one approval gives, e.g. <code>[{"type":"authentik","group":"cgw-member"}, {"type":"github","team":"cgw-staff"}]</code>. Types: '.implode(', ', array_map(function ($t, $k) {
			return $t.' ('.$k.')';
		}, array_keys(OnboardingAccess::TARGET_TYPES), OnboardingAccess::TARGET_TYPES)).'. The authentik groups '.implode(' and ', OnboardingAccess::REFUSED_GROUPS).' are never given this way.');
		$row('Approver roles', '<input name="approver_roles" class="minwidth300" value="'.$v('approver_roles').'">', 'Role tags whose holders decide, comma separated, e.g. security, treasurer. Nobody approves their own request.');
		$row('Approvals needed', '<input name="approvals_needed" class="width50" value="'.$v('approvals_needed', '1').'">', '0: given without asking anyone.');
		$row('Requires', '<input name="requires" class="minwidth400" value="'.$v('requires').'" spellcheck="false">', 'A JSON list of what a member needs to ask, e.g. <code>["membership", "role:security", "training:laser"]</code>. Empty: anyone with a member card.');
		$row('Protected', '<input type="checkbox" name="protected" value="1"'.($s && !empty($s->protected) ? ' checked' : '').'>', 'Never taken away automatically, even when the member stops meeting the requirements.');
		$row('In use', '<input type="checkbox" name="active" value="1"'.(!$s || !empty($s->active) ? ' checked' : '').'>', 'Off: nobody can ask for it or be given it. What people hold is kept.');
		print '</table>';
		print '<div class="center"><button class="button button-save" type="submit">Save</button> <a class="button button-cancel" href="'.$_SERVER['PHP_SELF'].'">Close</a></div>';
		print '</form>';
		if ($id) {
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="center" onsubmit="return confirm(\'Delete this service?\');">'.$hidden.'<input type="hidden" name="id" value="'.$id.'"><button class="button butActionDelete" name="action" value="delete">Delete</button></form>';
			print '<p class="opacitymedium center small">Only a service nobody has asked for or been given can be deleted. Untick In use to stop one that has.</p>';
		}
	}
}

llxFooter();
$db->close();
