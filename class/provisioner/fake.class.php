<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/provisioner/provisioner.class.php');
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

/**
 * Sandbox only: a pretend outside system for the access tests. It keeps who is
 * in which group in the constant ONBOARDING_ACCESS_FAKE (JSON: group => email =>
 * state). Only works in the sandbox (ONBOARDING_SANDBOX=1), never in a real
 * Dolibarr.
 *
 * Targets: array('type' => 'fake', 'group' => 'name'). Add 'fail' => 'retryable'
 * or 'permanent' to make every call fail that way.
 */
class OnboardingProvisionerFake implements OnboardingProvisioner
{
	const STATE = 'ONBOARDING_ACCESS_FAKE';

	/** @var DoliDB */
	private $db;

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
		return 'fake';
	}

	/** @return bool */
	public function configured()
	{
		return getenv('ONBOARDING_SANDBOX') === '1';
	}

	/**
	 * @return array<string,array<string,string>> group => email => present|paused
	 */
	public function state()
	{
		$s = json_decode(getDolGlobalString(self::STATE), true);
		return is_array($s) ? $s : array();
	}

	/**
	 * @param array<string,array<string,string>> $s State
	 * @return void
	 */
	private function save($s)
	{
		global $conf;
		dolibarr_set_const($this->db, self::STATE, json_encode($s), 'chaine', 0, 'Sandbox only: the fake access provisioner', $conf->entity);
	}

	/**
	 * @param array<string,mixed> $target Target
	 * @return OnboardingProvisionResult|null A failure when the target asks for one or the fake cannot run
	 */
	private function refuse($target)
	{
		if (!$this->configured()) {
			return OnboardingProvisionResult::failed('The fake provisioner only works in the sandbox.');
		}
		$fail = isset($target['fail']) ? (string) $target['fail'] : '';
		if ($fail === 'retryable') {
			return OnboardingProvisionResult::failed('Fake: try again later', true);
		}
		if ($fail === 'permanent') {
			return OnboardingProvisionResult::failed('Fake: no such user');
		}
		return null;
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return OnboardingProvisionResult
	 */
	public function grant($member, $target)
	{
		if ($r = $this->refuse($target)) {
			return $r;
		}
		$s = $this->state();
		$g = (string) $target['group'];
		$was = isset($s[$g][$member->email]) ? $s[$g][$member->email] : '';
		$s[$g][$member->email] = 'present';
		$this->save($s);
		return OnboardingProvisionResult::done('present', 'fake-'.((int) $member->rowid), $was === 'present' ? 'already in '.$g : 'added to '.$g);
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @param string $mode pause or remove
	 * @return OnboardingProvisionResult
	 */
	public function revoke($member, $target, $mode)
	{
		if ($r = $this->refuse($target)) {
			return $r;
		}
		$s = $this->state();
		$g = (string) $target['group'];
		$was = isset($s[$g][$member->email]) ? $s[$g][$member->email] : '';
		unset($s[$g][$member->email]);
		if ($mode == 'pause') {
			$s[$g][$member->email] = 'paused';
		}
		$this->save($s);
		return OnboardingProvisionResult::done('absent', 'fake-'.((int) $member->rowid), ($was === 'present' ? ($mode == 'pause' ? 'paused in ' : 'removed from ') : 'was not in ').$g);
	}

	/**
	 * @param object $member Member
	 * @param array<string,mixed> $target Target
	 * @return string
	 */
	public function check($member, $target)
	{
		if (!$this->configured()) {
			return 'unknown';
		}
		$s = $this->state();
		$g = (string) $target['group'];
		return isset($s[$g][$member->email]) && $s[$g][$member->email] === 'present' ? 'present' : 'absent';
	}

	/**
	 * @param array<string,mixed> $target Target
	 * @return string[]|null
	 */
	public function members($target)
	{
		if (!$this->configured()) {
			return null;
		}
		$s = $this->state();
		$g = (string) $target['group'];
		$out = array();
		foreach (isset($s[$g]) ? $s[$g] : array() as $email => $state) {
			if ($state === 'present') {
				$out[] = $email;
			}
		}
		return $out;
	}
}
