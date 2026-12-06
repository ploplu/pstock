<?php
declare(strict_types=1);

/*
 * Validity check of date custom fields.
 *   - Every date field: a stored value that is not a real date (e.g. from an old import) is "invalid".
 *   - Date fields with "Check validity" (Admin → Custom fields), e.g. warranty or inspection dates:
 *     the date is the last valid day. Past dates are "expired", dates within the field's warning period "expiring soon".
 *   - Best-before dates of items (food collections) the same way, with their own warning period (Admin → Date alerts).
 * Only active items are checked. New problems are mailed once a day to the recipients set
 * per location (Admin → Locations; inherited by sub-locations), users only for the collections they can see. A date is mailed again when its state changes
 * (expiring soon → expired) or when it is changed and becomes a problem again.
 */

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/maintenance.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/people.php'; // person in charge gets the alerts too

// Maintenance tasks (lib/maintenance.php) and lent items with a return date are checked the same way:
// rows with kind "task" / "loan", shown as "overdue" / "due in …" instead of "expired" / "expires in …".
const DATE_ALERT_STATES = ['invalid' => 'Invalid date', 'expired' => 'Expired / overdue', 'soon' => 'Expiring / due soon'];

/** Today as YYYY-MM-DD (server time zone). */
function date_alerts_today(): string
{
    return date('Y-m-d');
}

/**
 * State of one date value: null when fine (or empty / not checked), otherwise
 * ['state' => invalid|expired|soon, 'days' => days until the date (negative = ago)].
 */
function date_validity_status(array $field, ?string $value, ?string $today = null): ?array
{
    $value = trim((string)$value);
    if (($field['field_type'] ?? '') !== 'date' || $value === '') {
        return null;
    }
    if (!valid_date($value)) {
        return ['state' => 'invalid', 'days' => 0];
    }
    if (empty($field['validity'])) {
        return null;
    }
    $days = (int)(new DateTimeImmutable($today ?? date_alerts_today()))->diff(new DateTimeImmutable($value))->format('%r%a');
    if ($days < 0) {
        return ['state' => 'expired', 'days' => $days];
    }
    if ($days <= max(0, (int)$field['warn_days'])) {
        return ['state' => 'soon', 'days' => $days];
    }
    return null;
}

/** Human text for a state, e.g. "expired 3 days ago", "expires in 12 days". */
function date_validity_text(array $st): string
{
    $d = $st['days'];
    if (in_array($st['kind'] ?? '', ['task', 'loan'], true)) {
        return match ($st['state']) {
            'invalid' => 'not a valid date',
            'expired' => 'overdue ' . ($d === -1 ? 'since yesterday' : 'by ' . -$d . ' days'),
            default   => $d === 0 ? 'due today' : ($d === 1 ? 'due tomorrow' : "due in $d days"),
        };
    }
    return match ($st['state']) {
        'invalid' => 'not a valid date',
        'expired' => 'expired ' . ($d === -1 ? 'yesterday' : -$d . ' days ago'),
        default   => $d === 0 ? 'expires today' : ($d === 1 ? 'expires tomorrow' : "expires in $d days"),
    };
}

/** Badge shown next to a date value (item page). */
function date_validity_badge(array $field, ?string $value): string
{
    $st = date_validity_status($field, $value);
    return $st ? ' <span class="badge badge-date-' . $st['state'] . '">' . h(date_validity_text($st)) . '</span>' : '';
}

/** Warning period of best-before dates in days (Admin → Date alerts), default 3. */
function best_before_warn_days(): int
{
    return max(0, (int)setting_get('best_before_warn_days', '3'));
}

/** The best-before date as a checked "field" (for date_validity_status / date_validity_badge). */
function best_before_field(): array
{
    return ['field_type' => 'date', 'validity' => 1, 'warn_days' => best_before_warn_days()];
}

/**
 * All date problems of active items within $scopeSql (a condition on items alias i), most urgent first:
 * rows with item_id, code, name, collection_id, field ("cf<id>" or "best_before"), field_name, value, state, days.
 */
