<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/access.class.php');
dol_include_once('/onboarding/class/purchase.class.php');

/**
 * Access requests, phases 3 and 4: members asking for a service, and approvers
 * deciding.
 *
 * 1. A member types their email on public/access.php (or the website sends it with
 *    api.php?action=accesslink). If it is on a member card, a link is mailed to that
 *    address: it works for a day and proves who they are. The answer is the same for
 *    every email, and both the email and the address are rate limited.
 * 2. The link shows the services they may ask for (mode "request", active, and
 *    meeting the service's requires). They pick one and say why.
 * 3. The approvers are the members holding one of the service's approver roles,
 *    else the security owners; never the person asking. Each is asked on Discord
 *    when they are on it (kind "access"), else by email with signed Approve and
 *    Reject links. Administrators can decide on Members, Access requests too.
 * 4. One rejection ends it. When enough have approved (the service's
 *    approvals_needed, at most the number of approvers), every target is granted
 *    (OnboardingAccess::grant), the member is told, with the invitation link when
 *    they had no account yet, and the other questions are closed.
 *
 * Nothing here runs while access requests are turned off.
 */
class OnboardingAccessRequest
{
	const STATUSES = array('pending', 'approved', 'granted', 'rejected', 'cancelled', 'failed');
	/** Hours a member's link works. */
	const LINK_HOURS = 24;
	/** Links one email may be sent in a day, and one address may ask for in an hour. */
	const LINKS_PER_EMAIL = 3;
	const LINKS_PER_IP = 10;
	/** Every link asked for, across the whole form, in an hour. */
	const LINKS_ALL = 60;
	/** Most open requests a member may have at once. */
	const MAX_OPEN = 5;

	/** @var DoliDB */
	public $db;
	/** @var OnboardingService */
	public $svc;
	/** @var OnboardingAccess */
	public $ac;
	/** @var OnboardingPurchase */
	public $pu;

	/**
	 * @param DoliDB $db Database handler
	 * @param OnboardingService|null $svc Service, for mail
	 */
	public function __construct($db, $svc = null)
	{
		$this->db = $db;
		$this->svc = $svc ? $svc : new OnboardingService($db);
		$this->ac = new OnboardingAccess($db);
		$this->pu = new OnboardingPurchase($db, $this->svc);
	}

	// ---------------------------------------------------------------- signed links

	/**
	 * @return string Secret that signs the links on this page
	 */
	private function secret()
	{
		global $conf;
		$secret = getDolGlobalString('ONBOARDING_ACCESS_SECRET');
		if ($secret === '') {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
			$secret = bin2hex(random_bytes(24));
			dolibarr_set_const($this->db, 'ONBOARDING_ACCESS_SECRET', $secret, 'chaine', 0, 'Signs the links in access request emails', $conf->entity);
			$conf->global->ONBOARDING_ACCESS_SECRET = $secret;
		}
		return $secret;
	}

	/**
	 * @param string $what What is signed
	 * @return string Signature
	 */
	private function sign($what)
	{
		return substr(hash_hmac('sha256', 'access:'.$what, $this->secret()), 0, 32);
	}

	/**
	 * @return string The page's address
	 */
	public static function page()
	{
		return dol_buildpath('/onboarding/public/access.php', 2);
	}

	/**
	 * A member's own link: their services and the form to ask.
	 *
	 * @param int $memberId Member card
	 * @param int $expires Unix time it stops working (0: LINK_HOURS from now)
	 * @return string Full link
	 */
	public function memberLink($memberId, $expires = 0)
	{
		$expires = $expires > 0 ? (int) $expires : OnboardingService::now() + self::LINK_HOURS * 3600;
		return self::page().'?m='.((int) $memberId).'&x='.$expires.'&k='.$this->sign('m:'.((int) $memberId).':'.$expires);
	}

