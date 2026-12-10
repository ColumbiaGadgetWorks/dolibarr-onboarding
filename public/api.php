<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * The one endpoint the website Worker talks to. It is not Dolibarr's REST API:
 * the key it accepts can do nothing except drive a signup, deliver Givebutter
 * events, say which tools one given email address is trained on, and register
 * a training before its payment, so a leaked key cannot read the member list.
 *
 *   POST .../custom/onboarding/public/api.php?action=<name>
 *   Header  X-Onboarding-Key: <key from the module setup page>
 *   Body    JSON
 *
 * Actions: docs, start, subscribe, status, sign, id, cancel, givebutter, trainings,
 * trainingstart, budget, purchase, purchasefile, purchasefinish,
 * catalog, slots, trainee, traineenew, signlink, book, bookingstatus, lookup,
 * closeddays, notifyback, websitereport, classinfo, classjoin, freeclasses, freeclasssignup,
 * voteresend, tabcode, tabverify, tabstate, tabbuy, tabundo, tabforget, discorddecide, discordballot
 * (Givebutter itself calls public/givebutter.php, not this file.)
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

dol_include_once('/onboarding/class/onboarding.class.php');

/**
 * @param array<string,mixed> $data Response
 * @return never
 */
function onboarding_reply($data)
{
	$code = 200;
	if (isset($data['http'])) {
		$code = (int) $data['http'];
		unset($data['http']);
	}
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($data);
	exit;
}

if (!isModEnabled('onboarding')) {
	onboarding_reply(array('ok' => false, 'error' => 'disabled', 'http' => 503));
}

$expected = getDolGlobalString('ONBOARDING_API_KEY');
$given = isset($_SERVER['HTTP_X_ONBOARDING_KEY']) ? (string) $_SERVER['HTTP_X_ONBOARDING_KEY'] : '';
if ($expected === '' || !hash_equals($expected, $given)) {
	onboarding_reply(array('ok' => false, 'error' => 'unauthorized', 'http' => 401));
}

$action = isset($_GET['action']) ? preg_replace('/[^a-z]/', '', (string) $_GET['action']) : '';
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
	$in = array();
}

$svc = new OnboardingService($db);
$user = $svc->actor();

if ($action == 'docs') {
	onboarding_reply(array('ok' => true, 'docs' => $svc->docs()));
}

if ($action == 'start') {
	onboarding_reply($svc->signup()->start($in));
}

if ($action == 'subscribe') {
	onboarding_reply($svc->updates()->subscribe($in, true));
}

if ($action == 'trainings') {
	// What one email address is trained on: tool, zone and date only. The website
	// rate-limits this, since anyone can type any address.
	dol_include_once('/onboarding/class/training.class.php');
	$training = new OnboardingTraining($db, $svc);
	onboarding_reply(array('ok' => true, 'trainings' => $training->trainedOn(isset($in['email']) ? (string) $in['email'] : '')));
}

if (in_array($action, array('catalog', 'slots', 'trainee', 'traineenew', 'signlink', 'book', 'bookingstatus', 'lookup', 'closeddays', 'notifyback', 'websitereport', 'classinfo', 'classjoin', 'spotstart', 'spotinfo', 'spotnew'), true)) {
	// Training bookings (class/booking.class.php). Turnstile and per-IP limits are
	// the Worker's. Answers about a person say only what the booking page needs:
	// member or not, what is left to sign, a masked name for the lookup.
	dol_include_once('/onboarding/class/booking.class.php');
	$booking = new OnboardingBooking($db, $svc);
	if ($action == 'catalog') {
		// The Worker fetches this every 15 minutes, so from now it holds this version.
		$cat = $booking->schedule()->catalog();
		$booking->schedule()->websiteHas((int) $cat['version']);
		onboarding_reply(array('ok' => true, 'catalog' => $cat));
	}
	if ($action == 'slots') {
		$tool = isset($in['tool']) ? $booking->schedule()->toolByRef((string) $in['tool']) : null;
		$rows = $booking->schedule()->available($tool ? (int) $tool->rowid : 0);
		foreach ($rows as &$r) {
			unset($r['ts']);
		}
		unset($r);
		onboarding_reply(array('ok' => true, 'slots' => $rows));
	}
	if ($action == 'trainee') {
		onboarding_reply($booking->trainee(isset($in['email']) ? (string) $in['email'] : ''));
	}
	if ($action == 'traineenew') {
		onboarding_reply($booking->newTrainee($in));
	}
	if ($action == 'signlink') {
		onboarding_reply($booking->sendSignLink(isset($in['email']) ? (string) $in['email'] : ''));
	}
	if ($action == 'book') {
		onboarding_reply($booking->book($in));
	}
	if ($action == 'bookingstatus') {
		onboarding_reply($booking->status(isset($in['ref']) ? (string) $in['ref'] : '', isset($in['key']) ? (string) $in['key'] : ''));
	}
	if ($action == 'lookup') {
		onboarding_reply(array('ok' => true) + $booking->lookup(isset($in['email']) ? (string) $in['email'] : ''));
	}
	if ($action == 'closeddays') {
		onboarding_reply($booking->schedule()->setCalendarClosures(isset($in['days']) && is_array($in['days']) ? $in['days'] : array()));
	}
	if ($action == 'notifyback') {
		// People who asked, while Dolibarr was down, to hear when booking reopens.
		$n = 0;
		foreach ((isset($in['emails']) && is_array($in['emails']) ? array_slice($in['emails'], 0, 200) : array()) as $e) {
			$e = OnboardingService::cleanEmail($e);
			if (isValidEmail($e) && $svc->mail($e, 'Training booking is open again', "Hi,\n\nYou asked us to tell you when training booking was working again. It is:\n\n".$booking->bookUrl()."\n\nSorry for the wait.")) {
				$n++;
			}
		}
		onboarding_reply(array('ok' => true, 'sent' => $n));
	}
	if ($action == 'websitereport') {
		onboarding_reply($booking->websiteReport($in));
	}
	if ($action == 'spotstart') {
		// "I'm a trainer: train someone now". The same answer whoever typed what.
		onboarding_reply($booking->spots()->spotStart(isset($in['email']) ? (string) $in['email'] : ''));
	}
	if ($action == 'spotinfo') {
		onboarding_reply($booking->spots()->spotInfo(isset($in['ref']) ? (string) $in['ref'] : '', isset($in['key']) ? (string) $in['key'] : ''));
	}
	if ($action == 'spotnew') {
		onboarding_reply($booking->spots()->spotNew($in));
	}
	if ($action == 'classinfo') {
		onboarding_reply($booking->classes()->classInfo(isset($in['code']) ? (string) $in['code'] : ''));
	}
	onboarding_reply($booking->classes()->classJoin($in));
}

