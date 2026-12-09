<?php
/* Columbia Gadget Works member onboarding module for Dolibarr.
 * License: GPL-3.0-or-later
 *
 * The module's style sheet, loaded on every page (module_parts css):
 * onboarding.css, then the top menus the setup page hides (Hide top menus).
 */

if (!defined('NOREQUIRESOC')) {
	define('NOREQUIRESOC', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', 1);
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
if (!defined('NOLOGIN')) {
	define('NOLOGIN', 1); // The login page loads it too.
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
session_cache_limiter('public');

$res = 0;
foreach (array('../main.inc.php', '../../main.inc.php', '../../../main.inc.php', '../../../../main.inc.php') as $path) {
	if (!$res && file_exists(__DIR__.'/'.$path)) {
		$res = @include __DIR__.'/'.$path;
	}
}
if (!$res) {
	die('Include of main fails');
}

top_httphead('text/css');
// Short, so a change to Hide top menus shows within minutes.
header('Cache-Control: max-age=300, public, must-revalidate');

readfile(__DIR__.'/onboarding.css');

// Top menu codes as Dolibarr names them (li#mainmenutd_<code>), e.g. billing.
$hide = array();
foreach (preg_split('/[\s,]+/', getDolGlobalString('ONBOARDING_HIDE_TOPMENUS'), -1, PREG_SPLIT_NO_EMPTY) as $code) {
	if (preg_match('/^[a-z0-9_]+$/', $code) && $code !== 'cgw') {
		$hide[] = 'li#mainmenutd_'.$code;
	}
}
if ($hide) {
	print "\n/* Hide top menus (Member onboarding setup) */\n".implode(",\n", $hide)." {\n\tdisplay: none !important;\n}\n";
}