	/**
	 * @param int $memberId From the link
	 * @param int $expires From the link
	 * @param string $key From the link
	 * @return string ok, expired or bad
	 */
	public function checkMemberLink($memberId, $expires, $key)
	{
		if (!hash_equals($this->sign('m:'.((int) $memberId).':'.((int) $expires)), (string) $key)) {
			return 'bad';
		}
		return (int) $expires >= OnboardingService::now() ? 'ok' : 'expired';
	}

	/**
	 * An approver's link for one request.
	 *
	 * @param int $id Request
	 * @param string $email Approver
	 * @param string $action approve or reject
	 * @return string Full link
	 */
	public function approverLink($id, $email, $action)
	{
		$email = OnboardingService::cleanEmail($email);
		return self::page().'?r='.((int) $id).'&e='.rawurlencode($email).'&a='.$action.'&k='.$this->sign('r:'.((int) $id).':'.$email.':'.$action);
	}

	/**
	 * @param int $id Request
	 * @param string $email Approver
	 * @param string $action approve or reject
	 * @param string $key From the link
	 * @return bool
	 */
	public function checkApproverLink($id, $email, $action, $key)
	{
		return in_array($action, array('approve', 'reject'), true) && hash_equals($this->sign('r:'.((int) $id).':'.OnboardingService::cleanEmail($email).':'.$action), (string) $key);
	}

	/**
	 * A token for a form on the page, carrying the time the page was shown. A press
	 * without it, or sooner than a person could read (a mail scanner), counts for nothing.
	 *
	 * @param string $scope What the form is for
	 * @param int $at When the page was shown (0: now)
	 * @return string time.signature
	 */
	public function formToken($scope, $at = 0)
	{
		$at = $at > 0 ? (int) $at : OnboardingService::now();
		return $at.'.'.$this->sign('f:'.$scope.':'.$at);
	}

	/**
	 * @param string $scope What the form is for
	 * @param string $token From the form
	 * @return string ok, missing or fast
	 */
	public function checkFormToken($scope, $token)
	{
		$parts = explode('.', (string) $token);
		if (count($parts) != 2 || !ctype_digit($parts[0]) || !hash_equals($this->formToken($scope, (int) $parts[0]), (string) $token)) {
			return 'missing';
		}
		$age = OnboardingService::now() - (int) $parts[0];
		if ($age < 0 || $age > 86400) {
			return 'missing';
		}
		return $age < OnboardingPurchase::minFormSeconds() ? 'fast' : 'ok';
	}

	// ---------------------------------------------------------------- asking for a link

	/**
	 * @param string $bucket Bucket
	 * @param int $seconds Window
	 * @return int Links asked for in the window
	 */
	private function asked($bucket, $seconds)
	{
		$res = $this->db->query("SELECT COUNT(*) AS n FROM ".$this->db->prefix()."onboarding_attempt WHERE bucket = '".$this->db->escape($bucket)."' AND datec > '".$this->db->idate(OnboardingService::now() - $seconds)."'");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (int) $o->n : 0;
	}

	/**
	 * @param string $kind e (email), i (address) or all
	 * @param string $value The email or address
	 * @return string Bucket name
	 */
	private static function bucket($kind, $value)
	{
		return substr('al'.$kind.':'.sha1(strtolower((string) $value)), 0, 64);
	}

