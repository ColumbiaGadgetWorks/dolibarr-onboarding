<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/onboarding.class.php');
dol_include_once('/onboarding/class/sql.class.php');

/**
 * The member tab: prepaid credit for sodas, water and materials at the shop.
 *
 * A member taps an NFC tag (or scans its QR code) with their phone. The tag holds
 * a link such as https://tab.columbiagadgetworks.org/p/soda, served by the website
 * Worker, which asks this class through public/api.php. Nothing is installed on
 * the phone: the browser keeps a long random token in a cookie, and only its
 * SHA-256 is kept here, in onboarding_tab_device.
 *
 * Setting a browser up: the member types the email on their member card. If it is
 * an active member's, a six-digit code is emailed; the browser holds a ticket that
 * the code goes with. Every answer is the same whether or not the email was known.
 *
 * Money: an append-only ledger (onboarding_tab). A balance is the sum of the
 * member's rows: the starting credit, Givebutter top-ups (their own campaign),
 * purchases, undone purchases and staff adjustments. What is for sale is every
 * product tagged "Member tab" (Products, Tags) that is on sale; the tag's link
 * uses the product's ref in lower case. With a warehouse set, each purchase takes
 * the product out of stock there and an undo puts it back.
 */
class OnboardingTab
{
	const KINDS = array('welcome' => 'Starting credit', 'topup' => 'Added funds', 'buy' => 'Bought', 'undo' => 'Undone', 'adjust' => 'Adjustment');
	/** A code works this long. */
	const CODE_MINUTES = 15;
	/** Wrong codes allowed before a code stops working. */
	const CODE_TRIES = 5;
	/** Codes emailed to one member per hour. */
	const CODES_PER_HOUR = 5;
	/** A purchase can be undone from the phone this long. */
	const UNDO_SECONDS = 120;
	const MAX_QTY = 20;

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

	// ---------------------------------------------------------------- settings

	/**
	 * @return float Credit every active member starts with; 0 for none
	 */
	public static function welcomeAmount()
	{
		$v = getDolGlobalString('ONBOARDING_TAB_WELCOME', '5');
		return is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : 0.0;
	}

	/**
	 * @return float How far below zero a balance may go
	 */
	public static function overdraft()
	{
		$v = getDolGlobalString('ONBOARDING_TAB_OVERDRAFT', '0');
		return is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : 0.0;
	}

	/**
	 * @return string Label of the product tag that puts a product on the tab
	 */
	public static function tagLabel()
	{
		return getDolGlobalString('ONBOARDING_TAB_TAG', 'Member tab');
	}

	/**
	 * @param string $campaign Campaign code on a Givebutter transaction
	 * @return bool It is the tab's top-up campaign
	 */
	public static function isTabCampaign($campaign)
	{
		$want = getDolGlobalString('ONBOARDING_TAB_CAMPAIGN_CODE');
		return $want !== '' && strcasecmp(trim((string) $campaign), $want) == 0;
	}

	/**
	 * @param float|string $n Amount
	 * @return string For example $12.50
	 */
	public static function money($n)
	{
		$n = round((float) $n, 2);
		return ($n < 0 ? '-' : '').'$'.number_format(abs($n), 2);
	}

	// ---------------------------------------------------------------- members

	/**
	 * @param string $where SQL condition on table a (adherent), already escaped
	 * @return object|null rowid, firstname, lastname, email, statut
	 */
	private function memberWhere($where)
	{
		$res = $this->db->query("SELECT a.rowid, a.firstname, a.lastname, a.email, a.statut FROM ".$this->db->prefix()."adherent AS a WHERE ".$where." AND a.entity IN (".getEntity('adherent').") ORDER BY (a.statut = 1) DESC, a.rowid DESC LIMIT 1");
		return $res ? ($this->db->fetch_object($res) ?: null) : null;
	}

	/**
	 * @param string $email Email on a member card
	 * @return object|null The active member with it, else the newest
	 */
	public function memberByEmail($email)
	{
		$email = OnboardingService::cleanEmail($email);
		if ($email === '' || !isValidEmail($email)) {
			return null;
		}
		return $this->memberWhere("LOWER(a.email) = '".$this->db->escape($email)."'");
	}

	/**
	 * @param int $id Member id
	 * @return object|null
	 */
	public function memberById($id)
	{
		return $this->memberWhere('a.rowid = '.((int) $id));
	}

