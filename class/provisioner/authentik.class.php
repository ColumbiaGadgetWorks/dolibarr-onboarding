<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/onboarding.class.php');
dol_include_once('/onboarding/class/access.class.php');
dol_include_once('/onboarding/class/provisioner/provisioner.class.php');

/**
 * authentik groups: puts members in and takes them out of a group, through
 * authentik's API with the token of the service account svc-dolibarr-access.
 *
 * Targets: array('type' => 'authentik', 'group' => 'cgw-dolibarr').
 *
 * - The person is found by the email on their member card (case ignored), else by
 *   the authentik pk stored on the grant when it was first given.
 * - Someone with no account gets a single-use invitation to the sign-up flow
 *   (cgw-invite) carrying their email and the group(s), so signing up gives the
 *   access; an open invitation is reused rather than a second one made.
 * - Only the groups listed on the setup page are touched (by default
 *   cgw-dolibarr, cgw-vaultwarden, cgw-litellm), and never cgw-admin or
 *   cgw-board, whatever the list says. authentik's own role for the account
 *   limits it the same way.
 * - Pausing and removing both take the person out of the group: authentik has no
 *   paused membership. The account itself is never changed (the token cannot), so
 *   disabling an account stays a step done by hand.
 *
 * Settings (setup page, Access requests): ONBOARDING_AUTHENTIK_URL,
 * ONBOARDING_AUTHENTIK_TOKEN, ONBOARDING_AUTHENTIK_GROUPS,
 * ONBOARDING_AUTHENTIK_INVITE_FLOW, ONBOARDING_AUTHENTIK_INVITE_DAYS.
 */
class OnboardingProvisionerAuthentik implements OnboardingProvisioner
{
	const DEFAULT_GROUPS = 'cgw-dolibarr,cgw-vaultwarden,cgw-litellm';
	const DEFAULT_FLOW = 'cgw-invite';
	const DEFAULT_INVITE_DAYS = 7;
	/** Most pages read when listing a group's members (100 people a page). */
	const MAX_PAGES = 50;

	/** @var DoliDB */
	private $db;
	/** @var array<string,string> group name => pk, found this request */
	private $groupPks = array();
	/** @var string Invitation flow pk, found this request */
	private $flowPk = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/** @return string */
	public function type()
	{
		return 'authentik';
	}

	/**
	 * @return string authentik's address, without a trailing slash
	 */
	public static function base()
	{
		return rtrim(trim(getDolGlobalString('ONBOARDING_AUTHENTIK_URL')), '/');
	}

	/**
	 * @return string[] The groups Dolibarr may change, lower case
	 */
	public static function allowedGroups()
	{
		$out = array();
		foreach (preg_split('/[\s,]+/', strtolower(getDolGlobalString('ONBOARDING_AUTHENTIK_GROUPS', self::DEFAULT_GROUPS)), -1, PREG_SPLIT_NO_EMPTY) as $g) {
			if (!in_array($g, OnboardingAccess::REFUSED_GROUPS, true)) {
				$out[$g] = $g;
			}
		}
		return array_values($out);
	}

	/**
	 * @return string The invitation (sign-up) flow's slug
	 */
	public static function flowSlug()
	{
		$f = trim(getDolGlobalString('ONBOARDING_AUTHENTIK_INVITE_FLOW'));
		return $f !== '' ? $f : self::DEFAULT_FLOW;
	}

	/**
	 * The address and token are set, and the address is https (plain http only in
	 * the sandbox), so the token never travels in the clear.
	 *
	 * @return bool
	 */
	public function configured()
	{
		$base = self::base();
		if ($base === '' || getDolGlobalString('ONBOARDING_AUTHENTIK_TOKEN') === '') {
			return false;
		}
		return (bool) preg_match('#^https://[^/\s]+#i', $base) || (getenv('ONBOARDING_SANDBOX') === '1' && preg_match('#^http://[^/\s]+#i', $base));
	}

