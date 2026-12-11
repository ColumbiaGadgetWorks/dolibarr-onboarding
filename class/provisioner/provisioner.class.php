<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

/**
 * What a provisioner reports back from grant() and revoke().
 *
 * ok: it is done (or was already so). state: present or absent afterwards,
 * invited (the person has no account yet and was sent an invitation that gives
 * the access when they sign up), or unknown. external_id: the id the outside
 * system knows the person by (authentik pk, GitHub login), when it has one.
 * retryable: a failure that may pass by itself (a timeout, a 5xx), so the
 * 15-minute job tries again; false means a person must fix something first (no
 * such user, a bad username). message: for the log and for people. link: the
 * invitation link when state is invited; it lets whoever holds it sign up, so it
 * is shown to the person granting and never written to the log.
 */
class OnboardingProvisionResult
{
	/** @var bool */
	public $ok = false;
	/** @var string present, absent, invited or unknown */
	public $state = 'unknown';
	/** @var string */
	public $external_id = '';
	/** @var bool */
	public $retryable = false;
	/** @var string */
	public $message = '';
	/** @var string */
	public $link = '';

	/**
	 * @param string $link Invitation link
	 * @param string $message What happened
	 * @return OnboardingProvisionResult
	 */
	public static function invited($link, $message)
	{
		$r = self::done('invited', '', $message);
		$r->link = (string) $link;
		return $r;
	}

	/**
	 * @param string $state present or absent
	 * @param string $externalId Outside id, if any
	 * @param string $message What happened
	 * @return OnboardingProvisionResult
	 */
	public static function done($state, $externalId = '', $message = '')
	{
		$r = new self();
		$r->ok = true;
		$r->state = $state;
		$r->external_id = (string) $externalId;
		$r->message = (string) $message;
		return $r;
	}

	/**
	 * @param string $message What went wrong
	 * @param bool $retryable Whether trying again later may work
	 * @return OnboardingProvisionResult
	 */
	public static function failed($message, $retryable = false)
	{
		$r = new self();
		$r->retryable = (bool) $retryable;
		$r->message = (string) $message;
		return $r;
	}
}

/**
 * Gives and takes away one kind of outside access: an authentik group, a GitHub
 * team, a Vaultwarden collection and so on. One class per target type, in this
 * folder; OnboardingAccess::provisioner() picks it from the target's type.
 *
 * $member is an object with rowid, email, firstname, lastname, github_username
 * and tailscale_login (OnboardingAccess::member()). $target is one entry of a
 * service's targets list, e.g. array('type' => 'authentik', 'group' => 'cgw-member').
 *
 * grant() and revoke() must be idempotent: granting what is already there, or
 * taking away what is not, succeeds.
 */
interface OnboardingProvisioner
{
	/**
	 * @return string The target type it handles, e.g. authentik
	 */
	public function type();

	/**
	 * @return bool Whether the credentials it needs are set, so it can be used
	 */
	public function configured();

	/**
	 * @param object $member The member
	 * @param array<string,mixed> $target The target
	 * @return OnboardingProvisionResult
	 */
	public function grant($member, $target);

	/**
	 * @param object $member The member
	 * @param array<string,mixed> $target The target
	 * @param string $mode pause (can be given back as it was) or remove
	 * @return OnboardingProvisionResult
	 */
	public function revoke($member, $target, $mode);

	/**
	 * @param object $member The member
	 * @param array<string,mixed> $target The target
	 * @return string present, absent or unknown
	 */
	public function check($member, $target);

	/**
	 * Everyone the outside system has in the target, to find drift.
	 *
	 * @param array<string,mixed> $target The target
	 * @return string[]|null Emails or outside ids; null when it cannot list them
	 */
	public function members($target);
}
