<?php
// CLI only: check the custom date fields and mail new problems (see lib/date_alerts.php and Admin → Date alerts).
// Run it daily from a scheduled task:  php tools/check_dates.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
define('APP_DIR', dirname(__DIR__));
define('ROOT', '/');
define('PATH_ARGS', []);
require APP_DIR . '/lib/config.php';
$GLOBALS['config'] = load_config(APP_DIR);
require APP_DIR . '/lib/db.php';
require APP_DIR . '/lib/themes.php';
require APP_DIR . '/lib/helpers.php';
require APP_DIR . '/lib/date_alerts.php';
require APP_DIR . '/lib/digest.php';

// the web pages run the check at most once a day; a run from here counts as today's run
setting_set('date_alerts_day', date_alerts_today());
$r = date_alerts_run();
echo date('Y-m-d H:i:s') . " {$r['problems']} date(s) need attention, {$r['new']} new, {$r['mails']} mail(s) sent to {$r['recipients']} recipient(s).\n";
digest_run_weekly(); // weekly change summaries (Mondays; at most once a day, like the web pages)
foreach ($r['errors'] as $e) {
    fwrite(STDERR, "Error: $e\n");
}
exit($r['errors'] ? 1 : 0);
