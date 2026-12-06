<?php
declare(strict_types=1);

/*
 * Recurring maintenance tasks of items, e.g. "Change the battery every 12 months" or "Clean the filter every 3 months".
 * Each task has a next due date; "Done" logs the date and sets the next due date one interval after it.
 * Due and overdue tasks of active items show up with the date alerts (dashboard, mails), see date_alerts_list().
 */

const MAINT_UNITS = ['day' => 'day(s)', 'week' => 'week(s)', 'month' => 'month(s)', 'year' => 'year(s)'];

/** $date (YYYY-MM-DD) plus $every units. Months and years keep the day, clamped to the month's last day (31 Jan + 1 month = 28/29 Feb). */
function maint_add_interval(string $date, int $every, string $unit): string
{
    $d = new DateTimeImmutable($date);
    if ($unit === 'day' || $unit === 'week') {
        return $d->modify('+' . ($unit === 'week' ? 7 * $every : $every) . ' days')->format('Y-m-d');
    }
    $months = $unit === 'year' ? 12 * $every : $every;
    $y = (int)$d->format('Y');
    $m = (int)$d->format('n') - 1 + $months;
    $y += intdiv($m, 12);
    $m = $m % 12 + 1;
    $day = min((int)$d->format('j'), cal_days_in_month_safe($m, $y));
    return sprintf('%04d-%02d-%02d', $y, $m, $day);
}