	/**
	 * @param int $memberId Member
	 * @return float Balance
	 */
	public function balance($memberId)
	{
		global $conf;
		$res = $this->db->query("SELECT SUM(amount) AS s FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND fk_adherent = ".((int) $memberId));
		$o = $res ? $this->db->fetch_object($res) : null;
		return round($o && $o->s !== null ? (float) $o->s : 0, 2);
	}

	/**
	 * @param string $nonce Nonce
	 * @return object|null The row with it
	 */
	private function rowByNonce($nonce)
	{
		global $conf;
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND nonce = '".$this->db->escape($nonce)."'");
		return $res ? ($this->db->fetch_object($res) ?: null) : null;
	}

	/**
	 * @param array<string,mixed> $fields Row
	 * @return int New rowid, 0 if refused (a nonce or transaction seen before)
	 */
	private function post($fields)
	{
		global $conf;
		$fields['entity'] = (int) $conf->entity;
		if (!isset($fields['datec'])) {
			$fields['datec'] = $this->db->idate(OnboardingService::now());
		}
		return OnboardingSql::insert($this->db, 'onboarding_tab', $fields);
	}

	/**
	 * Give one active member the starting credit, once.
	 *
	 * @param int $memberId Member
	 * @return bool Given now
	 */
	public function grantWelcome($memberId)
	{
		$amount = self::welcomeAmount();
		if ($amount <= 0 || $memberId <= 0 || $this->rowByNonce('welcome:'.((int) $memberId))) {
			return false;
		}
		return $this->post(array(
			'fk_adherent' => (int) $memberId,
			'amount' => $amount,
			'kind' => 'welcome',
			'label' => 'Starting credit',
			'nonce' => 'welcome:'.((int) $memberId),
		)) > 0;
	}