function date_alerts_list(string $scopeSql = '1'): array
{
    $rows = q("SELECT i.id AS item_id, i.code, i.name, i.collection_id, i.location_id, 'cf' || f.id AS field, f.name AS field_name,
                      f.field_type, f.validity, f.warn_days, v.value
               FROM item_field_values v
               JOIN custom_fields f ON f.id = v.field_id AND f.field_type = 'date'
               JOIN items i ON i.id = v.item_id AND i.active = 1
               WHERE ($scopeSql) AND " . custom_field_applies_sql() . "
                 AND v.value IS NOT NULL AND trim(v.value) <> ''")->fetchAll();
    // best-before dates (food), in any collection
    $bb = best_before_field();
    foreach (q("SELECT i.id AS item_id, i.code, i.name, i.collection_id, i.location_id, i.best_before AS value FROM items i
                WHERE ($scopeSql) AND i.active = 1 AND i.best_before IS NOT NULL AND trim(i.best_before) <> ''")->fetchAll() as $r) {
        $rows[] = $r + ['field' => 'best_before', 'field_name' => 'Best before'] + $bb;
    }
    // maintenance tasks of active items
    foreach (q("SELECT i.id AS item_id, i.code, i.name, i.collection_id, i.location_id, t.id AS task_id, t.name AS task_name,
                       t.next_due AS value, t.warn_days FROM maintenance_tasks t JOIN items i ON i.id = t.item_id
                WHERE ($scopeSql) AND i.active = 1")->fetchAll() as $r) {
        $rows[] = $r + ['field' => 'mt' . $r['task_id'], 'field_name' => 'Maintenance: ' . $r['task_name'], 'kind' => 'task',
                        'field_type' => 'date', 'validity' => 1];
    }
    // lent items with a return date
    foreach (q("SELECT i.id AS item_id, i.code, i.name, i.collection_id, i.location_id, l.id AS loan_id, l.borrower, l.due_on AS value
                FROM item_loans l JOIN items i ON i.id = l.item_id
                WHERE ($scopeSql) AND i.retired_on IS NULL AND l.returned_on IS NULL AND l.due_on IS NOT NULL AND trim(l.due_on) <> ''")->fetchAll() as $r) {
        $rows[] = $r + ['field' => 'ln' . $r['loan_id'], 'field_name' => 'Lent to ' . $r['borrower'] . ', return by', 'kind' => 'loan',
                        'field_type' => 'date', 'validity' => 1, 'warn_days' => loan_warn_days()];
    }
    $today = date_alerts_today();
    $out = [];
    foreach ($rows as $r) {
        if ($st = date_validity_status($r, $r['value'], $today)) {
            $out[] = $r + $st;
        }
    }
    $rank = ['invalid' => 0, 'expired' => 1, 'soon' => 2];
    usort($out, fn($a, $b) => [$rank[$a['state']], $a['days'], $a['name']] <=> [$rank[$b['state']], $b['days'], $b['name']]);
    return $out;
}

/* ---------- Recipients per location ----------
 * A location's recipients (Admin → Locations → Edit) are users (their e-mail) and/or free e-mail addresses.
 * Sub-locations inherit them; a location with its own recipients replaces the inherited ones.
 * Users only get items of collections they can see, free addresses every item of the location.
 * Items whose location has no recipients (itself or above) are not mailed.
 */

/** Own recipients of every location: location id => [['user_id', 'email', 'name', 'is_admin'], ...] (users without e-mail left out). */
function location_recipients_own(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (q("SELECT r.location_id, r.user_id, COALESCE(u.email, r.email) AS email, u.is_admin,
                           COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS name
                    FROM location_alert_recipients r LEFT JOIN users u ON u.id = r.user_id
                    WHERE COALESCE(u.email, r.email) IS NOT NULL AND trim(COALESCE(u.email, r.email)) <> ''
                    ORDER BY r.user_id IS NULL, name COLLATE NOCASE, email COLLATE NOCASE")->fetchAll() as $r) {
            $cache[(int)$r['location_id']][] = $r;
        }
    }
    return $cache;
}

/** Recipients that apply to a location: ['from' => location id they are set on (null = none), 'rows' => [...]]. */
function location_recipients_effective(?int $locationId): array
{
    $own = location_recipients_own();
    foreach (array_reverse($locationId ? location_path_ids($locationId) : []) as $lid) {
        if (!empty($own[$lid])) {
            return ['from' => $lid, 'rows' => $own[$lid]];
        }
    }
    return ['from' => null, 'rows' => []];
}

/** May this user see items of the collection? (Same rule as can_view_collection(), for any user.) */
function date_alert_user_sees(array $user, ?int $collectionId, array $collectionsByUser): bool
{
    return $user['is_admin'] || ($collectionId !== null && in_array($collectionId, $collectionsByUser[(int)$user['user_id']] ?? [], true));
}

/**
 * Who gets which of the given alert rows: lower-cased e-mail => ['email', 'name', 'rows' => [key => row], 'locations' => [id => true]].
 */
function date_alert_assign(array $rows): array
{
    static $collections = null;
    if ($collections === null) {
        $collections = [];
        foreach (q('SELECT user_id, collection_id FROM user_collections')->fetchAll() as $uc) {
            $collections[(int)$uc['user_id']][] = (int)$uc['collection_id'];
        }
    }
    // the person in charge of each item (lib/people.php): its own, else its location's
    $owners = [];
    if ($ids = array_unique(array_map(fn($r) => (int)$r['item_id'], $rows))) {
        $owners = q('SELECT id, owner_id FROM items WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $out = [];
    foreach ($rows as $key => $r) {
        $eff = location_recipients_effective($r['location_id'] !== null ? (int)$r['location_id'] : null);
        $cid = $r['collection_id'] !== null ? (int)$r['collection_id'] : null;
        $charge = item_charge(['owner_id' => $owners[(int)$r['item_id']] ?? null, 'location_id' => $r['location_id']]);
        $person = $charge['user_id'] !== null ? people_all()[$charge['user_id']] : null;
        if ($person && trim((string)$person['email']) !== '' && person_sees($person, $cid)) {
            $mail = mb_strtolower(trim((string)$person['email']));
            $out[$mail] ??= ['email' => trim((string)$person['email']), 'name' => '', 'rows' => [], 'locations' => []];
            $out[$mail]['name'] = (string)$person['name'];
            $out[$mail]['rows'][$key] = $r;
            $out[$mail]['charge'] = true;
        }
        foreach ($eff['rows'] as $rec) {
            if ($rec['user_id'] !== null && !date_alert_user_sees($rec, $cid, $collections)) {
                continue;
            }
            $mail = mb_strtolower(trim((string)$rec['email']));
            $out[$mail] ??= ['email' => trim((string)$rec['email']), 'name' => '', 'rows' => [], 'locations' => []];
            if ($rec['user_id'] !== null) {
                $out[$mail]['name'] = (string)$rec['name'];
            }
            $out[$mail]['rows'][$key] = $r;
            $out[$mail]['locations'][$eff['from']] = true;
        }
    }
    return $out;
}

/** Text of an alert mail. */
function date_alert_mail_body(array $recipient, array $rows, int $otherOpen): string
{
    $base = public_base_url();
    $lines = [$recipient['name'] !== '' ? "Hello {$recipient['name']}," : 'Hello,', '', 'These dates in ' . cfg('app_name') . ' need attention:'];
    foreach (DATE_ALERT_STATES as $state => $title) {
        $group = array_filter($rows, fn($r) => $r['state'] === $state);
        if (!$group) {
            continue;
        }
        $lines[] = '';
        $lines[] = mb_strtoupper($title) . ' (' . count($group) . ')';
        foreach ($group as $r) {
            $lines[] = '- ' . $r['name'] . ' [' . $r['code'] . '] - ' . $r['field_name'] . ': '
                . ($r['state'] === 'invalid' ? '"' . $r['value'] . '" is not a valid date' : $r['value'] . ' (' . date_validity_text($r) . ')');
            $lines[] = '  ' . location_path_text($r['location_id'] !== null ? (int)$r['location_id'] : null) . ' · ' . item_url((string)$r['code']);
        }
    }
    if ($otherOpen) {
        $lines[] = '';
        $lines[] = "$otherOpen other date(s) reported earlier still need attention. See the dashboard: $base";
    }
    $lines[] = '';
    $lines[] = '--';
    $lines[] = 'Each date is reported once, and again when it changes from "due soon" to "overdue" (or "expiring soon" to "expired").';
    $why = [];
    if ($recipient['locations']) {
        $why[] = 'as date-alert recipient for: ' . implode('; ', array_map(fn($lid) => location_path_text((int)$lid), array_keys($recipient['locations'])));
    }
    if (!empty($recipient['charge'])) {
        $why[] = 'as the person in charge of these items';
    }
    $lines[] = 'You get these mails ' . implode(', and ', $why) . '. An administrator can change this in Admin → Locations, or on the item.';
    return implode("\n", $lines);
}

/**
 * Check all dates and mail the new problems. Returns a summary:
 * ['problems' => n, 'new' => n, 'mails' => n, 'recipients' => n, 'unassigned' => n, 'errors' => [..]].
 */
function date_alerts_run(): array
{
    $all = [];
    foreach (date_alerts_list() as $r) {
        $all[$r['item_id'] . ':' . $r['field']] = $r;
    }
    $sent = [];
    foreach (q('SELECT item_id, field, value, state FROM date_alerts_sent')->fetchAll() as $s) {
        $sent[$s['item_id'] . ':' . $s['field']] = $s;
    }
    $new = [];
    foreach ($all as $key => $r) {
        $prev = $sent[$key] ?? null;
        if (!$prev || $prev['value'] !== $r['value'] || $prev['state'] !== $r['state']) {
            $new[$key] = $r;
        }
    }
    // solved problems are forgotten, so they are reported again if they come back
    foreach (array_diff_key($sent, $all) as $s) {
        q('DELETE FROM date_alerts_sent WHERE item_id = ? AND field = ?', [$s['item_id'], $s['field']]);
    }

    $summary = ['problems' => count($all), 'new' => count($new), 'mails' => 0, 'recipients' => 0, 'unassigned' => 0, 'errors' => []];
    if ($new) {
        $assigned = date_alert_assign($new);
        $open = date_alert_assign(array_diff_key($all, $new)); // reported earlier, still open
        $summary['recipients'] = count($assigned);
        $covered = [];
        foreach ($assigned as $a) {
            $covered += $a['rows'];
        }
        $summary['unassigned'] = count($new) - count($covered);
        $delivered = [];
        foreach ($assigned as $mail => $a) {
            $counts = array_count_values(array_column($a['rows'], 'state'));
            $subject = cfg('app_name') . ': ' . implode(', ', array_map(
                fn($state) => $counts[$state] . ' ' . mb_strtolower(DATE_ALERT_STATES[$state]),
                array_keys(array_intersect_key(DATE_ALERT_STATES, $counts))));
            $error = mail_send($a['email'], $subject, date_alert_mail_body($a, $a['rows'], count($open[$mail]['rows'] ?? [])));
            if ($error !== null) {
                $summary['errors'][] = $a['email'] . ': ' . $error;
                continue;
            }
            $summary['mails']++;
            $delivered += $a['rows'];
        }
        // remembered only once mailed, so a broken mail setup (or a location without recipients) doesn't swallow alerts
        foreach ($delivered as $r) {
            q('INSERT INTO date_alerts_sent (item_id, field, value, state, sent_at) VALUES (?, ?, ?, ?, ?)
               ON CONFLICT(item_id, field) DO UPDATE SET value = excluded.value, state = excluded.state, sent_at = excluded.sent_at',
                [$r['item_id'], $r['field'], $r['value'], $r['state'], date('Y-m-d H:i:s')]);
        }
    }
    setting_set('date_alerts_last', json_encode(['at' => date('Y-m-d H:i:s')] + $summary, JSON_UNESCAPED_UNICODE));
    return $summary;
}

/** Run the check at most once per day (the first request of the day claims the run). */
function date_alerts_run_daily(): void
{
    $today = date_alerts_today();
    if (setting_get('date_alerts_day') === $today) {
        return;
    }
    q("INSERT OR IGNORE INTO settings (key, value) VALUES ('date_alerts_day', '')");
    if (q("UPDATE settings SET value = ? WHERE key = 'date_alerts_day' AND value IS NOT ?", [$today, $today])->rowCount() !== 1) {
        return; // another request is already running it
    }
    try {
        date_alerts_run();
    } catch (Throwable $e) {
        error_log('PolStock date alerts: ' . $e->getMessage());
    }
}