	/**
	 * One call to authentik's API. Redirects are not followed, so the token only
	 * ever goes to the address on the setup page.
	 *
	 * @param string $method GET or POST
	 * @param string $path Below /api/v3, e.g. /core/users/?email=x
	 * @param array<string,mixed>|null $body JSON body
	 * @return array{code:int,json:mixed,error:string}
	 */
	public function api($method, $path, $body = null)
	{
		$ch = curl_init(self::base().'/api/v3'.$path);
		$headers = array('Authorization: Bearer '.getDolGlobalString('ONBOARDING_AUTHENTIK_TOKEN'), 'Accept: application/json', 'User-Agent: CGW-Dolibarr-onboarding');
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
		}
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => $headers,
		));
		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
		}
		$content = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);
		$json = is_string($content) && $content !== '' ? json_decode($content, true) : null;
		if ($code >= 200 && $code < 300) {
			return array('code' => $code, 'json' => $json, 'error' => '');
		}
		if ($code == 0) {
			$why = 'could not reach authentik'.($curlError !== '' ? ': '.$curlError : '');
		} else {
			$detail = '';
			if (is_array($json)) {
				$detail = isset($json['detail']) && is_string($json['detail']) ? $json['detail'] : json_encode($json);
			}
			$why = 'authentik answered '.$code.($detail !== '' ? ': '.dol_trunc($detail, 200, 'right', 'UTF-8', 1) : '');
			if ($code == 401) {
				$why .= ' (the token was refused: check it on the Member onboarding setup page, Access requests)';
			} elseif ($code == 403) {
				$why .= ' (svc-dolibarr-access may not do this: check its role in authentik)';
			}
		}
		return array('code' => $code, 'json' => $json, 'error' => $why);
	}

	/**
	 * @param array{code:int,json:mixed,error:string} $r A failed call
	 * @return OnboardingProvisionResult
	 */
	private static function failure($r)
	{
		$c = (int) $r['code'];
		return OnboardingProvisionResult::failed($r['error'], $c == 0 || $c == 429 || $c >= 500);
	}

	/**
	 * @param array<string,mixed> $target Target
	 * @return array{0:string,1:OnboardingProvisionResult|null} The group, lower case, or a refusal
	 */
	private function groupOf($target)
	{
		$g = strtolower(trim(isset($target['group']) ? (string) $target['group'] : ''));
		if (!$this->configured()) {
			return array($g, OnboardingProvisionResult::failed('The authentik connection is not set up (Member onboarding setup, Access requests).'));
		}
		if ($g === '') {
			return array($g, OnboardingProvisionResult::failed('The target names no authentik group.'));
		}
		if (in_array($g, OnboardingAccess::REFUSED_GROUPS, true)) {
			return array($g, OnboardingProvisionResult::failed($g.' is never given or taken away through access requests.'));
		}
		if (!in_array($g, self::allowedGroups(), true)) {
			return array($g, OnboardingProvisionResult::failed($g.' is not one of the groups Dolibarr may change (Member onboarding setup, Access requests: '.implode(', ', self::allowedGroups()).').'));
		}
		return array($g, null);
	}

	/**
	 * @param mixed $json A list answer
	 * @return array<int,array<string,mixed>> Its results
	 */
	private static function results($json)
	{
		return is_array($json) && isset($json['results']) && is_array($json['results']) ? $json['results'] : array();
	}

	/**
	 * The member's authentik account: by email (authentik's exact filter, then its
	 * search, case ignored), else by the pk stored on the grant.
	 *
	 * @param object $member Member (external_id: the stored pk, if any)
	 * @return array{0:array<string,mixed>|null,1:OnboardingProvisionResult|null} The account (null: none), or a failure
	 */
	private function findUser($member)
	{
		$email = strtolower(trim((string) $member->email));
		if ($email === '' || strpos($email, '@') === false) {
			return array(null, OnboardingProvisionResult::failed('The member card has no email, so the authentik account cannot be found.'));
		}
		$same = function ($list) use ($email) {
			$out = array();
			foreach ($list as $u) {
				if (is_array($u) && isset($u['email']) && strtolower(trim((string) $u['email'])) === $email) {
					$out[(string) $u['pk']] = $u;
				}
			}
			return array_values($out);
		};
		$r = $this->api('GET', '/core/users/?'.http_build_query(array('email' => $email, 'page_size' => 20)));
		if ($r['error'] !== '') {
			return array(null, self::failure($r));
		}
		$found = $same(self::results($r['json']));
		if (!$found) {
			// The exact filter minds case; the search does not.
			$r = $this->api('GET', '/core/users/?'.http_build_query(array('search' => $email, 'page_size' => 20)));
			if ($r['error'] !== '') {
				return array(null, self::failure($r));
			}
			$found = $same(self::results($r['json']));
		}
		if (count($found) > 1) {
			$names = array();
			foreach ($found as $u) {
				$names[] = (string) $u['username'];
			}
			return array(null, OnboardingProvisionResult::failed(count($found).' authentik accounts have the email '.$email.' ('.implode(', ', $names).'): give each its own email in authentik first.'));
		}
		if (!$found && isset($member->external_id) && ctype_digit((string) $member->external_id)) {
			// Linked before: the member card's email may have changed since.
			$r = $this->api('GET', '/core/users/'.((int) $member->external_id).'/');
			if ($r['error'] === '' && is_array($r['json']) && isset($r['json']['pk'])) {
				$found = array($r['json']);
			} elseif ($r['code'] != 404) {
				return array(null, self::failure($r));
			}
		}
		return array($found ? $found[0] : null, null);
	}

	/**
	 * @param string $name Group name
	 * @return array{0:string,1:OnboardingProvisionResult|null} The group's pk, or a failure
	 */
	private function groupPk($name)
	{
		if (isset($this->groupPks[$name])) {
			return array($this->groupPks[$name], null);
		}
		$r = $this->api('GET', '/core/groups/?'.http_build_query(array('name' => $name, 'include_users' => 'false')));
		if ($r['error'] !== '') {
			return array('', self::failure($r));
		}
		foreach (self::results($r['json']) as $g) {
			if (is_array($g) && isset($g['name'], $g['pk']) && strtolower((string) $g['name']) === $name) {
				$this->groupPks[$name] = (string) $g['pk'];
				return array($this->groupPks[$name], null);
			}
		}
		return array('', OnboardingProvisionResult::failed('authentik has no group '.$name.' (or svc-dolibarr-access may not see it).'));
	}

	/**
	 * @param array<string,mixed> $u Account
	 * @return OnboardingProvisionResult|null Why it is not given access, if it is not
	 */
	private static function unusable($u)
	{
		if (isset($u['type']) && in_array($u['type'], array('service_account', 'internal_service_account'), true)) {
			return OnboardingProvisionResult::failed('The authentik account '.$u['username'].' with this email is a service account, not a person.');
		}
		if (empty($u['is_active'])) {
			return OnboardingProvisionResult::failed('The authentik account '.$u['username'].' is turned off: turn it back on in authentik first (Dolibarr cannot).');
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $u Account
	 * @param string $gpk Group pk
	 * @param string $name Group name
	 * @return bool|null In the group; null when authentik did not say
	 */
	private function inGroup($u, $gpk, $name)
	{
		if (isset($u['groups']) && is_array($u['groups'])) {
			return in_array($gpk, array_map('strval', $u['groups']), true);
		}
		$r = $this->api('GET', '/core/users/?'.http_build_query(array('username' => (string) $u['username'], 'groups_by_name' => $name)));
		if ($r['error'] !== '') {
			return null;
		}
		foreach (self::results($r['json']) as $x) {
			if (is_array($x) && isset($x['pk']) && (string) $x['pk'] === (string) $u['pk']) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return OnboardingProvisionResult
	 */
	public function grant($member, $target)
	{
		list($g, $refused) = $this->groupOf($target);
		if ($refused) {
			return $refused;
		}
		list($u, $fail) = $this->findUser($member);
		if ($fail) {
			return $fail;
		}
		list($gpk, $fail) = $this->groupPk($g);
		if ($fail) {
			return $fail;
		}
		if (!$u) {
			return $this->invite($member, $g);
		}
		if ($bad = self::unusable($u)) {
			return $bad;
		}
		if ($this->inGroup($u, $gpk, $g) === true) {
			return OnboardingProvisionResult::done('present', (string) $u['pk'], $u['username'].' was already in '.$g);
		}
		$r = $this->api('POST', '/core/groups/'.rawurlencode($gpk).'/add_user/', array('pk' => (int) $u['pk']));
		if ($r['error'] !== '') {
			return self::failure($r);
		}
		return OnboardingProvisionResult::done('present', (string) $u['pk'], 'added '.$u['username'].' to '.$g);
	}

	/**
	 * Take the person out of the group (pause and remove alike).
	 *
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @param string $mode pause or remove
	 * @return OnboardingProvisionResult
	 */
	public function revoke($member, $target, $mode)
	{
		list($g, $refused) = $this->groupOf($target);
		if ($refused) {
			return $refused;
		}
		list($u, $fail) = $this->findUser($member);
		if ($fail) {
			return $fail;
		}
		if (!$u) {
			$open = $this->openInvitations($member);
			$left = array();
			foreach ($open as $i) {
				if (in_array($g, self::invitationGroups($i), true)) {
					$left[] = $i['name'].' (until '.dol_print_date(self::expiresAt($i), 'day').')';
				}
			}
			return OnboardingProvisionResult::done('absent', '', 'has no authentik account'.($left ? '; the invitation '.implode(', ', $left).' would still add them to '.$g.' when used: delete it in authentik (Directory, Invitations)' : ''));
		}
		list($gpk, $fail) = $this->groupPk($g);
		if ($fail) {
			return $fail;
		}
		if ($this->inGroup($u, $gpk, $g) === false) {
			return OnboardingProvisionResult::done('absent', (string) $u['pk'], $u['username'].' was not in '.$g);
		}
		$r = $this->api('POST', '/core/groups/'.rawurlencode($gpk).'/remove_user/', array('pk' => (int) $u['pk']));
		if ($r['error'] !== '') {
			return self::failure($r);
		}
		return OnboardingProvisionResult::done('absent', (string) $u['pk'], ($mode == 'pause' ? 'paused: took ' : 'took ').$u['username'].' out of '.$g);
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return string present, absent or unknown
	 */
	public function check($member, $target)
	{
		list($g, $refused) = $this->groupOf($target);
		if ($refused) {
			return 'unknown';
		}
		list($u, $fail) = $this->findUser($member);
		if ($fail) {
			return 'unknown';
		}
		if (!$u) {
			return 'absent';
		}
		list($gpk, $fail) = $this->groupPk($g);
		if ($fail) {
			return 'unknown';
		}
		$in = $this->inGroup($u, $gpk, $g);
		return $in === null ? 'unknown' : ($in ? 'present' : 'absent');
	}

	/**
	 * @param array<string,mixed> $target Target
	 * @return string[]|null Emails (lower case; the username for an account with no email)
	 */
	public function members($target)
	{
		list($g, $refused) = $this->groupOf($target);
		if ($refused) {
			return null;
		}
		$out = array();
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$r = $this->api('GET', '/core/users/?'.http_build_query(array('groups_by_name' => $g, 'page_size' => 100, 'page' => $page, 'ordering' => 'pk')));
			if ($r['error'] !== '') {
				return null;
			}
			foreach (self::results($r['json']) as $u) {
				$e = strtolower(trim(isset($u['email']) ? (string) $u['email'] : ''));
				$out[] = $e !== '' ? $e : (string) $u['username'];
			}
			$next = is_array($r['json']) && isset($r['json']['pagination']['next']) ? (int) $r['json']['pagination']['next'] : 0;
			if ($next <= $page) {
				return array_values(array_unique($out));
			}
		}
		return null;
	}

	// ---------------------------------------------------------------- invitations

	/**
	 * @return array{0:string,1:OnboardingProvisionResult|null} The sign-up flow's pk, or a failure
	 */
	private function flowPk()
	{
		if ($this->flowPk !== '') {
			return array($this->flowPk, null);
		}
		$slug = self::flowSlug();
		$r = $this->api('GET', '/flows/instances/?'.http_build_query(array('slug' => $slug)));
		if ($r['error'] !== '') {
			return array('', self::failure($r));
		}
		foreach (self::results($r['json']) as $f) {
			if (is_array($f) && isset($f['slug'], $f['pk']) && $f['slug'] === $slug) {
				$this->flowPk = (string) $f['pk'];
				return array($this->flowPk, null);
			}
		}
		return array('', OnboardingProvisionResult::failed('authentik has no flow '.$slug.' for invitations.'));
	}

	/**
	 * @param object $member Member
	 * @return string Name prefix of the invitations made for this member
	 */
	private static function invitationPrefix($member)
	{
		return 'dolibarr-m'.((int) $member->rowid).'-';
	}

	/**
	 * @param array<string,mixed> $i Invitation
	 * @return int When it expires; 0 for never
	 */
	private static function expiresAt($i)
	{
		return !empty($i['expires']) ? (int) strtotime((string) $i['expires']) : 0;
	}

	/**
	 * @param array<string,mixed> $i Invitation
	 * @return string[] The groups signing up with it gives
	 */
	private static function invitationGroups($i)
	{
		$fd = isset($i['fixed_data']) && is_array($i['fixed_data']) ? $i['fixed_data'] : array();
		$g = isset($fd['cgw_group']) ? (string) $fd['cgw_group'] : '';
		return preg_split('/[\s,]+/', strtolower($g), -1, PREG_SPLIT_NO_EMPTY);
	}

	/**
	 * Invitations made for this member that can still be used: Dolibarr's name, the
	 * member's email, the sign-up flow, not expired.
	 *
	 * @param object $member Member
	 * @return array<int,array<string,mixed>> Newest first
	 */
	private function openInvitations($member)
	{
		$prefix = self::invitationPrefix($member);
		$email = strtolower(trim((string) $member->email));
		$r = $this->api('GET', '/stages/invitation/invitations/?'.http_build_query(array('search' => $prefix, 'page_size' => 50)));
		if ($r['error'] !== '') {
			return array();
		}
		$now = OnboardingService::now();
		$out = array();
		foreach (self::results($r['json']) as $i) {
			if (!is_array($i) || !isset($i['name'], $i['pk']) || strpos((string) $i['name'], $prefix) !== 0) {
				continue;
			}
			$fd = isset($i['fixed_data']) && is_array($i['fixed_data']) ? $i['fixed_data'] : array();
			$exp = self::expiresAt($i);
			$flow = isset($i['flow_obj']['slug']) ? (string) $i['flow_obj']['slug'] : '';
			if (isset($fd['email']) && strtolower((string) $fd['email']) === $email && ($exp == 0 || $exp > $now) && ($flow === '' || $flow === self::flowSlug())) {
				$out[] = $i;
			}
		}
		usort($out, function ($a, $b) {
			return strcmp((string) $b['name'], (string) $a['name']);
		});
		return $out;
	}

	/**
	 * @param array<string,mixed> $i Invitation
	 * @return string The link that opens the sign-up with it
	 */
	private static function link($i)
	{
		return self::base().'/if/flow/'.rawurlencode(self::flowSlug()).'/?itoken='.rawurlencode((string) $i['pk']);
	}

	/**
	 * Someone with no account: a single-use invitation to the sign-up flow with
	 * their email and the group, so signing up gives the access. An open one that
	 * already gives the group is reused; otherwise the new one also carries the
	 * groups of the open ones, so the newest link gives everything.
	 *
	 * @param object $member Member
	 * @param string $group Group
	 * @return OnboardingProvisionResult
	 */
	private function invite($member, $group)
	{
		list($flow, $fail) = $this->flowPk();
		if ($fail) {
			return $fail;
		}
		$open = $this->openInvitations($member);
		$groups = array($group);
		foreach ($open as $i) {
			if (in_array($group, self::invitationGroups($i), true)) {
				return OnboardingProvisionResult::invited(self::link($i), 'has no authentik account; the invitation '.$i['name'].' to sign up (until '.dol_print_date(self::expiresAt($i), 'day').') already gives '.$group);
			}
			$groups = array_merge($groups, self::invitationGroups($i));
		}
		$allowed = self::allowedGroups();
		$groups = array_values(array_unique(array_filter($groups, function ($g) use ($allowed) {
			return in_array($g, $allowed, true);
		})));
		$days = getDolGlobalInt('ONBOARDING_AUTHENTIK_INVITE_DAYS', self::DEFAULT_INVITE_DAYS);
		$days = $days > 0 && $days <= 30 ? $days : self::DEFAULT_INVITE_DAYS;
		$now = OnboardingService::now();
		$fixed = array('email' => strtolower(trim((string) $member->email)), 'cgw_group' => implode(',', $groups));
		$name = trim($member->firstname.' '.$member->lastname);
		if ($name !== '') {
			$fixed['name'] = $name;
		}
		$r = $this->api('POST', '/stages/invitation/invitations/', array(
			'name' => self::invitationPrefix($member).$now,
			'expires' => gmdate('Y-m-d\TH:i:s\Z', $now + $days * 86400),
			'fixed_data' => $fixed,
			'single_use' => true,
			'flow' => $flow,
		));
		if ($r['error'] !== '') {
			return self::failure($r);
		}
		$i = is_array($r['json']) ? $r['json'] : array();
		if (empty($i['pk'])) {
			return OnboardingProvisionResult::failed('authentik made the invitation but did not say its id; look for '.self::invitationPrefix($member).$now.' in Directory, Invitations.', false);
		}
		return OnboardingProvisionResult::invited(self::link($i), 'has no authentik account; made the invitation '.$i['name'].' to sign up, valid '.$days.' days, which gives '.implode(', ', $groups));
	}

	// ---------------------------------------------------------------- setup page

	/**
	 * The setup page's "Check the authentik connection": who the token is, and
	 * whether the groups and the sign-up flow are there. Changes nothing.
	 *
	 * @return array{ok:bool,lines:string[]}
	 */
	public function test()
	{
		if (!$this->configured()) {
			return array('ok' => false, 'lines' => array('Set the authentik address (https://...) and token first.'));
		}
		$lines = array();
		$ok = true;
		$r = $this->api('GET', '/core/users/me/');
		if ($r['error'] !== '') {
			return array('ok' => false, 'lines' => array($r['error']));
		}
		$me = is_array($r['json']) && isset($r['json']['user']) ? $r['json']['user'] : array();
		$lines[] = 'Connected as '.(isset($me['username']) ? $me['username'] : '(unknown)').'.';
		if (!empty($me['is_superuser'])) {
			$lines[] = 'Warning: this token belongs to an authentik administrator. Use the token of svc-dolibarr-access, which can only change the groups below.';
			$ok = false;
		}
		foreach (self::allowedGroups() as $g) {
			list($pk, $fail) = $this->groupPk($g);
			$lines[] = $fail ? 'Group '.$g.': '.$fail->message : 'Group '.$g.': found.';
			$ok = $ok && !$fail;
		}
		list($pk, $fail) = $this->flowPk();
		$lines[] = $fail ? 'Invitations: '.$fail->message : 'Invitations go to the flow '.self::flowSlug().'.';
		return array('ok' => $ok && !$fail, 'lines' => $lines);
	}
}
