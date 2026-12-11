<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/onboarding.class.php');
dol_include_once('/onboarding/class/sql.class.php');
dol_include_once('/onboarding/class/provisioner/provisioner.class.php');

/**
 * Access requests, phase 1: the catalogue of services a member can be given
 * (Members, Access services), what each member holds (grants), the append-only
 * log, and granting and taking away through a provisioner.
 *
 * Everything here is behind the setting ONBOARDING_ACCESS (setup page, Access
 * requests), off by default: with it off the pages refuse, the menu entry and the
 * member fields are hidden, and grant() and revoke() do nothing.
 *
 * Phase 2 adds the authentik provisioner (class/provisioner/authentik.class.php)
 * and the Access tab on member cards, where an administrator grants, pauses,
 * removes and checks by hand. Requests (members asking, approvers deciding) and
 * the nightly check come in later phases; the request table is created now so
 * the schema is complete.
 */
class OnboardingAccess
{
	/** request: a member asks and approvers decide. auto: everyone eligible gets it. role: follows a role tag. */
	const MODES = array('request' => 'On request', 'auto' => 'Automatic', 'role' => 'Follows a role');
	/** Target types, and the key that names the thing inside each. */
	const TARGET_TYPES = array(
		'authentik' => 'group',
		'github' => 'team',
		'vaultwarden' => 'collection',
		'tailscale' => 'group',
		'discord' => 'role',
		'manual' => 'task',
		'fake' => 'group',
	);
	/** authentik groups that are never given through this system. */
	const REFUSED_GROUPS = array('cgw-admin', 'cgw-board');
	/** invited: the person had no account and was sent an invitation that gives the access when they sign up. */
	const GRANT_STATUSES = array('active', 'invited', 'warned', 'paused', 'revoked', 'error');
	const LOG_ACTIONS = array('request', 'approve', 'reject', 'grant', 'invite', 'warn', 'pause', 'resume', 'revoke', 'drift', 'error', 'service');

	/** @var DoliDB */
	public $db;
	/** @var array<string,OnboardingProvisioner|null> One per type, so lookups are shared across targets */
	private $provisioners = array();

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @return bool Whether access requests are turned on (setup page)
	 */
	public static function enabled()
	{
		return getDolGlobalInt('ONBOARDING_ACCESS') > 0;
	}

