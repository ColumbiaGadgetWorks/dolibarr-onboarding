<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/accessrequest.class.php');

/**
 * Access requests, phases 5 and 6: importing who already has access, and the
 * nightly check (a step of the daily job, alert key cron-access).
 *
 * Every night, for every grant:
 * - a member who no longer meets the service's requires (dues unpaid past the
 *   ONBOARDING_GRACE_DAYS grace, a role taken away) is warned by email, and paused
 *   WARN_DAYS later unless they renewed;
 * - a grant paused for a lapse comes back by itself once they meet them again;
 *   one paused by an administrator does not;
 * - a grant paused for longer than REMOVE_DAYS is removed;
 * - an invited grant becomes active once the account exists;
 * - "auto" services are given to every member who meets their requires, and
 *   "role" services follow the role tags (given when a member gets the role,
 *   removed without a warning when it is taken away).
 * Grants in error are tried again every 15 minutes, MAX_ATTEMPTS times, then alerted.
 *
 * Safeguards: protected services are never paused or removed. It runs as a dry
 * run (a report of what it would do, nothing changed) until ONBOARDING_ACCESS_LIVE
 * is on. If more than BREAKER_MAX pauses or removals, or more than BREAKER_SHARE of
 * the active grants, would happen in one night, it does none of them and alerts.
 * While the Givebutter or PayPal sync is out of date, nobody is warned or paused.
 * Drift (an authentik group's actual members against the grants) is only reported.
 */
class OnboardingAccessReconcile
{
	const WARN_DAYS = 3;
	const REMOVE_DAYS = 90;
	const BREAKER_MAX = 3;
	const BREAKER_SHARE = 0.15;
	const MAX_ATTEMPTS = 5;
	/** Most services given by "auto" or "role" in one night; the rest wait for the next. */
	const MAX_GIVES = 25;
	/** The last night's report: JSON {at, live, stopped, actions, drift, skipped}. */
	const REPORT = 'ONBOARDING_ACCESS_REPORT';

	/** @var DoliDB */
	public $db;
	/** @var OnboardingService */
	public $svc;
	/** @var OnboardingAccess */
	public $ac;
	/** @var OnboardingAccessRequest */
	public $ar;

	/**
	 * @param DoliDB $db Database handler
	 * @param OnboardingService|null $svc Service
	 */
	public function __construct($db, $svc = null)
	{
		$this->db = $db;
		$this->svc = $svc ? $svc : new OnboardingService($db);
		$this->ar = new OnboardingAccessRequest($db, $this->svc);
		$this->ac = $this->ar->ac;
	}

	/**
	 * @return bool Whether the nightly check acts (false: dry run, report only)
	 */
	public static function live()
	{
		return getDolGlobalInt('ONBOARDING_ACCESS_LIVE') > 0;
	}

	/**
	 * @return int Days after the paid-through date that membership still counts
	 */
	public static function grace()
	{
		return max(1, (int) getDolGlobalString('ONBOARDING_GRACE_DAYS', '30'));
	}

	/**
	 * @return string '' when the payment syncs are up to date, else which is not
	 */
	public static function staleSync()
	{
		$now = OnboardingService::now();
		if (getDolGlobalString('ONBOARDING_GB_API_KEY') !== '' && getDolGlobalInt('ONBOARDING_GB_LAST_SYNC') < $now - 2 * 86400) {
			return 'Givebutter';
		}
		if (getDolGlobalString('ONBOARDING_PAYPAL_CLIENT_ID') !== '' && getDolGlobalInt('ONBOARDING_PAYPAL_SYNCED_THROUGH') < $now - 2 * 86400) {
			return 'PayPal';
		}
		return '';
	}

	/**
	 * @return array<string,mixed> The last night's report
	 */
	public static function report()
	{
		$r = json_decode(getDolGlobalString(self::REPORT), true);
		return is_array($r) ? $r : array();
	}

	// ---------------------------------------------------------------- import

