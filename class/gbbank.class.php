<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 */

dol_include_once('/onboarding/class/onboarding.class.php');
dol_include_once('/onboarding/class/sql.class.php');

/**
 * Givebutter money on the Givebutter bank account: every transaction the
 * webhook, the hourly sync or a catch-up sees is entered once, as the payment
 * and, on its own line, Givebutter's fee.
 *
 * - Dues: a plain entry linked to the member and set on the subscription, as
 *   the PayPal sync and the dues import record them.
 * - Training fees, tab top-ups and anything else (donations): a miscellaneous
 *   payment on the kind's accounting account, as the reconciling rules enter them.
 * - The fee: a miscellaneous payment on the fee account.
 *
 * Amounts follow what Givebutter's export shows, so uploading the export only
 * ticks these entries off: the payment is the transaction's amount, and the fee
 * is what did not arrive (amount less payout); a fee the payer covered costs
 * nothing. An entry already there (typed in, uploaded, or from the dues import)
 * with the same amount a few days apart is used instead of a second one.
 *
 * Payouts to the bank are not entered here: the bank statement enters them as
 * transfers from this account.
 */
class OnboardingGbBank
{
	const KINDS = array('dues', 'training', 'tab', 'donation');
	/** Days either side an entry already there may be */
	const REUSE_DAYS = 3;
	const DEFAULT_CODES = "training=4300\ntab=2500\ndonation=4100\nfee=6300";

	/** @var DoliDB */
	public $db;
	/** @var OnboardingService */
	public $svc;
	/** @var string */
	public $error = '';
	/** @var Account|null|false Cached account; false when there is none */
	private $acc = null;

	/**
	 * @param DoliDB $db Database handler
	 * @param OnboardingService $svc Service
	 */
	public function __construct($db, $svc)
	{
		$this->db = $db;
		$this->svc = $svc;
	}

	/**
	 * @return string Ref of the bank account Givebutter's money is entered on, '' when off
	 */
	public static function accountRef()
	{
		$ref = trim(getDolGlobalString('ONBOARDING_GB_BANK_ACCOUNT', 'GIVEBUTTER'));
		return $ref === '-' ? '' : $ref;
	}

