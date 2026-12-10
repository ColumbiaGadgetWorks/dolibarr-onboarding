<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/onboarding.class.php');
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

/**
 * The keys Dolibarr holds (the secrets on the setup page), when each was put in,
 * and the date to rotate it by. Saving a new key on the setup page notes the day
 * and sets "rotate by" a year later; the date can be changed on the setup page.
 * From 14 days before that date the daily job emails the security owner, once a
 * week until the key is replaced.
 *
 * Only while access requests are on (setup page, Access requests): the table and
 * the reminders are part of them. The dates are noted either way.
 *
 * Stored in ONBOARDING_KEY_DATES as JSON: name => {set, rotate, reminded}, with
 * set and reminded as timestamps and rotate as YYYY-MM-DD.
 */
class OnboardingKeys
{
	const STATE = 'ONBOARDING_KEY_DATES';
	const ROTATE_DAYS = 365;
	const REMIND_DAYS = 14;
	const REMIND_EVERY = 7;
	/** name => what it is and where a new one comes from. */
	const HELD = array(
		'ONBOARDING_AUTHENTIK_TOKEN' => array('authentik token', 'authentik admin, Directory, Tokens and App passwords: a new API token for svc-dolibarr-access, then delete the old one.'),
		'ONBOARDING_API_KEY' => array('Key for the website', 'A new random string here and the same in the website Worker\'s DOLIBARR_API_KEY secret.'),
		'ONBOARDING_GB_API_KEY' => array('Givebutter API key', 'Givebutter, Settings, Integrations, API Keys.'),
		'ONBOARDING_PAYPAL_SECRET' => array('PayPal secret', 'developer.paypal.com, Apps & Credentials, the app, a new secret.'),
		'ONBOARDING_PLAID_SECRET' => array('Plaid secret', 'Plaid dashboard, Developers, Keys, rotate.'),
		'ONBOARDING_VENMO_SECRET' => array('Venmo email script secret', 'A new random string here and in the script\'s DOLIBARR_SECRET property.'),
		'ONBOARDING_GCAL_SECRET' => array('Calendar script secret', 'A new random string here and in the script\'s DOLIBARR_SECRET property.'),
		'ONBOARDING_VOTE_GITHUB_TOKEN' => array('GitHub token (member votes)', 'A new fine-grained token on GitHub (see Member votes).'),
	);

	/**
	 * @return array<string,array<string,mixed>> name => {set, rotate, reminded}
	 */
	public static function state()
	{
		$s = json_decode(getDolGlobalString(self::STATE), true);
		return is_array($s) ? $s : array();
	}

	/**
	 * @param DoliDB $db Database handler
	 * @param array<string,array<string,mixed>> $s State
	 * @return void
	 */
	private static function save($db, $s)
	{
		global $conf;
		dolibarr_set_const($db, self::STATE, json_encode($s), 'chaine', 0, 'When each key on the setup page was put in, and when to rotate it', $conf->entity);
	}

	/**
	 * @param string $date YYYY-MM-DD
	 * @return bool A real date
	 */
	public static function validDate($date)
	{
		return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
	}

	/**
	 * A new key was saved on the setup page: today is its date, and it is to be
	 * rotated a year from now.
	 *
	 * @param DoliDB $db Database handler
	 * @param string $name Constant name
	 * @return void
	 */
	public static function saved($db, $name)
	{
		if (!isset(self::HELD[$name])) {
			return;
		}
		$now = OnboardingService::now();
		$s = self::state();
		$s[$name] = array('set' => $now, 'rotate' => date('Y-m-d', $now + self::ROTATE_DAYS * 86400), 'reminded' => 0);
		self::save($db, $s);
	}