	/**
	 * Mail a member their link. The answer is the same whether or not the email is on
	 * a member card, so the form cannot be used to find out who is a member.
	 *
	 * @param string $email Typed email
	 * @param string $ip Address it came from
	 * @return array{ok:bool,error?:string,http?:int}
	 */
	public function sendLink($email, $ip)
	{
		if (!OnboardingAccess::enabled()) {
			return array('ok' => false, 'error' => 'off', 'http' => 503);
		}
		$email = OnboardingService::cleanEmail($email);
		if ($email === '' || !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) {
			return array('ok' => false, 'error' => 'invalid', 'field' => 'email', 'http' => 400);
		}
		$ip = dol_trunc((string) $ip, 64, 'right', 'UTF-8', 1);
		if ($this->asked(self::bucket('e', $email), 86400) >= self::LINKS_PER_EMAIL
			|| ($ip !== '' && $this->asked(self::bucket('i', $ip), 3600) >= self::LINKS_PER_IP)
			|| $this->asked(self::bucket('all', ''), 3600) >= self::LINKS_ALL) {
			return array('ok' => false, 'error' => 'slow', 'http' => 429);
		}
		$buckets = array(self::bucket('e', $email), self::bucket('all', ''));
		if ($ip !== '') {
			$buckets[] = self::bucket('i', $ip);
		}
		foreach ($buckets as $b) {
			$this->db->query("INSERT INTO ".$this->db->prefix()."onboarding_attempt (bucket, datec) VALUES ('".$this->db->escape($b)."', '".$this->db->idate(OnboardingService::now())."')");
		}
		$m = $this->pu->memberByEmail($email);
		if ($m && (int) $m->statut == 1) {
			$org = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Columbia Gadget Works');
			$this->svc->mail($m->email, 'Your link to ask for access', "Hello ".trim($m->firstname).",\n\n"
				."Someone (we hope you) asked for a link to ask for access to ".$org."'s systems. Open it to see what you can ask for:\n\n"
				.$this->memberLink((int) $m->rowid)."\n\n"
				."It works for ".self::LINK_HOURS." hours. If you did not ask for it, ignore this email: nothing happens without you.");
		}
		return array('ok' => true);
	}

	// ---------------------------------------------------------------- who may ask, who decides

