<?php
/* Sandbox only. Runs a scheduled job right now, optionally pretending it is
 * some days in the future, so reminders and lapses can be watched without waiting.
 *
 *   php tick.php daily 8      run reminders as if it were 8 days from now
 *   php tick.php sync         pull from the fake Givebutter
 *   php tick.php dump EMAIL   print what Dolibarr holds for one person
 *   php tick.php contact EMAIL   the email updates list's view of one address
 *   php tick.php training match ID MEMBER | void ID | approve ID | reject ID | refunded ID
 *   php tick.php training balance zone|trainer KEY
 *   php tick.php training link TRAINING REGISTRATION | expire
 *   php tick.php deadlines 8     run deadline reminders as if it were 8 days from now
 *   php tick.php deadline setup STAMP | task JSON | link TASK USER | show TASK | find LABEL
 *   php tick.php reinit          disable and enable the module (new tables, fields, jobs)
 *   php tick.php bookings MINUTES   run the training booking job as if it were MINUTES from now
 *   php tick.php booking tool JSON | slot TOOL MEMBER WEEKDAY TIME [SEATS] | show REF | link REF trainer|trainee | answer REF trained|noshow|other MINUTES
 *                        | free JSON | class JSON | classfinish ID | close DAY | calendar JSON | lookup EMAIL | person EMAIL | sign EMAIL
 *   php tick.php docs            read the waiver and agreement from their addresses now
 *   php tick.php security user LOGIN MEMBERID admin|user | owners | yearly DAYS [now] | reviews | reviewlink YEAR EMAIL | run DAYS | logins | status LOGIN | resign MEMBERID | purge DAYS | line ACCOUNT DAY | count ACCOUNT | review
 *   php tick.php plaid connect PUBLIC_TOKEN NAME | items | map PLAIDACCOUNT BANK | sync | token [ITEM] | disconnect ITEM | stored
 *   php tick.php reconcile upload ACCOUNT NAME < FILE | paypal | daily | open ACCOUNT | missing ACCOUNT | lines ACCOUNT | files ACCOUNT | compare FILE | aside ACCOUNT | why ROW | transfer FROM TO DAY AMOUNT | link LINE MEMBER | twin LINE | undo FILE | rules ACCOUNT | unrule ROW | decide ID add|ignore|match [LINE] | force LINE
 *   php tick.php filing run DAY | link FY EMAIL | show FY | line ACCOUNT DAY AMOUNT LABEL | reconcile ACCOUNT Y-M | reset
 *   php tick.php tab setup WAREHOUSE CAMPAIGN | product REF LABEL PRICE TAGGED | restock PRODUCT QTY | stock PRODUCT | age ROW SECONDS | balance MEMBER | welcome | unmatched | assign ROW MEMBER | adjust MEMBER AMOUNT NOTE | status MEMBER 0|1 | daily
 *   php tick.php purchase const NAME VALUE | roletags | tag EMAIL ROLE | untag EMAIL ROLE | member EMAIL CODE FIRST LAST | budget ZONE AMOUNT | bank LABEL | pay ID ACCOUNT | link ID EMAIL ACTION | show ID
 *                         | login EMAIL (a Dolibarr login linked to that member) | handle ID VALUE | task ID
 *   php tick.php gbbank account REF | entries REF | tx TXID | catchup DAYS_AGO [dry] | typed REF DAYS_AGO AMOUNT LABEL | balance REF | feed REF
 *   php tick.php access tables | fields | save JSON [ID] | services | delete ID | grant MEMBER SERVICE | revoke MEMBER SERVICE pause|remove [REASON] | grants MEMBER | log [MEMBER] | fake
 *                       | check MEMBER SERVICE | prov TYPE GROUP grant|revoke|check|members [MEMBER] | authentiktest
 *                       | keys | keysaved NAME [DAYS] | keyrotate NAME DATE | remind [DAYS]
 */

if (php_sapi_name() !== 'cli') {
	die('CLI only');
}
define('NOSESSION', '1');
require '/var/www/html/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
dol_include_once('/onboarding/class/onboarding.class.php');

$svc = new OnboardingService($db);
$user = $svc->actor();
$job = isset($argv[1]) ? $argv[1] : '';

