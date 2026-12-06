<?php
declare(strict_types=1);

/*
 * Personal calendar feed (iCalendar, RFC 5545) for calendar apps: maintenance tasks, return dates of lent items,
 * custom date fields with "Check validity" (warranty, inspection…) and best-before dates. All-day events with a
 * reminder at 9:00. Only items of collections the user can see. The feed URL carries a secret token (users.ical_token).
 */

/** The user's feed URL, or null when the feed is off. */
function ical_url(array $user): ?string
{
    return $user['ical_token'] ? public_base_url() . 'calendar/t/' . $user['ical_token'] : null;
}

/** SQL condition on items (alias i) for the items this user may see (same rule as can_view_collection()). */
function ical_scope_sql(array $user): string
{
    if ($user['is_admin']) {
        return '1';
    }
    $ids = array_map('intval', q('SELECT collection_id FROM user_collections WHERE user_id = ?', [(int)$user['id']])->fetchAll(PDO::FETCH_COLUMN));
    return $ids ? 'i.collection_id IN (' . implode(',', $ids) . ')' : '0';
}

/**
 * Events for the user: list of ['uid', 'date' (YYYY-MM-DD), 'summary', 'description', 'url'].
 * Dates from 90 days ago (so overdue ones stay visible) to 3 years ahead.
 */
function ical_events(array $user): array
{
    $scope = ical_scope_sql($user);
    $from = date('Y-m-d', strtotime('-90 days'));
    $to = date('Y-m-d', strtotime('+3 years'));
    $events = [];
    $add = function (string $uid, string $date, string $summary, array $info, string $code) use (&$events, $from, $to) {
        if (!valid_date($date) || $date < $from || $date > $to) {
            return;
        }
        $events[] = ['uid' => $uid, 'date' => $date, 'summary' => $summary, 'description' => implode("\n", array_filter($info)), 'url' => item_url($code)];
    };
    $where = fn(?int $loc) => $loc !== null ? 'Location: ' . location_path_text($loc) : '';

    foreach (q("SELECT t.*, i.name AS item_name, i.code, i.location_id FROM maintenance_tasks t JOIN items i ON i.id = t.item_id
                WHERE i.active = 1 AND $scope")->fetchAll() as $t) {
        $add('task-' . $t['id'] . '-' . $t['next_due'], $t['next_due'], '🔧 ' . $t['name'] . ' – ' . $t['item_name'],
            ['Maintenance ' . maint_interval_text($t) . ($t['last_done'] ? ', last done ' . $t['last_done'] : '') . '.',
             $where($t['location_id'] !== null ? (int)$t['location_id'] : null)], $t['code']);
    }
    foreach (q("SELECT l.*, i.name AS item_name, i.code, i.location_id FROM item_loans l JOIN items i ON i.id = l.item_id
                WHERE l.returned_on IS NULL AND l.due_on IS NOT NULL AND i.retired_on IS NULL AND $scope")->fetchAll() as $l) {
        $add('loan-' . $l['id'] . '-' . $l['due_on'], $l['due_on'], '↩ Return ' . $l['item_name'] . ' (' . $l['borrower'] . ')',
            ['Lent to ' . $l['borrower'] . ' since ' . $l['lent_on'] . '.', (string)$l['note']], $l['code']);
    }
    foreach (q("SELECT r.*, i.name AS item_name, i.code FROM reservations r JOIN items i ON i.id = r.item_id
                WHERE i.retired_on IS NULL AND $scope")->fetchAll() as $r) {
        $add('res-' . $r['id'], $r['from_date'], '📅 ' . $r['item_name'] . ' – ' . $r['who'],
            ['Reserved ' . reservation_range($r) . '.', (string)$r['note']], $r['code']);
    }
    foreach (q("SELECT v.value, f.id AS field_id, f.name AS field_name, i.id, i.name AS item_name, i.code, i.location_id
                FROM item_field_values v JOIN custom_fields f ON f.id = v.field_id AND f.field_type = 'date' AND f.validity = 1
                JOIN items i ON i.id = v.item_id AND i.active = 1
                WHERE $scope AND " . custom_field_applies_sql() . " AND trim(COALESCE(v.value, '')) <> ''")->fetchAll() as $r) {
        $add('field-' . $r['field_id'] . '-' . $r['id'] . '-' . $r['value'], $r['value'], '📅 ' . $r['field_name'] . ': ' . $r['item_name'],
            ['Last valid day of “' . $r['field_name'] . '”.', $where($r['location_id'] !== null ? (int)$r['location_id'] : null)], $r['code']);
    }
    foreach (q("SELECT i.id, i.name, i.code, i.location_id, i.best_before FROM items i
                WHERE i.active = 1 AND i.best_before IS NOT NULL AND trim(i.best_before) <> '' AND $scope")->fetchAll() as $r) {
        $add('bb-' . $r['id'] . '-' . $r['best_before'], $r['best_before'], '🍽 Best before: ' . $r['name'],
            [$where($r['location_id'] !== null ? (int)$r['location_id'] : null)], $r['code']);
    }
    usort($events, fn($a, $b) => [$a['date'], $a['summary']] <=> [$b['date'], $b['summary']]);
    return $events;
}

/** Text value escaped for iCalendar. */
function ical_text(string $s): string
{
    return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', '\n'], $s);
}

/** A content line folded at 75 octets (without splitting UTF-8 characters), ended with CRLF. */
function ical_line(string $line): string
{
    $out = '';
    $max = 75; // the first line; continuation lines start with a space, so they hold 74
    while (strlen($line) > $max) {
        $cut = $max;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) { // don't cut inside a multi-byte character
            $cut--;
        }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
        $max = 74;
    }
    return $out . $line . "\r\n";
}

/** The whole calendar as text. */
function ical_render(array $events, string $name): string
{
    $host = parse_url(public_base_url(), PHP_URL_HOST) ?: 'polstock';
    $stamp = gmdate('Ymd\THis\Z');
    $out = ical_line('BEGIN:VCALENDAR') . ical_line('VERSION:2.0') . ical_line('PRODID:-//PolStock//Calendar//EN')
        . ical_line('CALSCALE:GREGORIAN') . ical_line('METHOD:PUBLISH')
        . ical_line('X-WR-CALNAME:' . ical_text($name)) . ical_line('REFRESH-INTERVAL;VALUE=DURATION:PT6H') . ical_line('X-PUBLISHED-TTL:PT6H');
    foreach ($events as $e) {
        $start = str_replace('-', '', $e['date']);
        $end = date('Ymd', strtotime($e['date'] . ' +1 day'));
        $out .= ical_line('BEGIN:VEVENT')
            . ical_line('UID:' . $e['uid'] . '@' . $host)
            . ical_line('DTSTAMP:' . $stamp)
            . ical_line('DTSTART;VALUE=DATE:' . $start)
            . ical_line('DTEND;VALUE=DATE:' . $end)
            . ical_line('SUMMARY:' . ical_text($e['summary']))
            . ical_line('DESCRIPTION:' . ical_text(trim($e['description'] . "\n" . $e['url'])))
            . ical_line('URL:' . $e['url'])
            . ical_line('TRANSP:TRANSPARENT')
            . ical_line('BEGIN:VALARM') . ical_line('ACTION:DISPLAY') . ical_line('DESCRIPTION:' . ical_text($e['summary']))
            . ical_line('TRIGGER;RELATED=START:PT9H') . ical_line('END:VALARM')
            . ical_line('END:VEVENT');
    }
    return $out . ical_line('END:VCALENDAR');
}