	/**
	 * @param DoliDB $db Database handler
	 * @param string $name Constant name
	 * @param string $date YYYY-MM-DD, or '' for no date
	 * @return bool Saved (false: not a held key, or not a date)
	 */
	public static function setRotate($db, $name, $date)
	{
		$date = trim((string) $date);
		if (!isset(self::HELD[$name]) || ($date !== '' && !self::validDate($date))) {
			return false;
		}
		$s = self::state();
		$old = isset($s[$name]['rotate']) ? (string) $s[$name]['rotate'] : '';
		if ($old === $date) {
			return true;
		}
		$s[$name] = array_merge(isset($s[$name]) ? $s[$name] : array(), array('rotate' => $date, 'reminded' => 0));
		self::save($db, $s);
		return true;
	}

	/**
	 * For the setup page.
	 *
	 * @return array<int,array<string,mixed>> name, label, how, held (a key is saved), set (timestamp or 0), rotate (YYYY-MM-DD or ''), days (left until rotate, null without a date)
	 */
	public static function rows()
	{
		$s = self::state();
		$today = strtotime(date('Y-m-d', OnboardingService::now()));
		$out = array();
		foreach (self::HELD as $name => $def) {
			$rotate = isset($s[$name]['rotate']) ? (string) $s[$name]['rotate'] : '';
			$out[] = array(
				'name' => $name,
				'label' => $def[0],
				'how' => $def[1],
				'held' => getDolGlobalString($name) !== '',
				'set' => isset($s[$name]['set']) ? (int) $s[$name]['set'] : 0,
				'rotate' => $rotate,
				'days' => self::validDate($rotate) ? (int) floor((strtotime($rotate) - $today) / 86400) : null,
			);
		}
		return $out;
	}

	/**
	 * Daily: email the security owner about keys due for rotation within 14 days
	 * (or overdue), once a week each, while access requests are on.
	 *
	 * @param DoliDB $db Database handler
	 * @param OnboardingService $svc Service
	 * @return string What was done, for the job's output
	 */
	public static function remind($db, $svc)
	{
		dol_include_once('/onboarding/class/access.class.php');
		if (!OnboardingAccess::enabled()) {
			return 'key rotation: access requests off';
		}
		$now = OnboardingService::now();
		$s = self::state();
		$due = array();
		foreach (self::rows() as $r) {
			if (!$r['held'] || $r['days'] === null || $r['days'] > self::REMIND_DAYS) {
				continue;
			}
			$last = isset($s[$r['name']]['reminded']) ? (int) $s[$r['name']]['reminded'] : 0;
			if ($last > 0 && $now - $last < self::REMIND_EVERY * 86400 - 3600) {
				continue;
			}
			$due[] = $r;
		}
		if (!$due) {
			return 'key rotation: nothing due';
		}
		dol_include_once('/onboarding/class/security.class.php');
		$to = (new OnboardingSecurity($db, $svc))->owners();
		if (!$to) {
			return 'key rotation: '.count($due).' due, but nobody to tell (Security owner email)';
		}
		$lines = array();
		foreach ($due as $r) {
			$lines[] = '- '.$r['label'].': rotate by '.dol_print_date(strtotime($r['rotate']), 'day').($r['days'] < 0 ? ' (overdue by '.(-$r['days']).' days)' : ($r['days'] == 0 ? ' (today)' : ' ('.$r['days'].' days left)')).($r['set'] ? ', put in '.dol_print_date($r['set'], 'day') : '').".\n  How: ".$r['how'];
			$s[$r['name']] = array_merge(isset($s[$r['name']]) ? $s[$r['name']] : array(), array('reminded' => $now));
		}
		$body = "These keys Dolibarr holds are due to be rotated:\n\n".implode("\n", $lines)
			."\n\nPut the new key in Member onboarding setup and save: that sets its date and a new rotate-by date a year later. To keep a key longer, change its rotate-by date in the Keys Dolibarr holds table on the same page.\n\nYou get this once a week while a key is due.";
		$svc->mail(implode(', ', $to), count($due) == 1 ? 'Rotate the '.$due[0]['label'].' by '.dol_print_date(strtotime($due[0]['rotate']), 'day') : count($due).' keys in Dolibarr are due to be rotated', $body);
		self::save($db, $s);
		return 'key rotation: reminded about '.count($due);
	}
}