if ($action == 'voteresend') {
	// "Send my ballot again" on the website's /voting/ page. The same answer every
	// time, so it cannot tell anyone who is on the roll; the link only goes to the
	// address on the member card.
	dol_include_once('/onboarding/class/vote.class.php');
	$vote = new OnboardingVote($db);
	$vote->resend(isset($in['email']) ? (string) $in['email'] : '', isset($in['pin']) ? (string) $in['pin'] : '');
	onboarding_reply(array('ok' => true));
}
if ($action == 'trainingstart') {
	// A training registered on the website's /training/pay/ page, just before the
	// trainee pays. Only adds a row that a later payment from the same email uses.
	dol_include_once('/onboarding/class/training.class.php');
	$training = new OnboardingTraining($db, $svc);
	onboarding_reply($training->register($in));
}

if ($action == 'freeclasses' || $action == 'freeclasssignup') {
	// The website's /classes/ page: the free classes to come with the seats left, and
	// signing up (name, email, the email-updates tick). Turnstile and the per-IP
	// limit are the Worker's. The answer never says whether the email was known.
	dol_include_once('/onboarding/class/freeclass.class.php');
	$fc = new OnboardingFreeClass($db);
	if ($action == 'freeclasses') {
		onboarding_reply(array('ok' => true, 'classes' => $fc->publicList()));
	}
	onboarding_reply($fc->signUp($in));
}

if (in_array($action, array('budget', 'purchase', 'purchasefile', 'purchasefinish'), true)) {
	// The website's /budget page. "budget" is totals per zone and nothing else. A request
	// is filed in three calls so receipts travel one at a time: purchase (checks the
	// member, returns a draft id and token), purchasefile for each receipt, then
	// purchasefinish, which sends it for approval. Turnstile and the per-IP limit are
	// the Worker's; the member check and the guessing limits are here.
	dol_include_once('/onboarding/class/purchase.class.php');
	$purchase = new OnboardingPurchase($db, $svc);
	if ($action == 'budget') {
		onboarding_reply(array('ok' => true, 'zones' => $purchase->budget()));
	}
	if ($action == 'purchase') {
		onboarding_reply($purchase->submit($in));
	}
	$pid = isset($in['id']) ? (int) $in['id'] : 0;
	$ptoken = isset($in['token']) ? (string) $in['token'] : '';
	if ($action == 'purchasefinish') {
		onboarding_reply($purchase->finish($pid, $ptoken));
	}
	$pbytes = base64_decode(isset($in['data']) ? (string) $in['data'] : '', true);
	if ($pbytes === false) {
		onboarding_reply(array('ok' => false, 'error' => 'type', 'http' => 400));
	}
	onboarding_reply($purchase->addFile($pid, $ptoken, $pbytes));
}