	/**
	 * The member card fields the later provisioners read: the GitHub username and
	 * the Tailscale login. Shown only while access requests are on. Safe to run again.
	 *
	 * @param DoliDB $db Database handler
	 * @return void
	 */
	public static function installFields($db)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('adherent', true);
		$have = isset($extrafields->attributes['adherent']['label']) ? $extrafields->attributes['adherent']['label'] : array();
		$fields = array(
			'github_username' => array('GitHub username', 176, 'Their GitHub login (not their email), for GitHub team access.'),
			'tailscale_login' => array('Tailscale login', 177, 'The email or login they sign in to Tailscale with, for Tailscale access.'),
		);
		foreach ($fields as $name => $def) {
			if (!isset($have[$name])) {
				$extrafields->addExtraField($name, $def[0], 'varchar', $def[1], 255, 'adherent', 0, 0, '', '', 1, '', '1', $def[2], '', '', '', 'getDolGlobalInt("ONBOARDING_ACCESS")');
			}
		}
	}

	/**
	 * @param User|string $who A Dolibarr user, or an actor string (cron, an email, discord:ID)
	 * @return string
	 */
	public static function actor($who)
	{
		if (is_object($who)) {
			return !empty($who->login) ? (string) $who->login : 'user:'.((int) $who->id);
		}
		return (string) $who;
	}

	// ---------------------------------------------------------------- log

	/**
	 * Add a row to the log. Rows are never changed or deleted.
	 *
	 * @param string $action One of LOG_ACTIONS
	 * @param array<string,int> $ids fk_grant, fk_request, fk_adherent, fk_service (any)
	 * @param User|string $actor Who did it
	 * @param string $detail What happened
	 * @return int New row id, 0 on failure
	 */
	public function log($action, $ids, $actor, $detail = '')
	{
		global $conf;
		$row = array(
			'entity' => (int) $conf->entity,
			'action' => in_array($action, self::LOG_ACTIONS, true) ? $action : 'error',
			'actor' => dol_trunc(self::actor($actor), 250, 'right', 'UTF-8', 1),
			'detail' => (string) $detail,
			'datec' => $this->db->idate(OnboardingService::now()),
		);
		foreach (array('fk_grant', 'fk_request', 'fk_adherent', 'fk_service') as $k) {
			$row[$k] = !empty($ids[$k]) ? (int) $ids[$k] : null;
		}
		return OnboardingSql::insert($this->db, 'onboarding_access_log', $row);
	}

	/**
	 * @param array<string,mixed> $filter fk_adherent, fk_service, action (any)
	 * @param int $limit Most rows
	 * @param int $offset Rows to skip
	 * @return object[] Newest first, with ref and label of the service and the member's name
	 */
	public function logRows($filter = array(), $limit = 100, $offset = 0)
	{
		global $conf;
		$p = $this->db->prefix();
		$where = array("l.entity = ".((int) $conf->entity));
		foreach (array('fk_adherent', 'fk_service') as $k) {
			if (!empty($filter[$k])) {
				$where[] = "l.".$k." = ".((int) $filter[$k]);
			}
		}
		if (!empty($filter['action']) && in_array($filter['action'], self::LOG_ACTIONS, true)) {
			$where[] = "l.action = '".$this->db->escape($filter['action'])."'";
		}
		$sql = "SELECT l.*, s.ref AS service_ref, s.label AS service_label, a.firstname, a.lastname, a.email FROM ".$p."onboarding_access_log AS l"
			." LEFT JOIN ".$p."onboarding_access_service AS s ON s.rowid = l.fk_service"
			." LEFT JOIN ".$p."adherent AS a ON a.rowid = l.fk_adherent"
			." WHERE ".implode(' AND ', $where)." ORDER BY l.rowid DESC LIMIT ".max(1, (int) $limit)." OFFSET ".max(0, (int) $offset);
		$out = array();
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	// ---------------------------------------------------------------- catalogue

	/**
	 * @param bool $activeOnly Only the ones in use
	 * @return object[] Services, by label
	 */
	public function services($activeOnly = false)
	{
		global $conf;
		$out = array();
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_access_service WHERE entity = ".((int) $conf->entity).($activeOnly ? " AND active = 1" : "")." ORDER BY label ASC, rowid ASC");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @param int|string $idOrRef Row id, or the service's ref
	 * @return object|null
	 */
	public function service($idOrRef)
	{
		global $conf;
		$where = is_int($idOrRef) || ctype_digit((string) $idOrRef) ? "rowid = ".((int) $idOrRef) : "ref = '".$this->db->escape((string) $idOrRef)."'";
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_access_service WHERE entity = ".((int) $conf->entity)." AND ".$where);
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ?: null;
	}

	/**
	 * Read a targets list typed on the catalogue page.
	 *
	 * @param string $json JSON list of targets
	 * @return array{0:array<int,array<string,mixed>>,1:string} The targets, and an error ('' if fine)
	 */
	public static function parseTargets($json)
	{
		$json = trim((string) $json);
		if ($json === '') {
			return array(array(), '');
		}
		$list = json_decode($json, true);
		if (!is_array($list) || ($list && array_keys($list) !== range(0, count($list) - 1))) {
			return array(array(), 'Targets must be a JSON list, e.g. [{"type":"authentik","group":"cgw-member"}].');
		}
		$seen = array();
		foreach ($list as $i => $t) {
			if (!is_array($t) || !isset($t['type']) || !isset(self::TARGET_TYPES[$t['type']])) {
				return array(array(), 'Target '.($i + 1).': type must be one of '.implode(', ', array_keys(self::TARGET_TYPES)).'.');
			}
			$key = self::TARGET_TYPES[$t['type']];
			if (!isset($t[$key]) || !is_string($t[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@ -]{0,120}$/', $t[$key])) {
				return array(array(), 'Target '.($i + 1).': a '.$t['type'].' target needs "'.$key.'" (letters, digits, - _ . : @).');
			}
			if ($t['type'] == 'authentik' && in_array(strtolower($t[$key]), self::REFUSED_GROUPS, true)) {
				return array(array(), 'Target '.($i + 1).': '.$t[$key].' is never given through access requests.');
			}
			$k = self::targetKey($t);
			if (isset($seen[$k])) {
				return array(array(), 'Target '.($i + 1).': '.$k.' is listed twice.');
			}
			$seen[$k] = 1;
		}
		return array($list, '');
	}

	/**
	 * @param array<string,mixed> $target A target
	 * @return string type:name, as stored on a grant
	 */
	public static function targetKey($target)
	{
		$type = (string) $target['type'];
		$key = isset(self::TARGET_TYPES[$type]) ? self::TARGET_TYPES[$type] : 'name';
		return $type.':'.(isset($target[$key]) ? (string) $target[$key] : '');
	}

	/**
	 * @param string $json JSON list of requirements
	 * @return array{0:string[],1:string} The requirements, and an error ('' if fine)
	 */
	public static function parseRequires($json)
	{
		$json = trim((string) $json);
		if ($json === '') {
			return array(array(), '');
		}
		$list = json_decode($json, true);
		if (!is_array($list) || ($list && array_keys($list) !== range(0, count($list) - 1))) {
			return array(array(), 'Requires must be a JSON list, e.g. ["membership", "training:laser"].');
		}
		foreach ($list as $r) {
			if (!is_string($r) || !preg_match('/^(membership|role:[a-z0-9][a-z0-9-]*|training:[a-z0-9][a-z0-9-]*)$/', $r)) {
				return array(array(), 'Requires: each entry is membership, role:<tag> or training:<tool id>.');
			}
		}
		return array(array_values(array_unique($list)), '');
	}

	/**
	 * @param string $text Role tags, separated by commas or spaces
	 * @return array{0:string[],1:string} The tags, and an error ('' if fine)
	 */
	public static function parseRoles($text)
	{
		$out = array();
		foreach (preg_split('/[\s,]+/', strtolower(trim((string) $text)), -1, PREG_SPLIT_NO_EMPTY) as $r) {
			if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $r)) {
				return array(array(), 'Approver roles: "'.$r.'" is not a role tag (lowercase letters, digits and dashes).');
			}
			$out[] = $r;
		}
		return array(array_values(array_unique($out)), '');
	}

	/**
	 * Create or change a service.
	 *
	 * @param array<string,mixed> $in ref, label, description, mode, targets (JSON), approver_roles, approvals_needed, requires (JSON), protected, active
	 * @param User $user Who
	 * @param int $id Row to change; 0 makes a new one
	 * @return array{ok:bool,id:int,error:string}
	 */
	public function saveService($in, $user, $id = 0)
	{
		global $conf;
		$fail = function ($e) use ($id) {
			return array('ok' => false, 'id' => (int) $id, 'error' => $e);
		};
		$old = $id ? $this->service((int) $id) : null;
		if ($id && !$old) {
			return $fail('No such service.');
		}
		$ref = strtolower(trim((string) (isset($in['ref']) ? $in['ref'] : '')));
		if (!preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $ref) || !preg_match('/[a-z]/', $ref)) {
			return $fail('Id: lowercase letters, digits and dashes, at most 32, with at least one letter.');
		}
		$label = trim((string) (isset($in['label']) ? $in['label'] : ''));
		if ($label === '') {
			return $fail('Name is required.');
		}
		$mode = isset($in['mode']) ? (string) $in['mode'] : 'request';
		if (!isset(self::MODES[$mode])) {
			return $fail('Mode must be one of '.implode(', ', array_keys(self::MODES)).'.');
		}
		list($targets, $e) = self::parseTargets(isset($in['targets']) ? $in['targets'] : '');
		if ($e !== '') {
			return $fail($e);
		}
		list($requires, $e) = self::parseRequires(isset($in['requires']) ? $in['requires'] : '');
		if ($e !== '') {
			return $fail($e);
		}
		list($roles, $e) = self::parseRoles(isset($in['approver_roles']) ? $in['approver_roles'] : '');
		if ($e !== '') {
			return $fail($e);
		}
		$needed = isset($in['approvals_needed']) && trim((string) $in['approvals_needed']) !== '' ? (int) $in['approvals_needed'] : 1;
		if ($needed < 0 || $needed > 9) {
			return $fail('Approvals needed: 0 to 9.');
		}
		if ($mode == 'request' && $needed > 0 && !$roles) {
			return $fail('A service given on request needs approver roles (or 0 approvals needed).');
		}
		$other = $this->service($ref);
		if ($other && (int) $other->rowid !== (int) $id) {
			return $fail('Another service already has the id '.$ref.'.');
		}
		$now = $this->db->idate(OnboardingService::now());
		$row = array(
			'ref' => $ref,
			'label' => dol_trunc($label, 128, 'right', 'UTF-8', 1),
			'description' => trim((string) (isset($in['description']) ? $in['description'] : '')),
			'mode' => $mode,
			'targets' => $targets ? json_encode($targets, JSON_UNESCAPED_SLASHES) : '',
			'approver_roles' => implode(',', $roles),
			'approvals_needed' => $needed,
			'requires' => $requires ? json_encode($requires, JSON_UNESCAPED_SLASHES) : '',
			'protected' => !empty($in['protected']) ? 1 : 0,
			'active' => !empty($in['active']) ? 1 : 0,
			'fk_user_modif' => (int) $user->id,
			'date_modif' => $now,
		);
		if (!$old) {
			$row['entity'] = (int) $conf->entity;
			$row['fk_user_creat'] = (int) $user->id;
			$row['datec'] = $now;
			$id = OnboardingSql::insert($this->db, 'onboarding_access_service', $row);
			if (!$id) {
				return $fail('Could not save: '.$this->db->lasterror());
			}
			$this->log('service', array('fk_service' => $id), $user, 'Created '.$ref.': '.$label);
			return array('ok' => true, 'id' => (int) $id, 'error' => '');
		}
		$changed = array();
		foreach ($row as $k => $v) {
			if (in_array($k, array('fk_user_modif', 'date_modif'), true)) {
				continue;
			}
			if ((string) $old->$k !== (string) $v) {
				$changed[] = $k.': '.((string) $old->$k === '' ? '(empty)' : $old->$k).' → '.((string) $v === '' ? '(empty)' : $v);
			}
		}
		if (!$changed) {
			return array('ok' => true, 'id' => (int) $id, 'error' => '');
		}
		if (!OnboardingSql::update($this->db, 'onboarding_access_service', $row, "rowid = ".((int) $id))) {
			return $fail('Could not save: '.$this->db->lasterror());
		}
		$this->log('service', array('fk_service' => $id), $user, 'Changed '.$ref.': '.implode('; ', $changed));
		return array('ok' => true, 'id' => (int) $id, 'error' => '');
	}

	/**
	 * Delete a service nobody has asked for or been given. One with history is
	 * turned off instead, so its log keeps making sense.
	 *
	 * @param int $id Service
	 * @param User $user Who
	 * @return array{ok:bool,error:string}
	 */
	public function deleteService($id, $user)
	{
		$s = $this->service((int) $id);
		if (!$s) {
			return array('ok' => false, 'error' => 'No such service.');
		}
		$p = $this->db->prefix();
		foreach (array('onboarding_access_grant' => 'given to someone', 'onboarding_access_request' => 'asked for') as $table => $what) {
			$res = $this->db->query("SELECT COUNT(*) AS n FROM ".$p.$table." WHERE fk_service = ".((int) $id));
			$o = $res ? $this->db->fetch_object($res) : null;
			if ($o && (int) $o->n > 0) {
				return array('ok' => false, 'error' => $s->label.' has been '.$what.', so it is kept: untick In use to stop it instead.');
			}
		}
		if (!$this->db->query("DELETE FROM ".$p."onboarding_access_service WHERE rowid = ".((int) $id))) {
			return array('ok' => false, 'error' => $this->db->lasterror());
		}
		$this->log('service', array('fk_service' => $id), $user, 'Deleted '.$s->ref.': '.$s->label);
		return array('ok' => true, 'error' => '');
	}

	/**
	 * @param object $s Service row
	 * @return array<int,array<string,mixed>>
	 */
	public static function targetsOf($s)
	{
		$t = json_decode((string) $s->targets, true);
		return is_array($t) ? $t : array();
	}

	// ---------------------------------------------------------------- grants

	/**
	 * @param int $id Member card
	 * @return object|null rowid, email, firstname, lastname, github_username, tailscale_login
	 */
	public function member($id)
	{
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT a.rowid, a.email, a.firstname, a.lastname, e.* FROM ".$p."adherent AS a LEFT JOIN ".$p."adherent_extrafields AS e ON e.fk_object = a.rowid WHERE a.rowid = ".((int) $id)." AND a.entity IN (".getEntity('adherent').")");
		$o = $res ? $this->db->fetch_object($res) : null;
		if (!$o) {
			return null;
		}
		return (object) array(
			'rowid' => (int) $id,
			'email' => OnboardingService::cleanEmail($o->email),
			'firstname' => (string) $o->firstname,
			'lastname' => (string) $o->lastname,
			'github_username' => isset($o->github_username) ? trim((string) $o->github_username) : '',
			'tailscale_login' => isset($o->tailscale_login) ? trim((string) $o->tailscale_login) : '',
		);
	}

	/**
	 * The provisioner for a target type, or null when there is none (yet).
	 *
	 * @param string $type Target type
	 * @return OnboardingProvisioner|null
	 */
	public function provisioner($type)
	{
		if (!array_key_exists($type, $this->provisioners)) {
			$p = null;
			if ($type == 'fake') {
				dol_include_once('/onboarding/class/provisioner/fake.class.php');
				$p = new OnboardingProvisionerFake($this->db);
			} elseif ($type == 'authentik') {
				dol_include_once('/onboarding/class/provisioner/authentik.class.php');
				$p = new OnboardingProvisionerAuthentik($this->db);
			}
			$this->provisioners[$type] = $p;
		}
		return $this->provisioners[$type];
	}

	/**
	 * @param array<string,mixed> $filter fk_adherent, fk_service, status (any)
	 * @return object[]
	 */
	public function grants($filter = array())
	{
		global $conf;
		$where = array("g.entity = ".((int) $conf->entity));
		foreach (array('fk_adherent', 'fk_service') as $k) {
			if (!empty($filter[$k])) {
				$where[] = "g.".$k." = ".((int) $filter[$k]);
			}
		}
		if (!empty($filter['status'])) {
			$where[] = "g.status = '".$this->db->escape((string) $filter['status'])."'";
		}
		$p = $this->db->prefix();
		$out = array();
		$res = $this->db->query("SELECT g.*, s.ref AS service_ref FROM ".$p."onboarding_access_grant AS g LEFT JOIN ".$p."onboarding_access_service AS s ON s.rowid = g.fk_service WHERE ".implode(' AND ', $where)." ORDER BY g.rowid ASC");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @param int $member Member card
	 * @param int $service Service
	 * @param string $key Target key
	 * @return object|null
	 */
	private function grantRow($member, $service, $key)
	{
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_access_grant WHERE fk_adherent = ".((int) $member)." AND fk_service = ".((int) $service)." AND target = '".$this->db->escape($key)."'");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ?: null;
	}

	/**
	 * Give a member every target of a service, and record it.
	 *
	 * @param int $memberId Member card
	 * @param int|string $serviceIdOrRef Service
	 * @param User|string $actor Who
	 * @param int $requestId The request this answers, if any
	 * @return array{ok:bool,message:string,results:array<string,string>,links:array<string,string>}
	 */
	public function grant($memberId, $serviceIdOrRef, $actor, $requestId = 0)
	{
		return $this->apply('grant', $memberId, $serviceIdOrRef, $actor, $requestId, '', '');
	}

	/**
	 * Take a service away from a member.
	 *
	 * @param int $memberId Member card
	 * @param int|string $serviceIdOrRef Service
	 * @param string $mode pause (status paused, can resume) or remove (status revoked)
	 * @param User|string $actor Who
	 * @param string $reason Pause reason: lapse, admin or training
	 * @return array{ok:bool,message:string,results:array<string,string>}
	 */
	public function revoke($memberId, $serviceIdOrRef, $mode, $actor, $reason = 'admin')
	{
		return $this->apply('revoke', $memberId, $serviceIdOrRef, $actor, 0, $mode == 'pause' ? 'pause' : 'remove', $reason);
	}

	/**
	 * @param string $what grant or revoke
	 * @param int $memberId Member
	 * @param int|string $serviceIdOrRef Service
	 * @param User|string $actor Who
	 * @param int $requestId Request
	 * @param string $mode Revoke mode
	 * @param string $reason Pause reason
	 * @return array{ok:bool,message:string,results:array<string,string>}
	 */
	private function apply($what, $memberId, $serviceIdOrRef, $actor, $requestId, $mode, $reason)
	{
		global $conf;
		$out = array('ok' => false, 'message' => '', 'results' => array(), 'links' => array());
		if (!self::enabled()) {
			$out['message'] = 'Access requests are turned off.';
			return $out;
		}
		$s = $this->service($serviceIdOrRef);
		$m = $this->member((int) $memberId);
		if (!$s || !$m) {
			$out['message'] = !$s ? 'No such service.' : 'No such member.';
			return $out;
		}
		if ($what == 'grant' && !$s->active) {
			$out['message'] = $s->label.' is not in use.';
			return $out;
		}
		$targets = self::targetsOf($s);
		if (!$targets) {
			$out['message'] = $s->label.' has no targets.';
			return $out;
		}
		$now = $this->db->idate(OnboardingService::now());
		$ok = true;
		foreach ($targets as $t) {
			$key = self::targetKey($t);
			$row = $this->grantRow($m->rowid, $s->rowid, $key);
			$ids = array('fk_adherent' => $m->rowid, 'fk_service' => $s->rowid, 'fk_request' => $requestId, 'fk_grant' => $row ? (int) $row->rowid : 0);
			if ($what == 'revoke' && (!$row || $row->status == 'revoked' || ($row->status == 'paused' && $mode == 'pause'))) {
				$out['results'][$key] = 'nothing to take away';
				continue;
			}
			$prov = $this->provisioner((string) $t['type']);
			// The id stored when it was first given finds the person again if their email changed.
			$mt = clone $m;
			$mt->external_id = $row ? (string) $row->external_id : '';
			if (!$prov || !$prov->configured()) {
				$r = OnboardingProvisionResult::failed($prov ? 'The '.$t['type'].' connection is not set up.' : 'There is no '.$t['type'].' provisioner yet.', false);
			} else {
				$r = $what == 'grant' ? $prov->grant($mt, $t) : $prov->revoke($mt, $t, $mode);
			}
			if ($r->ok) {
				$fields = array('external_id' => $r->external_id !== '' ? $r->external_id : ($row ? $row->external_id : null), 'attempts' => 0, 'last_error' => null, 'last_check' => $now, 'date_modif' => $now);
				if ($what == 'grant' && $r->state === 'invited') {
					// Given once they sign up with the invitation; granting again then finds them.
					$fields += array('status' => 'invited', 'pause_reason' => null, 'warned_at' => null, 'paused_at' => null);
					$action = 'invite';
				} elseif ($what == 'grant') {
					$fields += array('status' => 'active', 'pause_reason' => null, 'warned_at' => null, 'paused_at' => null);
					$action = $row && $row->status == 'paused' ? 'resume' : 'grant';
				} else {
					$fields += $mode == 'pause' ? array('status' => 'paused', 'pause_reason' => $reason, 'paused_at' => $now) : array('status' => 'revoked');
					$action = $mode == 'pause' ? 'pause' : 'revoke';
				}
			} else {
				$ok = false;
				$fields = array('attempts' => ($row ? (int) $row->attempts : 0) + 1, 'last_error' => dol_trunc($r->message, 250, 'right', 'UTF-8', 1), 'last_check' => $now, 'date_modif' => $now);
				if ($what == 'grant' && (!$row || $row->status != 'active')) {
					$fields['status'] = 'error';
				}
				$action = 'error';
			}
			if ($row) {
				OnboardingSql::update($this->db, 'onboarding_access_grant', $fields, "rowid = ".((int) $row->rowid));
			} elseif ($what == 'grant') {
				$fields += array('entity' => (int) $conf->entity, 'fk_adherent' => $m->rowid, 'fk_service' => (int) $s->rowid, 'fk_request' => $requestId ? (int) $requestId : null, 'target' => $key, 'datec' => $now);
				if (!isset($fields['status'])) {
					$fields['status'] = 'active';
				}
				$ids['fk_grant'] = OnboardingSql::insert($this->db, 'onboarding_access_grant', $fields);
			}
			$detail = $key.': '.($r->message !== '' ? $r->message : $action).($action == 'pause' ? ' ('.$reason.')' : '').($r->ok ? '' : ($r->retryable ? ' (will try again)' : ''));
			$this->log($action, $ids, $actor, $detail);
			$out['results'][$key] = $r->ok ? $action : 'error: '.$r->message;
			if ($r->link !== '') {
				// Only to whoever pressed Grant: the link lets its holder sign up.
				$out['links'][$key] = $r->link;
			}
		}
		$out['ok'] = $ok;
		$out['message'] = ($ok ? ($what == 'grant' ? 'Given: ' : 'Taken away: ') : 'Not all done: ').$s->label;
		return $out;
	}

	/**
	 * Ask the outside systems whether a member has each target of a service now,
	 * and note when it was checked. Changes nothing outside and logs nothing.
	 *
	 * @param int $memberId Member card
	 * @param int|string $serviceIdOrRef Service
	 * @return array{ok:bool,message:string,results:array<string,string>} target => present, absent or unknown
	 */
	public function check($memberId, $serviceIdOrRef)
	{
		$out = array('ok' => false, 'message' => '', 'results' => array());
		if (!self::enabled()) {
			$out['message'] = 'Access requests are turned off.';
			return $out;
		}
		$s = $this->service($serviceIdOrRef);
		$m = $this->member((int) $memberId);
		if (!$s || !$m) {
			$out['message'] = !$s ? 'No such service.' : 'No such member.';
			return $out;
		}
		$now = $this->db->idate(OnboardingService::now());
		foreach (self::targetsOf($s) as $t) {
			$key = self::targetKey($t);
			$row = $this->grantRow($m->rowid, $s->rowid, $key);
			$prov = $this->provisioner((string) $t['type']);
			$mt = clone $m;
			$mt->external_id = $row ? (string) $row->external_id : '';
			$state = $prov && $prov->configured() ? $prov->check($mt, $t) : 'unknown';
			$out['results'][$key] = $state;
			if ($row) {
				OnboardingSql::update($this->db, 'onboarding_access_grant', array('last_check' => $now), "rowid = ".((int) $row->rowid));
			}
		}
		$out['ok'] = true;
		$out['message'] = $s->label;
		return $out;
	}
}
