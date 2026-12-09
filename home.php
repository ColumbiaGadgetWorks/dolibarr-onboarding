<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * CGW home page: sections laid out by the YAML on the setup page (CGW home
 * page), else home.default.yaml. Top menu "CGW". Dark by default; the toggle
 * at the top right switches each person to light (css/onboarding.css).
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

dol_include_once('/onboarding/class/home.class.php');

if (!isModEnabled('onboarding')) {
	accessforbidden();
}
// Light or dark, each person's own choice (dark unless they picked light). Only
// "light" is stored: Dolibarr's user settings drop empty values.
if (GETPOST('action', 'aZ09') == 'theme' && GETPOST('token', 'alpha') === currentToken()) {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
	dol_set_user_param($db, $conf, $user, array('ONBOARDING_HOME_THEME' => GETPOST('theme', 'aZ09') == 'light' ? 'light' : ''));
	header('Location: '.dol_buildpath('/onboarding/home.php', 1).'?mainmenu=cgw');
	exit;
}
$dark = (isset($user->conf->ONBOARDING_HOME_THEME) ? (string) $user->conf->ONBOARDING_HOME_THEME : '') !== 'light';

$home = new OnboardingHome($db);
list($sections, $problems) = OnboardingHome::read(OnboardingHome::layoutText());

llxHeader('', 'CGW home', '', '', 0, 0, '', '', '', $dark ? 'cgw-dark' : '');
$right = '';
if (!empty($user->admin)) {
	$right .= '<a href="'.dol_buildpath('/onboarding/admin/setup.php', 1).'#home-layout">Edit this page</a>';
}
$right .= '<a class="cgw-theme-toggle" href="'.dol_buildpath('/onboarding/home.php', 1).'?mainmenu=cgw&action=theme&theme='.($dark ? 'light' : 'dark').'&token='.newToken().'" title="'.($dark ? 'Switch to light mode' : 'Switch to dark mode').'">'
	.'<i class="fas '.($dark ? 'fa-sun' : 'fa-moon').' paddingright"></i>'.($dark ? 'Light' : 'Dark').'</a>';
print load_fiche_titre(dol_escape_htmltag(getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'CGW')), $right, 'home');

if ($problems && !empty($user->admin)) {
	print '<div class="warning">The home page layout has problems, so some sections may be missing:<br>'.implode('<br>', array_map('dol_escape_htmltag', $problems)).'</div>';
}

print '<div style="display:flex;flex-wrap:wrap;gap:1em;align-items:flex-start">';
foreach ($sections as $s) {
	$html = $home->render($s, $user);
	if ($html === '') {
		continue; // Nothing this person may see.
	}
	$full = isset($s['width']) && $s['width'] == 'full';
	// A half section stays half wide when it is alone on its row (no flex-grow).
	print '<div style="flex:'.($full ? '1 1 100%' : '0 1 calc(50% - .5em)').';min-width:300px;box-sizing:border-box">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.dol_escape_htmltag(isset($s['title']) ? (string) $s['title'] : '').'</td></tr>';
	print '<tr><td style="padding-top:.6em">'.$html.'</td></tr></table>';
	print '</div>';
}
print '</div>';

llxFooter();
$db->close();
