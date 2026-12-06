<?php
declare(strict_types=1);

/*
 * Item journal: dated free-text notes on an item ("replaced the power supply"), shown as a timeline on the item page.
 * Retired items: sold, given away, broken, … with date, reason and an optional sale price. A retired item is inactive and
 * left out of all lists (collection_scope_sql()), but keeps its page, history and journal; "Bring back" undoes it.
 */

const RETIRE_HOW = [
    'sold'     => 'Sold',
    'given'    => 'Given away',
    'broken'   => 'Broken / thrown away',
    'recycled' => 'Recycled',
    'lost'     => 'Lost / stolen',
    'other'    => 'Other',
];

/** Journal entries of an item, newest first, with the author's name. */
function journal_entries(int $itemId): array
{
    return q("SELECT j.*, COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS user_name
              FROM item_journal j LEFT JOIN users u ON u.id = j.user_id
              WHERE j.item_id = ? ORDER BY j.entry_date DESC, j.id DESC", [$itemId])->fetchAll();
}

/** Short form of a text for the audit log. */
function journal_short(string $text, int $len = 80): string
{
    $text = preg_replace('/\s+/u', ' ', trim($text));
    return mb_strlen($text) > $len ? mb_substr($text, 0, $len - 1) . '…' : $text;
}

/** Is the item retired? */
function item_retired(array $item): bool
{
    return ($item['retired_on'] ?? null) !== null && $item['retired_on'] !== '';
}

/** "Sold on 2026-11-08 for 120.00 €" */
function retire_text(array $item): string
{
    if (!item_retired($item)) {
        return '';
    }
    $text = t(RETIRE_HOW[$item['retired_how']] ?? RETIRE_HOW['other']) . ' ' . t('on') . ' ' . $item['retired_on'];
    if ($item['retired_price'] !== null && $item['retired_price'] !== '') {
        $text .= ' ' . t('for') . ' ' . format_money((string)$item['retired_price']);
    }
    return $text;
}

/** Badge for item headings and lists. */
function retire_badge(array $item): string
{
    return item_retired($item)
        ? ' <span class="badge badge-retired" title="' . h(retire_text($item)) . '">' . h(t(RETIRE_HOW[$item['retired_how']] ?? 'Retired')) . '</span>'
        : '';
}

/* ---------- Missing items ----------
 * "Can't find it" on the item page sets missing_since; "Found it", moving the item (database trigger, migration 38)
 * or scanning it into its location clears it. Missing items are listed on the dashboard and with the status filter "Missing". */

/** Badge "Missing since …" for headings and lists. */
function missing_badge(array $item): string
{
    return !empty($item['missing_since'])
        ? ' <span class="badge badge-missing" title="' . h(t('Missing since {date}', ['date' => substr((string)$item['missing_since'], 0, 10)])) . '">' . h(t('Missing')) . '</span>'
        : '';
}
