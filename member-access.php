<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Member card, Access tab: what the member holds from the access catalogue, and
 * Grant, Pause, Remove and Check by hand for each service. Only while access
 * requests are turned on (setup page), and only for administrators. Every step
 * goes to the access log.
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
require_once DOL_DOCUMENT_ROOT.'/adherents/class/adherent.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/member.lib.php';

if (!isModEnabled('onboarding') || !$user->admin || !OnboardingAccess::enabled()) {
	accessforbidden(OnboardingAccess::enabled() ? '' : 'Access requests are turned off (Onboarding setup, Access requests).');
}
$ac = new OnboardingAccess($db);
$id = (int) GETPOST('id', 'int');
$object = new Adherent($db);
if ($id <= 0 || $object->fetch($id) <= 0) {
	accessforbidden();
}
$self = $_SERVER['PHP_SELF'].'?id='.$id;

$action = GETPOST('action', 'aZ09');
if (in_array($action, array('grant', 'pause', 'remove', 'check'), true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$service = (int) GETPOST('service', 'int');
	if ($action == 'grant') {
		$r = $ac->grant($id, $service, $user);
	} elseif ($action == 'check') {
		$r = $ac->check($id, $service);
	} else {
		$r = $ac->revoke($id, $service, $action, $user, 'admin');
	}
	$lines = array();
	foreach ($r['results'] as $key => $what) {
		$lines[] = $key.': '.$what;
	}
	setEventMessages(($action == 'check' ? 'Now: '.$r['message'] : $r['message']).($lines ? ' ('.implode('; ', $lines).')' : ''), null, $r['ok'] ? 'mesgs' : 'errors');
	if (!empty($r['links'])) {
		// Shown once, on the next page only: the link lets whoever holds it sign up.
		$_SESSION['onboarding_access_links'] = $r['links'];
	}
	header('Location: '.$self);
	exit;
}

$links = isset($_SESSION['onboarding_access_links']) && is_array($_SESSION['onboarding_access_links']) ? $_SESSION['onboarding_access_links'] : array();
unset($_SESSION['onboarding_access_links']);

$member = $ac->member($id);
$grants = array();
foreach ($ac->grants(array('fk_adherent' => $id)) as $g) {
	$grants[(int) $g->fk_service][$g->target] = $g;
}
// Services in use, and any other this member holds something of.
$services = array();
foreach ($ac->services() as $s) {
	if ($s->active || isset($grants[(int) $s->rowid])) {
		$services[] = $s;
	}
}

llxHeader('', 'Access');
print dol_get_fiche_head(member_prepare_head($object), 'onbaccess', 'Member', -1, 'user');
print '<p><strong>'.dol_escape_htmltag(trim($object->firstname.' '.$object->lastname)).'</strong> <span class="opacitymedium">'.dol_escape_htmltag($member ? $member->email : '').'</span></p>';

foreach ($links as $key => $link) {
	print '<div class="warning"><strong>'.dol_escape_htmltag($key).':</strong> no account yet, so an invitation to sign up was made. Send this link to '.dol_escape_htmltag($member ? $member->email : 'them').' yourself; it is shown only now, and it lets whoever has it sign up with their email:<br><input type="text" readonly class="quatrevingtpercent" value="'.dol_escape_htmltag($link).'" onclick="this.select()" data-invite-link="'.dol_escape_htmltag($key).'"></div>';
}

print '<p class="opacitymedium">Grant gives every target of the service (someone with no authentik account gets an invitation to sign up instead). Pause takes it away so it can be given back as it was; Remove takes it away for good. Check asks the outside systems what the member has now and changes nothing. Every step is in the <a href="'.dol_buildpath('/onboarding/access-log.php', 1).'?member='.$id.'">access log</a>.</p>';

$statuses = array('active' => 'badge-status4', 'invited' => 'badge-status1', 'warned' => 'badge-status1', 'paused' => 'badge-status8', 'revoked' => 'badge-status9', 'error' => 'badge-status8');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Service</td><td>Target</td><td>Status</td><td>Last check</td><td class="right"></td></tr>';
if (!$services) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">No services in the catalogue yet (Members, Access services).</span></td></tr>';
}
$button = function ($sid, $action, $label, $confirm = '') use ($self) {
	return '<form method="POST" action="'.$self.'" class="inline-block"'.($confirm !== '' ? ' onsubmit="return confirm(\''.dol_escape_htmltag(dol_escape_js($confirm)).'\')"' : '').'>'
		.'<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="'.$action.'"><input type="hidden" name="service" value="'.((int) $sid).'">'
		.'<button type="submit" class="button smallpaddingimp" data-action="'.$action.'">'.$label.'</button></form> ';
};
foreach ($services as $s) {
	$targets = OnboardingAccess::targetsOf($s);
	$n = max(1, count($targets));
	$first = true;
	foreach ($targets ? $targets : array(null) as $t) {
		$key = $t ? OnboardingAccess::targetKey($t) : '';
		$g = $t && isset($grants[(int) $s->rowid][$key]) ? $grants[(int) $s->rowid][$key] : null;
		print '<tr class="oddeven" data-service="'.dol_escape_htmltag($s->ref).'">';
		if ($first) {
			print '<td rowspan="'.$n.'">'.dol_escape_htmltag($s->label).($s->active ? '' : ' <span class="opacitymedium">(not in use)</span>').'</td>';
		}
		print '<td>'.($key !== '' ? '<code>'.dol_escape_htmltag($key).'</code>' : '<span class="opacitymedium">no targets</span>').'</td>';
		print '<td>'.($g ? '<span class="badge '.(isset($statuses[$g->status]) ? $statuses[$g->status] : '').'">'.dol_escape_htmltag($g->status).'</span>'.($g->pause_reason ? ' <span class="opacitymedium small">('.dol_escape_htmltag($g->pause_reason).')</span>' : '').($g->last_error ? '<br><span class="error small">'.dol_escape_htmltag($g->last_error).'</span>' : '') : '<span class="opacitymedium">not given</span>').'</td>';
		print '<td>'.($g && $g->last_check ? dol_print_date($db->jdate($g->last_check), 'dayhour') : '').'</td>';
		if ($first) {
			print '<td rowspan="'.$n.'" class="right nowraponall">';
			if ($targets) {
				if ($s->active) {
					print $button($s->rowid, 'grant', 'Grant');
				}
				print $button($s->rowid, 'pause', 'Pause', 'Pause '.$s->label.' for this member?');
				print $button($s->rowid, 'remove', 'Remove', 'Remove '.$s->label.' from this member for good?');
				print $button($s->rowid, 'check', 'Check');
			}
			print '</td>';
		}
		print '</tr>';
		$first = false;
	}
}
print '</table>';

print dol_get_fiche_end();
llxFooter();
$db->close();