	/**
	 * @return array<string,string> Kind (training, tab, donation, fee) => accounting account
	 */
	public static function codes()
	{
		$out = array();
		foreach (array(self::DEFAULT_CODES, getDolGlobalString('ONBOARDING_GB_BANK_CODES')) as $text) {
			foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
				if (preg_match('/^\s*([a-z]+)\s*[=:]\s*(\S+)/i', $line, $m)) {
					$out[strtolower($m[1])] = $m[2];
				}
			}
		}
		return $out;
	}

	/**
	 * @return Account|null The Givebutter bank account
	 */
	public function account()
	{
		if ($this->acc === null) {
			$this->acc = false;
			$ref = self::accountRef();
			if ($ref !== '' && (isModEnabled('banque') || isModEnabled('bank'))) {
				require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
				$acc = new Account($this->db);
				if ($acc->fetch(0, $ref) > 0) {
					$this->acc = $acc;
				}
			}
		}
		return $this->acc ?: null;
	}

	/**
	 * The payment and Givebutter's fee, as the export shows them.
	 *
	 * @param array $t TransactionResource
	 * @return array{0:float,1:float,2:float,3:bool} Payment, fee (0 or less), what arrived, offline (no money moved through Givebutter)
	 */
	public static function money($t)
	{
		$num = function ($k) use ($t) {
			return isset($t[$k]) && is_numeric($t[$k]) ? (float) $t[$k] : null;
		};
		$amount = round((float) $num('amount'), 2);
		$fee = abs((float) $num('fee'));
		$covered = abs((float) $num('fee_covered'));
		$payout = $num('payout');
		// Givebutter: a payout of 0 is a payment recorded offline (cash, check).
		if ($payout !== null && $payout <= 0.005) {
			return array($amount, 0.0, 0.0, true);
		}
		if ($payout !== null) {
			$net = round($payout, 2);
		} else {
			$net = round($amount - ($covered + 0.005 >= $fee ? 0 : $fee), 2);
		}
		if ($net > $amount) {
			$amount = $net;
		}
		$feeLine = round($net - $amount, 2);
		return array($amount, $feeLine > -0.005 ? 0.0 : $feeLine, $net, false);
	}

	/**
	 * @param array $t TransactionResource
	 * @return int When it happened
	 */
	public static function when($t)
	{
		$when = !empty($t['transacted_at']) ? strtotime((string) $t['transacted_at']) : 0;
		return $when ? $when : OnboardingService::now();
	}

	/**
	 * @param array $t TransactionResource
	 * @param string $kind Kind
	 * @return string The entry's label
	 */
	public static function label($t, $kind)
	{
		$who = trim((isset($t['first_name']) ? (string) $t['first_name'] : '').' '.(isset($t['last_name']) ? (string) $t['last_name'] : ''));
		if ($who === '') {
			$who = isset($t['email']) ? (string) $t['email'] : '';
		}
		$month = date('Y-m', self::when($t));
		$campaign = isset($t['campaign_code']) ? (string) $t['campaign_code'] : '';
		switch ($kind) {
			case 'dues':
				$label = 'Dues '.$month.' '.$who;
				break;
			case 'training':
				$label = 'Training fee '.$who;
				break;
			case 'tab':
				$label = 'Tab top-up '.$who;
				break;
			default:
				$label = 'Donation '.$who.($campaign !== '' ? ' ('.$campaign.')' : '');
		}
		return dol_trunc(trim($label), 200, 'right', 'UTF-8', 1);
	}

	/**
	 * Enter one transaction on the Givebutter bank account, once.
	 *
	 * @param array $t TransactionResource (status succeeded)
	 * @param string $kind dues, training, tab or donation
	 * @param bool $onlyReuse Only claim an entry already there; enter nothing new
	 * @return string What was done, '' when nothing is entered (no account)
	 */
	public function record($t, $kind, $onlyReuse = false)
	{
		global $conf;
		$txid = isset($t['id']) ? (string) $t['id'] : '';
		$acc = $this->account();
		if ($txid === '' || !$acc || !in_array($kind, self::KINDS, true)) {
			return '';
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT rowid FROM ".$p."onboarding_gb_bank WHERE gb_transaction_id = '".$this->db->escape($txid)."' AND entity = ".((int) $conf->entity));
		if ($res && $this->db->fetch_object($res)) {
			if ($kind == 'dues') {
				$this->linkDues($txid);
			}
			return 'bank: already entered';
		}
		list($amount, $fee, , $offline) = self::money($t);
		$when = self::when($t);
		if ($amount <= 0) {
			return 'bank: no amount';
		}
		// Claim the transaction first, so two deliveries at once cannot both enter it.
		$id = OnboardingSql::insert($this->db, 'onboarding_gb_bank', array(
			'entity' => (int) $conf->entity,
			'gb_transaction_id' => $txid,
			'kind' => $kind,
			'amount' => (float) price2num($amount),
			'fee' => (float) price2num($fee),
			'transacted_at' => $this->db->idate($when),
			'note' => $offline ? 'offline: nothing reached Givebutter' : null,
			'datec' => $this->db->idate(OnboardingService::now()),
		));
		if (!$id) {
			return 'bank: already entered';
		}
		if ($offline) {
			return 'bank: offline payment, nothing to enter';
		}
		$label = self::label($t, $kind);
		$hint = isset($t['last_name']) ? trim((string) $t['last_name']) : '';
		$line = $this->reuse((int) $acc->id, $amount, $when, $hint);
		$reused = $line > 0;
		if (!$line && !$onlyReuse) {
			$line = $this->enter($kind, $amount, $when, $label, $txid);
		}
		if (!$line) {
			// Nothing entered: let the next sync try again.
			$this->db->query("DELETE FROM ".$p."onboarding_gb_bank WHERE rowid = ".((int) $id));
			return $onlyReuse ? 'bank: nothing to claim' : 'bank: failed: '.$this->error;
		}
		$feeLine = 0;
		if ($fee < 0) {
			$feeLine = $this->reuse((int) $acc->id, $fee, $when, '');
			if (!$feeLine && !$onlyReuse) {
				$feeLine = $this->enter('fee', $fee, $when, dol_trunc('Givebutter fee, '.$label, 200, 'right', 'UTF-8', 1), $txid);
			}
		}
		$this->db->query("UPDATE ".$p."onboarding_gb_bank SET fk_bank = ".((int) $line).", fk_bank_fee = ".($feeLine > 0 ? (int) $feeLine : 'NULL').", note = '".$this->db->escape($reused ? 'matched an entry already there' : 'entered')."' WHERE rowid = ".((int) $id));
		if ($kind == 'dues') {
			$this->linkDues($txid);
		}
		return 'bank: '.($reused ? 'matched entry '.$line : 'entered '.$line).($feeLine > 0 ? ', fee '.$feeLine : '');
	}

	/**
	 * Whether Givebutter refunded a transaction. Its documentation gives the
	 * flag as a boolean in one place and a string in another, and a refund
	 * shows in the status too, so all three are read.
	 *
	 * @param array $t TransactionResource
	 * @return array{partial:bool,when:int}|null Null when not refunded
	 */
	public static function refundOf($t)
	{
		$status = strtolower(isset($t['status']) ? (string) $t['status'] : '');
		$subs = isset($t['transactions']) && is_array($t['transactions']) ? $t['transactions'] : array();
		$flag = function ($v) {
			if (is_bool($v)) {
				return $v;
			}
			$v = strtolower(trim((string) $v));
			return $v !== '' && !in_array($v, array('false', '0', 'no', 'null'), true);
		};
		$refunded = strpos($status, 'refund') !== false || (isset($t['refunded']) && $flag($t['refunded']));
		$when = !empty($t['refunded_at']) ? strtotime((string) $t['refunded_at']) : 0;
		foreach ($subs as $s) {
			if (is_array($s) && isset($s['refunded']) && $flag($s['refunded'])) {
				$refunded = true;
				$when = $when ? $when : (!empty($s['refunded_at']) ? strtotime((string) $s['refunded_at']) : 0);
			}
		}
		if (!$refunded) {
			return null;
		}
		if (!$when) {
			$when = !empty($t['updated_at']) ? strtotime((string) $t['updated_at']) : 0;
		}
		return array('partial' => strpos($status, 'partial') !== false, 'when' => $when ? $when : OnboardingService::now());
	}

	/**
	 * Enter a refund on the Givebutter bank account, once: the payment back out,
	 * on the same accounting account as the payment. Givebutter keeps its fee,
	 * so the fee line stays. The payment is entered first if it never was. A
	 * partial refund does not say how much went back, so a person is told
	 * instead; a refunded member's dues or tab top-up is told too, as the
	 * membership or the tab may need changing.
	 *
	 * @param array $t TransactionResource
	 * @param string $kind dues, training, tab or donation
	 * @param array{partial:bool,when:int} $info From refundOf()
	 * @return string What was done, '' when nothing is entered (no account)
	 */
	public function refund($t, $kind, $info)
	{
		global $conf;
		$txid = isset($t['id']) ? (string) $t['id'] : '';
		$acc = $this->account();
		if ($txid === '' || !$acc || !in_array($kind, self::KINDS, true)) {
			return '';
		}
		$p = $this->db->prefix();
		$find = function () use ($p, $txid, $conf) {
			$res = $this->db->query("SELECT rowid, amount, fk_bank, fk_bank_refund, note FROM ".$p."onboarding_gb_bank WHERE gb_transaction_id = '".$this->db->escape($txid)."' AND entity = ".((int) $conf->entity));
			return $res ? $this->db->fetch_object($res) : null;
		};
		$row = $find();
		if (!$row) {
			$this->record($t, $kind);
			$row = $find();
		}
		if (!$row || (int) $row->fk_bank <= 0) {
			return 'bank: refund, but the payment is not on the account (offline, or not entered yet)';
		}
		if ((int) $row->fk_bank_refund > 0) {
			return 'bank: refund already entered';
		}
		$label = self::label($t, $kind);
		if ($info['partial']) {
			if ($row->note !== 'partial refund: told a person') {
				$this->db->query("UPDATE ".$p."onboarding_gb_bank SET note = 'partial refund: told a person' WHERE rowid = ".((int) $row->rowid));
				$this->svc->alert('gb_refund_'.$txid, 'Givebutter partial refund: '.$label, "Givebutter refunded part of this payment, and does not say how much:\n\n".$label.', '.price((float) $row->amount).' on '.dol_print_date($info['when'], 'day').' (Givebutter transaction '.$txid.").\n\nEnter the refund on the Givebutter bank account by hand (a negative line with the amount Givebutter shows, on the same accounting account as the payment). The daily Givebutter reconciling ticks it off.");
			}
			return 'bank: partial refund, a person was told';
		}
		// Claim the refund first, so two deliveries at once cannot both enter it.
		$res = $this->db->query("UPDATE ".$p."onboarding_gb_bank SET fk_bank_refund = -1 WHERE rowid = ".((int) $row->rowid)." AND (fk_bank_refund IS NULL OR fk_bank_refund = 0)");
		if (!$res || $this->db->affected_rows($res) < 1) {
			return 'bank: refund already entered';
		}
		$amount = -abs((float) $row->amount);
		$hint = isset($t['last_name']) ? trim((string) $t['last_name']) : '';
		$line = $this->reuse((int) $acc->id, $amount, $info['when'], $hint);
		$reused = $line > 0;
		if (!$line) {
			$line = $this->enter($kind, $amount, $info['when'], dol_trunc('Refund: '.$label, 200, 'right', 'UTF-8', 1), $txid);
		}
		if (!$line) {
			$this->db->query("UPDATE ".$p."onboarding_gb_bank SET fk_bank_refund = NULL WHERE rowid = ".((int) $row->rowid));
			return 'bank: refund failed: '.$this->error;
		}
		$this->db->query("UPDATE ".$p."onboarding_gb_bank SET fk_bank_refund = ".((int) $line).", refunded_at = '".$this->db->idate($info['when'])."' WHERE rowid = ".((int) $row->rowid));
		if ($kind == 'dues' || $kind == 'tab') {
			$this->svc->alert('gb_refund_'.$txid, 'Givebutter refund: '.$label, "Givebutter refunded this payment, and the refund is now on the Givebutter bank account:\n\n".$label.', '.price(abs($amount)).' on '.dol_print_date($info['when'], 'day').' (Givebutter transaction '.$txid.").\n\n".($kind == 'dues' ? "The member's subscription was not changed: decide whether their membership should end earlier." : "The member's tab was not changed: take the top-up off their tab if it is still there."));
		}
		return 'bank: refund '.($reused ? 'matched entry '.$line : 'entered '.$line);
	}

	/**
	 * An entry on the account with this amount a few days either side that no
	 * Givebutter transaction has claimed and that is not a transfer or an opening
	 * balance: typed in, uploaded, or from the dues import.
	 *
	 * @param int $accountId Account
	 * @param float $amount Amount
	 * @param int $when Payment time
	 * @param string $hint A name the label preferably holds
	 * @param array<int> $exclude Entries not to use (a preview's own claims)
	 * @return int The entry, 0 when there is none
	 */
	public function reuse($accountId, $amount, $when, $hint = '', $exclude = array())
	{
		$p = $this->db->prefix();
		$d = date('Y-m-d', $when);
		$sql = "SELECT b.rowid FROM ".$p."bank AS b WHERE b.fk_account = ".((int) $accountId)." AND ABS(b.amount - ".price2num((float) $amount).") < 0.005";
		$sql .= " AND b.dateo >= '".date('Y-m-d', $when - self::REUSE_DAYS * 86400)."' AND b.dateo <= '".date('Y-m-d', $when + self::REUSE_DAYS * 86400)."'";
		$sql .= " AND (b.fk_type IS NULL OR b.fk_type <> 'SOLD')";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$p."onboarding_gb_bank AS g WHERE g.fk_bank = b.rowid OR g.fk_bank_fee = b.rowid OR g.fk_bank_refund = b.rowid)";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$p."bank_url AS u WHERE u.fk_bank = b.rowid AND u.type = 'banktransfert')";
		if ($exclude) {
			$sql .= " AND b.rowid NOT IN (".implode(',', array_map('intval', $exclude)).")";
		}
		$sql .= " ORDER BY ".($hint !== '' ? "(b.label LIKE '%".$this->db->escape($this->db->escapeforlike($hint))."%') DESC, " : '')."ABS(DATEDIFF(b.dateo, '".$d."')), b.rowid LIMIT 1";
		$res = $this->db->query($sql);
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * Enter a new line.
	 *
	 * @param string $kind dues, training, tab, donation or fee
	 * @param float $amount Signed amount
	 * @param int $when When
	 * @param string $label Label
	 * @param string $txid Givebutter transaction, kept as the entry's number
	 * @return int The entry, 0 on failure
	 */
	private function enter($kind, $amount, $when, $label, $txid)
	{
		$acc = $this->account();
		$actor = $this->svc->actor();
		if ($kind == 'dues') {
			$line = $acc->addline($when, 'VIR', $label, (float) $amount, $txid, 0, $actor);
			if ($line <= 0) {
				$this->error = $acc->error;
				dol_syslog('Onboarding: Givebutter bank line failed: '.$acc->error, LOG_WARNING);
				return 0;
			}
			return (int) $line;
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
		$codes = self::codes();
		$pv = new PaymentVarious($this->db);
		$pv->fk_account = (int) $acc->id;
		$pv->datep = $when;
		$pv->datev = $when;
		$pv->sens = $amount > 0 ? 1 : 0;
		$pv->amount = abs((float) $amount);
		$pv->type_payment = dol_getIdFromCode($this->db, 'VIR', 'c_paiement', 'code', 'id', 1);
		$pv->num_payment = $txid;
		$pv->label = $label;
		$pv->accountancy_code = isset($codes[$kind]) ? $codes[$kind] : '';
		$pv->note = 'Givebutter transaction '.$txid.', entered by the Givebutter sync';
		if ($pv->create($actor) <= 0) {
			$this->error = $pv->error;
			dol_syslog('Onboarding: Givebutter '.$kind.' entry failed: '.$pv->error, LOG_WARNING);
			return 0;
		}
		$pv->fetch($pv->id);
		return (int) $pv->fk_bank;
	}

	/**
	 * Link a dues payment's entry to the member and to the subscription the
	 * payment recorded (its note is "Givebutter <transaction>"). Does nothing
	 * until both exist, or when the entry is booked some other way already.
	 *
	 * @param string $txid Givebutter transaction
	 * @return bool Linked
	 */
	public function linkDues($txid)
	{
		global $conf;
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT fk_bank FROM ".$p."onboarding_gb_bank WHERE gb_transaction_id = '".$this->db->escape($txid)."' AND entity = ".((int) $conf->entity)." AND fk_bank > 0");
		$g = $res ? $this->db->fetch_object($res) : null;
		if (!$g) {
			return false;
		}
		$line = (int) $g->fk_bank;
		$res = $this->db->query("SELECT s.rowid, s.fk_adherent, s.fk_bank, a.firstname, a.lastname FROM ".$p."subscription AS s INNER JOIN ".$p."adherent AS a ON a.rowid = s.fk_adherent WHERE s.note = '".$this->db->escape('Givebutter '.$txid)."' ORDER BY s.rowid LIMIT 1");
		$s = $res ? $this->db->fetch_object($res) : null;
		if (!$s) {
			return false;
		}
		// An entry booked as a miscellaneous payment (an upload's rule) keeps that
		// booking; linking it to the subscription too would count it twice.
		$res = $this->db->query("SELECT type, url_id FROM ".$p."bank_url WHERE fk_bank = ".$line);
		$member = false;
		while ($res && ($u = $this->db->fetch_object($res))) {
			if ($u->type == 'payment_various') {
				return false;
			}
			if ($u->type == 'member') {
				$member = true;
			}
		}
		if (!$member) {
			$acc = $this->account();
			$acc->add_url_line($line, (int) $s->fk_adherent, DOL_URL_ROOT.'/adherents/card.php?rowid=', trim($s->firstname.' '.$s->lastname), 'member');
		}
		if (empty($s->fk_bank)) {
			$this->db->query("UPDATE ".$p."subscription SET fk_bank = ".$line." WHERE rowid = ".((int) $s->rowid));
		}
		return true;
	}

	/**
	 * Enter every Givebutter transaction since a day that is not on the account
	 * yet: after this was turned on, or after the sync was off a while. The week
	 * before the day is read too, but only to claim the entries already there
	 * for those payments, so none is taken for a later one.
	 *
	 * @param int $since From this time
	 * @param bool $dry Only say what would be done
	 * @return array{summary:string,rows:array<int,array<string,mixed>>}
	 */
	public function catchUp($since, $dry)
	{
		global $conf;
		$rows = array();
		$acc = $this->account();
		if (!$acc) {
			return array('summary' => 'There is no bank account with ref '.(self::accountRef() !== '' ? self::accountRef() : '(none set)').': nothing can be entered.', 'rows' => $rows);
		}
		if (getDolGlobalString('ONBOARDING_GB_API_KEY') === '') {
			return array('summary' => 'No Givebutter API key is set.', 'rows' => $rows);
		}
		$gb = $this->svc->givebutter();
		$from = $since - 7 * 86400;
		$url = '/transactions?updatedAfter='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $from));
		$all = array();
		for ($page = 0; $page < 100 && $url; $page++) {
			$json = $gb->gbGet($url);
			if ($json === null) {
				return array('summary' => 'Givebutter could not be read (page '.($page + 1).').', 'rows' => $rows);
			}
			foreach ((isset($json['data']) && is_array($json['data']) ? $json['data'] : array()) as $t) {
				if (isset($t['id']) && (!isset($t['status']) || $t['status'] === 'succeeded' || self::refundOf($t) !== null) && self::when($t) >= $from) {
					$all[(string) $t['id']] = $t;
				}
			}
			$url = !empty($json['links']['next']) ? $json['links']['next'] : '';
		}
		if ($url !== '') {
			return array('summary' => 'Givebutter has more than 100 pages since then: pick a later day.', 'rows' => $rows);
		}
		// Oldest first, so each claims the entry nearest its own day before a later one can.
		uasort($all, function ($a, $b) {
			return self::when($a) <=> self::when($b);
		});
		$p = $this->db->prefix();
		$counts = array('entered' => 0, 'matched' => 0, 'already' => 0, 'other' => 0);
		$claimed = array();
		foreach ($all as $txid => $t) {
			$kind = $gb->kindOf($t);
			$before = self::when($t) < $since;
			list($amount, $fee, , $offline) = self::money($t);
			$row = array('id' => $txid, 'day' => date('Y-m-d', self::when($t)), 'kind' => $kind, 'label' => self::label($t, $kind), 'amount' => $amount, 'fee' => $fee, 'before' => $before);
			$res = $this->db->query("SELECT fk_bank FROM ".$p."onboarding_gb_bank WHERE gb_transaction_id = '".$this->db->escape((string) $txid)."' AND entity = ".((int) $conf->entity));
			$done = $res ? $this->db->fetch_object($res) : null;
			if ($done) {
				$row['what'] = 'already entered';
				$counts['already']++;
			} elseif ($dry) {
				$line = $offline ? 0 : $this->reuse((int) $acc->id, $amount, self::when($t), isset($t['last_name']) ? trim((string) $t['last_name']) : '', $claimed);
				if ($line) {
					$claimed[] = $line;
				}
				$row['what'] = $offline ? 'offline, nothing to enter' : ($line ? 'would match entry '.$line : ($before ? 'before the day: left alone' : 'would enter'));
				$counts[$line ? 'matched' : ($before || $offline ? 'other' : 'entered')]++;
			} else {
				$row['what'] = $this->record($t, $kind, $before);
				$counts[strpos($row['what'], 'matched') !== false ? 'matched' : (strpos($row['what'], 'entered ') !== false ? 'entered' : 'other')]++;
			}
			// A refund since: its own entry, entered only for payments from the day on.
			$refund = self::refundOf($t);
			if ($refund !== null && !$before) {
				$row['what'] .= $dry ? '; refunded '.dol_print_date($refund['when'], 'day').': the refund would be entered too' : '; '.$this->refund($t, $kind, $refund);
			}
			$rows[] = $row;
		}
		$summary = count($all).' Givebutter transactions since '.dol_print_date($from, 'day').' (a week before the day, for claiming only): '
			.$counts['entered'].($dry ? ' to enter, ' : ' entered, ').$counts['matched'].($dry ? ' to match' : ' matched').' to entries already there, '
			.$counts['already'].' already entered, '.$counts['other'].' left alone.';
		return array('summary' => $summary, 'rows' => $rows);
	}

	/**
	 * @return array{last:int,month:int} When the last entry was written, how many in 30 days
	 */
	public function status()
	{
		global $conf;
		$res = $this->db->query("SELECT MAX(datec) AS last, SUM(CASE WHEN datec >= '".$this->db->idate(OnboardingService::now() - 30 * 86400)."' THEN 1 ELSE 0 END) AS n FROM ".$this->db->prefix()."onboarding_gb_bank WHERE entity = ".((int) $conf->entity)." AND fk_bank > 0");
		$o = $res ? $this->db->fetch_object($res) : null;
		return array('last' => $o && $o->last ? (int) $this->db->jdate($o->last) : 0, 'month' => $o ? (int) $o->n : 0);
	}
}