	/**
	 * Record as grants the people already in each service's authentik groups, so the
	 * nightly check knows about them. Nothing changes in authentik.
	 *
	 * @param bool $go false: only say what it would do
	 * @param User|string $actor Who
	 * @return array{added:array<int,string>,have:int,unmatched:array<int,string>,errors:array<int,string>}
	 */
	public function import($go, $actor)
	{
		global $conf;
		$out = array('added' => array(), 'have' => 0, 'unmatched' => array(), 'errors' => array());
		if (!OnboardingAccess::enabled()) {
			$out['errors'][] = 'Access requests are turned off.';
			return $out;
		}
		$now = $this->db->idate(OnboardingService::now());
		foreach ($this->ac->services() as $s) {
			foreach (OnboardingAccess::targetsOf($s) as $t) {
				$prov = $this->ac->provisioner((string) $t['type']);
				if (!$prov || !$prov->configured()) {
					continue;
				}
				$key = OnboardingAccess::targetKey($t);
				$list = $prov->members($t);
				if ($list === null) {
					$out['errors'][] = $key.': its members could not be read';
					continue;
				}
				foreach ($list as $email) {
					$m = $this->ar->pu->memberByEmail((string) $email);
					if (!$m) {
						$out['unmatched'][] = $key.': '.$email;
						continue;
					}
					$res = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."onboarding_access_grant WHERE fk_adherent = ".((int) $m->rowid)." AND fk_service = ".((int) $s->rowid)." AND target = '".$this->db->escape($key)."'");
					if ($res && $this->db->fetch_object($res)) {
						$out['have']++;
						continue;
					}
					$out['added'][] = $s->ref.' '.$key.': '.$m->email;
					if (!$go) {
						continue;
					}
					$id = OnboardingSql::insert($this->db, 'onboarding_access_grant', array('entity' => (int) $conf->entity, 'fk_adherent' => (int) $m->rowid, 'fk_service' => (int) $s->rowid, 'target' => $key, 'status' => 'active', 'attempts' => 0, 'last_check' => $now, 'datec' => $now, 'date_modif' => $now));
					$this->ac->log('grant', array('fk_grant' => $id, 'fk_adherent' => (int) $m->rowid, 'fk_service' => (int) $s->rowid), $actor, $key.': imported (already in it)');
				}
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------- the nightly check

	/**
	 * @param array<int,object> $cache Member rows by id
	 * @param int $id Member card
	 * @return object|null
	 */
	private function memberRow(&$cache, $id)
	{
		if (!array_key_exists($id, $cache)) {
			$cache[$id] = $this->ar->pu->memberById($id);
		}
		return $cache[$id];
	}

	/**
	 * Work out what tonight's check would do.
	 *
	 * @return array{actions:array<int,array<string,mixed>>,skipped:string}
	 */
	public function plan()
	{
		$now = OnboardingService::now();
		$stale = self::staleSync();
		$services = array();
		foreach ($this->ac->services() as $s) {
			$services[(int) $s->rowid] = $s;
		}
		$members = array();
		$actions = array();
		// One row per member and service: the grant rows of a service move together.
		$byPair = array();
		foreach ($this->ac->grants() as $g) {
			$byPair[(int) $g->fk_adherent.':'.(int) $g->fk_service][] = $g;
		}
		foreach ($byPair as $pair => $rows) {
			list($mid, $sid) = array_map('intval', explode(':', $pair));
			if (!isset($services[$sid])) {
				continue;
			}
			$s = $services[$sid];
			$m = $this->memberRow($members, $mid);
			$label = $m ? trim($m->firstname.' '.$m->lastname).' <'.$m->email.'>' : 'member '.$mid;
			$st = array();
			foreach ($rows as $g) {
				$st[$g->status] = $g;
			}
			list($requires) = OnboardingAccess::parseRequires((string) $s->requires);
			$why = $this->ar->unmet($m, $requires, self::grace());
			$base = array('member' => $mid, 'service' => $sid, 'who' => $label, 'what' => $s->label);
			if (isset($st['paused'])) {
				$g = $st['paused'];
				$since = $g->paused_at ? $this->db->jdate($g->paused_at) : $now;
				if ($g->pause_reason == 'lapse' && $why === '' && $s->active) {
					$actions[] = $base + array('do' => 'resume', 'why' => 'meets the requirements again');
				} elseif ($g->pause_reason != 'admin' && $now - $since >= self::REMOVE_DAYS * 86400 && !$s->protected) {
					$actions[] = $base + array('do' => 'remove', 'why' => 'paused for more than '.self::REMOVE_DAYS.' days');
				}
				continue;
			}
			if (isset($st['invited']) && count($st) == 1) {
				$actions[] = $base + array('do' => 'check', 'why' => 'invited: is the account made yet?');
				continue;
			}
			if (!isset($st['active']) && !isset($st['warned'])) {
				continue;
			}
			if ($s->protected) {
				continue;
			}
			if ($s->mode == 'role' && $why !== '') {
				$actions[] = $base + array('do' => 'remove', 'why' => $why);
				continue;
			}
			if ($why === '') {
				if (isset($st['warned'])) {
					$actions[] = $base + array('do' => 'unwarn', 'why' => 'meets the requirements again');
				}
				continue;
			}
			if ($stale !== '') {
				continue;
			}
			if (isset($st['warned'])) {
				$warned = $st['warned']->warned_at ? $this->db->jdate($st['warned']->warned_at) : $now;
				if ($now - $warned >= self::WARN_DAYS * 86400 - 3600) {
					$actions[] = $base + array('do' => 'pause', 'why' => $why);
				}
			} else {
				$actions[] = $base + array('do' => 'warn', 'why' => $why);
			}
		}
		// auto and role services: given to every member who meets the requirements and has no grant.
		$gives = 0;
		foreach ($services as $s) {
			if (!$s->active || !in_array($s->mode, array('auto', 'role'), true)) {
				continue;
			}
			list($requires) = OnboardingAccess::parseRequires((string) $s->requires);
			if ($s->mode == 'role' && !preg_grep('/^role:/', $requires)) {
				continue;
			}
			$res = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."adherent WHERE statut = 1 AND entity IN (".getEntity('adherent').") ORDER BY rowid ASC");
			while ($res && ($o = $this->db->fetch_object($res))) {
				$mid = (int) $o->rowid;
				if (isset($byPair[$mid.':'.(int) $s->rowid])) {
					continue;
				}
				$m = $this->memberRow($members, $mid);
				if ($this->ar->unmet($m, $requires) !== '') {
					continue;
				}
				if (++$gives > self::MAX_GIVES) {
					break 2;
				}
				$actions[] = array('member' => $mid, 'service' => (int) $s->rowid, 'who' => trim($m->firstname.' '.$m->lastname).' <'.$m->email.'>', 'what' => $s->label, 'do' => 'give', 'why' => $s->mode == 'auto' ? 'given to every member who qualifies' : 'holds the role');
			}
		}
		return array('actions' => $actions, 'skipped' => $stale !== '' ? 'The '.$stale.' sync is out of date: nobody was warned or paused for unpaid dues.' : '');
	}

	/**
	 * @return array<int,string> Each authentik group's members that differ from the grants
	 */
	public function drift()
	{
		$out = array();
		$want = array();
		foreach ($this->ac->grants() as $g) {
			if (in_array($g->status, array('active', 'warned'), true)) {
				$want[(string) $g->target][(int) $g->fk_adherent] = true;
			}
		}
		$seen = array();
		foreach ($this->ac->services(true) as $s) {
			foreach (OnboardingAccess::targetsOf($s) as $t) {
				$key = OnboardingAccess::targetKey($t);
				if ($t['type'] != 'authentik' || isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$prov = $this->ac->provisioner('authentik');
				if (!$prov || !$prov->configured()) {
					continue;
				}
				$list = $prov->members($t);
				if ($list === null) {
					$out[] = $key.': its members could not be read';
					continue;
				}
				$in = array();
				foreach ($list as $email) {
					$m = $this->ar->pu->memberByEmail((string) $email);
					if (!$m) {
						$out[] = $key.': '.$email.' is in it but on no member card';
						continue;
					}
					$in[(int) $m->rowid] = true;
					if (empty($want[$key][(int) $m->rowid])) {
						$out[] = $key.': '.$m->email.' is in it without a grant';
					}
				}
				foreach (array_keys(isset($want[$key]) ? $want[$key] : array()) as $mid) {
					if (empty($in[$mid])) {
						$m = $this->ar->pu->memberById($mid);
						$out[] = $key.': '.($m ? $m->email : 'member '.$mid).' has a grant but is not in it';
					}
				}
			}
		}
		return $out;
	}

	/**
	 * The nightly check.
	 *
	 * @param bool $force Go past the circuit breaker this once (an administrator's button)
	 * @return string Summary for the job's output
	 */
	public function run($force = false)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		global $conf;
		if (!OnboardingAccess::enabled()) {
			return 'access: off';
		}
		$plan = $this->plan();
		$actions = $plan['actions'];
		$live = self::live();
		$harsh = 0;
		foreach ($actions as $a) {
			$harsh += in_array($a['do'], array('pause', 'remove'), true) ? 1 : 0;
		}
		$active = 0;
		foreach ($this->ac->grants() as $g) {
			$active += in_array($g->status, array('active', 'warned'), true) ? 1 : 0;
		}
		$stopped = '';
		if (!$force && ($harsh > self::BREAKER_MAX || ($harsh >= 2 && $harsh > self::BREAKER_SHARE * max(1, $active)))) {
			$stopped = $harsh.' pauses or removals at once (of '.$active.' active grants) is more than the check does by itself.';
		}
		$drift = array();
		try {
			$drift = $this->drift();
		} catch (Throwable $e) {
			$drift[] = 'Drift could not be checked: '.$e->getMessage();
		}
		if ($live && $stopped === '') {
			foreach ($actions as $i => $a) {
				$actions[$i]['result'] = $this->act($a);
			}
		}
		$report = array('at' => OnboardingService::now(), 'live' => $live ? 1 : 0, 'stopped' => $stopped, 'skipped' => $plan['skipped'], 'actions' => array_slice($actions, 0, 200), 'drift' => array_slice($drift, 0, 200));
		$before = self::report();
		dolibarr_set_const($this->db, self::REPORT, json_encode($report), 'chaine', 0, '', $conf->entity);
		$conf->global->{self::REPORT} = json_encode($report);
		if ($stopped !== '') {
			$this->svc->alert('access-breaker', 'Access check stopped: too many pauses at once', $stopped." Nothing was paused or removed.\n\n".self::describe($actions)."\n\nIf this is right, an administrator can run it past the limit from Members, Access services, Nightly check. If not, find what is wrong (often a payment sync) first.");
		} else {
			$this->svc->alertClear('access-breaker', 'The access check runs within its limits again.');
		}
		// Dry run: tell the security owners what it would do, when that changes.
		$sig = function ($r) {
			return md5(json_encode(array(array_map(function ($a) {
				return $a['do'].$a['member'].':'.$a['service'];
			}, isset($r['actions']) ? $r['actions'] : array()), isset($r['drift']) ? $r['drift'] : array())));
		};
		if (!$live && ($actions || $drift) && $sig($before) !== $sig($report)) {
			dol_include_once('/onboarding/class/security.class.php');
			$owners = (new OnboardingSecurity($this->db, $this->svc))->owners();
			foreach ($owners as $e) {
				$this->svc->mail($e, 'Access check (dry run): what it would do', "The nightly access check is in dry run: it changed nothing. Tonight it would:\n\n".self::describe($actions)
					.($drift ? "\n\nauthentik groups that differ from the grants (only reported):\n- ".implode("\n- ", $drift) : '')
					.($plan['skipped'] !== '' ? "\n\n".$plan['skipped'] : '')
					."\n\nWhen this looks right every night, turn on \"Nightly access check acts\" in the Onboarding setup.");
			}
		}
		$count = array();
		foreach ($actions as $a) {
			$count[$a['do']] = (isset($count[$a['do']]) ? $count[$a['do']] : 0) + 1;
		}
		$parts = array();
		foreach ($count as $k => $n) {
			$parts[] = $n.' '.$k;
		}
		return 'access'.($live ? '' : ' (dry run)').': '.($stopped !== '' ? 'stopped by the limit, ' : '').($parts ? implode(', ', $parts) : 'nothing to do').($drift ? ', '.count($drift).' drift' : '');
	}

	/**
	 * @param array<int,array<string,mixed>> $actions From plan()
	 * @return string One line each
	 */
	public static function describe($actions)
	{
		if (!$actions) {
			return '(nothing)';
		}
		$words = array('warn' => 'Warn', 'unwarn' => 'Clear the warning of', 'pause' => 'Pause', 'resume' => 'Resume', 'remove' => 'Remove', 'give' => 'Give', 'check' => 'Check');
		$out = array();
		foreach ($actions as $a) {
			$out[] = '- '.$words[$a['do']].' '.$a['who'].': '.$a['what'].' ('.$a['why'].')'.(isset($a['result']) ? ' -> '.$a['result'] : '');
		}
		return implode("\n", $out);
	}

	/**
	 * Do one planned step.
	 *
	 * @param array<string,mixed> $a From plan()
	 * @return string What happened
	 */
	private function act($a)
	{
		$now = $this->db->idate(OnboardingService::now());
		$ids = array('fk_adherent' => (int) $a['member'], 'fk_service' => (int) $a['service']);
		$m = $this->ar->pu->memberById((int) $a['member']);
		$hello = $m ? "Hello ".trim($m->firstname).",\n\n" : '';
		if ($a['do'] == 'warn') {
			OnboardingSql::update($this->db, 'onboarding_access_grant', array('status' => 'warned', 'warned_at' => $now, 'date_modif' => $now), "fk_adherent = ".((int) $a['member'])." AND fk_service = ".((int) $a['service'])." AND status = 'active'");
			$this->ac->log('warn', $ids, 'cron', $a['why']);
			if ($m) {
				$this->svc->mail($m->email, 'Your access to '.$a['what'].' will be paused', $hello."Your access to ".$a['what']." will be paused in ".self::WARN_DAYS." days: ".lcfirst(rtrim($a['why'], '.')).".\n\n"
					."Renew your membership before then to keep it. If you renew later, it comes back by itself the next night.");
			}
			return 'warned';
		}
		if ($a['do'] == 'unwarn') {
			OnboardingSql::update($this->db, 'onboarding_access_grant', array('status' => 'active', 'warned_at' => null, 'date_modif' => $now), "fk_adherent = ".((int) $a['member'])." AND fk_service = ".((int) $a['service'])." AND status = 'warned'");
			$this->ac->log('resume', $ids, 'cron', 'warning cleared: '.$a['why']);
			return 'cleared';
		}
		if ($a['do'] == 'pause' || $a['do'] == 'remove') {
			$r = $this->ac->revoke((int) $a['member'], (int) $a['service'], $a['do'] == 'pause' ? 'pause' : 'remove', 'cron', 'lapse');
			if ($r['ok'] && $m && $a['do'] == 'pause') {
				$this->svc->mail($m->email, 'Your access to '.$a['what'].' is paused', $hello."Your access to ".$a['what']." is paused: ".lcfirst(rtrim($a['why'], '.')).".\n\nIt comes back by itself the night after you renew your membership.");
			}
			return $r['ok'] ? ($a['do'] == 'pause' ? 'paused' : 'removed') : 'error: '.$r['message'];
		}
		if ($a['do'] == 'resume' || $a['do'] == 'give') {
			$r = $this->ac->grant((int) $a['member'], (int) $a['service'], 'cron');
			if ($m && ($r['ok'] || $r['links'])) {
				if ($r['links']) {
					$this->svc->mail($m->email, 'Create your account for '.$a['what'], $hello."You now have ".$a['what'].", but you do not have an account yet. Create it with this link, which works once:\n\n".implode("\n", array_unique(array_values($r['links'])))."\n\nUse this email address.");
				} elseif ($a['do'] == 'resume') {
					$this->svc->mail($m->email, 'Your access to '.$a['what'].' is back', $hello."Thank you for renewing. Your access to ".$a['what']." is back.");
				}
			}
			return $r['ok'] ? ($a['do'] == 'give' ? 'given' : 'resumed') : 'error: '.$r['message'];
		}
		if ($a['do'] == 'check') {
			$c = $this->ac->check((int) $a['member'], (int) $a['service']);
			if ($c['results'] && !array_diff(array_values($c['results']), array('present'))) {
				$r = $this->ac->grant((int) $a['member'], (int) $a['service'], 'cron');
				return $r['ok'] ? 'account made: active' : 'error: '.$r['message'];
			}
			return 'still invited';
		}
		return 'unknown step';
	}

	/**
	 * Every 15 minutes: try again the grants that failed, MAX_ATTEMPTS times, then alert.
	 * Not a dry-run matter: these were asked for and approved.
	 *
	 * @return string Summary
	 */
	public function retry()
	{
		if (!OnboardingAccess::enabled()) {
			return 'access retries: off';
		}
		$tried = 0;
		$fixed = 0;
		$gaveUp = array();
		$pairs = array();
		foreach ($this->ac->grants(array('status' => 'error')) as $g) {
			$pairs[(int) $g->fk_adherent.':'.(int) $g->fk_service] = $g;
		}
		foreach ($pairs as $g) {
			if ((int) $g->attempts >= self::MAX_ATTEMPTS) {
				$gaveUp[] = $g->service_ref.' for member '.((int) $g->fk_adherent).': '.$g->last_error;
				continue;
			}
			$tried++;
			$r = $this->ac->grant((int) $g->fk_adherent, (int) $g->fk_service, 'cron', (int) $g->fk_request);
			if ($r['ok']) {
				$fixed++;
				if ($g->fk_request) {
					$req = $this->ar->fetch((int) $g->fk_request);
					if ($req && $req->status == 'failed') {
						OnboardingSql::update($this->db, 'onboarding_access_request', array('status' => 'granted', 'date_done' => $this->db->idate(OnboardingService::now())), 'rowid = '.((int) $req->rowid));
						$body = "Hello ".trim($req->firstname).",\n\nYou have ".$req->service_label." now.";
						if ($r['links']) {
							$body = "Hello ".trim($req->firstname).",\n\nYou have ".$req->service_label.", but no account yet. Create it with this link, which works once:\n\n".implode("\n", array_unique(array_values($r['links'])))."\n\nUse this email address.";
						}
						$this->svc->mail($req->email, 'Access request '.$req->ref.': done', $body);
					}
				}
			}
		}
		if ($gaveUp) {
			$this->svc->alert('access-retry', 'Access grants that keep failing', "These were tried ".self::MAX_ATTEMPTS." times and still fail:\n\n- ".implode("\n- ", $gaveUp)."\n\nFix the cause, then press Grant on the member card's Access tab.");
		} else {
			$this->svc->alertClear('access-retry', 'No access grants are failing any more.');
		}
		return 'access retries: '.$tried.' tried, '.$fixed.' fixed'.($gaveUp ? ', '.count($gaveUp).' given up' : '');
	}
}
