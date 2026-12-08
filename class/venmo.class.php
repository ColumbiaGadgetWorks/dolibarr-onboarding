<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Venmo payments read from Venmo's own emails. Venmo has no API, so a Google
 * Apps Script in the mailbox that gets them (google/venmo-email.gs) reads only
 * Venmo's payment emails for the organization's Venmo profile and posts a
 * signed report here (public/venmo.php) every hour. Each payment becomes a
 * statement line of the Venmo account, matched and entered by the rules like
 * an uploaded Venmo statement. The monthly statement upload stays the final
 * check: its lines that the emails already gave are left out as duplicates,
 * and it adds Venmo's fees, which the emails do not show.
 */

dol_include_once('/onboarding/class/onboarding.class.php');
dol_include_once('/onboarding/class/reconcile.class.php');

class OnboardingVenmo
{
	/** Shared with the script's DOLIBARR_SECRET property */
	const SECRET = 'ONBOARDING_VENMO_SECRET';
	/** Which Dolibarr account is Venmo (ref or label) */
	const ACCOUNT = 'ONBOARDING_VENMO_ACCOUNT';
	/** The last report: {"t":unix time,"result":"..."} */
	const LAST = 'ONBOARDING_VENMO_LAST';
	/** A report older than this (seconds) is refused, so a copied one can't be sent again later */
	const MAX_AGE = 900;
	const MAX_PAYMENTS = 500;
	/** The script reports every hour, payments or not: silent this long means it stopped */
	const SILENT_DAYS = 2;

	/** @var DoliDB */
	public $db;
	/** @var OnboardingService */
	public $svc;

	/**
	 * @param DoliDB $db Database handler
	 * @param OnboardingService|null $svc Service
	 */
	public function __construct($db, $svc = null)
	{
		$this->db = $db;
		$this->svc = $svc ? $svc : new OnboardingService($db);
	}

	/**
	 * @return bool A secret long enough is set
	 */
	public static function configured()
	{
		return strlen(getDolGlobalString(self::SECRET)) >= 20;
	}

	/**
	 * @param string $secret Shared secret
	 * @param string $time Unix time the script signed at
	 * @param string $raw Request body
	 * @return string Hex HMAC-SHA256 of "time.body"
	 */
	public static function signature($secret, $time, $raw)
	{
		return hash_hmac('sha256', $time.'.'.$raw, $secret);
	}

	/**
	 * @param string $raw Request body
	 * @param string $time X-Venmo-Time
	 * @param string $given X-Venmo-Signature
	 * @return string '' when the report may be read, else why not
	 */
	public static function check($raw, $time, $given)
	{
		if (!self::configured()) {
			return 'not set up';
		}
		if (!preg_match('/^\d{9,11}$/', $time) || abs(OnboardingService::now() - (int) $time) > self::MAX_AGE) {
			return 'time missing or too far off';
		}
		if (!hash_equals(self::signature(getDolGlobalString(self::SECRET), $time, $raw), strtolower(trim($given)))) {
			return 'signature did not match';
		}
		return '';
	}

	/**
	 * @param mixed $s Text from the report
	 * @param int $max Longest kept
	 * @return string One line, no control characters
	 */
	private static function clean($s, $max)
	{
		$s = is_scalar($s) ? (string) $s : '';
		// No control characters, and no emoji (Dolibarr's tables may not hold 4-byte characters).
		$s = (string) preg_replace('/[\x00-\x1F\x7F]|[\x{10000}-\x{10FFFF}]|[\x{FE0F}\x{200D}]/u', ' ', $s);
		$s = trim((string) preg_replace('/\s+/u', ' ', $s));
		return dol_trunc($s, $max, 'right', 'UTF-8', 1);
	}

	/**
	 * The report's payments as statement lines. Anything not exactly as
	 * expected is left out and counted.
	 *
	 * @param mixed $payments The report's "payments"
	 * @return array{0:array<int,array>,1:int} Lines, and how many were left out
	 */
	public static function rows($payments)
	{
		$rows = array();
		$bad = 0;
		foreach (is_array($payments) ? array_slice($payments, 0, self::MAX_PAYMENTS) : array() as $p) {
			$p = is_array($p) ? $p : array();
			$id = isset($p['id']) && is_scalar($p['id']) ? (string) $p['id'] : '';
			$date = isset($p['date']) && is_scalar($p['date']) ? (string) $p['date'] : '';
			$kind = isset($p['kind']) && is_scalar($p['kind']) ? (string) $p['kind'] : '';
			$amount = isset($p['amount']) && is_numeric($p['amount']) ? round((float) $p['amount'], 2) : 0.0;
			$ok = preg_match('/^\d{8,30}$/', $id) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
			$ok = $ok && in_array($kind, array('in', 'out'), true) && abs($amount) >= 0.01 && abs($amount) <= 100000 && ($amount > 0) === ($kind === 'in');
			if (!$ok) {
				$bad++;
				continue;
			}
			$name = self::clean(isset($p['name']) ? $p['name'] : '', 100);
			$note = self::clean(isset($p['note']) ? $p['note'] : '', 200);
			// Like a Venmo statement line ("Note - Type"), so the same rules fit.
			$label = ($note !== '' ? $note.' - ' : '').'Payment '.($kind === 'in' ? 'from ' : 'to ').($name !== '' ? $name : 'someone');
			$rows[] = array('date' => $date, 'amount' => $amount, 'fee' => 0.0, 'alts' => array(), 'label' => dol_trunc($label, 250, 'right', 'UTF-8', 1), 'ref' => $id, 'balance' => null);
		}
		$bad += is_array($payments) ? max(0, count($payments) - self::MAX_PAYMENTS) : 0;
		return array($rows, $bad);
	}

