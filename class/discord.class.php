<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * Approvals and alerts on Discord, through the website Worker's bot.
 *
 * With an approvals channel set on the setup page, each person asked to decide
 * something (a purchase request, a held email) gets a private thread in that
 * channel that only they (and the server's admins) can see: the details, the
 * attached files and the buttons. A press goes to the Worker, which asks
 * Dolibarr (public/api.php, action discorddecide) with the token of that one
 * request and the Discord user who pressed. Only the person asked can decide:
 * the user must be the one stored with the token. The decision is then made
 * exactly as from the signed email link.
 *
 * Alerts go to one private thread, "Alerts", with the people alerts go to.
 *
 * Besides purchases and held emails, the same private threads carry what the
 * other emails ask of the board and the trainers (HANDLERS below): a trainer's
 * "will you be there?" and "how did it go?", the list of a tool training class or
 * a free class, a deadline reminder, the yearly access review, the treasurer's
 * filing steps. Each kind's class answers the press (discordDecide) and says when
 * a question was settled some other way, by email link or in Dolibarr
 * (discordOpen); sweep() asks it every 15 minutes and closes those.
 *
 * Member votes (class/vote.class.php) use a second channel, the voting channel:
 * each voter Discord can reach gets one private thread there for the whole vote
 * (the notice, the reminders and the ballot), and the notice, the opening and the
 * result are posted in the channel itself. The ballot is filled in on screens
 * only the voter sees (the Worker asks ballot() for the questions); the thread
 * only ever shows that they voted. The Secretary and the President get the
 * vote's steps as buttons in their own thread in the approvals channel.
 *
 * Who is who on Discord: the "Discord user ID" field on the member card. When it
 * is empty, the Worker looks the member's "Discord handle" up in the server and
 * the id it finds is kept on the card.
 *
 * Email keeps working as before unless "Also email" is set to 0; when Discord
 * cannot reach someone, they are emailed anyway.
 *
 *   Dolibarr -> POST <website>/api/discord/notify, header X-Onboarding-Key
 *     {type: ask,   channel, person: {user_id, username}, token, thread_name, card, files, thread_id}
 *     {type: close, items: [{thread_id, message_id, text, keep}]}
 *     {type: alert, channel, thread_id, people: [{email, user_id, username}], title, text}
 *     {type: post,  channel, title, text, url, thread_name}
 */

dol_include_once('/onboarding/class/onboarding.class.php');

/**
 * Approvals and alerts on Discord.
 */
class OnboardingDiscord
{
	/** Largest file sent along to Discord; bigger ones are named, not sent. */
	const MAX_FILE = 8000000;
	/** Most bytes of files sent with one request. */
	const MAX_TOTAL = 20000000;
	/** Longest text put on a card; longer text is attached as a file as well. */
	const MAX_TEXT = 3500;

	/**
	 * The other kinds of question: the class that answers them, as [file, class].
	 * Each has discordDecide($row, $action, $reason, $values, $name), returning
	 * {ok, text}, and discordOpen($row), returning '' while the question still
	 * stands or the words to close it with.
	 */
	const HANDLERS = array(
		'booking' => array('/onboarding/class/booking.class.php', 'OnboardingBooking'),
		'bkafter' => array('/onboarding/class/booking.class.php', 'OnboardingBooking'),
		'tclass' => array('/onboarding/class/booking.class.php', 'OnboardingBooking'),
		'fclass' => array('/onboarding/class/freeclass.class.php', 'OnboardingFreeClass'),
		'task' => array('/onboarding/class/deadline.class.php', 'OnboardingDeadlines'),
		'review' => array('/onboarding/class/security.class.php', 'OnboardingSecurity'),
		'filing' => array('/onboarding/class/filing.class.php', 'OnboardingFiling'),
		'vote' => array('/onboarding/class/vote.class.php', 'OnboardingVote'),
		'vstep' => array('/onboarding/class/vote.class.php', 'OnboardingVote'),
		'vtie' => array('/onboarding/class/vote.class.php', 'OnboardingVote'),
		'access' => array('/onboarding/class/accessrequest.class.php', 'OnboardingAccessRequest'),
	);

	/** Kinds whose thread holds a series of messages: it stays open after a press. */
	const KEEP_THREAD = array('vote', 'vstep', 'vtie');

	/** @var DoliDB */
	public $db;
	/** @var OnboardingService */
	private $svc;

	/**
	 * @param DoliDB $db Database handler
	 * @param OnboardingService|null $svc Service
	 */
	public function __construct($db, $svc = null)
	{
		$this->db = $db;
		$this->svc = $svc ? $svc : new OnboardingService($db);
	}

	/**
	 * @return string The approvals channel's id, '' when Discord is off
	 */
	public static function channel()
	{
		$c = preg_replace('/[^0-9]/', '', getDolGlobalString('ONBOARDING_DISCORD_CHANNEL'));
		return (string) $c;
	}

	/**
	 * @return bool Approvals and alerts go to Discord
	 */
	public static function on()
	{
		return self::channel() !== '' && getDolGlobalString('ONBOARDING_WEBSITE_URL') !== '' && getDolGlobalString('ONBOARDING_API_KEY') !== '';
	}

	/**
	 * @return string The voting channel's id, '' when votes stay on email
	 */
	public static function voteChannel()
	{
		return self::on() ? (string) preg_replace('/[^0-9]/', '', getDolGlobalString('ONBOARDING_DISCORD_VOTE_CHANNEL')) : '';
	}

	/**
	 * @return string The role a voter needs to see the voting channel, '' when anyone can
	 */
	public static function voteRole()
	{
		return self::voteChannel() !== '' ? (string) preg_replace('/[^0-9]/', '', getDolGlobalString('ONBOARDING_DISCORD_VOTE_ROLE')) : '';
	}

	/**
	 * @return bool Posts in the voting channel itself, seen by everyone there. Not
	 *   while "Only these people, for now" is set: that is for trying it out quietly.
	 */
	public static function mayAnnounce()
	{
		return self::voteChannel() !== '' && trim(getDolGlobalString('ONBOARDING_DISCORD_ONLY')) === '';
	}

	/**
	 * @return bool Also email people who were reached on Discord (default yes)
	 */
	public static function emailToo()
	{
		return !self::on() || getDolGlobalString('ONBOARDING_DISCORD_EMAIL_TOO', '1') !== '0';
	}

	/**
	 * The "Discord user ID" field on the member card. Owned by this module.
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
		if (!isset($have['discord_id'])) {
			$extrafields->addExtraField('discord_id', 'Discord user ID', 'varchar', 175, 32, 'adherent', 0, 0, '', '', 1, '', '1', 'Right-click the person in Discord, Copy User ID (needs Developer Mode). Filled in by itself the first time they are asked on Discord, from their Discord handle.');
		}
	}

	/**
	 * @param string $email Email on a member card
	 * @return object|null rowid, email, firstname, lastname, discord_id, discord_handle
	 */
	public function member($email)
	{
		$email = OnboardingService::cleanEmail($email);
		if ($email === '') {
			return null;
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT e.*, a.rowid AS member_id, a.email, a.firstname, a.lastname FROM ".$p."adherent AS a LEFT JOIN ".$p."adherent_extrafields AS e ON e.fk_object = a.rowid WHERE LOWER(a.email) = '".$this->db->escape($email)."' AND a.entity IN (".getEntity('adherent').") ORDER BY a.statut DESC, a.rowid ASC LIMIT 1");
		$o = $res ? $this->db->fetch_object($res) : null;
		if (!$o) {
			return null;
		}
		return (object) array(
			'rowid' => (int) $o->member_id,
			'email' => $email,
			'firstname' => (string) $o->firstname,
			'lastname' => (string) $o->lastname,
			'discord_id' => isset($o->discord_id) ? preg_replace('/[^0-9]/', '', (string) $o->discord_id) : '',
			'discord_handle' => isset($o->discord_handle) ? trim((string) $o->discord_handle) : '',
		);
	}

	/**
	 * @param object $m Member from member()
	 * @return array{user_id:string,username:string}|null How the Worker finds them, null when it cannot
	 */
	private function person($m)
	{
		if (!$m || ($m->discord_id === '' && $m->discord_handle === '') || !self::allowed($m->email) || $this->sharedWith($m) !== '') {
			return null;
		}
		return array('user_id' => $m->discord_id, 'username' => ltrim($m->discord_handle, '@'));
	}

	/**
	 * One Discord account, one member card. When an earlier active card already has the
	 * same Discord user ID or handle, this card is reached by email only, so nobody gets
	 * two ballots or two copies of a question.
	 *
	 * @param object $m Member from member()
	 * @return string Email on the earlier card, '' when there is none
	 */
	private function sharedWith($m)
	{
		$same = array();
		if ($m->discord_id !== '') {
			$same[] = "e.discord_id = '".$this->db->escape($m->discord_id)."'";
		}
		$handle = strtolower(ltrim($m->discord_handle, '@'));
		if ($handle !== '') {
			$same[] = "LOWER(TRIM(LEADING '@' FROM TRIM(e.discord_handle))) = '".$this->db->escape($handle)."'";
		}
		if (!$same) {
			return '';
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT a.email FROM ".$p."adherent AS a JOIN ".$p."adherent_extrafields AS e ON e.fk_object = a.rowid WHERE a.rowid < ".((int) $m->rowid)." AND a.statut = 1 AND a.entity IN (".getEntity('adherent').") AND (".implode(' OR ', $same).") ORDER BY a.rowid LIMIT 1");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (string) $o->email : '';
	}

	/**
	 * @param string $email Email on a member card
	 * @return bool Discord is on and could reach them (it may still fail to)
	 */
	public function reachable($email)
	{
		return self::on() && $this->person($this->member($email)) !== null;
	}

	/**
	 * "Only these people, for now": while it lists anyone, nobody else is asked or
	 * alerted on Discord (they are emailed as before). For trying it out quietly.
	 *
	 * @param string $email Email
	 * @return bool May be reached on Discord
	 */
	public static function allowed($email)
	{
		$only = array_filter(array_map(array('OnboardingService', 'cleanEmail'), explode(',', getDolGlobalString('ONBOARDING_DISCORD_ONLY'))), 'strlen');
		return !$only || in_array(OnboardingService::cleanEmail($email), $only, true);
	}

	/**
	 * Keep an id the Worker found from someone's handle.
	 *
	 * @param object $m Member
	 * @param string $id Discord user id
	 * @return void
	 */
	private function remember($m, $id)
	{
		$id = preg_replace('/[^0-9]/', '', (string) $id);
		if (!$m || $id === '' || $m->discord_id === $id) {
			return;
		}
		$p = $this->db->prefix();
		$res = $this->db->query("SELECT rowid FROM ".$p."adherent_extrafields WHERE fk_object = ".((int) $m->rowid));
		if ($res && $this->db->fetch_object($res)) {
			$this->db->query("UPDATE ".$p."adherent_extrafields SET discord_id = '".$this->db->escape($id)."' WHERE fk_object = ".((int) $m->rowid));
		} else {
			$this->db->query("INSERT INTO ".$p."adherent_extrafields (fk_object, discord_id) VALUES (".((int) $m->rowid).", '".$this->db->escape($id)."')");
		}
		$m->discord_id = $id;
	}

	/**
	 * Where Discord calls go: the website's /api/discord/notify. The hidden constant
	 * ONBOARDING_DISCORD_URL (no setup field; the sandbox tests use it) can send them
	 * elsewhere, but only to the website's own host or to a sandbox host: a name with no
	 * dot, such as a Docker service. The calls carry the website key, so any other
	 * address is ignored and logged.
	 *
	 * @param string $base ONBOARDING_WEBSITE_URL without the trailing slash
	 * @return string URL
	 */
	public static function notifyUrl($base)
	{
		$default = $base.'/api/discord/notify';
		$over = trim(getDolGlobalString('ONBOARDING_DISCORD_URL'));
		if ($over === '') {
			return $default;
		}
		$scheme = strtolower((string) parse_url($over, PHP_URL_SCHEME));
		$host = strtolower((string) parse_url($over, PHP_URL_HOST));
		$own = strtolower((string) parse_url($base, PHP_URL_HOST));
		if (in_array($scheme, array('http', 'https'), true) && $host !== '' && ($host === $own || (strpos($host, '.') === false && strpos($host, ':') === false))) {
			return $over;
		}
		dol_syslog('onboarding: ONBOARDING_DISCORD_URL ignored: only the website host or a sandbox host may be used', LOG_WARNING);
		return $default;
	}

	/**
	 * POST to the Worker.
	 *
	 * @param array<string,mixed> $payload What to do
	 * @return array<string,mixed>|null Its answer when it said ok
	 */
	private function post($payload)
	{
		$base = rtrim(getDolGlobalString('ONBOARDING_WEBSITE_URL'), '/');
		$key = getDolGlobalString('ONBOARDING_API_KEY');
		if ($base === '' || $key === '') {
			return null;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
		$r = getURLContent(self::notifyUrl($base), 'POSTALREADYFORMATED', json_encode($payload), 1, array('Content-Type: application/json', 'X-Onboarding-Key: '.$key), array('http', 'https'), 2);
		$code = isset($r['http_code']) ? (int) $r['http_code'] : 0;
		$json = isset($r['content']) ? json_decode((string) $r['content'], true) : null;
		if ($code == 200 && is_array($json) && !empty($json['ok'])) {
			return $json;
		}
		$why = is_array($json) && isset($json['error']) ? (string) $json['error'] : dol_trunc(isset($r['content']) ? (string) $r['content'] : (isset($r['curl_error_msg']) ? $r['curl_error_msg'] : ''), 200);
		dol_syslog('Onboarding: Discord '.(isset($payload['type']) ? $payload['type'] : '').' returned '.$code.' '.$why, LOG_WARNING);
		return null;
	}

	/**
	 * Files for Discord: read, size-checked and base64 encoded.
	 *
	 * @param array<int,array{path?:string,content?:string,name:string,mime:string}> $files Files, on disk or given
	 * @param string[] $skipped Names left out, filled in
	 * @return array<int,array{name:string,mime:string,data:string}>
	 */
	private function pack($files, &$skipped)
	{
		$out = array();
		$total = 0;
		foreach (array_slice($files, 0, 10) as $f) {
			if (isset($f['content'])) {
				$size = strlen((string) $f['content']);
			} else {
				$size = !empty($f['path']) && is_readable($f['path']) ? (int) filesize($f['path']) : -1;
			}
			if ($size < 0) {
				continue;
			}
			if ($size > self::MAX_FILE || $total + $size > self::MAX_TOTAL) {
				$skipped[] = $f['name'];
				continue;
			}
			$total += $size;
			$bytes = isset($f['content']) ? (string) $f['content'] : (string) file_get_contents($f['path']);
			$out[] = array('name' => dol_sanitizeFileName($f['name']), 'mime' => !empty($f['mime']) ? $f['mime'] : 'application/octet-stream', 'data' => base64_encode($bytes));
		}
		return $out;
	}

	/**
	 * Ask one person on Discord.
	 *
	 * @param string $kind purchase, mail, test, or one of HANDLERS
	 * @param int $id The purchase request, held email, booking, task...
	 * @param string $email Who is asked
	 * @param string $threadName Name of their private thread
	 * @param array<string,mixed> $card title, url, description, fields [{name, value}], color,
	 *   buttons [{action, label, style, reason} or {label, url} for a link],
	 *   select {action, placeholder, min, max, options [{value, label, description, default}]}
	 * @param array<int,array{path:string,name:string,mime:string}> $files Attachments
	 * @param string $channel Another channel than the approvals channel ('' for that one)
	 * @param string $threadId Post in this earlier thread of theirs instead of a new one
	 * @return bool Asked (false: not on Discord, or Discord did not take it)
	 */
	public function ask($kind, $id, $email, $threadName, $card, $files = array(), $channel = '', $threadId = '')
	{
		global $conf;
		if (!self::on()) {
			return false;
		}
		$m = $this->member($email);
		$person = $this->person($m);
		if (!$person) {
			return false;
		}
		$p = $this->db->prefix();
		// Already asked and still open: do not open a second thread.
		$res = $this->db->query("SELECT rowid FROM ".$p."onboarding_discord WHERE status = 'open' AND kind = '".$this->db->escape($kind)."' AND fk_object = ".((int) $id)." AND email = '".$this->db->escape($m->email)."'");
		if ($res && $this->db->fetch_object($res)) {
			return true;
		}
		$token = bin2hex(random_bytes(16));
		$skipped = array();
		$packed = $this->pack($files, $skipped);
		if ($skipped) {
			$card['note'] = 'Too big to attach here, open them in Dolibarr: '.implode(', ', $skipped);
		}
		$payload = array('type' => 'ask', 'channel' => $channel !== '' ? $channel : self::channel(), 'person' => $person, 'token' => $token, 'thread_name' => dol_trunc($threadName, 95, 'right', 'UTF-8', 1), 'card' => $card, 'files' => $packed);
		$threadId = preg_replace('/[^0-9]/', '', (string) $threadId);
		if ($threadId !== '') {
			$payload['thread_id'] = $threadId;
		}
		// Only members with the voter role can see the voting channel: the website
		// refuses anyone without it, and they are emailed instead.
		if ($payload['channel'] === self::voteChannel() && self::voteRole() !== '') {
			$payload['require_role'] = self::voteRole();
		}
		$r = $this->post($payload);
		if (!$r) {
			return false;
		}
		if (!empty($r['user_id'])) {
			$this->remember($m, $r['user_id']);
		}
		$this->db->query("INSERT INTO ".$p."onboarding_discord (entity, kind, fk_object, email, discord_user, token, status, thread_id, message_id, datec) VALUES (".((int) $conf->entity).", '".$this->db->escape($kind)."', ".((int) $id).", '".$this->db->escape($m->email)."', '".$this->db->escape($m->discord_id)."', '".$this->db->escape($token)."', 'open', '".$this->db->escape(isset($r['thread_id']) ? (string) $r['thread_id'] : '')."', '".$this->db->escape(isset($r['message_id']) ? (string) $r['message_id'] : '')."', '".$this->db->idate(OnboardingService::now())."')");
		return true;
	}

	/**
	 * Mark Discord questions answered, and say so on their messages (the buttons go).
	 *
	 * @param string $kind purchase or mail
	 * @param int $id The purchase request or held email
	 * @param string $text What happened
	 * @param string $email Only this person's question; '' for everyone asked
	 * @return int How many were closed
	 */
	public function close($kind, $id, $text, $email = '')
	{
		$p = $this->db->prefix();
		$where = "status = 'open' AND kind = '".$this->db->escape($kind)."' AND fk_object = ".((int) $id).($email !== '' ? " AND email = '".$this->db->escape(OnboardingService::cleanEmail($email))."'" : '');
		$res = $this->db->query("SELECT rowid, kind, thread_id, message_id FROM ".$p."onboarding_discord WHERE ".$where);
		$rows = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$rows[] = $o;
		}
		return $this->closeRows($rows, $text);
	}

	/**
	 * @param object[] $rows Questions (rowid, thread_id, message_id)
	 * @param string $text What happened
	 * @return int How many were closed
	 */
	private function closeRows($rows, $text)
	{
		$items = array();
		$ids = array();
		foreach ($rows as $o) {
			$ids[] = (int) $o->rowid;
			if ($o->thread_id && $o->message_id) {
				$item = array('thread_id' => $o->thread_id, 'message_id' => $o->message_id, 'text' => $text);
				if (isset($o->kind) && in_array($o->kind, self::KEEP_THREAD, true)) {
					$item['keep'] = 1;
				}
				$items[] = $item;
			}
		}
		if (!$ids) {
			return 0;
		}
		$this->db->query("UPDATE ".$this->db->prefix()."onboarding_discord SET status = 'done', result = '".$this->db->escape(dol_trunc($text, 250, 'right', 'UTF-8', 1))."', date_done = '".$this->db->idate(OnboardingService::now())."' WHERE status = 'open' AND rowid IN (".implode(',', $ids).")");
		if ($items && self::on()) {
			// The Worker takes 25 at a time.
			foreach (array_chunk($items, 25) as $chunk) {
				$this->post(array('type' => 'close', 'items' => $chunk));
			}
		}
		return count($ids);
	}

	/**
	 * @param string $kind Kind
	 * @param int $id What it is about
	 * @param string $email Who
	 * @return string The thread of their latest question of that kind about it, or ''
	 */
	public function lastThread($kind, $id, $email)
	{
		$res = $this->db->query("SELECT thread_id FROM ".$this->db->prefix()."onboarding_discord WHERE kind = '".$this->db->escape($kind)."' AND fk_object = ".((int) $id)." AND email = '".$this->db->escape(OnboardingService::cleanEmail($email))."' AND thread_id IS NOT NULL AND thread_id <> '' ORDER BY rowid DESC LIMIT 1");
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (string) $o->thread_id : '';
	}

	/**
	 * Post in the voting channel itself, for everyone there (see mayAnnounce()).
	 *
	 * @param string $title Title
	 * @param string $text Text (Markdown)
	 * @param string $threadName Start a public thread on it with this name, for discussion
	 * @param string $url Where the title links to
	 * @return bool Posted
	 */
	public function announce($title, $text, $threadName = '', $url = '')
	{
		if (!self::mayAnnounce()) {
			return false;
		}
		$payload = array('type' => 'post', 'channel' => self::voteChannel(), 'title' => dol_trunc($title, 250, 'right', 'UTF-8', 1), 'text' => dol_trunc($text, 4000, 'right', 'UTF-8', 1));
		if ($threadName !== '') {
			$payload['thread_name'] = dol_trunc($threadName, 95, 'right', 'UTF-8', 1);
		}
		if (preg_match('#^https://#', $url)) {
			$payload['url'] = $url;
		}
		return $this->post($payload) !== null;
	}

	/**
	 * The questions of a ballot, for the screens only the voter sees: what the
	 * Worker asks when the Vote button (and each Next) is pressed.
	 *
	 * @param string $token The voter's question token
	 * @param string $userId Discord user who pressed
	 * @return array<string,mixed> ok, title, questions; or ok false with text
	 */
	public function ballot($token, $userId)
	{
		$token = preg_replace('/[^a-f0-9]/', '', strtolower((string) $token));
		$userId = preg_replace('/[^0-9]/', '', (string) $userId);
		if ($token === '' || $userId === '') {
			return array('ok' => false, 'error' => 'invalid', 'http' => 400);
		}
		$res = $this->db->query("SELECT * FROM ".$this->db->prefix()."onboarding_discord WHERE token = '".$this->db->escape($token)."' AND kind = 'vote'");
		$row = $res ? $this->db->fetch_object($res) : null;
		if (!$row) {
			return array('ok' => false, 'error' => 'unknown', 'text' => 'This ballot is no longer in Dolibarr.', 'http' => 404);
		}
		if ((string) $row->discord_user === '' || !hash_equals((string) $row->discord_user, $userId)) {
			return array('ok' => false, 'error' => 'not-yours', 'text' => 'Only the member this ballot was sent to can use it.', 'http' => 403);
		}
		if ($row->status != 'open') {
			return array('ok' => false, 'error' => 'settled', 'text' => (string) $row->result, 'http' => 200);
		}
		$h = $this->handler('vote');
		return $h ? $h->discordBallot($row) : array('ok' => false, 'error' => 'missing', 'text' => 'Voting is not available.', 'http' => 500);
	}

	/**
	 * @param string $kind One of HANDLERS
	 * @return object|null The class that answers that kind
	 */
	private function handler($kind)
	{
		if (!isset(self::HANDLERS[$kind])) {
			return null;
		}
		list($file, $class) = self::HANDLERS[$kind];
		dol_include_once($file);
		return class_exists($class) ? new $class($this->db, $this->svc) : null;
	}

	/**
	 * Close the questions that were settled some other way (an email link, a page
	 * in Dolibarr, time running out), so nobody presses a button that no longer
	 * means anything. Run by the 15-minute job.
	 *
	 * @return string Summary
	 */
	public function sweep()
	{
		$p = $this->db->prefix();
		$kinds = array();
		foreach (array_keys(self::HANDLERS) as $k) {
			$kinds[] = "'".$this->db->escape($k)."'";
		}
		$res = $this->db->query("SELECT rowid, kind, fk_object, email, thread_id, message_id, datec FROM ".$p."onboarding_discord WHERE status = 'open' AND kind IN (".implode(',', $kinds).") ORDER BY rowid");
		$open = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$open[] = $o;
		}
		$closed = 0;
		$handlers = array();
		foreach ($open as $o) {
			if (!isset($handlers[$o->kind])) {
				$handlers[$o->kind] = $this->handler($o->kind);
			}
			$text = $handlers[$o->kind] ? (string) $handlers[$o->kind]->discordOpen($o) : 'No longer asked.';
			if ($text !== '') {
				$closed += $this->closeRows(array($o), $text);
			}
		}
		return 'discord: '.$closed.' of '.count($open).' open questions closed';
	}

	/**
	 * A card from an email's subject and text: the text on the card, and as a file
	 * too when it is too long for one.
	 *
	 * @param string $title Title
	 * @param string $text Text
	 * @param string $url Where the title links to
	 * @param array<int,array<string,mixed>> $buttons Buttons
	 * @param string $fileName Name of the file with the whole text
	 * @return array{0:array<string,mixed>,1:array<int,array<string,string>>} Card and files
	 */
	public static function textCard($title, $text, $url, $buttons, $fileName = 'details.txt')
	{
		$text = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', (string) $text)));
		$files = array();
		if (dol_strlen($text) > self::MAX_TEXT) {
			$files[] = array('content' => $text, 'name' => $fileName, 'mime' => 'text/plain');
			$cut = dol_substr($text, 0, self::MAX_TEXT);
			$at = strrpos($cut, "\n");
			$text = ($at > self::MAX_TEXT / 2 ? substr($cut, 0, $at) : $cut)."\n\n... the whole text is in ".$fileName.'.';
		}
		$card = array('title' => dol_trunc($title, 250, 'right', 'UTF-8', 1), 'description' => $text, 'color' => 0x2f6fb0, 'buttons' => $buttons);
		if ($url !== '') {
			$card['url'] = $url;
		}
		return array($card, $files);
	}

	/**
	 * An email's text for Discord: each "Label:" line followed by one of the email's
	 * own links is left out, because the card has a button for it instead.
	 *
	 * @param string $text Email text with {placeholders}, before they are filled in
	 * @return string
	 */
	public static function withoutLinks($text)
	{
		$text = preg_replace('/(^|\n)[^\n]*:[ \t]*\n\{link[a-z_]*\}[ \t]*(?=\n|$)/', '$1', (string) $text);
		return preg_replace('/(^|\n)\{link[a-z_]*\}[ \t]*(?=\n|$)/', '$1', $text);
	}

	/**
	 * An email's finished text for Discord: each "Label:" line followed by a line
	 * that is only a link is left out, with that link; the card links there instead.
	 *
	 * @param string $text Email text
	 * @return string
	 */
	public static function withoutUrls($text)
	{
		$text = preg_replace('#(^|\n)[^\n]*:[ \t]*\n[ \t]*https?://\S+[ \t]*(?=\n|$)#', '$1', str_replace("\r", '', (string) $text));
		return preg_replace('#(^|\n)[ \t]*https?://\S+[ \t]*(?=\n|$)#', '$1', $text);
	}

	/**
	 * Ask on Discord in place of an email: what the classes call before mailing.
	 * Any earlier question of the same kind about the same thing to the same
	 * person is closed first, so the newest message is the one with buttons.
	 *
	 * @param string $kind One of HANDLERS
	 * @param int $id What it is about
	 * @param string $email Who
	 * @param string $threadName Thread name
	 * @param array<string,mixed> $card Card
	 * @param array<int,array<string,string>> $files Files
	 * @param string $channel Another channel than the approvals channel ('' for that one)
	 * @param string $threadId Post in this earlier thread of theirs instead of a new one
	 * @return bool Asked on Discord, and email is not wanted as well: skip the email
	 */
	public function instead($kind, $id, $email, $threadName, $card, $files = array(), $channel = '', $threadId = '')
	{
		if (!self::on() || !self::allowed($email)) {
			return false;
		}
		$this->close($kind, $id, 'Replaced by the newer message below.', $email);
		return $this->ask($kind, $id, $email, $threadName, $card, $files, $channel, $threadId) && !self::emailToo();
	}

	/**
	 * Post an alert in the private "Alerts" thread, with the people alerts go to.
	 *
	 * @param string $title Title
	 * @param string $text What is wrong (or fixed)
	 * @return bool Posted
	 */
	public function alert($title, $text)
	{
		global $conf;
		if (!self::on()) {
			return false;
		}
		$people = array();
		$members = array();
		foreach (array_filter(array_map('trim', explode(',', $this->svc->alertTo())), 'strlen') as $addr) {
			if (preg_match('/<([^>]+)>/', $addr, $mm)) {
				$addr = $mm[1];
			}
			$m = $this->member($addr);
			$person = $this->person($m);
			if ($person) {
				$people[] = array('email' => $m->email) + $person;
				$members[$m->email] = $m;
			}
		}
		if (!$people) {
			return false;
		}
		$r = $this->post(array('type' => 'alert', 'channel' => self::channel(), 'thread_id' => getDolGlobalString('ONBOARDING_DISCORD_ALERT_THREAD'), 'people' => $people, 'title' => dol_trunc($title, 250, 'right', 'UTF-8', 1), 'text' => dol_trunc($text, 3500, 'right', 'UTF-8', 1)));
		if (!$r) {
			return false;
		}
		if (!empty($r['thread_id']) && $r['thread_id'] !== getDolGlobalString('ONBOARDING_DISCORD_ALERT_THREAD')) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
			dolibarr_set_const($this->db, 'ONBOARDING_DISCORD_ALERT_THREAD', preg_replace('/[^0-9]/', '', (string) $r['thread_id']), 'chaine', 0, 'The Discord thread alerts are posted in', $conf->entity);
		}
		foreach (isset($r['people']) && is_array($r['people']) ? $r['people'] : array() as $found) {
			if (is_array($found) && isset($found['email'], $members[$found['email']]) && !empty($found['user_id'])) {
				$this->remember($members[$found['email']], $found['user_id']);
			}
		}
		return true;
	}

	/**
	 * A button pressed on Discord, passed on by the Worker.
	 *
	 * @param string $token The question's token
	 * @param string $userId Discord user who pressed
	 * @param string $action approve, always, reject, or the action of one of HANDLERS
	 * @param string $reason For a rejection, or a comment
	 * @param string[] $values What was picked in a list
	 * @return array<string,mixed> ok, text for the person; error when refused
	 */
	public function decide($token, $userId, $action, $reason = '', $values = array())
	{
		$p = $this->db->prefix();
		$token = preg_replace('/[^a-f0-9]/', '', strtolower((string) $token));
		$userId = preg_replace('/[^0-9]/', '', (string) $userId);
		if ($token === '' || $userId === '') {
			return array('ok' => false, 'error' => 'invalid', 'http' => 400);
		}
		$res = $this->db->query("SELECT * FROM ".$p."onboarding_discord WHERE token = '".$this->db->escape($token)."'");
		$row = $res ? $this->db->fetch_object($res) : null;
		if (!$row) {
			return array('ok' => false, 'error' => 'unknown', 'text' => 'This request is no longer in Dolibarr.', 'http' => 404);
		}
		if ((string) $row->discord_user === '' || !hash_equals((string) $row->discord_user, $userId)) {
			return array('ok' => false, 'error' => 'not-yours', 'text' => 'Only the person this was sent to can decide it.', 'http' => 403);
		}
		if ($row->status != 'open') {
			return array('ok' => true, 'text' => 'Already settled: '.$row->result, 'final' => true);
		}
		$m = $this->member($row->email);
		$name = $m ? trim($m->firstname.' '.$m->lastname) : $row->email;
		// Close this question first, so the decision's own close() leaves its message to the Worker.
		// Only the press that moves it from open to deciding runs the action: a double tap or a
		// Discord retry arriving at the same time finds no open row and stops here.
		$claim = $this->db->query("UPDATE ".$p."onboarding_discord SET status = 'deciding' WHERE status = 'open' AND rowid = ".((int) $row->rowid));
		if (!$claim || $this->db->affected_rows($claim) < 1) {
			return array('ok' => true, 'text' => 'Already being handled.', 'final' => true);
		}
		$text = '';
		if ($row->kind == 'purchase' && in_array($action, array('approve', 'reject'), true)) {
			dol_include_once('/onboarding/class/purchase.class.php');
			$pu = new OnboardingPurchase($this->db, $this->svc);
			$result = $pu->decide((int) $row->fk_object, $row->email, $action, $reason);
			$req = $pu->fetch((int) $row->fk_object);
			$texts = array(
				'rejected' => 'Rejected. The member has been told'.(trim($reason) !== '' ? ' why.' : '.'),
				'approved' => 'Approved. That was the last approval needed; the treasurer has been told.',
				'done' => 'Approved. Waiting for the other approvals'.($req ? ' (it needs '.$pu->needsText($req).' in all).' : '.'),
				'already' => 'You had already approved it.',
				'closed' => 'It was already decided or withdrawn. Nothing changed.',
				'not-approver' => 'You are no longer one of its approvers. Nothing changed.',
			);
			$text = isset($texts[$result]) ? $texts[$result] : $result;
		} elseif ($row->kind == 'mail' && in_array($action, array('approve', 'always', 'reject'), true)) {
			dol_include_once('/onboarding/class/mailgate.class.php');
			$gate = new OnboardingMailGate($this->db);
			$text = $gate->decide((int) $row->fk_object, $action, $name.' (Discord)');
		} elseif ($row->kind == 'test' && in_array($action, array('approve', 'reject'), true)) {
			$text = 'The test worked: you pressed '.($action == 'approve' ? 'Approve' : 'Reject').(trim($reason) !== '' ? ' and wrote "'.dol_trunc(trim($reason), 100, 'right', 'UTF-8', 1).'"' : '').'. Nothing else happens.';
		} elseif (($h = $this->handler((string) $row->kind)) && preg_match('/^[a-z]{1,16}$/', $action)) {
			$values = array_slice(array_values(array_filter(array_map('strval', (array) $values), function ($v) {
				return preg_match('/^[\w.-]{1,64}$/', $v);
			})), 0, 25);
			$r = $h->discordDecide($row, $action, (string) $reason, $values, $name);
			if (empty($r['ok'])) {
				// Not settled (too early, or it moved on): the buttons stay, the person is told why.
				$this->db->query("UPDATE ".$p."onboarding_discord SET status = 'open' WHERE status = 'deciding' AND rowid = ".((int) $row->rowid));
				$moved = $h->discordOpen($row);
				if ($moved !== '') {
					$this->closeRows(array($row), $moved);
				}
				return array('ok' => false, 'error' => 'refused', 'text' => isset($r['text']) ? (string) $r['text'] : 'Nothing changed.', 'http' => 200);
			}
			$text = (string) $r['text'];
		} else {
			$this->db->query("UPDATE ".$p."onboarding_discord SET status = 'open' WHERE rowid = ".((int) $row->rowid));
			return array('ok' => false, 'error' => 'action', 'text' => 'That button does not belong here.', 'http' => 400);
		}
		$this->db->query("UPDATE ".$p."onboarding_discord SET status = 'done', result = '".$this->db->escape(dol_trunc($text, 250, 'right', 'UTF-8', 1))."', date_done = '".$this->db->idate(OnboardingService::now())."' WHERE rowid = ".((int) $row->rowid));
		// message_id: the card, for a press that came from somewhere else (the ballot screens).
		// keep: the thread goes on (a vote's), so the Worker does not archive it.
		$out = array('ok' => true, 'text' => $text, 'final' => true, 'message_id' => (string) $row->message_id);
		if (in_array($row->kind, self::KEEP_THREAD, true)) {
			$out['keep'] = true;
		}
		return $out;
	}

	/**
	 * A test question to one person only (the setup page's "Send me a test" button):
	 * a private thread with Approve and Reject, which change nothing.
	 *
	 * @param string $email Their email, on a member card
	 * @return array{ok:bool,text:string}
	 */
	public function test($email)
	{
		if (!self::on()) {
			return array('ok' => false, 'text' => 'Set the approvals channel ID first (and the website address and key).');
		}
		$m = $this->member($email);
		if (!$m) {
			return array('ok' => false, 'text' => 'No member card has the email '.$email.', so Discord cannot tell who you are.');
		}
		if (!$this->person($m)) {
			return array('ok' => false, 'text' => self::allowed($m->email) ? 'Your member card has no Discord user ID or Discord handle.' : 'You are not in "Only these people, for now".');
		}
		$this->close('test', 0, 'Replaced by a newer test.', $m->email);
		$card = array(
			'title' => 'Test from Dolibarr',
			'description' => 'This checks that Dolibarr can ask you on Discord and hear your answer. Press either button: nothing else happens. Reject asks for a reason first, as it does for a purchase request.',
			'color' => 0x95a5a6,
			'buttons' => array(
				array('action' => 'approve', 'label' => 'Approve', 'style' => 'success'),
				array('action' => 'reject', 'label' => 'Reject', 'style' => 'danger', 'reason' => 1),
			),
		);
		if (!$this->ask('test', 0, $m->email, 'Test from Dolibarr', $card)) {
			return array('ok' => false, 'text' => 'Discord did not take it. Check that the bot can see the channel and create private threads there, and that '.($m->discord_id !== '' ? 'user ID '.$m->discord_id : 'handle '.$m->discord_handle).' is in the server. The website\'s logs (Workers, website, Observability) say what Discord answered.');
		}
		return array('ok' => true, 'text' => 'Sent: look for a "Test from Dolibarr" thread in the approvals channel. Only you were added to it.');
	}

	/**
	 * For the setup page: everyone who may be asked or alerted, and whether Discord can reach them.
	 *
	 * @return array<int,array{email:string,name:string,why:string,discord:string}>
	 */
	public function reach()
	{
		dol_include_once('/onboarding/class/purchase.class.php');
		dol_include_once('/onboarding/class/mailgate.class.php');
		$pu = new OnboardingPurchase($this->db, $this->svc);
		$out = array();
		$add = function ($email, $why) use (&$out) {
			$email = OnboardingService::cleanEmail($email);
			if ($email === '') {
				return;
			}
			if (!isset($out[$email])) {
				$out[$email] = array('email' => $email, 'why' => array());
			}
			$out[$email]['why'][] = $why;
		};
		$roles = array_merge(array(OnboardingPurchase::ROLE_TREASURER, OnboardingPurchase::ROLE_PRESIDENT), OnboardingPurchase::BOARD_ROLES);
		foreach ($pu->zoneNames() as $z) {
			$roles[] = OnboardingPurchase::bossRole($z);
		}
		foreach (array_unique($roles) as $role) {
			foreach ($pu->roleMembers(array($role)) as $m) {
				$add($m->email, $role);
			}
		}
		if (OnboardingMailGate::approver() !== '') {
			$add(OnboardingMailGate::approver(), 'email approver');
		}
		foreach (array_filter(array_map('trim', explode(',', $this->svc->alertTo())), 'strlen') as $addr) {
			$add(preg_match('/<([^>]+)>/', $addr, $mm) ? $mm[1] : $addr, 'alerts');
		}
		dol_include_once('/onboarding/class/booking.class.php');
		$bk = new OnboardingBooking($this->db, $this->svc);
		foreach ($bk->schedule()->slots() as $s) {
			if ($s->email) {
				$add($s->email, 'trainer');
			}
		}
		dol_include_once('/onboarding/class/security.class.php');
		foreach ((new OnboardingSecurity($this->db, $this->svc))->owners() as $e) {
			$add($e, 'access review');
		}
		$rows = array();
		foreach ($out as $email => $o) {
			$m = $this->member($email);
			$shared = $m ? $this->sharedWith($m) : '';
			$rows[] = array(
				'email' => $email,
				'name' => $m ? trim($m->firstname.' '.$m->lastname) : '(no member card)',
				'why' => implode(', ', array_unique($o['why'])),
				'discord' => !$m ? 'No member card with this email: email only' : (!self::allowed($email) ? 'Not in "Only these people, for now": email only' : ($shared !== '' ? 'Same Discord account as '.$shared.': email only' : ($m->discord_id !== '' ? 'User ID '.$m->discord_id : ($m->discord_handle !== '' ? 'Handle '.$m->discord_handle.' (looked up when first asked)' : 'Not on Discord: email only')))),
			);
		}
		return $rows;
	}
}
