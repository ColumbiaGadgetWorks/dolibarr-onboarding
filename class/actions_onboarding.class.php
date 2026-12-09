<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Hooks. "mail": every email Dolibarr sends passes through sendMail first, where
 * email approval may hold it (see mailgate.class.php). "main": the site's own
 * address opens the CGW home page when that is the landing page (updateSession).
 */

/**
 * Hook handler, found by Dolibarr by its name.
 */
class ActionsOnboarding
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var array */
	public $results = array();
	/** @var string */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Before an email is sent. Returning 1 tells Dolibarr it was taken care of
	 * (held for approval), so it is not sent now.
	 *
	 * @param array $parameters Hook parameters
	 * @param CMailFile $object The email
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0 send it, 1 held, -1 error
	 */
	public function sendMail($parameters, &$object, &$action, $hookmanager)
	{
		if (!isModEnabled('onboarding') || !is_object($object)) {
			return 0;
		}
		dol_include_once('/onboarding/class/mailgate.class.php');
		if (!getDolGlobalString('ONBOARDING_MAILGATE_APPROVER') || OnboardingMailGate::$passing) {
			return 0;
		}
		$gate = new OnboardingMailGate($this->db);
		$r = $gate->intercept($object);
		if ($r < 0) {
			$this->error = 'This email could not be held for approval, so it was not sent.';
			$this->errors[] = $this->error;
		}
		return $r;
	}

	/**
	 * Every page of a logged-in session, before anything is drawn. Dolibarr only
	 * sends people to the landing page when they log in, so the site's own address
	 * (/, i.e. index.php with nothing after it) opened later would show Dolibarr's
	 * home page. When the CGW home page is this person's landing page, send them
	 * there instead. The Home top menu (index.php?mainmenu=home) still opens
	 * Dolibarr's own.
	 *
	 * @param array $parameters Hook parameters
	 * @param User $object The user
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0
	 */
	public function updateSession($parameters, &$object, &$action, $hookmanager)
	{
		if (!isModEnabled('onboarding') || !empty($_GET) || !empty($_POST) || (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET')) {
			return 0;
		}
		if (!isset($_SERVER['PHP_SELF']) || $_SERVER['PHP_SELF'] !== DOL_URL_ROOT.'/index.php') {
			return 0;
		}
		dol_include_once('/onboarding/class/home.class.php');
		$landing = (is_object($object) && !empty($object->conf->MAIN_LANDING_PAGE)) ? (string) $object->conf->MAIN_LANDING_PAGE : getDolGlobalString('MAIN_LANDING_PAGE');
		if ($landing !== OnboardingHome::LANDING) {
			return 0;
		}
		header('Location: '.dol_buildpath(OnboardingHome::LANDING, 1));
		exit;
	}
}