	/**
	 * @return int The Venmo account (setup page; ref or label, default VENMO), 0 when there is none
	 */
	public function account()
	{
		$want = strtolower(trim(getDolGlobalString(self::ACCOUNT, 'VENMO')));
		foreach ((new OnboardingReconcile($this->db, $this->svc))->accounts() as $a) {
			if (strtolower((string) $a->ref) === $want || strtolower((string) $a->label) === $want) {
				return (int) $a->rowid;
			}
		}
		return 0;
	}

	/**
	 * Read one report from the script: its payments become Venmo statement
	 * lines, and the account is reconciled.
	 *
	 * @param mixed $report Decoded JSON: payments, and the script's own counts
	 * @param User $user Who reconciles
	 * @return string What happened
	 */
	public function receive($report, $user)
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$report = is_array($report) ? $report : array();
		list($rows, $bad) = self::rows(isset($report['payments']) ? $report['payments'] : array());
		$acc = $this->account();
		if (!$acc) {
			$result = 'Venmo emails: no open Venmo account ('.getDolGlobalString(self::ACCOUNT, 'VENMO').') to put '.count($rows).' payments on';
		} else {
			$rec = new OnboardingReconcile($this->db, $this->svc);
			// A transaction already kept (by its Venmo id, from an email or a statement) is not kept again.
			$p = $this->db->prefix();
			$db = $this->db;
			$rows = array_values(array_filter($rows, function ($r) use ($db, $p, $acc) {
				$res = $db->query("SELECT rowid FROM ".$p."onboarding_stmt WHERE fk_account = ".((int) $acc)." AND ref = '".$db->escape($r['ref'])."' LIMIT 1");
				return !($res && $db->fetch_object($res));
			}));
			$done = 0;
			if ($rows) {
				$rec->store($acc, $rows, array('source' => 'venmo', 'original' => 'Venmo, read from its emails', 'filename' => '', 'who' => 'Venmo emails'));
				$done = $rec->match($acc, $user);
			}
			$left = $rec->openCount($acc);
			$result = 'Venmo emails: '.count($rows).' new payments, '.$done.' entries reconciled'.($left ? ', '.$left.' to check' : '');
		}
		if ($bad) {
			$result .= ', '.$bad.' left out (not understood)';
		}
		// What the script skipped itself: emails it could not read are worth a look.
		$unread = isset($report['unread']) && is_numeric($report['unread']) ? (int) $report['unread'] : 0;
		if ($unread > 0) {
			$result .= ', '.$unread.' Venmo emails the script could not read (upload the month\'s statement)';
		}
		$forged = isset($report['forged']) && is_numeric($report['forged']) ? (int) $report['forged'] : 0;
		if ($forged > 0) {
			$result .= ', '.$forged.' emails claiming to be from Venmo that Gmail could not confirm (ignored)';
		}
		dolibarr_set_const($this->db, self::LAST, json_encode(array('t' => OnboardingService::now(), 'result' => $result)), 'chaine', 0, 'Last report from the Venmo email script', $conf->entity);
		$this->svc->alertClear('venmo-email', 'Venmo payment emails are reaching Dolibarr again.');
		dol_syslog('Onboarding: '.$result);
		return $result;
	}

	/**
	 * @return array{t:int,result:string}|null The last report
	 */
	public static function last()
	{
		$j = json_decode(getDolGlobalString(self::LAST), true);
		return is_array($j) && isset($j['t']) ? array('t' => (int) $j['t'], 'result' => isset($j['result']) ? (string) $j['result'] : '') : null;
	}

	/**
	 * Daily: the script reports every hour, so silence means it stopped (its
	 * trigger was removed, Google wants it allowed again, or Dolibarr can't be
	 * reached).
	 *
	 * @return string Summary
	 */
	public function daily()
	{
		if (!self::configured()) {
			return 'Venmo emails: off';
		}
		$last = self::last();
		$days = $last ? (int) floor((OnboardingService::now() - $last['t']) / 86400) : -1;
		if ($last && $days < self::SILENT_DAYS) {
			return 'Venmo emails: last report '.dol_print_date($last['t'], 'dayhour');
		}
		$this->svc->alert('venmo-email', 'Venmo payment emails are not reaching Dolibarr', ($last ? 'The Venmo email script last reported '.$days.' days ago.' : 'The Venmo email script has not reported yet.')."\n\nOpen the script at script.google.com (Executions shows its errors), run setup() again if its hourly trigger is gone, and check the address and secret in its Script properties match the setup page, Venmo emails. Until it works, upload Venmo's monthly statement in Reconcile bank accounts.");
		return 'Venmo emails: silent'.($last ? ' for '.$days.' days' : '');
	}
}