/** Days in a month without the calendar extension. */
function cal_days_in_month_safe(int $month, int $year): int
{
    return (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
}

/** "every 12 months", "every week". */
function maint_interval_text(array $t): string
{
    $n = (int)$t['every'];
    $unit = $t['unit'];
    return 'every ' . ($n === 1 ? $unit : "$n {$unit}s");
}

/** Tasks of an item, the next due first. */
function maint_tasks(int $itemId): array
{
    return q('SELECT * FROM maintenance_tasks WHERE item_id = ? ORDER BY next_due, name COLLATE NOCASE', [$itemId])->fetchAll();
}

/** The task as a checked date "field" (for date_validity_status). */
function maint_field(array $t): array
{
    return ['field_type' => 'date', 'validity' => 1, 'warn_days' => (int)$t['warn_days']];
}

/** Badge for a task's next due date: overdue / due soon, or nothing when it is further away. */
function maint_badge(array $t): string
{
    $st = date_validity_status(maint_field($t), $t['next_due']);
    return $st ? ' <span class="badge badge-date-' . $st['state'] . '">' . h(date_validity_text($st + ['kind' => 'task'])) . '</span>' : '';
}

/**
 * Validate the task form ($src = $_POST). Returns [data, errors]; data has name, every, unit, next_due, warn_days.
 * An empty first due date means one interval from today.
 */
function maint_input(array $src): array
{
    $errors = [];
    $name = trim((string)($src['task_name'] ?? ''));
    $every = (int)($src['task_every'] ?? 0);
    $unit = (string)($src['task_unit'] ?? 'month');
    $due = trim((string)($src['task_due'] ?? ''));
    $warn = (int)($src['task_warn'] ?? 7);
    if ($name === '') {
        $errors[] = 'Give the maintenance task a name, e.g. “Change the battery”.';
    }
    if ($every < 1 || $every > 1000) {
        $errors[] = 'The interval must be between 1 and 1000.';
    }
    if (!isset(MAINT_UNITS[$unit])) {
        $errors[] = 'Invalid interval unit.';
        $unit = 'month';
    }
    if ($due !== '' && !valid_date($due)) {
        $errors[] = 'The next due date is not a valid date.';
    }
    if ($warn < 0 || $warn > 365) {
        $errors[] = 'Warn days must be between 0 and 365.';
    }
    if ($due === '' && !$errors) {
        $due = maint_add_interval(date('Y-m-d'), $every, $unit);
    }
    return [['name' => mb_substr($name, 0, 120), 'every' => $every, 'unit' => $unit, 'next_due' => $due, 'warn_days' => max(0, min(365, $warn))], $errors];
}

/** Mark a task done on $date: log it and move the next due date one interval after $date. Returns the new due date. */
function maint_done(array $t, string $date, string $note = '', ?float $cost = null, string $supplier = ''): string
{
    $next = maint_add_interval($date, (int)$t['every'], $t['unit']);
    q('INSERT INTO maintenance_log (task_id, done_on, user_id, note, cost, supplier) VALUES (?, ?, ?, ?, ?, ?)',
        [(int)$t['id'], $date, current_user()['id'] ?? null, $note !== '' ? mb_substr($note, 0, 500) : null, $cost,
         trim($supplier) !== '' ? mb_substr(trim($supplier), 0, 120) : null]);
    q('UPDATE maintenance_tasks SET last_done = ?, next_due = ? WHERE id = ?', [$date, $next, (int)$t['id']]);
    return $next;
}

/** Last log entries of a task (newest first), with the user's name. */
function maint_log(int $taskId, int $limit = 10): array
{
    return q("SELECT l.*, COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS user_name FROM maintenance_log l
              LEFT JOIN users u ON u.id = l.user_id WHERE l.task_id = ? ORDER BY l.done_on DESC, l.id DESC LIMIT $limit", [$taskId])->fetchAll();
}

/** Total cost of the maintenance work of an item (all tasks, all times): ['total' => float, 'count' => entries with a cost]. */
function maint_costs(int $itemId): array
{
    $r = q('SELECT COALESCE(SUM(l.cost), 0) AS total, COUNT(l.cost) AS n FROM maintenance_log l JOIN maintenance_tasks t ON t.id = l.task_id
            WHERE t.item_id = ? AND l.cost IS NOT NULL', [$itemId])->fetch();
    return ['total' => (float)$r['total'], 'count' => (int)$r['n']];
}

/* ---------- Default tasks of a category (Admin → Item categories) ---------- */

function category_tasks(int $categoryId): array
{
    return q('SELECT * FROM category_tasks WHERE category_id = ? ORDER BY name COLLATE NOCASE', [$categoryId])->fetchAll();
}

/**
 * Give an item the default tasks of its category that it doesn't have yet (same name, any case); the first due date is
 * one interval from today. Used when an item is created in the category or moved into it. Returns the added task names.
 */
function category_tasks_apply(int $itemId, ?int $categoryId, bool $log = true): array
{
    if ($categoryId === null || !category_feature($categoryId, 'feat_maintenance')) {
        return []; // no category, or maintenance switched off for it
    }
    $have = array_map('mb_strtolower', q('SELECT name FROM maintenance_tasks WHERE item_id = ?', [$itemId])->fetchAll(PDO::FETCH_COLUMN));
    $added = [];
    foreach (category_tasks($categoryId) as $t) {
        if (in_array(mb_strtolower($t['name']), $have, true)) {
            continue;
        }
        $due = maint_add_interval(date('Y-m-d'), (int)$t['every'], $t['unit']);
        q('INSERT INTO maintenance_tasks (item_id, name, every, unit, next_due, warn_days) VALUES (?, ?, ?, ?, ?, ?)',
            [$itemId, $t['name'], (int)$t['every'], $t['unit'], $due, (int)$t['warn_days']]);
        $added[] = $t['name'] . ' (' . maint_interval_text($t) . ', next due ' . $due . ')';
    }
    if ($added && $log) {
        $it = q('SELECT name, collection_id FROM items WHERE id = ?', [$itemId])->fetch();
        audit('update', 'item', $itemId, (string)($it['name'] ?? ''), ['Maintenance' => ['', 'added from the category: ' . implode('; ', $added)]],
            $it && $it['collection_id'] !== null ? (int)$it['collection_id'] : null);
    }
    return $added;
}

/* ---------- Lending ---------- */

/** Warning period before a loan's return date in days (Admin → Date alerts), default 2. */
function loan_warn_days(): int
{
    return max(0, (int)setting_get('loan_warn_days', '2'));
}

/** The open loan of an item (still lent out), or null. */
function loan_open(int $itemId): ?array
{
    return q('SELECT * FROM item_loans WHERE item_id = ? AND returned_on IS NULL ORDER BY id DESC LIMIT 1', [$itemId])->fetch() ?: null;
}

/** All loans of an item, newest first. */
function loans_of_item(int $itemId): array
{
    return q('SELECT * FROM item_loans WHERE item_id = ? ORDER BY lent_on DESC, id DESC', [$itemId])->fetchAll();
}

/** Badge for an open loan's return date: overdue / due soon. */
function loan_badge(array $loan): string
{
    if ($loan['returned_on'] !== null || (string)$loan['due_on'] === '') {
        return '';
    }
    $st = date_validity_status(['field_type' => 'date', 'validity' => 1, 'warn_days' => loan_warn_days()], $loan['due_on']);
    return $st ? ' <span class="badge badge-date-' . $st['state'] . '">' . h(date_validity_text($st + ['kind' => 'loan'])) . '</span>' : '';
}

/** Names to suggest as borrower: earlier borrowers and the users. */
function loan_borrower_suggestions(): array
{
    $names = q('SELECT DISTINCT borrower FROM item_loans ORDER BY borrower COLLATE NOCASE')->fetchAll(PDO::FETCH_COLUMN);
    foreach (q("SELECT COALESCE(NULLIF(trim(display_name), ''), username) FROM users")->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $names[] = $u;
    }
    $out = [];
    foreach ($names as $n) {
        $out[mb_strtolower((string)$n)] ??= (string)$n;
    }
    natcasesort($out);
    return array_values($out);
}

/* ---------- Reservations (with lending: switched on / off per category with "Lending") ----------
 * Book an item for a date range ("Pol, 12–14 Dec"). Ranges of one item must not overlap. */

/** Reservations of an item that are not over yet (to_date today or later), soonest first. */
function reservations_of_item(int $itemId): array
{
    return q("SELECT r.*, COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS created_by_name FROM reservations r
              LEFT JOIN users u ON u.id = r.created_by WHERE r.item_id = ? AND r.to_date >= ? ORDER BY r.from_date, r.id",
        [$itemId, date('Y-m-d')])->fetchAll();
}

/** A reservation of the item that overlaps the range (inclusive), or null. */
function reservation_overlap(int $itemId, string $from, string $to, int $exceptId = 0): ?array
{
    return q('SELECT * FROM reservations WHERE item_id = ? AND id <> ? AND from_date <= ? AND to_date >= ? ORDER BY from_date LIMIT 1',
        [$itemId, $exceptId, $to, $from])->fetch() ?: null;
}

/** "12.–14.12." style range text: "2026-12-12 → 2026-12-14", one date when it is a single day. */
function reservation_range(array $r): string
{
    return $r['from_date'] === $r['to_date'] ? $r['from_date'] : $r['from_date'] . ' → ' . $r['to_date'];
}
