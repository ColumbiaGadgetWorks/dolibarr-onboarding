<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/onboarding.class.php');

/**
 * Scheduled jobs. Declared in modOnboarding, run by Dolibarr's cron module.
 */
class OnboardingCron
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $output = '';
	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Hourly: pull payments and plan statuses from Givebutter.
	 *
	 * @return int 0 if OK
	 */
	public function reconcile()
	{
		$svc = new OnboardingService($this->db);
		$this->output = $svc->givebutter()->reconcile();
		dol_include_once('/onboarding/class/tab.class.php');
		$this->output .= '; '.(new OnboardingTab($this->db, $svc))->retryUnmatched();
		if (strpos($this->output, 'failed') !== false) {
			$svc->alert('givebutter-sync', 'The hourly Givebutter sync is failing', 'The hourly sync with Givebutter said: '.$this->output."\n\nPayments still reach Dolibarr by webhook, but a missed one is not caught until this works. Check the Givebutter API key on the module setup page.");
		} elseif (getDolGlobalString('ONBOARDING_GB_API_KEY') !== '') {
			$svc->alertClear('givebutter-sync', 'The hourly Givebutter sync works again.');
		}
		dol_include_once('/onboarding/class/plaid.class.php');
		if (OnboardingPlaid::configured()) {
			$feeds = (new OnboardingPlaid($this->db, $svc))->sync();
			$this->output .= '; '.$feeds;
			if (strpos($feeds, 'failed') !== false || strpos($feeds, 'login again') !== false) {
				$svc->alert('plaid-sync', 'A bank feed needs attention', 'Reading the bank feeds said: '.$feeds."\n\nOpen Banks, Bank feeds (Plaid): Reconnect asks the bank for the login again.");
			} else {
				$svc->alertClear('plaid-sync', 'The bank feeds read cleanly again.');
			}
		}
		dol_include_once('/onboarding/class/paypal.class.php');
		if (OnboardingPaypal::configured()) {
			$pp = (new OnboardingPaypal($this->db, $svc))->sync();
			$this->output .= '; '.$pp;
			if (strpos($pp, 'failed') !== false) {
				$svc->alert('paypal-sync', 'The hourly PayPal sync is failing', 'The hourly sync with PayPal said: '.$pp."\n\nPayPal dues are not recorded until this works, and PayPal members are judged by the last data that came in.");
			} else {
				$svc->alertClear('paypal-sync', 'The hourly PayPal sync works again.');
			}
		}
		return 0;
	}

	/**
	 * Daily: reminders, lapses, cleanup, expired training registrations, and a
	 * fresh copy of the website's training catalog.
	 *
	 * @return int 0 if OK
	 */
	public function daily()
	{
		$svc = new OnboardingService($this->db);
		dol_include_once('/onboarding/class/training.class.php');
		$training = new OnboardingTraining($this->db, $svc);
		dol_include_once('/onboarding/class/purchase.class.php');
		$purchase = new OnboardingPurchase($this->db, $svc);
		dol_include_once('/onboarding/class/mailgate.class.php');
		$gate = new OnboardingMailGate($this->db);
		dol_include_once('/onboarding/class/tab.class.php');
		$tab = new OnboardingTab($this->db, $svc);
		$this->output = $svc->dues()->dunning().'; '.$svc->signup()->cleanup().'; '.$svc->copyAllToMembers().'; '.$training->expireRegistrations().'; '.$purchase->purge().'; '.$svc->fetchDocs().'; '.$gate->daily().'; '.$tab->daily();
		dol_include_once('/onboarding/class/filing.class.php');
		try {
			$this->output .= '; '.(new OnboardingFiling($this->db, $svc))->run();
			$svc->alertClear('cron-filings', 'The yearly filings step of the daily job runs cleanly again.');
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$svc->alert('cron-filings', 'The yearly filings job failed', 'The yearly filings step of "Onboarding: payment reminders, lapses and cleanup" stopped with: '.$e->getMessage()."\n\nThe treasurer is not being reminded about the tax filings until it runs cleanly.");
			return 1;
		}
		dol_include_once('/onboarding/class/reconcile.class.php');
		try {
			$this->output .= '; '.(new OnboardingReconcile($this->db, $svc))->daily();
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$svc->alert('cron-reconcile', 'Reconciling bank accounts failed', 'The reconciling step of "Onboarding: payment reminders, lapses and cleanup" stopped with: '.$e->getMessage());
			return 1;
		}
		$svc->alertClear('cron-reconcile', 'Reconciling bank accounts works again.');
		dol_include_once('/onboarding/class/venmo.class.php');
		$this->output .= '; '.(new OnboardingVenmo($this->db, $svc))->daily();
		dol_include_once('/onboarding/class/security.class.php');
		try {
			$sec = new OnboardingSecurity($this->db, $svc);
			$this->output .= '; '.$sec->run().'; '.$sec->purge().'; '.$sec->review().'; '.$sec->issues();
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$svc->alert('cron-security', 'Removing logins and old bank data failed', 'The security step of "Onboarding: payment reminders, lapses and cleanup" stopped with: '.$e->getMessage()."\n\nLogins of people whose role ended are not being disabled until it runs cleanly.");
			return 1;
		}
		$svc->alertClear('cron-security', 'Removing logins and old bank data works again.');
		// Keys Dolibarr holds that are due to be rotated (only while access requests are on).
		dol_include_once('/onboarding/class/keys.class.php');
		$this->output .= '; '.OnboardingKeys::remind($this->db, $svc);
		// Access requests: warn and pause lapsed members, resume renewed ones, auto and role
		// services (class/accessreconcile.class.php). A dry run until turned on in setup.
		dol_include_once('/onboarding/class/accessreconcile.class.php');
		try {
			$this->output .= '; '.(new OnboardingAccessReconcile($this->db, $svc))->run();
			$svc->alertClear('cron-access', 'The nightly access check runs cleanly again.');
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$svc->alert('cron-access', 'The nightly access check failed', 'The access step of "Onboarding: payment reminders, lapses and cleanup" stopped with: '.$e->getMessage()."\n\nNobody is being warned, paused or resumed until it runs cleanly.");
			return 1;
		}
		// Free classes: put back calendar events someone changed by hand.
		dol_include_once('/onboarding/class/freeclass.class.php');
		try {
			$this->output .= '; '.(new OnboardingFreeClass($this->db))->checkCalendar();
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			return 1;
		}
		return 0;
	}

	/**
	 * Every 15 minutes: training bookings (holds, the trainer's confirmation,
	 * reminders, the questions after a session, group classes) and the check
	 * that the website has the current catalog.
	 *
	 * @return int 0 if OK
	 */
	public function bookings()
	{
		dol_include_once('/onboarding/class/booking.class.php');
		$booking = new OnboardingBooking($this->db);
		try {
			$this->output = $booking->run();
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$booking->svc->alert('cron-bookings', 'The training booking job failed', 'The scheduled job "Onboarding: training bookings" stopped with: '.$e->getMessage()."\n\nReminders and confirmations are not going out until it runs cleanly. See Home, Admin tools, Scheduled jobs.");
			return 1;
		}
		$booking->svc->alertClear('cron-bookings', 'The training booking job runs cleanly again.');
		// Member votes share this job, so updating the module needs no new scheduled job.
		dol_include_once('/onboarding/class/vote.class.php');
		try {
			$vote = new OnboardingVote($this->db);
			$done = $vote->runJob();
			$this->output .= $done !== '' ? ($this->output !== '' ? '; ' : '').$done : '';
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$booking->svc->alert('cron-votes', 'The member vote job failed', 'The member vote steps in the scheduled job "Onboarding: training bookings" stopped with: '.$e->getMessage()."\n\nVote reminders, ballots and the count are not going out until it runs cleanly.");
			return 1;
		}
		$booking->svc->alertClear('cron-votes', 'The member vote job runs cleanly again.');
		// Free classes share this job too: reminders, class lists, classes that are over.
		dol_include_once('/onboarding/class/freeclass.class.php');
		try {
			$this->output .= '; '.(new OnboardingFreeClass($this->db))->run();
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$booking->svc->alert('cron-freeclasses', 'The free class job failed', 'The free class steps in the scheduled job "Onboarding: training bookings" stopped with: '.$e->getMessage()."\n\nClass reminders and class lists are not going out until it runs cleanly.");
			return 1;
		}
		$booking->svc->alertClear('cron-freeclasses', 'The free class job runs cleanly again.');
		// Access grants that failed (authentik down, say) are tried again.
		dol_include_once('/onboarding/class/accessreconcile.class.php');
		if (OnboardingAccess::enabled()) {
			try {
				$this->output .= '; '.(new OnboardingAccessReconcile($this->db, $booking->svc))->retry();
			} catch (Throwable $e) {
				dol_syslog('Onboarding: access retries failed: '.$e->getMessage(), LOG_WARNING);
			}
		}
		// Discord questions settled some other way (an email link, a page in Dolibarr) lose their buttons.
		dol_include_once('/onboarding/class/discord.class.php');
		if (OnboardingDiscord::on()) {
			try {
				$this->output .= '; '.(new OnboardingDiscord($this->db, $booking->svc))->sweep();
			} catch (Throwable $e) {
				dol_syslog('Onboarding: Discord sweep failed: '.$e->getMessage(), LOG_WARNING);
			}
		}
		return 0;
	}

	/**
	 * Daily: reminders and escalations for project tasks with a deadline set.
	 *
	 * @return int 0 if OK
	 */
	public function deadlines()
	{
		dol_include_once('/onboarding/class/deadline.class.php');
		$deadlines = new OnboardingDeadlines($this->db);
		$this->output = $deadlines->run();
		return 0;
	}
}