if (in_array($action, array('tabcode', 'tabverify', 'tabstate', 'tabbuy', 'tabundo', 'tabforget'), true)) {
	// The member tab (class/tab.class.php), behind the website's tab pages. Turnstile
	// and the per-IP limits are the Worker's. tabcode answers the same for any email;
	// the rest act on the browser named by the token from its cookie.
	dol_include_once('/onboarding/class/tab.class.php');
	$tab = new OnboardingTab($db, $svc);
	$token = isset($in['token']) ? (string) $in['token'] : '';
	if ($action == 'tabcode') {
		onboarding_reply($tab->requestCode(isset($in['email']) ? (string) $in['email'] : '', isset($in['ip']) ? (string) $in['ip'] : ''));
	}
	if ($action == 'tabverify') {
		onboarding_reply($tab->verifyCode(isset($in['ticket']) ? (string) $in['ticket'] : '', isset($in['code']) ? (string) $in['code'] : '', isset($in['label']) ? (string) $in['label'] : ''));
	}
	if ($action == 'tabstate') {
		onboarding_reply($tab->state($token, isset($in['product']) ? (string) $in['product'] : ''));
	}
	if ($action == 'tabbuy') {
		onboarding_reply($tab->buy($token, isset($in['product']) ? (string) $in['product'] : '', isset($in['nonce']) ? (string) $in['nonce'] : '', isset($in['qty']) ? (int) $in['qty'] : 1));
	}
	if ($action == 'tabundo') {
		onboarding_reply($tab->undo($token, isset($in['id']) ? (int) $in['id'] : 0));
	}
	onboarding_reply($tab->forget($token, isset($in['device']) ? (int) $in['device'] : 0));
}

if ($action == 'accesslink') {
	// A member asks for their access request link (class/accessrequest.class.php), from a
	// form on the website. Turnstile is the Worker's; the limits per email and address are
	// here. The answer is the same whether or not the email is on a member card.
	dol_include_once('/onboarding/class/accessrequest.class.php');
	$ar = new OnboardingAccessRequest($db, $svc);
	onboarding_reply($ar->sendLink(isset($in['email']) ? (string) $in['email'] : '', isset($in['ip']) ? (string) $in['ip'] : ''));
}

if ($action == 'discorddecide') {
	// A button pressed in the Discord approvals channel (class/discord.class.php). The
	// Worker checked Discord's signature, so the user id is who really pressed it; the
	// token names one question, and only the Discord user it was asked of may answer.
	dol_include_once('/onboarding/class/discord.class.php');
	$discord = new OnboardingDiscord($db, $svc);
	onboarding_reply($discord->decide(
		isset($in['token']) ? (string) $in['token'] : '',
		isset($in['user']) ? (string) $in['user'] : '',
		isset($in['action']) ? (string) $in['action'] : '',
		isset($in['reason']) ? (string) $in['reason'] : '',
		isset($in['values']) && is_array($in['values']) ? $in['values'] : array()
	));
}

if ($action == 'discordballot') {
	// The Vote button (and each Next) on a member's ballot thread in the voting
	// channel: the questions, for the screens only that member sees. Nothing is
	// recorded here; the ballot is cast with discorddecide, action cast.
	dol_include_once('/onboarding/class/discord.class.php');
	$discord = new OnboardingDiscord($db, $svc);
	onboarding_reply($discord->ballot(isset($in['token']) ? (string) $in['token'] : '', isset($in['user']) ? (string) $in['user'] : ''));
}

if ($action == 'givebutter') {
	// Nothing here proves the event came from Givebutter, so it is read back
	// from Givebutter by id and only Givebutter's copy is applied.
	$event = isset($in['event']) ? (string) $in['event'] : '';
	list($checked, $result) = $svc->givebutter()->handleVerifiedEvent($event, isset($in['data']) ? $in['data'] : null);
	dol_syslog('Onboarding: Givebutter '.$event.' => '.$result, $checked ? LOG_INFO : LOG_WARNING);
	$svc->givebutter()->noteWebhook($event.': '.$result.' (through the website)', !$checked);
	if (!$checked) {
		// Not 2xx, so a real event is delivered again later.
		onboarding_reply(array('ok' => false, 'error' => 'unverified', 'result' => $result, 'http' => 502));
	}
	onboarding_reply(array('ok' => true, 'result' => $result));
}

// Everything below acts on one applicant, named by their token.
$app = $svc->findByToken(isset($in['token']) ? $in['token'] : '');
if (!$app) {
	onboarding_reply(array('ok' => false, 'error' => 'token', 'http' => 404));
}

if ($action == 'status') {
	onboarding_reply(array('ok' => true) + $svc->signup()->status($app));
}

if ($action == 'sign') {
	$extra = array();
	foreach (array('birthdate', 'guardian_name', 'guardian_relation', 'guardian_email') as $k) {
		if (isset($in[$k])) {
			$extra[$k] = (string) $in[$k];
		}
	}
	onboarding_reply($svc->signup()->sign(
		$app,
		isset($in['doc']) ? (string) $in['doc'] : '',
		isset($in['name']) ? (string) $in['name'] : '',
		isset($in['version']) ? (string) $in['version'] : '',
		isset($in['ip']) ? (string) $in['ip'] : '',
		(string) base64_decode(isset($in['signature']) ? (string) $in['signature'] : '', true),
		$extra
	));
}

if ($action == 'cancel') {
	onboarding_reply($svc->signup()->cancel($app));
}

if ($action == 'id') {
	$bytes = base64_decode(isset($in['data']) ? (string) $in['data'] : '', true);
	if ($bytes === false) {
		onboarding_reply(array('ok' => false, 'error' => 'type', 'http' => 400));
	}
	onboarding_reply($svc->signup()->uploadId($app, $bytes));
}

onboarding_reply(array('ok' => false, 'error' => 'unknown action', 'http' => 404));
