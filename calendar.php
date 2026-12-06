<?php
// Calendar feed (/calendar/t/<token>), see lib/calendar.php. Public, because calendar apps fetch it without the login
// cookie: the secret token in the URL identifies the user (My account → Calendar feed creates, renews or removes it).
const PUBLIC_PAGE = true;
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/calendar.php';

$token = (string)($_GET['t'] ?? '');
$user = preg_match('/^[a-f0-9]{40}$/', $token) ? q('SELECT * FROM users WHERE ical_token = ?', [$token])->fetch() : false;
if (!$user) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Unknown calendar link. Create a new one under My account → Calendar feed.');
}

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="polstock.ics"');
header('Cache-Control: private, max-age=900');
echo ical_render(ical_events($user), cfg('app_name'));
