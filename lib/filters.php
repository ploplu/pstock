<?php
declare(strict_types=1);

/*
 * Saved item filters: a name for an Items page query (search, filters, sort). Each user has their own; a shared filter
 * is seen by everyone (still limited to what each user may see). Saved filters are buttons on the Items page and,
 * when chosen, on the dashboard with their number of items.
 */

/** The filters the current user sees: own first, then shared ones of others. */
function saved_filters(): array
{
    $uid = (int)(current_user()['id'] ?? 0);
    return q('SELECT f.*, COALESCE(NULLIF(trim(u.display_name), \'\'), u.username) AS owner_name FROM saved_filters f
              LEFT JOIN users u ON u.id = f.user_id
              WHERE f.user_id = ? OR f.shared = 1 ORDER BY f.user_id = ? DESC, f.name COLLATE NOCASE', [$uid, $uid])->fetchAll();
}

/** May the current user change / delete this saved filter? */
function saved_filter_can_edit(array $f): bool
{
    return (int)$f['user_id'] === (int)(current_user()['id'] ?? 0) || is_admin();
}

/** The query string of a page request to store: the filter and sort, without the page number. */
function saved_filter_query(array $get): string
{
    unset($get['page'], $get['use_collection']);
    $get = array_filter($get, fn($v) => $v !== '' && $v !== [] && $v !== null);
    ksort($get);
    return http_build_query($get);
}

/** Number of items a saved filter finds now (for the dashboard). */
function saved_filter_count(array $f): int
{
    parse_str((string)$f['query'], $get);
    [$where, $params] = item_filter_sql(item_filter_input($get));
    return (int)q("SELECT COUNT(*) FROM items i $where", $params)->fetchColumn();
}

/** Link to the Items page with the saved filter (always lists, even when it has no filter in it). */
function saved_filter_url(array $f): string
{
    return url('items') . '?' . ((string)$f['query'] !== '' ? $f['query'] : 'all=1');
}