if ($job == 'daily') {
	OnboardingService::$now = dol_now() + ((int) (isset($argv[2]) ? $argv[2] : 0)) * 86400;
	echo $svc->dues()->dunning().'; '.$svc->signup()->cleanup()."\n";
} elseif ($job == 'sync') {
	echo $svc->givebutter()->reconcile()."\n";
} elseif ($job == 'retry') {
	echo $svc->givebutter()->retryUnmatched()."\n";
} elseif ($job == 'dues') {
	// The dues import's calendar month for a Givebutter payment made DAYS ago.
	// dues import ID DAYS: subscription "Givebutter <date> Name" from DAYS+27 days
	// ago to DAYS-2 days ago, as end date, flagged as a payment problem since then |
	// dues payment EMAIL DAYS STATUS: a Givebutter payment row that many days ago |
	// dues run: the reminders job | dues show ID: end date and payment state
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'import') {
		$adh = new Adherent($db);
		$adh->fetch((int) $argv[3]);
		$paid = dol_now() - (int) $argv[4] * 86400;
		$db->query("DELETE FROM ".$db->prefix()."subscription WHERE fk_adherent = ".((int) $adh->id));
		$adh->subscription($paid - 27 * 86400, 50, 0, '', 'Givebutter '.date('Y-m-d', $paid).' '.$adh->firstname.' '.$adh->lastname, '', '', '', $paid + 2 * 86400);
		$db->query("UPDATE ".$db->prefix()."adherent SET datefin = '".$db->idate($paid + 2 * 86400)."' WHERE rowid = ".((int) $adh->id));
		$adh->array_options['options_payment_channel'] = 'Givebutter';
		$adh->insertExtraFields();
		$app = $svc->applicantForMember((int) $adh->id);
		$svc->save($app->rowid, array('payment_state' => 'past_due', 'problem_since' => $db->idate($paid + 2 * 86400), 'reminders_sent' => '3'));
		echo $app->rowid."\n";
	} elseif ($what == 'payment') {
		$app = $svc->findByEmail($argv[3]);
		$st = isset($argv[5]) ? $argv[5] : 'unmatched';
		$db->query("INSERT INTO ".$db->prefix()."onboarding_payment (entity, gb_transaction_id, email, firstname, lastname, amount, transacted_at, status, fk_applicant, datec) VALUES (".((int) $conf->entity).", 'repro".mt_rand()."', '".$db->escape($argv[3])."', 'X', 'Y', 50, '".$db->idate(dol_now() - (int) $argv[4] * 86400)."', '".$db->escape($st)."', ".($st == 'matched' && $app ? (int) $app->rowid : 'NULL').", '".$db->idate(dol_now())."')");
		echo "ok\n";
	} elseif ($what == 'run') {
		echo $svc->dues()->dunning()."\n";
	} elseif ($what == 'show') {
		$adh = new Adherent($db);
		$adh->fetch((int) $argv[3]);
		$app = $svc->applicantForMember((int) $adh->id);
		echo json_encode(array('end' => dol_print_date($adh->datefin, '%Y-%m-%d'), 'state' => $app->payment_state, 'problem' => $app->problem_since))."\n";
	}
} elseif ($job == 'pp') {
	// PayPal sync: pp bank | pp sync | pp reset | pp subs ID | pp row TXID |
	// pp assign TXID MEMBERID | pp importsub ID DAYS | pp through
	dol_include_once('/onboarding/class/paypal.class.php');
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$pp = new OnboardingPaypal($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'bank') {
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$acc = new Account($db);
		if ($acc->fetch(0, 'PAYPAL') <= 0) {
			$acc->ref = 'PAYPAL';
			$acc->label = 'PayPal';
			$acc->type = Account::TYPE_CURRENT;
			$acc->currency_code = 'USD';
			$acc->country_id = 11;
			$acc->date_solde = dol_now() - 400 * 86400;
			$acc->solde = 0;
			$acc->balance = 0;
			$id = $acc->create($user);
			echo ($id > 0 ? 'created '.$id : 'failed: '.$acc->error)."\n";
		} else {
			echo "exists\n";
		}
	} elseif ($what == 'sync') {
		echo $pp->sync()."\n";
	} elseif ($what == 'reset') {
		dolibarr_del_const($db, 'ONBOARDING_PAYPAL_LAST_SYNC', $conf->entity);
		dolibarr_del_const($db, 'ONBOARDING_PAYPAL_SYNCED_THROUGH', $conf->entity);
		echo "ok\n";
	} elseif ($what == 'subs') {
		$out = array();
		$res = $db->query("SELECT note, subscription, fk_bank, dateadh, datef FROM ".$db->prefix()."subscription WHERE fk_adherent = ".((int) $argv[3])." ORDER BY rowid");
		while ($res && ($o = $db->fetch_object($res))) {
			$out[] = array('note' => $o->note, 'amount' => (float) $o->subscription, 'bank' => (int) $o->fk_bank, 'from' => substr($o->dateadh, 0, 10), 'to' => substr($o->datef, 0, 10));
		}
		echo json_encode($out)."\n";
	} elseif ($what == 'row') {
		$res = $db->query("SELECT status, fk_adherent, note FROM ".$db->prefix()."onboarding_paypal WHERE txid = '".$db->escape($argv[3])."'");
		echo json_encode($res ? $db->fetch_object($res) : null)."\n";
	} elseif ($what == 'assign') {
		$res = $db->query("SELECT rowid FROM ".$db->prefix()."onboarding_paypal WHERE txid = '".$db->escape($argv[3])."'");
		$o = $res ? $db->fetch_object($res) : null;
		echo $pp->record($o ? (int) $o->rowid : 0, (int) $argv[4])."\n";
	} elseif ($what == 'importsub') {
		// As the dues import records a PayPal payment made DAYS ago: its calendar month.
		$adh = new Adherent($db);
		$adh->fetch((int) $argv[3]);
		$paid = dol_now() - (int) $argv[4] * 86400;
		$from = dol_mktime(12, 0, 0, (int) date('m', $paid), 1, (int) date('Y', $paid));
		$adh->subscription($from, 40, 0, '', 'PayPal '.date('Y-m-d', $paid).' '.$adh->firstname.' '.$adh->lastname, '', '', '', dol_time_plus_duree(dol_time_plus_duree($from, 1, 'm'), -1, 'd'));
		echo "ok\n";
	} elseif ($what == 'through') {
		echo dol_print_date(getDolGlobalInt('ONBOARDING_PAYPAL_SYNCED_THROUGH'), '%Y-%m-%d %H:%M')."\n";
	}
} elseif ($job == 'gbbank') {
	// Givebutter bank entries: gbbank account REF | entries REF | tx TXID | catchup DAYS_AGO [dry]
	//                          | typed REF DAYS_AGO AMOUNT LABEL (an entry somebody typed in) | balance REF
	//                          | feed REF (the daily reconciling from Givebutter's transactions)
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	$what = isset($argv[2]) ? $argv[2] : '';
	$acc = new Account($db);
	$found = isset($argv[3]) && !in_array($what, array('tx', 'catchup', 'get'), true) ? $acc->fetch(0, $argv[3]) > 0 : false;
	if ($what == 'account') {
		if (!$found) {
			$acc->ref = $argv[3];
			$acc->label = 'Givebutter '.$argv[3];
			$acc->rappro = 1;
			$acc->type = Account::TYPE_CURRENT;
			$acc->currency_code = 'USD';
			$acc->country_id = 11;
			$acc->date_solde = dol_now() - 400 * 86400;
			$acc->solde = 0;
			$id = $acc->create($user);
			echo ($id > 0 ? 'created '.$id : 'failed: '.$acc->error)."\n";
		} else {
			echo 'exists '.$acc->id."\n";
		}
	} elseif ($what == 'get') {
		echo getDolGlobalString($argv[3])."\n";
	} elseif ($what == 'entries') {
		$p = $db->prefix();
		$out = array();
		$res = $db->query("SELECT b.rowid, b.dateo, b.amount, b.label, b.num_chq, (SELECT GROUP_CONCAT(u.type) FROM ".$p."bank_url AS u WHERE u.fk_bank = b.rowid) AS links, (SELECT pv.accountancy_code FROM ".$p."payment_various AS pv WHERE pv.fk_bank = b.rowid LIMIT 1) AS code, (SELECT s.rowid FROM ".$p."subscription AS s WHERE s.fk_bank = b.rowid LIMIT 1) AS sub FROM ".$p."bank AS b WHERE b.fk_account = ".((int) $acc->id)." ORDER BY b.rowid");
		while ($res && ($o = $db->fetch_object($res))) {
			$out[] = array('id' => (int) $o->rowid, 'day' => substr($o->dateo, 0, 10), 'amount' => round((float) $o->amount, 2), 'label' => $o->label, 'ref' => (string) $o->num_chq, 'links' => (string) $o->links, 'code' => (string) $o->code, 'sub' => (int) $o->sub);
		}
		echo json_encode($out)."\n";
	} elseif ($what == 'tx') {
		$res = $db->query("SELECT kind, amount, fee, fk_bank, fk_bank_fee, fk_bank_refund, refunded_at, note FROM ".$db->prefix()."onboarding_gb_bank WHERE gb_transaction_id = '".$db->escape($argv[3])."'");
		echo json_encode($res ? $db->fetch_object($res) : null)."\n";
	} elseif ($what == 'catchup') {
		echo json_encode($svc->givebutter()->bank()->catchUp(dol_now() - (int) $argv[3] * 86400, isset($argv[4]) && $argv[4] == 'dry'))."\n";
	} elseif ($what == 'typed') {
		echo $acc->addline(dol_now() - (int) $argv[4] * 86400, 'VIR', $argv[6], (float) $argv[5], '', 0, $user)."\n";
	} elseif ($what == 'balance') {
		echo round((float) $acc->solde(1), 2)."\n";
	} elseif ($what == 'feed') {
		dol_include_once('/onboarding/class/reconcile.class.php');
		$rec = new OnboardingReconcile($db, $svc);
		echo $rec->givebutter($user)."\n";
	}
} elseif ($job == 'paypal') {
	// paypal setup ID: a PayPal member whose last month ended 10 days ago |
	// paypal hold ID | paypal fresh on|off | paypal end ID
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'setup') {
		$adh = new Adherent($db);
		$adh->fetch((int) $argv[3]);
		$adh->array_options['options_payment_channel'] = 'PayPal';
		$adh->insertExtraFields();
		$db->query("DELETE FROM ".$db->prefix()."subscription WHERE fk_adherent = ".((int) $adh->id));
		$adh->subscription(dol_now() - 40 * 86400, 40, 0, '', 'PayPal sandbox', '', '', '', dol_now() - 10 * 86400);
		$db->query("UPDATE ".$db->prefix()."adherent SET datefin = (SELECT MAX(datef) FROM ".$db->prefix()."subscription WHERE fk_adherent = ".((int) $adh->id).") WHERE rowid = ".((int) $adh->id));
		echo "ok\n";
	} elseif ($what == 'hold') {
		// What 0.8.2 to 0.10 did to a PayPal member while PayPal data was missing.
		$db->query("UPDATE ".$db->prefix()."adherent SET datefin = '".$db->idate(dol_now() + 86400)."' WHERE rowid = ".((int) $argv[3]));
		echo "ok\n";
	} elseif ($what == 'fresh') {
		// fresh on|off: the PayPal sync connected and just run, or not
		if ($argv[3] == 'on') {
			dolibarr_set_const($db, 'ONBOARDING_PAYPAL_CLIENT_ID', 'sandbox-paypal-id', 'chaine', 0, '', $conf->entity);
			dolibarr_set_const($db, 'ONBOARDING_PAYPAL_SYNCED_THROUGH', dol_now(), 'chaine', 0, '', $conf->entity);
		} else {
			dolibarr_del_const($db, 'ONBOARDING_PAYPAL_CLIENT_ID', $conf->entity);
			dolibarr_del_const($db, 'ONBOARDING_PAYPAL_SYNCED_THROUGH', $conf->entity);
		}
		echo "ok\n";
	} elseif ($what == 'end') {
		$res = $db->query("SELECT datefin FROM ".$db->prefix()."adherent WHERE rowid = ".((int) $argv[3]));
		$o = $res ? $db->fetch_object($res) : null;
		echo ($o && $o->datefin ? dol_print_date($db->jdate($o->datefin), '%Y-%m-%d') : '')."\n";
	}
} elseif ($job == 'mailgate') {
	// mailgate send TO SUBJECT: an email straight through CMailFile, as Dolibarr's
	// own code sends them | mailgate daily
	dol_include_once('/onboarding/class/mailgate.class.php');
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'send') {
		require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
		// A temporary attachment, gone before anyone approves, as Dolibarr's own are.
		$tmp = tempnam(sys_get_temp_dir(), 'att');
		file_put_contents($tmp, "attached text\n");
		$m = new CMailFile($argv[4], $argv[3], 'sandbox@example.test', "Sent by Dolibarr itself.\n", array($tmp), array('text/plain'), array('note.txt'));
		echo ($m->sendfile() ? 'true' : 'false')."\n";
		@unlink($tmp);
	} elseif ($what == 'daily') {
		echo (new OnboardingMailGate($db))->daily()."\n";
	} elseif ($what == 'reset') {
		$db->query("DELETE FROM ".$db->prefix()."onboarding_mail_kind");
		$db->query("UPDATE ".$db->prefix()."onboarding_mail_hold SET status = 'rejected' WHERE status = 'pending'");
		echo "ok\n";
	}
} elseif ($job == 'home') {
	// home check < YAML: the problems found in a home page layout, one per line
	dol_include_once('/onboarding/class/home.class.php');
	list($sections, $problems) = OnboardingHome::read((string) file_get_contents('php://stdin'));
	echo count($sections)." sections\n".implode("\n", $problems)."\n";
} elseif ($job == 'selfupdate') {
	// selfupdate latest: the version the mock "GitHub" offers |
	// selfupdate install: install a zip of this module, version 9.9.9, into a copy
	// of it (the real one is read-only here), with a file the new one lacks
	dol_include_once('/onboarding/class/selfupdate.class.php');
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$su = new OnboardingSelfUpdate($db);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'latest') {
		dolibarr_set_const($db, 'ONBOARDING_UPDATE_VERSION_URL', 'http://givebutter:8090/update/modOnboarding.class.php', 'chaine', 0, '', $conf->entity);
		echo json_encode(array('latest' => $su->latest(true), 'installed' => OnboardingSelfUpdate::installed(), 'cannot' => OnboardingSelfUpdate::cannotWrite()))."\n";
	} elseif ($what == 'install') {
		$src = OnboardingSelfUpdate::moduleDir();
		$target = DOL_DATA_ROOT.'/onboarding/selftest-target';
		dol_delete_dir_recursive($target);
		dolCopyDir($src, $target, '0', 1);
		file_put_contents($target.'/old-file-gone.txt', 'stale');
		$zipPath = DOL_DATA_ROOT.'/onboarding/selftest.zip';
		@unlink($zipPath);
		$zip = new ZipArchive();
		$zip->open($zipPath, ZipArchive::CREATE);
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
		foreach ($it as $f) {
			$rel = substr($f->getPathname(), strlen($src) + 1);
			if (strpos($rel, '.git') === 0 || strpos($rel, 'sandbox/node_modules') === 0) {
				continue;
			}
			$body = file_get_contents($f->getPathname());
			if ($rel == 'core/modules/modOnboarding.class.php') {
				$body = preg_replace("/\\\$this->version = '[^']*'/", "\\\$this->version = '9.9.9'", $body);
			}
			$zip->addFromString('dolibarr-onboarding-main/'.$rel, $body);
		}
		$zip->close();
		$r = $su->install($zipPath, $target);
		$r['installed'] = OnboardingSelfUpdate::versionIn(file_get_contents($target.'/core/modules/modOnboarding.class.php'));
		$r['stale_gone'] = !file_exists($target.'/old-file-gone.txt');
		$r['backups'] = count(glob(OnboardingSelfUpdate::workDir().'/backup-*', GLOB_ONLYDIR) ?: array());
		$r['bad'] = $su->install(__FILE__, $target);
		dol_delete_dir_recursive($target);
		echo json_encode($r)."\n";
	}
} elseif ($job == 'connect') {
	echo $svc->givebutter()->connectGivebutter(isset($argv[2]) ? $argv[2] : '')."\n";
} elseif ($job == 'import') {
	echo implode("\n", $svc->importLegacy((string) file_get_contents('php://stdin'), !(isset($argv[2]) && $argv[2] == 'go')))."\n";
} elseif ($job == 'emails') {
	echo implode("\n", $svc->updates()->importEmails((string) file_get_contents('php://stdin'), 'sandbox import', !(isset($argv[2]) && $argv[2] == 'go')))."\n";
} elseif ($job == 'contact') {
	// What the email updates list holds for one address.
	$id = $svc->contactByEmail(isset($argv[2]) ? $argv[2] : '');
	$out = array('id' => $id, 'tagged' => false, 'unsubscribed' => $svc->updates()->isUnsubscribed(isset($argv[2]) ? $argv[2] : ''), 'contacts' => 0);
	if ($id) {
		$c = new Contact($db);
		$c->fetch($id);
		$res = $db->query("SELECT COUNT(*) AS n FROM ".$db->prefix()."socpeople WHERE LOWER(email) = '".$db->escape(OnboardingService::cleanEmail($argv[2]))."'");
		$out = array_merge($out, array('tagged' => $svc->updates()->isTaggedForUpdates($id), 'firstname' => $c->firstname, 'lastname' => $c->lastname, 'note' => $c->note_private, 'fields' => $c->array_options, 'contacts' => (int) $db->fetch_object($res)->n));
	}
	echo json_encode($out)."\n";
} elseif ($job == 'unsubscribe') {
	$c = new Contact($db);
	$c->email = OnboardingService::cleanEmail(isset($argv[2]) ? $argv[2] : '');
	echo $c->setNoEmail(1)."\n";
} elseif ($job == 'training') {
	dol_include_once('/onboarding/class/training.class.php');
	$t = new OnboardingTraining($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	$id = (int) (isset($argv[3]) ? $argv[3] : 0);
	if ($what == 'match') {
		echo $t->assignTrainer($id, (int) $argv[4])."\n";
	} elseif ($what == 'void') {
		echo ($t->voidTraining($id, $user) ? 'voided' : 'not voided')."\n";
	} elseif ($what == 'approve') {
		echo $t->approveCredit($id, $user)."\n";
	} elseif ($what == 'reject') {
		echo $t->rejectCredit($id, $user)."\n";
	} elseif ($what == 'refunded') {
		echo $t->markRefunded($id)."\n";
	} elseif ($what == 'link') {
		echo $t->linkRegistration($id, (int) $argv[4])."\n";
	} elseif ($what == 'expire') {
		echo $t->expireRegistrations()."\n";
	} elseif ($what == 'balance') {
		echo $t->balance($argv[3], $argv[4])."\n";
	}
} elseif ($job == 'deadlines') {
	dol_include_once('/onboarding/class/deadline.class.php');
	OnboardingService::$now = dol_now() + ((int) (isset($argv[2]) ? $argv[2] : 0)) * 86400;
	echo (new OnboardingDeadlines($db, $svc))->run()."\n";
} elseif ($job == 'deadline') {
	// Fixtures for the deadline reminder test: people, a group, a project, tasks.
	dol_include_once('/onboarding/class/deadline.class.php');
	require_once DOL_DOCUMENT_ROOT.'/user/class/usergroup.class.php';
	require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
	require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
	$deadlines = new OnboardingDeadlines($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'setup') {
		$stamp = preg_replace('/\D/', '', $argv[3]);
		$ids = array();
		foreach (array('treasurer' => 'Tess', 'president' => 'Pres', 'secretary' => 'Sec', 'quiet' => 'Quinn') as $role => $first) {
			$u = new User($db);
			$u->login = $role.$stamp;
			$u->firstname = $first;
			$u->lastname = 'Board'.$stamp;
			$u->email = $role !== 'quiet' ? $role.'-'.$stamp.'@example.test' : '';
			$ids[$role] = $u->create($user);
		}
		$g = new UserGroup($db);
		$g->name = 'Board '.$stamp;
		$ids['group'] = $g->create($user);
		foreach (array('treasurer', 'president', 'secretary', 'quiet') as $role) {
			$u = new User($db);
			$u->fetch($ids[$role]);
			$u->SetInGroup($ids['group'], $conf->entity);
		}
		$p = new Project($db);
		$p->ref = 'PJ'.$stamp;
		$p->title = 'Board deadlines '.$stamp;
		$p->socid = 0;
		$p->date_start = dol_now();
		$ids['project'] = $p->create($user);
		$p->setValid($user);
		echo json_encode($ids)."\n";
	} elseif ($what == 'task') {
		$in = json_decode($argv[3], true);
		$t = new Task($db);
		$t->fk_project = (int) $in['project'];
		$t->ref = 'TK'.preg_replace('/\D/', '', microtime(true));
		$t->label = $in['label'];
		$t->description = isset($in['description']) ? $in['description'] : '';
		$t->date_start = isset($in['start']) ? dol_now() + $in['start'] * 86400 : '';
		$t->date_end = isset($in['due']) ? dol_now() + $in['due'] * 86400 : '';
		$t->progress = 0;
		foreach (array('remind_every', 'escalate_days', 'escalate_group', 'repeat_yearly') as $f) {
			if (isset($in[$f])) {
				$t->array_options['options_'.$f] = $in[$f];
			}
		}
		$id = $t->create($user);
		if ($id <= 0) {
			fwrite(STDERR, 'task create failed: '.$t->error."\n");
			exit(1);
		}
		foreach ((array) (isset($in['assign']) ? $in['assign'] : array()) as $uid) {
			$t->add_contact((int) $uid, 'TASKEXECUTIVE', 'internal');
		}
		echo $id."\n";
	} elseif ($what == 'link') {
		echo $deadlines->link((int) $argv[3], (int) $argv[4])."\n";
	} elseif ($what == 'show' || $what == 'find') {
		$where = $what == 'show' ? "t.rowid = ".((int) $argv[3]) : "t.label = '".$db->escape($argv[3])."'";
		$res = $db->query("SELECT t.rowid, t.dateo, t.datee, t.progress, t.fk_statut, ef.remind_every, ef.escalate_days, ef.escalate_group, ef.repeat_yearly FROM ".$db->prefix()."projet_task AS t LEFT JOIN ".$db->prefix()."projet_task_extrafields AS ef ON ef.fk_object = t.rowid WHERE ".$where." ORDER BY t.rowid");
		$out = array();
		while ($res && ($o = $db->fetch_object($res))) {
			$o->assigned = array_keys($deadlines->assignees($o->rowid));
			$out[] = $o;
		}
		echo json_encode($out)."\n";
	}
} elseif ($job == 'tab') {
	// Fixtures and actions for the member tab test (e2e-tab.mjs).
	dol_include_once('/onboarding/class/tab.class.php');
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
	$tab = new OnboardingTab($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'setup') {
		// setup WAREHOUSE CAMPAIGN: Products, Tags and Stocks on, a warehouse, the settings, the tag
		foreach (array('modProduct', 'modCategorie', 'modStock') as $module) {
			$r = activateModule($module);
			if (!empty($r['errors'])) {
				fwrite(STDERR, $module.': '.implode('; ', $r['errors'])."\n");
				exit(1);
			}
		}
		// Older Dolibarr versions don't add a module to $conf when it is turned on.
		$conf->setValues($db);
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
		$res = $db->query("SELECT rowid FROM ".$db->prefix()."entrepot WHERE ref = '".$db->escape($argv[3])."'");
		if (!$res || !$db->fetch_object($res)) {
			$e = new Entrepot($db);
			$e->ref = $argv[3];
			$e->label = $argv[3];
			$e->statut = 1;
			if ($e->create($user) <= 0) {
				fwrite(STDERR, 'warehouse: '.$e->error."\n");
				exit(1);
			}
		}
		foreach (array('ONBOARDING_TAB_WAREHOUSE' => $argv[3], 'ONBOARDING_TAB_CAMPAIGN_CODE' => $argv[4], 'ONBOARDING_TAB_TOPUP_URL' => 'http://givebutter:8090/checkout?campaign='.$argv[4], 'ONBOARDING_TAB_WELCOME' => '5', 'ONBOARDING_TAB_OVERDRAFT' => '0') as $k => $v) {
			dolibarr_set_const($db, $k, $v, 'chaine', 0, '', $conf->entity);
		}
		echo $tab->installTag()."\n";
	} elseif ($what == 'product') {
		// product REF LABEL PRICE TAGGED(1|0): a product on sale, with or without the tab's tag
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$pr = new Product($db);
		$pr->ref = $argv[3];
		$pr->label = $argv[4];
		$pr->type = 0;
		$pr->status = 1;
		$pr->status_buy = 1;
		$pr->tva_tx = 0;
		$pr->price_base_type = 'TTC';
		$pr->price = (float) $argv[5];
		$pr->price_ttc = (float) $argv[5];
		$id = $pr->create($user);
		if ($id <= 0) {
			fwrite(STDERR, 'product: '.$pr->error."\n");
			exit(1);
		}
		if (!empty($argv[6])) {
			$cat = new Categorie($db);
			$cat->fetch(0, OnboardingTab::tagLabel(), Categorie::TYPE_PRODUCT);
			$pr->fetch($id);
			$cat->add_type($pr, Categorie::TYPE_PRODUCT);
		}
		echo $id."\n";
	} elseif ($what == 'restock') {
		// restock PRODUCT QTY: put stock into the tab's warehouse
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';
		$m = new MouvementStock($db);
		echo $m->reception($user, (int) $argv[3], $tab->warehouse(), (float) $argv[4], 0, 'Sandbox restock')."\n";
	} elseif ($what == 'stock') {
		// stock PRODUCT: what the tab's warehouse holds
		$res = $db->query("SELECT reel FROM ".$db->prefix()."product_stock WHERE fk_product = ".((int) $argv[3])." AND fk_entrepot = ".$tab->warehouse());
		$o = $res ? $db->fetch_object($res) : null;
		echo ($o ? (float) $o->reel : 0)."\n";
	} elseif ($what == 'age') {
		// age ROW SECONDS: make an entry older
		echo (int) $db->query("UPDATE ".$db->prefix()."onboarding_tab SET datec = '".$db->idate(dol_now() - (int) $argv[4])."' WHERE rowid = ".((int) $argv[3]))."\n";
	} elseif ($what == 'balance') {
		echo $tab->balance((int) $argv[3])."\n";
	} elseif ($what == 'welcome') {
		echo $tab->grantWelcomeAll()."\n";
	} elseif ($what == 'unmatched') {
		echo json_encode($tab->unmatched())."\n";
	} elseif ($what == 'assign') {
		echo ($tab->assign((int) $argv[3], (int) $argv[4]) ? 'assigned' : 'refused')."\n";
	} elseif ($what == 'adjust') {
		echo $tab->adjust((int) $argv[3], (float) $argv[4], $argv[5], $user)."\n";
	} elseif ($what == 'status') {
		// status MEMBER 0|1: a member who is no longer active, or is again
		echo (int) $db->query("UPDATE ".$db->prefix()."adherent SET statut = ".((int) $argv[4])." WHERE rowid = ".((int) $argv[3]))."\n";
	} elseif ($what == 'daily') {
		echo $tab->daily()."\n";
	} else {
		fwrite(STDERR, "tab setup|product|restock|stock|age|balance|welcome|unmatched|assign|adjust|status|daily\n");
		exit(1);
	}
} elseif ($job == 'purchase') {
	// Fixtures and actions for the purchase request test.
	dol_include_once('/onboarding/class/purchase.class.php');
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$pu = new OnboardingPurchase($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'const') {
		echo dolibarr_set_const($db, $argv[3], isset($argv[4]) ? $argv[4] : '', 'chaine', 0, '', $conf->entity)."\n";
	} elseif ($what == 'member') {
		// member EMAIL CODE FIRST LAST: a validated member paid up for a year, with a member code
		$adh = new Adherent($db);
		$adh->firstname = $argv[5];
		$adh->lastname = $argv[6];
		$adh->email = $argv[3];
		$adh->login = $argv[3];
		$adh->morphy = 'phy';
		$adh->typeid = getDolGlobalInt('ONBOARDING_TYPE_STANDARD');
		$adh->public = 0;
		$adh->statut = Adherent::STATUS_DRAFT;
		$adh->status = Adherent::STATUS_DRAFT;
		$adh->array_options = array('options_member_code' => $argv[4]);
		$id = $adh->create($user);
		if ($id <= 0) {
			fwrite(STDERR, 'member create failed: '.$adh->error."\n");
			exit(1);
		}
		$adh->fetch($id);
		$adh->validate($user);
		$db->query("UPDATE ".$db->prefix()."adherent SET datefin = '".$db->idate(dol_now() + 365 * 86400)."' WHERE rowid = ".((int) $id));
		echo $id."\n";
	} elseif ($what == 'roletags') {
		echo $pu->installRoleTags()."\n";
	} elseif ($what == 'tag' || $what == 'untag') {
		// tag|untag EMAIL ROLE: give a member a role, or take it away
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
		$pu->installRoleTags();
		$m = $pu->memberByEmail($argv[3]);
		$cat = new Categorie($db);
		if (!$m || $cat->fetch(0, $argv[4], Categorie::TYPE_MEMBER) <= 0) {
			fwrite(STDERR, 'no such member or role: '.$argv[3].' '.$argv[4]."\n");
			exit(1);
		}
		$adh = new Adherent($db);
		$adh->fetch((int) $m->rowid);
		echo ($what == 'tag' ? $cat->add_type($adh, Categorie::TYPE_MEMBER) : $cat->del_type($adh, Categorie::TYPE_MEMBER))."\n";
	} elseif ($what == 'budget') {
		echo ($pu->training->post('zone', $argv[3], (float) $argv[4], 'allocation', 0, 'test budget', 0, (int) $user->id) ? 'ok' : 'failed')."\n";
	} elseif ($what == 'bank') {
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$a = new Account($db);
		$a->ref = 'T'.mt_rand(100000, 999999); // the column is short
		$a->label = $argv[3];
		$a->courant = 1;
		$a->clos = 0;
		$a->currency_code = 'USD';
		$a->country_id = 1;
		$a->date_solde = dol_now();
		$a->solde = 0;
		$made = $a->create($user);
		if ($made <= 0) {
			fwrite(STDERR, 'bank create failed: '.$a->error.' '.implode('; ', (array) $a->errors)."\n");
		}
		echo $made."\n";
	} elseif ($what == 'pay') {
		// pay ID BANK [FINAL [none]]: a request for purchase needs the final amount and the
		// order receipt (a small PDF here; "none" leaves it out)
		$pdf = "%PDF-1.4\n".str_repeat("1 0 obj<<>>endobj\n", 10)."%%EOF";
		echo $pu->markPaid((int) $argv[3], (int) $argv[4], $user, isset($argv[5]) ? (float) $argv[5] : 0, isset($argv[6]) && $argv[6] == 'none' ? '' : $pdf)."\n";
	} elseif ($what == 'resend') {
		echo $pu->resend((int) $argv[3])."\n";
	} elseif ($what == 'cancel') {
		echo $pu->cancel((int) $argv[3], $user)."\n";
	} elseif ($what == 'link') {
		echo $pu->link((int) $argv[3], $argv[4], $argv[5])."\n";
	} elseif ($what == 'login') {
		// login EMAIL: a Dolibarr login linked to the member with that email
		$m = $pu->memberByEmail($argv[3]);
		if (!$m) {
			fwrite(STDERR, 'no such member: '.$argv[3]."
");
			exit(1);
		}
		$u = new User($db);
		$u->login = 'm'.$m->rowid.'-'.mt_rand(1000, 9999);
		$u->firstname = $m->firstname;
		$u->lastname = $m->lastname;
		$u->email = $argv[3];
		$uid = $u->create($user);
		if ($uid <= 0) {
			fwrite(STDERR, 'user create failed: '.$u->error."
");
			exit(1);
		}
		$db->query("UPDATE ".$db->prefix()."user SET fk_member = ".((int) $m->rowid)." WHERE rowid = ".((int) $uid));
		echo $uid."
";
	} elseif ($what == 'handle') {
		// handle ID VALUE: change the Venmo handle on a request, to test a missing one
		echo ($db->query("UPDATE ".$db->prefix()."onboarding_purchase SET pay_handle = '".$db->escape(isset($argv[4]) ? $argv[4] : '')."' WHERE rowid = ".((int) $argv[3])) ? 'ok' : 'failed')."
";
	} elseif ($what == 'task') {
		// task ID: the request's Venmo task, with who is assigned
		$row = $pu->fetch((int) $argv[3]);
		$out = null;
		if ($row && (int) $row->fk_task > 0) {
			$res = $db->query("SELECT t.rowid, t.label, t.description, t.progress, t.datee, t.fk_projet, ef.remind_every FROM ".$db->prefix()."projet_task AS t LEFT JOIN ".$db->prefix()."projet_task_extrafields AS ef ON ef.fk_object = t.rowid WHERE t.rowid = ".((int) $row->fk_task));
			$out = $res ? $db->fetch_object($res) : null;
			if ($out) {
				dol_include_once('/onboarding/class/deadline.class.php');
				$out->assignees = array_keys((new OnboardingDeadlines($db, $svc))->assignees((int) $out->rowid));
			}
		}
		echo json_encode($out)."
";
	} elseif ($what == 'show') {
		$row = $pu->fetch((int) $argv[3]);
		if ($row) {
			unset($row->token);
		}
		echo json_encode($row)."\n";
	}
} elseif ($job == 'discord') {
	// discord set EMAIL FIELD VALUE: discord_id or discord_handle on a member card |
	// discord get EMAIL | discord const NAME | discord alert KEY SUBJECT BODY |
	// discord clear KEY MESSAGE | discord rows KIND ID (tokens left out) | discord sweep |
	// discord reach EMAIL (1: Discord would be tried) | discord url (where Discord calls go)
	dol_include_once('/onboarding/class/discord.class.php');
	$what = isset($argv[2]) ? $argv[2] : '';
	$p = $db->prefix();
	if ($what == 'set' || $what == 'get') {
		$res = $db->query("SELECT rowid FROM ".$p."adherent WHERE LOWER(email) = '".$db->escape(strtolower($argv[3]))."' ORDER BY rowid DESC LIMIT 1");
		$o = $res ? $db->fetch_object($res) : null;
		if (!$o) {
			fwrite(STDERR, 'no such member: '.$argv[3]."\n");
			exit(1);
		}
		if ($what == 'set') {
			$field = $argv[4] == 'discord_handle' ? 'discord_handle' : 'discord_id';
			$res = $db->query("SELECT rowid FROM ".$p."adherent_extrafields WHERE fk_object = ".((int) $o->rowid));
			if ($res && $db->fetch_object($res)) {
				$ok = $db->query("UPDATE ".$p."adherent_extrafields SET ".$field." = '".$db->escape($argv[5])."' WHERE fk_object = ".((int) $o->rowid));
			} else {
				$ok = $db->query("INSERT INTO ".$p."adherent_extrafields (fk_object, ".$field.") VALUES (".((int) $o->rowid).", '".$db->escape($argv[5])."')");
			}
			echo ($ok ? 'ok' : 'failed: '.$db->lasterror())."\n";
		} else {
			$m = (new OnboardingDiscord($db, $svc))->member($argv[3]);
			echo ($m ? $m->discord_id : '')."\n";
		}
	} elseif ($what == 'const') {
		echo getDolGlobalString($argv[3])."\n";
	} elseif ($what == 'alert') {
		$svc->alert($argv[3], $argv[4], $argv[5]);
		echo "ok\n";
	} elseif ($what == 'clear') {
		$svc->alertClear($argv[3], $argv[4]);
		echo "ok\n";
	} elseif ($what == 'test') {
		echo json_encode((new OnboardingDiscord($db, $svc))->test($argv[3]))."\n";
	} elseif ($what == 'rows') {
		$out = array();
		$res = $db->query("SELECT kind, fk_object, email, discord_user, status, thread_id, message_id, result FROM ".$p."onboarding_discord WHERE kind = '".$db->escape($argv[3])."' AND fk_object = ".((int) $argv[4])." ORDER BY rowid");
		while ($res && ($o = $db->fetch_object($res))) {
			$out[] = $o;
		}
		echo json_encode($out)."\n";
	} elseif ($what == 'sweep') {
		echo (new OnboardingDiscord($db, $svc))->sweep()."\n";
	} elseif ($what == 'reach') {
		echo ((new OnboardingDiscord($db, $svc))->reachable($argv[3]) ? '1' : '0')."\n";
	} elseif ($what == 'url') {
		echo OnboardingDiscord::notifyUrl(rtrim(getDolGlobalString('ONBOARDING_WEBSITE_URL'), '/'))."\n";
	}
} elseif ($job == 'security') {
	// Removing logins when a role ends, and old bank data, without waiting for the daily job.
	dol_include_once('/onboarding/class/security.class.php');
	$sec = new OnboardingSecurity($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'user') {
		// user LOGIN MEMBERID admin|user: a working login linked to a member card
		$u = new User($db);
		$u->login = $argv[3];
		$u->lastname = $argv[3];
		$u->email = $argv[3].'@example.org';
		$u->admin = $argv[5] == 'admin' ? 1 : 0;
		$u->entity = $conf->entity;
		$id = $u->create($user);
		if ($id <= 0) {
			fwrite(STDERR, 'user create failed: '.$u->error."\n");
			exit(1);
		}
		$db->query("UPDATE ".$db->prefix()."user SET fk_member = ".((int) $argv[4])." WHERE rowid = ".((int) $id));
		echo $id."\n";
	} elseif ($what == 'run') {
		OnboardingService::$now = dol_now() + ((int) (isset($argv[3]) ? $argv[3] : 0)) * 86400;
		echo $sec->run()."\n";
	} elseif ($what == 'yearly') {
		OnboardingService::$now = dol_now() + ((int) (isset($argv[3]) ? $argv[3] : 0)) * 86400;
		echo $sec->review(isset($argv[4]) && $argv[4] == 'now')."\n";
	} elseif ($what == 'issues') {
		// issues DAYS: the daily read of the monthly security checks, DAYS from now
		OnboardingService::$now = dol_now() + ((int) (isset($argv[3]) ? $argv[3] : 0)) * 86400;
		echo $sec->issues()."\n";
	} elseif ($what == 'openissues') {
		echo json_encode((object) $sec->openIssues())."\n";
	} elseif ($what == 'reviews') {
		echo json_encode((object) $sec->reviews())."\n";
	} elseif ($what == 'reviewlink') {
		echo $sec->reviewLink((int) $argv[3], $argv[4])."\n";
	} elseif ($what == 'owners') {
		echo json_encode($sec->owners())."\n";
	} elseif ($what == 'logins') {
		echo json_encode($sec->logins())."\n";
	} elseif ($what == 'status') {
		$res = $db->query("SELECT statut FROM ".$db->prefix()."user WHERE login = '".$db->escape($argv[3])."'");
		$o = $db->fetch_object($res);
		echo ($o ? (int) $o->statut : -1)."\n";
	} elseif ($what == 'resign') {
		$adh = new Adherent($db);
		$adh->fetch((int) $argv[3]);
		echo $adh->resiliate($user)."\n";
	} elseif ($what == 'purge') {
		OnboardingService::$now = dol_now() + ((int) (isset($argv[3]) ? $argv[3] : 0)) * 86400;
		echo $sec->purge()."\n";
	} elseif ($what == 'line') {
		// line ACCOUNT DAY: a statement line on that day, as if read from the bank
		$db->query("INSERT INTO ".$db->prefix()."onboarding_stmt (entity, fk_account, dateo, amount, label, status, hash, datec) VALUES (".((int) $conf->entity).", ".((int) $argv[3]).", '".$db->escape($argv[4])."', 1, 'retention test', 'open', '".sha1(mt_rand().$argv[4])."', '".$db->idate(dol_now())."')");
		echo $db->last_insert_id($db->prefix()."onboarding_stmt")."\n";
	} elseif ($what == 'count') {
		$res = $db->query("SELECT COUNT(*) AS n FROM ".$db->prefix()."onboarding_stmt WHERE fk_account = ".((int) $argv[3]));
		echo (int) $db->fetch_object($res)->n."\n";
	} elseif ($what == 'review') {
		echo json_encode($sec->pastRetention())."\n";
	}
} elseif ($job == 'plaid') {
	// Bank feeds without the page: plaid connect PUBLIC_TOKEN NAME | items | map PLAIDACCOUNT BANKACCOUNT | sync
	dol_include_once('/onboarding/class/plaid.class.php');
	$pl = new OnboardingPlaid($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'connect') {
		echo $pl->connect($argv[3], isset($argv[4]) ? $argv[4] : 'Test Bank')."\n";
	} elseif ($what == 'items') {
		echo json_encode(array_values($pl->items()))."\n";
	} elseif ($what == 'map') {
		$pl->map((int) $argv[3], (int) $argv[4]);
		echo "ok\n";
	} elseif ($what == 'sync') {
		echo $pl->sync()."\n";
	} elseif ($what == 'token') {
		echo $pl->linkToken($user, isset($argv[3]) ? (int) $argv[3] : 0)."\n";
	} elseif ($what == 'disconnect') {
		echo $pl->disconnect((int) $argv[3])."\n";
	} elseif ($what == 'stored') {
		$res = $db->query("SELECT access_token FROM ".$db->prefix()."onboarding_plaid_item ORDER BY rowid DESC LIMIT 1");
		$o = $db->fetch_object($res);
		echo ($o ? substr($o->access_token, 0, 9) : '')."\n";
	}
} elseif ($job == 'venmo') {
	// The Venmo email reports' daily check, and making the last report look old.
	dol_include_once('/onboarding/class/venmo.class.php');
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'daily') {
		echo (new OnboardingVenmo($db, $svc))->daily()."\n";
	} elseif ($what == 'age') {
		$last = OnboardingVenmo::last();
		dolibarr_set_const($db, OnboardingVenmo::LAST, json_encode(array('t' => ($last ? $last['t'] : dol_now()) - (int) $argv[3] * 86400, 'result' => $last ? $last['result'] : '')), 'chaine', 0, '', $conf->entity);
		echo "aged\n";
	} elseif ($what == 'last') {
		echo json_encode(OnboardingVenmo::last())."\n";
	}
} elseif ($job == 'reconcile') {
	// Reconcile bank accounts, without the page.
	dol_include_once('/onboarding/class/reconcile.class.php');
	$rec = new OnboardingReconcile($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'upload') {
		$tmp = tempnam(sys_get_temp_dir(), 'stmt');
		file_put_contents($tmp, file_get_contents('php://stdin'));
		echo $rec->upload((int) $argv[3], $tmp, $argv[4], $user)."\n";
		@unlink($tmp);
	} elseif ($what == 'paypal') {
		echo $rec->paypal($user)."\n";
	} elseif ($what == 'daily') {
		echo $rec->daily()."\n";
	} elseif ($what == 'open') {
		echo json_encode($rec->open((int) $argv[3]))."\n";
	} elseif ($what == 'missing') {
		echo json_encode($rec->missing((int) $argv[3]))."\n";
	} elseif ($what == 'files') {
		echo json_encode($rec->files((int) $argv[3]))."\n";
	} elseif ($what == 'lines') {
		$out = array();
		$res = $db->query("SELECT rowid, dateo, amount, label, rappro, num_releve FROM ".$db->prefix()."bank WHERE fk_account = ".((int) $argv[3])." ORDER BY rowid");
		while ($res && ($o = $db->fetch_object($res))) {
			$out[] = $o;
		}
		echo json_encode($out)."\n";
	} elseif ($what == 'transfer') {
		// transfer FROM TO DAY AMOUNT: an internal transfer, both sides linked as Dolibarr makes them
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$a = new Account($db);
		$a->fetch((int) $argv[3]);
		$b = new Account($db);
		$b->fetch((int) $argv[4]);
		$t = strtotime($argv[5].' 12:00:00');
		$la = $a->addline($t, 'VIR', 'Transfer to '.$b->label, -(float) $argv[6], '', 0, $user);
		$lb = $b->addline($t, 'VIR', 'Transfer from '.$a->label, (float) $argv[6], '', 0, $user);
		$a->add_url_line($la, $lb, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert');
		$b->add_url_line($lb, $la, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert');
		echo $la.' '.$lb."\n";
	} elseif ($what == 'link') {
		// link LINE MEMBER: an entry linked to a member, as the PayPal sync makes them
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$a = new Account($db);
		echo $a->add_url_line((int) $argv[3], (int) $argv[4], DOL_URL_ROOT.'/adherents/card.php?rowid=', 'member', 'member')."\n";
	} elseif ($what == 'undo') {
		echo $rec->undo((int) $argv[3])."\n";
	} elseif ($what == 'rules') {
		echo json_encode($rec->byRules((int) $argv[3]))."\n";
	} elseif ($what == 'unrule') {
		echo $rec->undoRule((int) $argv[3], $user)."\n";
	} elseif ($what == 'twin') {
		echo $rec->fixTwin((int) $argv[3], $user)."\n";
	} elseif ($what == 'compare') {
		$res = $db->query("SELECT * FROM ".$db->prefix()."onboarding_stmt_file WHERE rowid = ".((int) $argv[3]));
		echo json_encode($rec->compare($db->fetch_object($res)))."\n";
	} elseif ($what == 'aside') {
		echo json_encode($rec->setAside((int) $argv[3]))."\n";
	} elseif ($what == 'why') {
		echo $rec->why($rec->row((int) $argv[3]))."\n";
	} elseif ($what == 'decide') {
		echo $rec->decide((int) $argv[3], $argv[4], isset($argv[5]) ? (int) $argv[5] : 0, $user)."\n";
	} elseif ($what == 'force') {
		echo $rec->forceLine((int) $argv[3], $user)."\n";
	}
} elseif ($job == 'filing') {
	// Yearly filings: run the daily step as if it were DAY (Y-m-d), and fixtures.
	dol_include_once('/onboarding/class/filing.class.php');
	$fi = new OnboardingFiling($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'run') {
		OnboardingService::$now = strtotime($argv[3].' 12:00:00');
		echo $fi->run()."\n";
	} elseif ($what == 'link') {
		$f = $fi->fetchFy((int) $argv[3]);
		echo ($f ? $fi->link($f->rowid, $argv[4]) : '')."\n";
	} elseif ($what == 'show') {
		$f = $fi->fetchFy((int) $argv[3]);
		if ($f) {
			$f->missing = $fi->missingCount($f);
			$f->form = $fi->form($f);
		}
		echo json_encode($f)."\n";
	} elseif ($what == 'line') {
		// line ACCOUNT DAY AMOUNT LABEL
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$a = new Account($db);
		$a->fetch((int) $argv[3]);
		echo $a->addline(strtotime($argv[4].' 12:00:00'), 'VIR', $argv[6], (float) $argv[5], '', 0, $user)."\n";
	} elseif ($what == 'reconcile') {
		$db->query("UPDATE ".$db->prefix()."bank SET rappro = 1, num_releve = '".$db->escape($argv[4])."' WHERE fk_account = ".((int) $argv[3])." AND dateo >= '".$db->escape($argv[4])."-01' AND dateo < '".date('Y-m-d', strtotime($argv[4].'-01 12:00:00 +1 month'))."'");
		echo "ok\n";
	} elseif ($what == 'reset') {
		foreach (array('onboarding_filing_event', 'onboarding_filing_doc', 'onboarding_filing') as $t) {
			$db->query("DELETE FROM ".$db->prefix().$t);
		}
		echo "ok\n";
	}
} elseif ($job == 'reinit') {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	// Enabling again runs the module's init: new tables, columns, fields, jobs.
	$user = new User($db);
	$user->fetch(0, getenv('DOLI_ADMIN_LOGIN') ?: 'admin');
	$user->getrights();
	$r = activateModule('modOnboarding');
	// activateModule skips init when the module is already on; run it anyway.
	dol_include_once('/onboarding/core/modules/modOnboarding.class.php');
	$mod = new modOnboarding($db);
	$ok = $mod->init('') > 0;
	echo empty($r['errors']) && $ok ? "ok\n" : trim(implode('; ', $r['errors']).' '.$mod->error)."\n";
} elseif ($job == 'docs') {
	echo $svc->fetchDocs()."\n";
} elseif ($job == 'bookings') {
	dol_include_once('/onboarding/class/booking.class.php');
	OnboardingService::$now = dol_now() + ((int) (isset($argv[2]) ? $argv[2] : 0)) * 60;
	echo (new OnboardingBooking($db, $svc))->run()."\n";
} elseif ($job == 'booking') {
	dol_include_once('/onboarding/class/booking.class.php');
	$bk = new OnboardingBooking($db, $svc);
	$what = isset($argv[2]) ? $argv[2] : '';
	$byRef = function ($ref) use ($bk, $db) {
		$rows = $bk->bookingsWhere("ref = '".$db->escape($ref)."'");
		return $rows ? $rows[0] : null;
	};
	if ($what == 'tool') {
		$in = json_decode($argv[3], true);
		$t = $bk->schedule()->toolByRef($in['ref']);
		echo json_encode($bk->schedule()->saveTool($in, $user, $t ? (int) $t->rowid : 0))."\n";
	} elseif ($what == 'slot') {
		$t = $bk->schedule()->toolByRef($argv[3]);
		echo json_encode($bk->schedule()->addSlot($t ? (int) $t->rowid : 0, (int) $argv[4], (int) $argv[5], $argv[6], 0, isset($argv[7]) ? (int) $argv[7] : 0, $user))."\n";
	} elseif ($what == 'show') {
		echo json_encode($byRef($argv[3]))."\n";
	} elseif ($what == 'link') {
		echo $bk->link($byRef($argv[3]), $argv[4])."\n";
	} elseif ($what == 'answer') {
		OnboardingService::$now = dol_now() + ((int) (isset($argv[5]) ? $argv[5] : 0)) * 60;
		echo json_encode($bk->answer($byRef($argv[3]), $argv[4], 'from the test'))."\n";
	} elseif ($what == 'free') {
		echo json_encode($bk->free(json_decode($argv[3], true), $user))."\n";
	} elseif ($what == 'class') {
		echo json_encode($bk->classes()->createClass(json_decode($argv[3], true), $user))."\n";
	} elseif ($what == 'classfinish') {
		$c = $bk->classes()->klass((int) $argv[3]);
		$ids = array();
		foreach ($bk->bookingsWhere("fk_class = ".((int) $argv[3])." AND status = 'confirmed'") as $b) {
			$ids[] = (int) $b->rowid;
		}
		echo $bk->classes()->classFinish($c, $ids, (int) $user->id)."\n";
	} elseif ($what == 'close') {
		echo $bk->schedule()->closeDay($argv[3], 'test', $user)."\n";
	} elseif ($what == 'calendar') {
		echo json_encode($bk->schedule()->setCalendarClosures(json_decode($argv[3], true)))."\n";
	} elseif ($what == 'lookup') {
		echo json_encode($bk->lookup($argv[3]))."\n";
	} elseif ($what == 'person') {
		$p = $bk->person($argv[3]);
		echo json_encode(array('kind' => $p['kind'], 'needs' => $p['needs'], 'member' => $p['member'] ? (int) $p['member']->rowid : 0, 'contact' => $p['contact'], 'applicant' => $p['applicant']))."\n";
	} elseif ($what == 'sign') {
		// The signing token, as the emailed link would carry it.
		$p = $bk->person($argv[3]);
		$app = $bk->applicantFor($p);
		echo ($app ? $svc->signup()->issueToken($app, false) : '')."\n";
	}
} elseif ($job == 'dump') {
	$app = $svc->findByEmail(isset($argv[2]) ? $argv[2] : '');
	$out = array('applicant' => $app, 'member' => null, 'contact_fields' => null);
	if ($app && $app->fk_adherent > 0) {
		$adh = new Adherent($db);
		$adh->fetch((int) $app->fk_adherent);
		$res = $db->query("SELECT COUNT(*) AS n FROM ".$db->prefix()."subscription WHERE fk_adherent = ".((int) $adh->id));
		$n = $res ? $db->fetch_object($res) : null;
		$out['member'] = array('id' => $adh->id, 'status' => (int) $adh->statut, 'typeid' => (int) $adh->typeid, 'paid_until' => $adh->datefin ? gmdate('Y-m-d', $adh->datefin) : null, 'subscriptions' => $n ? (int) $n->n : 0, 'fields' => $adh->array_options);
	}
	if ($app && $app->fk_socpeople > 0) {
		$c = new Contact($db);
		if ($c->fetch((int) $app->fk_socpeople) > 0) {
			$out['contact_fields'] = $c->array_options;
		}
	}
	if ($app) {
		unset($out['applicant']->token_hash);
		$out['files'] = array_map('basename', glob(DOL_DATA_ROOT.'/onboarding/applicant/'.((int) $app->rowid).'/*') ?: array());
		$mdir = $app->fk_adherent > 0 ? $svc->memberDir((int) $app->fk_adherent) : '';
		$out['member_files'] = $mdir !== '' ? array_map('basename', glob($mdir.'/*') ?: array()) : array();
	}
	echo json_encode($out)."\n";
} elseif ($job == 'areas') {
	// areas get NAME | set NAME TEXT (TEXT taken as is) | repair
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'get') {
		echo json_encode(getDolGlobalString($argv[3]))."\n";
	} elseif ($what == 'set') {
		dolibarr_set_const($db, $argv[3], $argv[4], 'chaine', 0, '', $conf->entity);
		echo "ok\n";
	} elseif ($what == 'repair') {
		echo json_encode(OnboardingService::repairAreaSettings($db))."\n";
	}
} elseif ($job == 'freeclass') {
	// Free classes. freeclass series | dates | save JSON [ID] | show ID | list |
	// run [HOURS] | check | cancel ID [WHY] | link SIGNUP
	dol_include_once('/onboarding/class/freeclass.class.php');
	$fc = new OnboardingFreeClass($db);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'series') {
		$r = (new OnboardingGcal())->series();
		echo json_encode($r)."\n";
	} elseif ($what == 'dates') {
		echo json_encode($fc->freeDates())."\n";
	} elseif ($what == 'save') {
		echo json_encode($fc->saveClass(json_decode($argv[3], true), $user, isset($argv[4]) ? (int) $argv[4] : 0))."\n";
	} elseif ($what == 'show') {
		$c = $fc->fetch((int) $argv[3]);
		echo json_encode(array('class' => $c, 'signups' => $c ? $fc->signups((int) $c->rowid, '') : array()))."\n";
	} elseif ($what == 'list') {
		echo json_encode($fc->publicList())."\n";
	} elseif ($what == 'run') {
		echo $fc->run(dol_now() + (int) (isset($argv[3]) ? $argv[3] : 0) * 3600)."\n";
	} elseif ($what == 'check') {
		echo $fc->checkCalendar()."\n";
	} elseif ($what == 'cancel') {
		echo $fc->cancelClass((int) $argv[3], isset($argv[4]) ? $argv[4] : '')."\n";
	} elseif ($what == 'link') {
		echo $fc->link($fc->signupRow((int) $argv[3]))."\n";
	}
} elseif ($job == 'memberfiles') {
	// Copies on the member card. memberfiles EMAIL drop NAME | forget | copy
	$app = $svc->findByEmail(isset($argv[2]) ? $argv[2] : '');
	$what = isset($argv[3]) ? $argv[3] : 'copy';
	if ($what == 'drop') {
		@unlink($svc->memberDir((int) $app->fk_adherent).'/'.basename($argv[4]));
	} elseif ($what == 'forget') {
		@unlink(DOL_DATA_ROOT.'/onboarding/applicant/'.((int) $app->rowid).'/member-copies.json');
	}
	echo $svc->copyAllToMembers()."\n";
} elseif ($job == 'vote') {
	// Member votes. vote create DAYS LABEL [test] | run MINUTES | meeting ID DAYS |
	// joined EMAIL DAYS | link ID EMAIL WHO | show ID | tables
	dol_include_once('/onboarding/class/vote.class.php');
	$vt = new OnboardingVote($db);
	$what = isset($argv[2]) ? $argv[2] : '';
	$memberId = function ($email) use ($vt) {
		$m = $vt->memberByEmail($email);
		return $m ? (int) $m->rowid : 0;
	};
	if ($what == 'create') {
		$v = $vt->create(dol_now() + (int) round(((float) $argv[3]) * 86400), $argv[4], !empty($argv[5]));
		echo ($v ? $v->rowid : 0)."\n";
	} elseif ($what == 'run') {
		OnboardingService::$now = dol_now() + ((int) (isset($argv[3]) ? $argv[3] : 0)) * 60;
		echo $vt->runJob()."\n";
	} elseif ($what == 'meeting') {
		$db->query("UPDATE ".$db->prefix()."onboarding_vote SET meeting_at = '".$db->idate(dol_now() + (int) round(((float) $argv[4]) * 86400))."' WHERE rowid = ".((int) $argv[3]));
		echo "ok\n";
	} elseif ($what == 'joined') {
		// Pretend the member joined DAYS ago.
		$db->query("UPDATE ".$db->prefix()."adherent SET datevalid = '".$db->idate(dol_now() - ((int) $argv[4]) * 86400)."' WHERE rowid = ".$memberId($argv[3]));
		$db->query("DELETE FROM ".$db->prefix()."subscription WHERE fk_adherent = ".$memberId($argv[3]));
		echo "ok\n";
	} elseif ($what == 'birth') {
		$db->query("UPDATE ".$db->prefix()."adherent SET birth = '".$db->escape($argv[4])."' WHERE rowid = ".$memberId($argv[3]));
		echo "ok\n";
	} elseif ($what == 'link') {
		echo $vt->link($vt->get((int) $argv[3]), $memberId($argv[4]), $argv[5])."\n";
	} elseif ($what == 'show') {
		$v = $vt->get((int) $argv[3]);
		$r = $vt->results($v);
		$qs = array();
		foreach ($r['questions'] as $row) {
			$qs[] = array('title' => $row['q']->title, 'outcome' => $row['outcome'], 'passed' => $row['passed'], 'options' => array_map(function ($o) {
				return array('label' => $o->label, 'votes' => (int) $o->votes);
			}, $row['options']), 'candidates' => array_map(function ($c) {
				return $c->name;
			}, $vt->candidates($v, (int) $row['q']->rowid)));
		}
		echo json_encode(array('status' => $v->status, 'voters' => (int) $v->voters, 'ballots' => (int) $v->ballots, 'quorum' => $r['quorum'], 'met' => $r['met'], 'tag' => $v->tag, 'posted' => $v->posted_url, 'post_error' => $v->post_error, 'questions' => $qs, 'result' => $v->result))."\n";
	} elseif ($what == 'tables') {
		// The columns of the roll and the answers: proof that nothing ties a voter to a choice.
		$out = array();
		foreach (array('onboarding_vote_roll', 'onboarding_vote_option') as $t) {
			$res = $db->query("SHOW COLUMNS FROM ".$db->prefix().$t);
			while ($res && ($o = $db->fetch_object($res))) {
				$out[$t][] = $o->Field.' '.$o->Type;
			}
		}
		echo json_encode($out)."\n";
	}
} elseif ($job == 'access') {
	// Access requests (e2e-access.mjs): access tables | fields | save JSON [ID] | services | delete ID
	// | grant MEMBER SERVICE | revoke MEMBER SERVICE pause|remove [REASON] | grants MEMBER | log [MEMBER] | fake
	dol_include_once('/onboarding/class/access.class.php');
	$ac = new OnboardingAccess($db);
	$what = isset($argv[2]) ? $argv[2] : '';
	if ($what == 'tables') {
		$out = array();
		foreach (array('service', 'request', 'grant', 'log') as $t) {
			$res = $db->query("SHOW TABLES LIKE '".$db->escape($db->prefix().'onboarding_access_'.$t)."'");
			$out[$t] = $res && $db->num_rows($res) > 0;
		}
		echo json_encode($out)."
";
	} elseif ($what == 'fields') {
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$ef = new ExtraFields($db);
		$ef->fetch_name_optionals_label('adherent', true);
		$out = array();
		foreach (array('github_username', 'tailscale_login') as $f) {
			$out[$f] = isset($ef->attributes['adherent']['label'][$f]) ? $ef->attributes['adherent']['enabled'][$f] : null;
		}
		echo json_encode($out)."
";
	} elseif ($what == 'save') {
		$in = json_decode($argv[3], true);
		echo json_encode($ac->saveService(is_array($in) ? $in : array(), $user, isset($argv[4]) ? (int) $argv[4] : 0))."
";
	} elseif ($what == 'services') {
		echo json_encode($ac->services())."
";
	} elseif ($what == 'delete') {
		echo json_encode($ac->deleteService((int) $argv[3], $user))."
";
	} elseif ($what == 'grant') {
		echo json_encode($ac->grant((int) $argv[3], $argv[4], $user))."
";
	} elseif ($what == 'revoke') {
		echo json_encode($ac->revoke((int) $argv[3], $argv[4], $argv[5], $user, isset($argv[6]) ? $argv[6] : 'admin'))."
";
	} elseif ($what == 'grants') {
		echo json_encode($ac->grants(array('fk_adherent' => (int) $argv[3])))."
";
	} elseif ($what == 'log') {
		echo json_encode($ac->logRows(array('fk_adherent' => isset($argv[3]) ? (int) $argv[3] : 0), 200))."
";
	} elseif ($what == 'fake') {
		dol_include_once('/onboarding/class/provisioner/fake.class.php');
		echo json_encode((new OnboardingProvisionerFake($db))->state())."
";
	} elseif ($what == 'check') {
		echo json_encode($ac->check((int) $argv[3], $argv[4]))."
";
	} elseif ($what == 'prov') {
		// A provisioner called directly, past the catalogue's checks: prov TYPE GROUP grant|revoke|check|members [MEMBER]
		$prov = $ac->provisioner($argv[3]);
		$target = array('type' => $argv[3], 'group' => $argv[4]);
		$m = isset($argv[6]) ? $ac->member((int) $argv[6]) : null;
		if ($m) {
			$m->external_id = '';
		}
		$op = $argv[5];
		if ($op == 'members') {
			$out = $prov->members($target);
		} elseif ($op == 'check') {
			$out = $prov->check($m, $target);
		} else {
			$out = $op == 'grant' ? $prov->grant($m, $target) : $prov->revoke($m, $target, 'remove');
		}
		echo json_encode($out)."
";
	} elseif (in_array($what, array('link', 'memberlink', 'approverlink', 'submit', 'decide', 'cancel', 'requests', 'catalogue', 'approvers'), true)) {
		// Phase 3: link EMAIL [IP] | memberlink MEMBER | approverlink REQUEST EMAIL ACTION | submit MEMBER SERVICE REASON
		// | decide REQUEST EMAIL approve|reject [REASON] | cancel REQUEST MEMBER | requests MEMBER | catalogue MEMBER | approvers SERVICE EMAIL
		dol_include_once('/onboarding/class/accessrequest.class.php');
		$ar = new OnboardingAccessRequest($db, $svc);
		if ($what == 'link') {
			$out = $ar->sendLink($argv[3], isset($argv[4]) ? $argv[4] : '');
		} elseif ($what == 'memberlink') {
			$out = $ar->memberLink((int) $argv[3]);
		} elseif ($what == 'approverlink') {
			$out = $ar->approverLink((int) $argv[3], $argv[4], $argv[5]);
		} elseif ($what == 'submit') {
			$out = $ar->submit((int) $argv[3], $argv[4], $argv[5], '127.0.0.1');
		} elseif ($what == 'decide') {
			$out = $ar->decide((int) $argv[3], $argv[4], $argv[5], isset($argv[6]) ? $argv[6] : '');
		} elseif ($what == 'cancel') {
			$out = $ar->cancel((int) $argv[3], (int) $argv[4]);
		} elseif ($what == 'requests') {
			$out = $ar->requests(array('fk_adherent' => (int) $argv[3]));
		} elseif ($what == 'approvers') {
			$out = $ar->approvers($ar->ac->service($argv[3]), $argv[4]);
		} else {
			$out = $ar->catalogue((int) $argv[3]);
		}
		echo json_encode($out)."\n";
	} elseif (in_array($what, array('nightly', 'plan', 'import', 'retry', 'report', 'datefin'), true)) {
		// Phases 5 and 6: nightly [DAYS] [force] | plan [DAYS] | import [go] | retry | report | datefin MEMBER DAYS
		// DAYS moves the clock forward, as the daily job would see it then.
		dol_include_once('/onboarding/class/accessreconcile.class.php');
		$rec = new OnboardingAccessReconcile($db, $svc);
		if ($what == 'datefin') {
			$db->query("UPDATE ".$db->prefix()."adherent SET datefin = '".$db->idate(dol_now() + ((int) $argv[4]) * 86400)."' WHERE rowid = ".((int) $argv[3]));
			echo json_encode(array('ok' => true))."\n";
			exit(0);
		}
		if (in_array($what, array('nightly', 'plan'), true) && isset($argv[3])) {
			OnboardingService::$now = dol_now() + ((int) $argv[3]) * 86400;
		}
		if ($what == 'nightly') {
			$out = array('summary' => $rec->run(isset($argv[4]) && $argv[4] == 'force'), 'report' => OnboardingAccessReconcile::report());
		} elseif ($what == 'plan') {
			$out = $rec->plan();
		} elseif ($what == 'import') {
			$out = $rec->import(isset($argv[3]) && $argv[3] == 'go', 'sandbox');
		} elseif ($what == 'retry') {
			$out = $rec->retry();
		} else {
			$out = OnboardingAccessReconcile::report();
		}
		echo json_encode($out)."\n";
	} elseif ($what == 'authentiktest') {
		dol_include_once('/onboarding/class/provisioner/authentik.class.php');
		echo json_encode((new OnboardingProvisionerAuthentik($db))->test())."
";
	} elseif (in_array($what, array('keys', 'keysaved', 'keyrotate', 'remind'), true)) {
		dol_include_once('/onboarding/class/keys.class.php');
		if ($what == 'keysaved') {
			OnboardingService::$now = dol_now() + ((int) (isset($argv[4]) ? $argv[4] : 0)) * 86400;
			OnboardingKeys::saved($db, $argv[3]);
		} elseif ($what == 'keyrotate') {
			echo json_encode(OnboardingKeys::setRotate($db, $argv[3], $argv[4]))."
";
			exit(0);
		} elseif ($what == 'remind') {
			OnboardingService::$now = dol_now() + ((int) (isset($argv[3]) ? $argv[3] : 0)) * 86400;
			echo json_encode(OnboardingKeys::remind($db, $svc))."
";
			exit(0);
		}
		echo json_encode(array('state' => OnboardingKeys::state(), 'rows' => OnboardingKeys::rows()))."
";
	}
} else {
	fwrite(STDERR, "Usage: php tick.php daily [days] | sync | dump EMAIL | connect [URL] | import [go] < sheet | emails [go] < list | contact EMAIL | unsubscribe EMAIL | training ...\n");
	exit(1);
}