	/**
	 * Give every active member who has not had it the starting credit. Run when
	 * the module is turned on and by the daily job, so new members get it too.
	 *
	 * @return string What was done
	 */
	public function grantWelcomeAll()
	{
		global $conf;
		$amount = self::welcomeAmount();
		if ($amount <= 0) {
			return 'tab: no starting credit set';
		}
		$had = array();
		$res = $this->db->query("SELECT fk_adherent FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND kind = 'welcome'");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$had[(int) $o->fk_adherent] = true;
		}
		$ids = array();
		$res = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."adherent WHERE statut = 1 AND entity IN (".getEntity('adherent').")");
		while ($res && ($o = $this->db->fetch_object($res))) {
			if (empty($had[(int) $o->rowid])) {
				$ids[] = (int) $o->rowid;
			}
		}
		$n = 0;
		foreach ($ids as $id) {
			if ($this->grantWelcome($id)) {
				$n++;
			}
		}
		return 'tab: starting credit of '.self::money($amount).' given to '.$n.' member'.($n == 1 ? '' : 's');
	}

	// ---------------------------------------------------------------- products

	/**
	 * Create the product tag that puts products on the tab, if it is missing.
	 *
	 * @return string What was done
	 */
	public function installTag()
	{
		if (!isModEnabled('categorie') || !isModEnabled('product')) {
			return 'Turn on the Products and Tags/Categories modules for the member tab.';
		}
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$cat = new Categorie($this->db);
		if ($cat->fetch(0, self::tagLabel(), Categorie::TYPE_PRODUCT) > 0) {
			return 'The product tag '.self::tagLabel().' is there.';
		}
		$cat = new Categorie($this->db);
		$cat->label = self::tagLabel();
		$cat->type = Categorie::TYPE_PRODUCT;
		$cat->fk_parent = 0;
		$cat->description = 'Products members buy with their tab by tapping a tag. The link on the tag is the product ref in lower case: tab address/p/<ref>.';
		$cat->visible = 0;
		if ($cat->create($this->svc->actor()) <= 0) {
			dol_syslog('Onboarding: could not create the member tab product tag: '.$cat->error, LOG_ERR);
			return 'The product tag '.self::tagLabel().' could not be created.';
		}
		return 'Created the product tag '.self::tagLabel().'.';
	}

	/**
	 * @return array<int,array{id:int,ref:string,slug:string,label:string,price:float}> What is for sale on the tab
	 */
	public function products()
	{
		if (!isModEnabled('product') || !isModEnabled('categorie')) {
			return array();
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT pr.rowid, pr.ref, pr.label, pr.price_ttc FROM ".$p."product AS pr"
			." INNER JOIN ".$p."categorie_product AS cp ON cp.fk_product = pr.rowid"
			." INNER JOIN ".$p."categorie AS c ON c.rowid = cp.fk_categorie"
			." WHERE c.type = 0 AND c.label = '".$this->db->escape(self::tagLabel())."' AND c.entity IN (".getEntity('category').")"
			." AND pr.entity IN (".getEntity('product').") AND pr.tosell = 1 ORDER BY pr.label");
		$out = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = array('id' => (int) $o->rowid, 'ref' => (string) $o->ref, 'slug' => strtolower((string) $o->ref), 'label' => (string) $o->label, 'price' => round((float) $o->price_ttc, 2));
		}
		return $out;
	}

	/**
	 * @param string $slug From the tag's link, e.g. soda
	 * @return array{id:int,ref:string,slug:string,label:string,price:float}|null
	 */
	public function product($slug)
	{
		$slug = strtolower(trim((string) $slug));
		if ($slug === '') {
			return null;
		}
		foreach ($this->products() as $pr) {
			if ($pr['slug'] === $slug) {
				return $pr;
			}
		}
		return null;
	}

	/**
	 * @return int Warehouse purchases come out of; 0 for no stock tracking
	 */
	public function warehouse()
	{
		$v = trim(getDolGlobalString('ONBOARDING_TAB_WAREHOUSE'));
		if ($v === '' || !isModEnabled('stock')) {
			return 0;
		}
		if (ctype_digit($v)) {
			return (int) $v;
		}
		$res = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."entrepot WHERE ref = '".$this->db->escape($v)."' AND entity IN (".getEntity('stock').") LIMIT 1");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * Move stock for a purchase or an undo. A failure is logged, never fatal: the
	 * money is already right, and stock is counted by hand now and then anyway.
	 *
	 * @param int $productId Product
	 * @param float $qty Quantity
	 * @param bool $out True: out of stock (bought); false: back in (undone)
	 * @param string $label Movement label
	 * @return void
	 */
	private function moveStock($productId, $qty, $out, $label)
	{
		$wh = $this->warehouse();
		if ($wh <= 0 || $productId <= 0 || $qty <= 0) {
			return;
		}
		try {
			require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
			$m = new MouvementStock($this->db);
			$actor = $this->svc->actor();
			$r = $out ? $m->livraison($actor, $productId, $wh, $qty, 0, $label) : $m->reception($actor, $productId, $wh, $qty, 0, $label);
			if ($r < 0) {
				dol_syslog('Onboarding: member tab stock movement failed: '.$m->error, LOG_WARNING);
			}
		} catch (Throwable $e) {
			dol_syslog('Onboarding: member tab stock movement failed: '.$e->getMessage(), LOG_WARNING);
		}
	}

	// ---------------------------------------------------------------- setting up a browser

	/**
	 * Email a code to an active member. The answer is the same for any email: a
	 * ticket to send back with the code. An unknown email's ticket matches nothing.
	 *
	 * @param string $email Typed email
	 * @param string $ip The browser's address, for the record
	 * @return array<string,mixed>
	 */
	public function requestCode($email, $ip = '')
	{
		global $conf;
		$ticket = bin2hex(random_bytes(24));
		$out = array('ok' => true, 'ticket' => $ticket);
		$m = $this->memberByEmail($email);
		if (!$m || (int) $m->statut != 1) {
			return $out;
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT COUNT(*) AS n FROM ".$p."onboarding_tab_code WHERE fk_adherent = ".((int) $m->rowid)." AND datec >= '".$this->db->idate(OnboardingService::now() - 3600)."'");
		$o = $res ? $this->db->fetch_object($res) : null;
		if ($o && (int) $o->n >= self::CODES_PER_HOUR) {
			return $out;
		}
		$code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
		$id = OnboardingSql::insert($this->db, 'onboarding_tab_code', array(
			'entity' => (int) $conf->entity,
			'fk_adherent' => (int) $m->rowid,
			'ticket_hash' => hash('sha256', $ticket),
			'code_hash' => hash('sha256', $ticket.':'.$code),
			'ip' => dol_trunc((string) $ip, 64, 'right', 'UTF-8', 1),
			'datec' => $this->db->idate(OnboardingService::now()),
		));
		if ($id) {
			$org = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'the makerspace');
			$this->svc->mail(
				(string) $m->email,
				'Member tab code: '.$code,
				"Hi ".$m->firstname.",\n\nYour code to set up the member tab on your phone is:\n\n    ".$code."\n\nType it on the page that asked for it. It works for ".self::CODE_MINUTES." minutes.\n\nIf you did not ask for this, ignore this email: nobody can use your tab without the code.\n\n".$org
			);
		}
		return $out;
	}

	/**
	 * Check a code. Right: the browser gets a token for its cookie and is known
	 * from now on. Every failure gives the same answer.
	 *
	 * @param string $ticket From requestCode
	 * @param string $code Six digits from the email
	 * @param string $label What the browser is, e.g. iPhone Safari
	 * @return array<string,mixed>
	 */
	public function verifyCode($ticket, $code, $label = '')
	{
		global $conf;
		$fail = array('ok' => false, 'error' => 'code', 'http' => 400);
		$ticket = (string) $ticket;
		$code = preg_replace('/\D/', '', (string) $code);
		if (!preg_match('/^[0-9a-f]{48}$/', $ticket) || strlen($code) != 6) {
			return $fail;
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT * FROM ".$p."onboarding_tab_code WHERE ticket_hash = '".$this->db->escape(hash('sha256', $ticket))."' AND entity = ".((int) $conf->entity));
		$row = $res ? $this->db->fetch_object($res) : null;
		if (!$row || (int) $row->used || (int) $row->attempts >= self::CODE_TRIES || $this->db->jdate($row->datec) < OnboardingService::now() - self::CODE_MINUTES * 60) {
			return $fail;
		}
		// Count the try first, so two at once cannot both get extra guesses.
		$res = $this->db->query("UPDATE ".$p."onboarding_tab_code SET attempts = attempts + 1 WHERE rowid = ".((int) $row->rowid)." AND attempts < ".self::CODE_TRIES." AND used = 0");
		if (!$res || $this->db->affected_rows($res) != 1) {
			return $fail;
		}
		if (!hash_equals((string) $row->code_hash, hash('sha256', $ticket.':'.$code))) {
			return $fail;
		}
		$res = $this->db->query("UPDATE ".$p."onboarding_tab_code SET used = 1 WHERE rowid = ".((int) $row->rowid)." AND used = 0");
		if (!$res || $this->db->affected_rows($res) != 1) {
			return $fail;
		}
		$m = $this->memberById((int) $row->fk_adherent);
		if (!$m || (int) $m->statut != 1) {
			return $fail;
		}
		$token = bin2hex(random_bytes(32));
		$now = $this->db->idate(OnboardingService::now());
		$id = OnboardingSql::insert($this->db, 'onboarding_tab_device', array(
			'entity' => (int) $conf->entity,
			'fk_adherent' => (int) $m->rowid,
			'token_hash' => hash('sha256', $token),
			'label' => dol_trunc(trim((string) $label) !== '' ? trim((string) $label) : 'Phone', 100, 'right', 'UTF-8', 1),
			'datec' => $now,
			'date_last' => $now,
		));
		if (!$id) {
			return array('ok' => false, 'error' => 'unavailable', 'http' => 500);
		}
		$this->grantWelcome((int) $m->rowid);
		return array('ok' => true, 'token' => $token, 'firstname' => (string) $m->firstname);
	}

	/**
	 * @param string $token From the browser's cookie
	 * @return object|null Device row with the member's firstname, lastname, email and statut
	 */
	private function device($token)
	{
		global $conf;
		$token = (string) $token;
		if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
			return null;
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT d.rowid, d.fk_adherent, d.label, d.date_last, a.firstname, a.lastname, a.email, a.statut FROM ".$p."onboarding_tab_device AS d"
			." INNER JOIN ".$p."adherent AS a ON a.rowid = d.fk_adherent"
			." WHERE d.token_hash = '".$this->db->escape(hash('sha256', $token))."' AND d.revoked = 0 AND d.entity = ".((int) $conf->entity));
		$d = $res ? $this->db->fetch_object($res) : null;
		if (!$d) {
			return null;
		}
		$now = OnboardingService::now();
		if (!$d->date_last || $this->db->jdate($d->date_last) < $now - 3600) {
			$this->db->query("UPDATE ".$p."onboarding_tab_device SET date_last = '".$this->db->idate($now)."' WHERE rowid = ".((int) $d->rowid));
		}
		return $d;
	}

	// ---------------------------------------------------------------- the pages

	/**
	 * What a tab page shows: the member's first name and balance, a product when
	 * asked for, the latest entries and the browsers set up for the tab.
	 *
	 * @param string $token Cookie token
	 * @param string $slug Product, or empty
	 * @return array<string,mixed>
	 */
	public function state($token, $slug = '')
	{
		global $conf;
		$d = $this->device($token);
		if (!$d) {
			return array('ok' => false, 'error' => 'device', 'http' => 403);
		}
		$memberId = (int) $d->fk_adherent;
		if ((int) $d->statut == 1) {
			$this->grantWelcome($memberId);
		}
		$out = array(
			'ok' => true,
			'firstname' => (string) $d->firstname,
			'active' => (int) $d->statut == 1,
			'balance' => $this->balance($memberId),
			'overdraft' => self::overdraft(),
			'topup_url' => getDolGlobalString('ONBOARDING_TAB_TOPUP_URL'),
			'email' => (string) $d->email,
		);
		if ($slug !== '') {
			$pr = $this->product($slug);
			$out['product'] = $pr ? array('slug' => $pr['slug'], 'label' => $pr['label'], 'price' => $pr['price']) : null;
		}
		$p = $this->db->prefix();
		$now = OnboardingService::now();
		$history = array();
		$res = $this->db->query("SELECT t.rowid, t.kind, t.label, t.amount, t.datec, u.rowid AS undone FROM ".$p."onboarding_tab AS t"
			." LEFT JOIN ".$p."onboarding_tab AS u ON u.fk_undo = t.rowid AND u.entity = t.entity"
			." WHERE t.entity = ".((int) $conf->entity)." AND t.fk_adherent = ".$memberId." ORDER BY t.rowid DESC LIMIT 15");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$at = $this->db->jdate($o->datec);
			$history[] = array(
				'id' => (int) $o->rowid,
				'kind' => (string) $o->kind,
				'label' => (string) $o->label,
				'amount' => round((float) $o->amount, 2),
				'at' => gmdate('Y-m-d\TH:i:s\Z', $at),
				'undone' => !empty($o->undone),
				'undoable' => $o->kind == 'buy' && empty($o->undone) && $at >= $now - self::UNDO_SECONDS,
			);
		}
		$out['history'] = $history;
		$devices = array();
		$res = $this->db->query("SELECT rowid, label, datec, date_last FROM ".$p."onboarding_tab_device WHERE entity = ".((int) $conf->entity)." AND fk_adherent = ".$memberId." AND revoked = 0 ORDER BY rowid");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$devices[] = array('id' => (int) $o->rowid, 'label' => (string) $o->label, 'since' => gmdate('Y-m-d', $this->db->jdate($o->datec)), 'this' => (int) $o->rowid == (int) $d->rowid);
		}
		$out['devices'] = $devices;
		return $out;
	}

	/**
	 * Buy a product with the tab. The same nonce sent again (a double tap, a
	 * reload) answers with the first purchase instead of buying twice.
	 *
	 * @param string $token Cookie token
	 * @param string $slug Product
	 * @param string $nonce Id the buy page made when it was shown
	 * @param int $qty How many
	 * @return array<string,mixed>
	 */
	public function buy($token, $slug, $nonce, $qty = 1)
	{
		$d = $this->device($token);
		if (!$d) {
			return array('ok' => false, 'error' => 'device', 'http' => 403);
		}
		$memberId = (int) $d->fk_adherent;
		$nonce = (string) $nonce;
		$qty = (int) $qty;
		if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $nonce) || $qty < 1 || $qty > self::MAX_QTY) {
			return array('ok' => false, 'error' => 'invalid', 'http' => 400);
		}
		$seen = $this->rowByNonce('buy:'.$nonce);
		if ($seen) {
			if ((int) $seen->fk_adherent != $memberId) {
				return array('ok' => false, 'error' => 'invalid', 'http' => 400);
			}
			return array('ok' => true, 'id' => (int) $seen->rowid, 'repeat' => true, 'label' => (string) $seen->label, 'amount' => round(-(float) $seen->amount, 2), 'balance' => $this->balance($memberId));
		}
		if ((int) $d->statut != 1) {
			return array('ok' => false, 'error' => 'inactive', 'http' => 403);
		}
		$pr = $this->product($slug);
		if (!$pr) {
			return array('ok' => false, 'error' => 'product', 'http' => 404);
		}
		$total = round($pr['price'] * $qty, 2);
		$label = $pr['label'].($qty > 1 ? ' x '.$qty : '');

		$this->db->begin();
		// One purchase at a time per member, so two taps cannot both spend the last dollar.
		$this->db->query("SELECT rowid FROM ".$this->db->prefix()."adherent WHERE rowid = ".$memberId." FOR UPDATE");
		$balance = $this->balance($memberId);
		if ($balance - $total < -self::overdraft() - 0.005) {
			$this->db->rollback();
			return array('ok' => false, 'error' => 'funds', 'balance' => $balance, 'price' => $total, 'http' => 402);
		}
		$id = $this->post(array(
			'fk_adherent' => $memberId,
			'amount' => -$total,
			'kind' => 'buy',
			'fk_product' => $pr['id'],
			'qty' => (float) $qty,
			'label' => $label,
			'nonce' => 'buy:'.$nonce,
			'fk_device' => (int) $d->rowid,
		));
		if (!$id) {
			$this->db->rollback();
			$seen = $this->rowByNonce('buy:'.$nonce);
			if ($seen && (int) $seen->fk_adherent == $memberId) {
				return array('ok' => true, 'id' => (int) $seen->rowid, 'repeat' => true, 'label' => (string) $seen->label, 'amount' => round(-(float) $seen->amount, 2), 'balance' => $this->balance($memberId));
			}
			return array('ok' => false, 'error' => 'unavailable', 'http' => 500);
		}
		$this->db->commit();
		$this->moveStock($pr['id'], $qty, true, 'Member tab: '.trim($d->firstname.' '.$d->lastname));
		return array('ok' => true, 'id' => $id, 'label' => $label, 'amount' => $total, 'balance' => round($balance - $total, 2));
	}

	/**
	 * Take back a purchase made from this member's tab in the last two minutes.
	 * Sent twice, it is undone once.
	 *
	 * @param string $token Cookie token
	 * @param int $id The purchase
	 * @return array<string,mixed>
	 */
	public function undo($token, $id)
	{
		global $conf;
		$d = $this->device($token);
		if (!$d) {
			return array('ok' => false, 'error' => 'device', 'http' => 403);
		}
		$memberId = (int) $d->fk_adherent;
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_tab WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity)." AND fk_adherent = ".$memberId." AND kind = 'buy'");
		$row = $res ? $this->db->fetch_object($res) : null;
		if (!$row) {
			return array('ok' => false, 'error' => 'notfound', 'http' => 404);
		}
		if ($this->rowByNonce('undo:'.((int) $row->rowid))) {
			return array('ok' => true, 'repeat' => true, 'balance' => $this->balance($memberId));
		}
		if ($this->db->jdate($row->datec) < OnboardingService::now() - self::UNDO_SECONDS) {
			return array('ok' => false, 'error' => 'late', 'http' => 409);
		}
		$new = $this->post(array(
			'fk_adherent' => $memberId,
			'amount' => -(float) $row->amount,
			'kind' => 'undo',
			'fk_product' => $row->fk_product ? (int) $row->fk_product : null,
			'qty' => $row->qty !== null ? (float) $row->qty : null,
			'label' => dol_trunc('Undone: '.$row->label, 255, 'right', 'UTF-8', 1),
			'nonce' => 'undo:'.((int) $row->rowid),
			'fk_undo' => (int) $row->rowid,
			'fk_device' => (int) $d->rowid,
		));
		if ($new) {
			$this->moveStock((int) $row->fk_product, (float) $row->qty, false, 'Member tab undo: '.trim($d->firstname.' '.$d->lastname));
		}
		return array('ok' => true, 'balance' => $this->balance($memberId));
	}

	/**
	 * Stop a browser working: this one, or another of the same member's.
	 *
	 * @param string $token Cookie token
	 * @param int $deviceId Another device of the member's; 0 for this one
	 * @return array<string,mixed>
	 */
	public function forget($token, $deviceId = 0)
	{
		$d = $this->device($token);
		if (!$d) {
			return array('ok' => true);
		}
		$target = $deviceId > 0 ? (int) $deviceId : (int) $d->rowid;
		$this->db->query("UPDATE ".$this->db->prefix()."onboarding_tab_device SET revoked = 1 WHERE rowid = ".$target." AND fk_adherent = ".((int) $d->fk_adherent));
		return array('ok' => true);
	}

	// ---------------------------------------------------------------- Givebutter top-ups

	/**
	 * A payment to the tab's Givebutter campaign: credit to the member with the
	 * payer's email, or kept for staff to assign under Member tabs.
	 *
	 * @param array<string,mixed> $t Givebutter transaction
	 * @return string What was done; "applied..." when credited
	 */
	public function topup($t)
	{
		global $conf;
		$txid = isset($t['id']) ? (string) $t['id'] : '';
		if ($txid === '') {
			return 'ignored: no id';
		}
		$res = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND gb_transaction_id = '".$this->db->escape($txid)."'");
		if ($res && $this->db->fetch_object($res)) {
			return 'duplicate';
		}
		// The gift itself, not a fee the payer chose to cover.
		$amount = isset($t['donated']) && is_numeric($t['donated']) && (float) $t['donated'] > 0 ? (float) $t['donated'] : (float) (isset($t['amount']) ? $t['amount'] : 0);
		$amount = round($amount, 2);
		if ($amount <= 0) {
			return 'ignored: no amount';
		}
		$email = OnboardingService::cleanEmail(isset($t['email']) ? $t['email'] : '');
		$m = $this->memberByEmail($email);
		$when = !empty($t['transacted_at']) ? strtotime((string) $t['transacted_at']) : 0;
		$id = $this->post(array(
			'fk_adherent' => $m ? (int) $m->rowid : 0,
			'amount' => $amount,
			'kind' => 'topup',
			'label' => 'Added funds (Givebutter)',
			'gb_transaction_id' => $txid,
			'email' => dol_trunc($email, 255, 'right', 'UTF-8', 1),
			'note' => dol_trunc(trim((isset($t['first_name']) ? $t['first_name'] : '').' '.(isset($t['last_name']) ? $t['last_name'] : '')), 255, 'right', 'UTF-8', 1),
			'datec' => $this->db->idate($when ? $when : OnboardingService::now()),
		));
		if (!$id) {
			return 'duplicate';
		}
		if (!$m) {
			$this->svc->mail(getDolGlobalString('ONBOARDING_STAFF_EMAIL'), 'Member tab top-up from an unknown email', self::money($amount).' was added to the member tab by '.($email !== '' ? $email : 'someone with no email').", which is not on any member card.\n\nAssign it to the right member under Members, Onboarding, Member tabs.");
			return 'unmatched: tab top-up '.$txid;
		}
		$this->receipt($m, $amount);
		return 'applied: tab top-up of '.self::money($amount).' for member '.((int) $m->rowid);
	}

	/**
	 * @param object $m Member row
	 * @param float $amount Added
	 * @return void
	 */
	private function receipt($m, $amount)
	{
		$this->svc->mail((string) $m->email, 'Added '.self::money($amount).' to your member tab', "Hi ".$m->firstname.",\n\n".self::money($amount)." is now on your member tab. Your balance is ".self::money($this->balance((int) $m->rowid)).".\n\n".getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'The makerspace'));
	}

	/**
	 * Try unmatched top-ups again, for members whose email was added since.
	 *
	 * @return string What was done
	 */
	public function retryUnmatched()
	{
		global $conf;
		$rows = array();
		$res = $this->db->query("SELECT rowid, email, amount FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND fk_adherent = 0 AND kind = 'topup'");
		while ($res && ($o = $this->db->fetch_object($res))) {
			$rows[] = $o;
		}
		$n = 0;
		foreach ($rows as $o) {
			$m = $this->memberByEmail((string) $o->email);
			if ($m && $this->assign((int) $o->rowid, (int) $m->rowid)) {
				$n++;
			}
		}
		return 'tab: '.$n.' unmatched top-up'.($n == 1 ? '' : 's').' matched';
	}

	/**
	 * Give an unmatched top-up to a member.
	 *
	 * @param int $rowid Top-up row
	 * @param int $memberId Member
	 * @return bool Done
	 */
	public function assign($rowid, $memberId)
	{
		global $conf;
		$m = $this->memberById($memberId);
		if (!$m) {
			return false;
		}
		$res = $this->db->query("SELECT amount FROM ".$this->db->prefix()."onboarding_tab WHERE rowid = ".((int) $rowid)." AND entity = ".((int) $conf->entity)." AND fk_adherent = 0 AND kind = 'topup'");
		$row = $res ? $this->db->fetch_object($res) : null;
		if (!$row) {
			return false;
		}
		$res = $this->db->query("UPDATE ".$this->db->prefix()."onboarding_tab SET fk_adherent = ".((int) $m->rowid)." WHERE rowid = ".((int) $rowid)." AND fk_adherent = 0");
		if (!$res || $this->db->affected_rows($res) != 1) {
			return false;
		}
		$this->receipt($m, (float) $row->amount);
		return true;
	}

	/**
	 * A correction by staff: cash put in the box, a refund, a mistake.
	 *
	 * @param int $memberId Member
	 * @param float $amount Positive adds to the tab, negative takes off
	 * @param string $note Why
	 * @param User $by Who
	 * @return string Message for the page; starts "Error" on failure
	 */
	public function adjust($memberId, $amount, $note, $by)
	{
		$amount = round((float) $amount, 2);
		$note = trim((string) $note);
		if (!$this->memberById($memberId)) {
			return 'Error: choose a member.';
		}
		if (abs($amount) < 0.01 || abs($amount) > 1000) {
			return 'Error: type an amount between -1000 and 1000, not 0.';
		}
		if ($note === '') {
			return 'Error: say why, for the record.';
		}
		$ok = $this->post(array(
			'fk_adherent' => (int) $memberId,
			'amount' => $amount,
			'kind' => 'adjust',
			'label' => dol_trunc($note, 255, 'right', 'UTF-8', 1),
			'fk_user' => (int) $by->id,
		));
		return $ok ? 'Recorded '.self::money($amount).'. The balance is now '.self::money($this->balance($memberId)).'.' : 'Error: could not record it.';
	}

	// ---------------------------------------------------------------- staff page

	/**
	 * @return array<int,object> Every member with a tab: rowid, name, balance, last activity, devices
	 */
	public function accounts()
	{
		global $conf;
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT t.fk_adherent, SUM(t.amount) AS balance, MAX(t.datec) AS last, a.firstname, a.lastname, a.email, a.statut,"
			." (SELECT COUNT(*) FROM ".$p."onboarding_tab_device AS d WHERE d.fk_adherent = t.fk_adherent AND d.revoked = 0) AS devices"
			." FROM ".$p."onboarding_tab AS t INNER JOIN ".$p."adherent AS a ON a.rowid = t.fk_adherent"
			." WHERE t.entity = ".((int) $conf->entity)." AND t.fk_adherent > 0"
			." GROUP BY t.fk_adherent, a.firstname, a.lastname, a.email, a.statut ORDER BY a.lastname, a.firstname");
		$out = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @return array<int,object> Top-ups that matched no member
	 */
	public function unmatched()
	{
		global $conf;
		$res = $this->db->query("SELECT rowid, amount, email, note, datec FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND fk_adherent = 0 AND kind = 'topup' ORDER BY rowid DESC");
		$out = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @param int $limit How many
	 * @param int $memberId Only this member's; 0 for everyone
	 * @return array<int,object> Latest entries with the member's name and who entered adjustments
	 */
	public function recent($limit = 100, $memberId = 0)
	{
		global $conf;
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT t.*, a.firstname, a.lastname, u.login AS by_login FROM ".$p."onboarding_tab AS t"
			." LEFT JOIN ".$p."adherent AS a ON a.rowid = t.fk_adherent LEFT JOIN ".$p."user AS u ON u.rowid = t.fk_user"
			." WHERE t.entity = ".((int) $conf->entity).($memberId > 0 ? " AND t.fk_adherent = ".((int) $memberId) : "")
			." ORDER BY t.rowid DESC LIMIT ".((int) $limit));
		$out = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @param int $months How many months back, this one included
	 * @return array<string,array<string,float>> Y-m => kind => total
	 */
	public function monthTotals($months = 12)
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
		$since = dol_mktime(0, 0, 0, (int) dol_print_date(OnboardingService::now(), '%m'), 1, (int) dol_print_date(OnboardingService::now(), '%Y'));
		$since = dol_time_plus_duree($since, -($months - 1), 'm');
		$res = $this->db->query("SELECT kind, amount, datec FROM ".$this->db->prefix()."onboarding_tab WHERE entity = ".((int) $conf->entity)." AND datec >= '".$this->db->idate($since)."'");
		$out = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$ym = dol_print_date($this->db->jdate($o->datec), '%Y-%m');
			if (!isset($out[$ym])) {
				$out[$ym] = array_fill_keys(array_keys(self::KINDS), 0.0);
			}
			$out[$ym][$o->kind] = (isset($out[$ym][$o->kind]) ? $out[$ym][$o->kind] : 0) + (float) $o->amount;
		}
		krsort($out);
		return $out;
	}

	/**
	 * Daily: starting credit for new members, and old codes deleted.
	 *
	 * @return string What was done
	 */
	public function daily()
	{
		$this->db->query("DELETE FROM ".$this->db->prefix()."onboarding_tab_code WHERE datec < '".$this->db->idate(OnboardingService::now() - 86400)."'");
		return $this->grantWelcomeAll();
	}
}
