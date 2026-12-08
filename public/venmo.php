<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * The Venmo email script (google/venmo-email.gs) posts its hourly report of
 * the organization's Venmo payments here. The report is signed with the secret
 * on the setup page (Venmo emails); anything else is refused.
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

dol_include_once('/onboarding/class/venmo.class.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * @param int $code HTTP status
 * @param array $body Reply
 * @return void
 */
function onboarding_venmo_reply($code, $body)
{
	http_response_code($code);
	echo json_encode($body);
	exit;
}

if (!isModEnabled('onboarding') || !OnboardingVenmo::configured()) {
	onboarding_venmo_reply(503, array('ok' => false, 'error' => 'not set up'));
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	onboarding_venmo_reply(405, array('ok' => false, 'error' => 'POST only'));
}
$raw = (string) file_get_contents('php://input', false, null, 0, 1048577);
if (strlen($raw) > 1048576) {
	onboarding_venmo_reply(413, array('ok' => false, 'error' => 'too large'));
}
$time = isset($_SERVER['HTTP_X_VENMO_TIME']) ? (string) $_SERVER['HTTP_X_VENMO_TIME'] : '';
$sig = isset($_SERVER['HTTP_X_VENMO_SIGNATURE']) ? (string) $_SERVER['HTTP_X_VENMO_SIGNATURE'] : '';
$why = OnboardingVenmo::check($raw, $time, $sig);
if ($why !== '') {
	dol_syslog('Onboarding: Venmo report refused: '.$why, LOG_WARNING);
	onboarding_venmo_reply(401, array('ok' => false, 'error' => $why));
}
$report = json_decode($raw, true);
if (!is_array($report)) {
	onboarding_venmo_reply(400, array('ok' => false, 'error' => 'not JSON'));
}
$svc = new OnboardingService($db);
$result = (new OnboardingVenmo($db, $svc))->receive($report, $svc->actor());
onboarding_venmo_reply(200, array('ok' => true, 'result' => $result));