	/**
	 * Whether a member meets a service's requirements.
	 *
	 * @param object $m Member row (OnboardingPurchase::memberById)
	 * @param string[] $requires From the service
	 * @param int $graceDays Days after the paid-through date membership still counts
	 * @return string '' when they do, else why not, in words for the member
	 */
	public function unmet($m, $requires, $graceDays = 0)
	{
		if (!$m || (int) $m->statut != 1) {
			return 'Your membership is not active.';
		}
		$trained = null;
		foreach ($requires as $r) {
			if ($r == 'membership') {
				if (!$this->paidUp($m, $graceDays)) {
					return 'Your membership dues are not paid up.';
				}
			} elseif (strpos($r, 'role:') === 0) {
				$role = substr($r, 5);
				$has = false;
				foreach ($this->pu->roleMembers(array($role)) as $o) {
					$has = $has || (int) $o->rowid === (int) $m->rowid;
				}
				if (!$has) {
					return 'It is for members holding the '.$role.' role.';
				}
			} elseif (strpos($r, 'training:') === 0) {
				if ($trained === null) {
					$trained = array();
					foreach ($this->pu->training->trainedOn((string) $m->email) as $t) {
						$trained[] = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($t['tool'])), '-');
					}
				}
				if (!in_array(substr($r, 9), $trained, true)) {
					return 'It needs training on '.substr($r, 9).' first.';
				}
			}
		}
		return '';
	}

	/**
	 * Paid through today, or through the given days ago (a grace period), or waived.
	 *
	 * @param object $m Member row
	 * @param int $graceDays Grace
	 * @return bool
	 */
	public function paidUp($m, $graceDays = 0)
	{
		if ($this->pu->isPayingMember($m)) {
			return true;
		}
		if ($graceDays <= 0 || empty($m->datefin)) {
			return false;
		}
		return $this->db->jdate($m->datefin) + $graceDays * 86400 >= OnboardingService::now();
	}

	/**
	 * Who decides a request: the members holding one of the service's approver roles,
	 * else the security owners. Never the person asking.
	 *
	 * @param object $s Service
	 * @param string $requester The member's email
	 * @return string[] Emails
	 */
	public function approvers($s, $requester)
	{
		$requester = OnboardingService::cleanEmail($requester);
		list($roles) = OnboardingAccess::parseRoles((string) $s->approver_roles);
		$out = array();
		if ($roles) {
			foreach ($this->pu->roleEmails($roles) as $e) {
				$out[] = OnboardingService::cleanEmail($e);
			}
		}
		$out = array_values(array_diff(array_unique(array_filter($out, 'strlen')), array($requester)));
		if (!$out) {
			dol_include_once('/onboarding/class/security.class.php');
			$sec = new OnboardingSecurity($this->db, $this->svc);
			$out = array_values(array_diff(array_unique(array_map(array('OnboardingService', 'cleanEmail'), $sec->owners())), array($requester)));
		}
		return $out;
	}

	/**
	 * @param object $row Request
	 * @param int $approvers How many can decide
	 * @return int Approvals needed
	 */
	public static function needed($row, $approvers)
	{
		$n = json_decode((string) $row->needs, true);
		$n = is_array($n) && isset($n['n']) ? (int) $n['n'] : 1;
		return max(1, min($n, max(1, $approvers)));
	}

	// ---------------------------------------------------------------- the member's page

	/**
	 * What a member may ask for, and where each stands.
	 *
	 * @param int $memberId Member card
	 * @return array<int,array<string,mixed>> ref, label, description, state (have, paused, invited, pending, can, cannot), why, request
	 */
	public function catalogue($memberId)
	{
		$m = $this->pu->memberById((int) $memberId);
		$held = array();
		foreach ($this->ac->grants(array('fk_adherent' => (int) $memberId)) as $g) {
			$held[(int) $g->fk_service][] = (string) $g->status;
		}
		$open = array();
		foreach ($this->requests(array('fk_adherent' => (int) $memberId, 'status' => 'pending')) as $r) {
			$open[(int) $r->fk_service] = $r;
		}
		$out = array();
		foreach ($this->ac->services(true) as $s) {
			if ($s->mode != 'request') {
				continue;
			}
			list($requires) = OnboardingAccess::parseRequires((string) $s->requires);
			$st = isset($held[(int) $s->rowid]) ? $held[(int) $s->rowid] : array();
			$why = '';
			$req = null;
			if ($st && !array_diff($st, array('active', 'warned'))) {
				$state = 'have';
			} elseif (in_array('invited', $st, true)) {
				$state = 'invited';
			} elseif (isset($open[(int) $s->rowid])) {
				$state = 'pending';
				$req = $open[(int) $s->rowid];
			} elseif (in_array('paused', $st, true)) {
				$state = 'paused';
				$why = 'Paused. It comes back by itself when your membership is renewed; otherwise ask an administrator.';
			} else {
				$why = $this->unmet($m, $requires);
				$state = $why === '' ? 'can' : 'cannot';
			}
			$out[] = array('id' => (int) $s->rowid, 'ref' => (string) $s->ref, 'label' => (string) $s->label, 'description' => (string) $s->description, 'state' => $state, 'why' => $why, 'request' => $req ? (string) $req->ref : '');
		}
		return $out;
	}

	// ---------------------------------------------------------------- requests

	/**
	 * @param int $id Request
	 * @return object|null With service_ref, service_label, email, firstname, lastname
	 */
	public function fetch($id)
	{
		$rows = $this->requests(array('rowid' => (int) $id));
		return $rows ? $rows[0] : null;
	}

	/**
	 * @param array<string,mixed> $filter rowid, fk_adherent, fk_service, status (any)
	 * @param int $limit Most rows
	 * @return object[] Newest first
	 */
	public function requests($filter = array(), $limit = 500)
	{
		global $conf;
		$p = $this->db->prefix();
		$where = array("r.entity = ".((int) $conf->entity));
		foreach (array('rowid', 'fk_adherent', 'fk_service') as $k) {
			if (!empty($filter[$k])) {
				$where[] = "r.".$k." = ".((int) $filter[$k]);
			}
		}
		if (!empty($filter['status'])) {
			$where[] = "r.status = '".$this->db->escape((string) $filter['status'])."'";
		}
		$out = array();
		$res = $this->db->query("SELECT r.*, s.ref AS service_ref, s.label AS service_label, a.email, a.firstname, a.lastname FROM ".$p."onboarding_access_request AS r"
			." LEFT JOIN ".$p."onboarding_access_service AS s ON s.rowid = r.fk_service LEFT JOIN ".$p."adherent AS a ON a.rowid = r.fk_adherent"
			." WHERE ".implode(' AND ', $where)." ORDER BY r.rowid DESC LIMIT ".max(1, (int) $limit));
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @param object $row Request
	 * @return array<int,array{email:string,name:string,at:int}>
	 */
	public static function approvalsOf($row)
	{
		$a = json_decode((string) $row->approvals, true);
		return is_array($a) ? $a : array();
	}

	/**
	 * A member asks for a service.
	 *
	 * @param int $memberId Member card (from their signed link)
	 * @param int|string $serviceIdOrRef Service
	 * @param string $reason Why
	 * @param string $ip Address
	 * @return array{ok:bool,ref?:string,error?:string,message:string}
	 */
	public function submit($memberId, $serviceIdOrRef, $reason, $ip = '')
	{
		global $conf;
		$no = function ($error, $message) {
			return array('ok' => false, 'error' => $error, 'message' => $message);
		};
		if (!OnboardingAccess::enabled()) {
			return $no('off', 'Access requests are turned off.');
		}
		$m = $this->pu->memberById((int) $memberId);
		$s = $this->ac->service($serviceIdOrRef);
		if (!$m || !$s || !$s->active || $s->mode != 'request') {
			return $no('service', 'That cannot be asked for.');
		}
		$reason = trim(dol_trunc((string) $reason, 1000, 'right', 'UTF-8', 1));
		if (dol_strlen($reason) < 3) {
			return $no('reason', 'Say in a few words what you need it for.');
		}
		foreach ($this->catalogue((int) $m->rowid) as $c) {
			if ((int) $c['id'] === (int) $s->rowid && $c['state'] != 'can') {
				$says = array('have' => 'You already have it.', 'invited' => 'You were already sent an invitation for it; check your email.', 'pending' => 'You already asked ('.$c['request'].'); it is waiting for a decision.', 'paused' => $c['why'], 'cannot' => $c['why']);
				return $no($c['state'], isset($says[$c['state']]) ? $says[$c['state']] : 'That cannot be asked for now.');
			}
		}
		if (count($this->requests(array('fk_adherent' => (int) $m->rowid, 'status' => 'pending'))) >= self::MAX_OPEN) {
			return $no('many', 'You have '.self::MAX_OPEN.' requests waiting already. Wait for those first.');
		}
		$approvers = $this->approvers($s, (string) $m->email);
		if (!$approvers) {
			return $no('noapprover', 'Nobody else can approve '.$s->label.' yet. Ask an administrator to give it to you from your member card.');
		}
		$now = $this->db->idate(OnboardingService::now());
		$id = OnboardingSql::insert($this->db, 'onboarding_access_request', array(
			'entity' => (int) $conf->entity,
			'fk_adherent' => (int) $m->rowid,
			'fk_service' => (int) $s->rowid,
			'reason' => $reason,
			'status' => 'pending',
			'needs' => json_encode(array('n' => max(1, (int) $s->approvals_needed))),
			'approvals' => '[]',
			'token' => bin2hex(random_bytes(16)),
			'ip' => dol_trunc((string) $ip, 64, 'right', 'UTF-8', 1),
			'datec' => $now,
		));
		if (!$id) {
			return $no('server', 'It could not be saved. Try again later.');
		}
		$ref = 'AR-'.sprintf('%04d', $id);
		OnboardingSql::update($this->db, 'onboarding_access_request', array('ref' => $ref), 'rowid = '.((int) $id));
		$this->ac->log('request', array('fk_request' => $id, 'fk_adherent' => (int) $m->rowid, 'fk_service' => (int) $s->rowid), (string) $m->email, $ref.': '.dol_trunc($reason, 200, 'right', 'UTF-8', 1));
		$row = $this->fetch($id);
		$this->askApprovers($row, $approvers);
		return array('ok' => true, 'ref' => $ref, 'message' => 'Asked: '.$ref.'. You will get an email when it is decided.');
	}

	/**
	 * Ask each approver: on Discord when they are on it, else by email.
	 *
	 * @param object $row Request
	 * @param string[] $approvers Emails
	 * @return void
	 */
	private function askApprovers($row, $approvers)
	{
		$who = trim($row->firstname.' '.$row->lastname).' <'.$row->email.'>';
		$needed = self::needed($row, count($approvers));
		$text = $who.' asks for '.$row->service_label.' ('.$row->service_ref.").\n\nWhy: ".$row->reason."\n\n"
			.($needed > 1 ? 'It needs '.$needed.' approvals.' : 'One approval is enough.').' One rejection ends it.';
		dol_include_once('/onboarding/class/discord.class.php');
		$discord = new OnboardingDiscord($this->db, $this->svc);
		foreach ($approvers as $e) {
			$card = array(
				'title' => 'Please decide: '.$row->ref.' '.$row->service_label.' for '.trim($row->firstname.' '.$row->lastname),
				'url' => $this->approverLink((int) $row->rowid, $e, 'approve'),
				'description' => dol_trunc($text, 3800, 'right', 'UTF-8', 1),
				'color' => 0x2f6fb0,
				'fields' => array(
					array('name' => 'Member', 'value' => $who),
					array('name' => 'Service', 'value' => $row->service_label),
				),
				'buttons' => array(
					array('action' => 'approve', 'label' => 'Approve', 'style' => 'success'),
					array('action' => 'reject', 'label' => 'Reject', 'style' => 'danger', 'reason' => 1),
				),
			);
			if ($discord->instead('access', (int) $row->rowid, $e, $row->ref.' '.$row->service_label, $card)) {
				continue;
			}
			$this->svc->mail($e, 'Access request '.$row->ref.': '.$row->service_label.' for '.trim($row->firstname.' '.$row->lastname), $text."\n\n"
				."Approve: ".$this->approverLink((int) $row->rowid, $e, 'approve')."\n"
				."Reject: ".$this->approverLink((int) $row->rowid, $e, 'reject')."\n\n"
				."Each link opens a page with a button; nothing is decided until you press it.");
		}
	}

	/**
	 * An approver decides.
	 *
	 * @param int $id Request
	 * @param string $email Who decides (an approver's email, or an administrator's)
	 * @param string $action approve or reject
	 * @param string $reason For a rejection
	 * @param string $actor For the log ('' for the email)
	 * @param bool $admin An administrator in Dolibarr: may decide without being an approver
	 * @return string approved (last approval, granted or failed after), done (more needed),
	 *   rejected, already, closed, self, not-approver, invalid
	 */
	public function decide($id, $email, $action, $reason = '', $actor = '', $admin = false)
	{
		if (!in_array($action, array('approve', 'reject'), true)) {
			return 'invalid';
		}
		for ($try = 0; $try < 3; $try++) {
			$r = $this->decideOnce((int) $id, OnboardingService::cleanEmail($email), $action, trim((string) $reason), $actor !== '' ? $actor : OnboardingService::cleanEmail($email), $admin);
			if ($r !== 'retry') {
				return $r;
			}
		}
		return 'closed';
	}

	/**
	 * @param int $id Request
	 * @param string $email Who
	 * @param string $action approve or reject
	 * @param string $reason Reason
	 * @param string $actor For the log
	 * @param bool $admin An administrator
	 * @return string See decide(); retry when someone else changed it at the same time
	 */
	private function decideOnce($id, $email, $action, $reason, $actor, $admin)
	{
		$row = $this->fetch($id);
		if (!$row || $row->status != 'pending') {
			return 'closed';
		}
		if ($email !== '' && $email === OnboardingService::cleanEmail($row->email)) {
			return 'self';
		}
		$s = $this->ac->service((int) $row->fk_service);
		$approvers = $s ? $this->approvers($s, (string) $row->email) : array();
		if (!$admin && !in_array($email, $approvers, true)) {
			return 'not-approver';
		}
		$approvals = self::approvalsOf($row);
		foreach ($approvals as $a) {
			if ($a['email'] === $email && $action == 'approve') {
				return 'already';
			}
		}
		$ids = array('fk_request' => (int) $row->rowid, 'fk_adherent' => (int) $row->fk_adherent, 'fk_service' => (int) $row->fk_service);
		$now = OnboardingService::now();
		$was = "rowid = ".((int) $row->rowid)." AND status = 'pending' AND approvals = '".$this->db->escape((string) $row->approvals)."'";
		if ($action == 'reject') {
			$res = OnboardingSql::update($this->db, 'onboarding_access_request', array('status' => 'rejected', 'decided_by' => dol_trunc($actor, 250, 'right', 'UTF-8', 1), 'date_decided' => $this->db->idate($now)), $was);
			if (!$res || $this->db->affected_rows($res) < 1) {
				return 'retry';
			}
			$this->ac->log('reject', $ids, $actor, $row->ref.($reason !== '' ? ': '.dol_trunc($reason, 200, 'right', 'UTF-8', 1) : ''));
			$this->closeQuestions($row, 'Rejected by '.$actor.'.');
			$this->svc->mail($row->email, 'Access request '.$row->ref.': not approved', "Hello ".trim($row->firstname).",\n\n"
				."Your request for ".$row->service_label." was not approved".($reason !== '' ? ":\n\n".$reason : '.')."\n\nReply to this email if you have questions.");
			return 'rejected';
		}
		$approvals[] = array('email' => $email, 'name' => $actor, 'at' => $now);
		$enough = count($approvals) >= self::needed($row, count($approvers));
		$fields = array('approvals' => json_encode($approvals));
		if ($enough) {
			$fields += array('status' => 'approved', 'decided_by' => dol_trunc($actor, 250, 'right', 'UTF-8', 1), 'date_decided' => $this->db->idate($now));
		}
		$res = OnboardingSql::update($this->db, 'onboarding_access_request', $fields, $was);
		if (!$res || $this->db->affected_rows($res) < 1) {
			return 'retry';
		}
		$this->ac->log('approve', $ids, $actor, $row->ref.($enough ? '' : ' (more approvals needed)'));
		if (!$enough) {
			$this->closeQuestions($row, 'Approved by you. Waiting for the other approvals.', $email);
			return 'done';
		}
		$this->closeQuestions($row, 'Approved by '.$actor.'.');
		$this->give($this->fetch((int) $row->rowid), $actor);
		return 'approved';
	}

	/**
	 * Grant an approved request and tell the member.
	 *
	 * @param object $row Request, approved
	 * @param string $actor Who approved last
	 * @return bool Granted
	 */
	private function give($row, $actor)
	{
		$g = $this->ac->grant((int) $row->fk_adherent, (int) $row->fk_service, $actor, (int) $row->rowid);
		$now = $this->db->idate(OnboardingService::now());
		$hello = "Hello ".trim($row->firstname).",\n\n";
		if (!$g['ok']) {
			OnboardingSql::update($this->db, 'onboarding_access_request', array('status' => 'failed', 'date_done' => $now), 'rowid = '.((int) $row->rowid));
			$this->svc->mail($row->email, 'Access request '.$row->ref.': approved, not done yet', $hello."Your request for ".$row->service_label." was approved, but giving it did not work yet. An administrator has been told and will finish it.");
			$this->svc->alert('access-grant', 'Access request '.$row->ref.' approved but not given', $row->service_label.' for '.$row->email.': '.implode('; ', array_map(function ($k, $v) {
				return $k.' '.$v;
			}, array_keys($g['results']), $g['results']))."\n\nSee Members, Access log, and grant it again from the member card's Access tab.");
			return false;
		}
		OnboardingSql::update($this->db, 'onboarding_access_request', array('status' => 'granted', 'date_done' => $now), 'rowid = '.((int) $row->rowid));
		$body = $hello."Your request for ".$row->service_label." was approved, and you have it now.";
		if ($g['links']) {
			$body = $hello."Your request for ".$row->service_label." was approved. You do not have an account yet: create it with this link, which works once:\n\n"
				.implode("\n", array_unique(array_values($g['links'])))."\n\nUse this email address. You get ".$row->service_label." as soon as the account is made.";
		}
		$this->svc->mail($row->email, 'Access request '.$row->ref.': approved', $body);
		return true;
	}

	/**
	 * A member withdraws a request of theirs.
	 *
	 * @param int $id Request
	 * @param int $memberId From their link
	 * @return bool
	 */
	public function cancel($id, $memberId)
	{
		$row = $this->fetch((int) $id);
		if (!$row || (int) $row->fk_adherent !== (int) $memberId || $row->status != 'pending') {
			return false;
		}
		$res = OnboardingSql::update($this->db, 'onboarding_access_request', array('status' => 'cancelled', 'date_decided' => $this->db->idate(OnboardingService::now())), "rowid = ".((int) $row->rowid)." AND status = 'pending'");
		if (!$res || $this->db->affected_rows($res) < 1) {
			return false;
		}
		$this->ac->log('cancel', array('fk_request' => (int) $row->rowid, 'fk_adherent' => (int) $row->fk_adherent, 'fk_service' => (int) $row->fk_service), (string) $row->email, $row->ref.': withdrawn by the member');
		$this->closeQuestions($row, 'Withdrawn by the member.');
		return true;
	}

	/**
	 * @param object $row Request
	 * @param string $text What happened
	 * @param string $email Only this person's question ('' for all)
	 * @return void
	 */
	private function closeQuestions($row, $text, $email = '')
	{
		dol_include_once('/onboarding/class/discord.class.php');
		(new OnboardingDiscord($this->db, $this->svc))->close('access', (int) $row->rowid, $text, $email);
	}

	// ---------------------------------------------------------------- Discord (kind access)

	/**
	 * Approve or Reject pressed on Discord.
	 *
	 * @param object $row The question (fk_object: the request; email: who was asked)
	 * @param string $action approve or reject
	 * @param string $reason For a rejection
	 * @param string[] $values Unused
	 * @param string $name Who pressed
	 * @return array{ok:bool,text:string}
	 */
	public function discordDecide($row, $action, $reason, $values, $name)
	{
		if (!in_array($action, array('approve', 'reject'), true)) {
			return array('ok' => false, 'text' => 'That button does not belong here.');
		}
		$r = $this->decide((int) $row->fk_object, (string) $row->email, $action, $reason, $row->email.' (Discord)');
		$texts = array(
			'approved' => 'Approved. That was the last approval needed; it has been given and the member told.',
			'done' => 'Approved. Waiting for the other approvals.',
			'rejected' => 'Rejected. The member has been told'.(trim($reason) !== '' ? ' why.' : '.'),
			'already' => 'You had already approved it.',
			'closed' => 'It was already decided or withdrawn. Nothing changed.',
			'not-approver' => 'You are no longer one of its approvers. Nothing changed.',
			'self' => 'You cannot decide your own request.',
		);
		$req = $this->fetch((int) $row->fk_object);
		if ($r == 'approved' && $req && $req->status == 'failed') {
			return array('ok' => true, 'text' => 'Approved, but giving it did not work yet; the administrators were alerted.');
		}
		return array('ok' => true, 'text' => isset($texts[$r]) ? $texts[$r] : $r);
	}

	/**
	 * @param object $row An open question on Discord
	 * @return string '' while the request waits, else what happened
	 */
	public function discordOpen($row)
	{
		$req = $this->fetch((int) $row->fk_object);
		if (!$req) {
			return 'Gone.';
		}
		if ($req->status != 'pending') {
			return 'Already '.$req->status.'.';
		}
		foreach (self::approvalsOf($req) as $a) {
			if ($a['email'] === OnboardingService::cleanEmail($row->email)) {
				return 'Approved by you. Waiting for the other approvals.';
			}
		}
		return '';
	}
}
