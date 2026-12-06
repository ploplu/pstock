<?php
declare(strict_types=1);

/*
 * Favourites: items and locations a user stars; shown as shortcuts on the dashboard.
 * Person in charge: a user set on an item or on a location (sub-locations and their items inherit it, an item's own
 * person wins). They get the date alerts and maintenance reminders of those items by mail, and the dashboard shows
 * them "My items".
 */

/* ---------- Favourites ---------- */

function fav_is(string $kind, int $id): bool
{
    $uid = (int)(current_user()['id'] ?? 0);
    return $kind === 'item'
        ? (bool)q('SELECT 1 FROM favourite_items WHERE user_id = ? AND item_id = ?', [$uid, $id])->fetchColumn()
        : (bool)q('SELECT 1 FROM favourite_locations WHERE user_id = ? AND location_id = ?', [$uid, $id])->fetchColumn();
}

/** Star or unstar; returns the new state. */
function fav_toggle(string $kind, int $id): bool
{
    $uid = (int)(current_user()['id'] ?? 0);
    [$table, $col] = $kind === 'item' ? ['favourite_items', 'item_id'] : ['favourite_locations', 'location_id'];
    if (fav_is($kind, $id)) {
        q("DELETE FROM $table WHERE user_id = ? AND $col = ?", [$uid, $id]);
        return false;
    }
    q("INSERT OR IGNORE INTO $table (user_id, $col) VALUES (?, ?)", [$uid, $id]);
    return true;
}

/** The star button (a small POST form) for a page head. */
function fav_button(string $kind, int $id): string
{
    $on = fav_is($kind, $id);
    return '<form method="post" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="fav_toggle">'
        . '<button class="btn btn-fav' . ($on ? ' is-on' : '') . '" type="submit" aria-pressed="' . ($on ? 'true' : 'false') . '" title="'
        . h($on ? t('Remove from favourites') : t('Add to favourites (shown on the dashboard)')) . '">' . ($on ? '★' : '☆')
        . '<span class="btn-fav-text"> ' . h(t('Favourite')) . '</span></button></form>';
}

/** The current user's favourites the user may still see: ['items' => [...], 'locations' => [...]]. */
function fav_list(): array
{
    $uid = (int)(current_user()['id'] ?? 0);
    $items = array_values(array_filter(
        q('SELECT i.* FROM favourite_items f JOIN items i ON i.id = f.item_id WHERE f.user_id = ? ORDER BY i.name COLLATE NOCASE', [$uid])->fetchAll(),
        fn($i) => can_view_collection(item_collection_id($i))));
    $all = locations_all();
    $locations = [];
    foreach (q('SELECT location_id FROM favourite_locations WHERE user_id = ?', [$uid])->fetchAll(PDO::FETCH_COLUMN) as $lid) {
        if (isset($all[(int)$lid])) {
            $locations[] = $all[(int)$lid];
        }
    }
    usort($locations, fn($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
    return ['items' => $items, 'locations' => $locations];
}

/* ---------- Person in charge ---------- */

/** Users by id (id, username, display_name, email, is_admin, name). */
function people_all(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (q("SELECT id, username, display_name, email, is_admin, COALESCE(NULLIF(trim(display_name), ''), username) AS name
                    FROM users ORDER BY name COLLATE NOCASE")->fetchAll() as $u) {
            $cache[(int)$u['id']] = $u;
        }
    }
    return $cache;
}

/** Collection ids per user (user_collections), for "may this user see the item". */
function people_collections(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (q('SELECT user_id, collection_id FROM user_collections')->fetchAll() as $r) {
            $cache[(int)$r['user_id']][] = (int)$r['collection_id'];
        }
    }
    return $cache;
}

/** May this user (row of people_all()) see items of the collection? */
function person_sees(array $user, ?int $collectionId): bool
{
    return (bool)$user['is_admin'] || ($collectionId !== null && in_array($collectionId, people_collections()[(int)$user['id']] ?? [], true));
}

/** The person in charge of a location: ['user_id' => id|null, 'from' => location id it is set on|null]. */
function location_charge(?int $locationId): array
{
    $all = locations_all();
    foreach (array_reverse($locationId ? location_path_ids($locationId) : []) as $lid) {
        if (!empty($all[$lid]['owner_id']) && isset(people_all()[(int)$all[$lid]['owner_id']])) {
            return ['user_id' => (int)$all[$lid]['owner_id'], 'from' => (int)$lid];
        }
    }
    return ['user_id' => null, 'from' => null];
}

/** The person in charge of an item (its own, else its location's): ['user_id', 'from' => 'item' | location id | null]. */
function item_charge(array $item): array
{
    if (!empty($item['owner_id']) && isset(people_all()[(int)$item['owner_id']])) {
        return ['user_id' => (int)$item['owner_id'], 'from' => 'item'];
    }
    return location_charge($item['location_id'] !== null ? (int)$item['location_id'] : null);
}

/** Ids of the locations whose (inherited) person in charge is the user. */
function charge_location_ids(int $userId): array
{
    $ids = [];
    foreach (locations_all() as $lid => $l) {
        if (location_charge((int)$lid)['user_id'] === $userId) {
            $ids[] = (int)$lid;
        }
    }
    return $ids;
}

/** SQL condition (items alias i): the user is in charge of the item. */
function charge_sql(int $userId): string
{
    $locs = charge_location_ids($userId);
    return '(i.owner_id = ' . $userId . ($locs ? ' OR (i.owner_id IS NULL AND i.location_id IN (' . implode(',', $locs) . '))' : '') . ')';
}

/** Name of the person in charge, with where it comes from ("Max (from Heating)"), or ''. */
function charge_text(array $charge, bool $withSource = true): string
{
    if ($charge['user_id'] === null) {
        return '';
    }
    $name = (string)(people_all()[$charge['user_id']]['name'] ?? '?');
    if ($withSource && is_int($charge['from'])) {
        $name .= ' (' . t('from') . ' ' . (locations_all()[$charge['from']]['name'] ?? '?') . ')';
    }
    return $name;
}

/** A <select> of users for "person in charge" (only users who can see $collectionId; null = any collection). */
function charge_select(string $name, ?int $selected, ?int $collectionId, string $emptyLabel): string
{
    $out = '<select name="' . h($name) . '"><option value="">' . h($emptyLabel) . '</option>';
    foreach (people_all() as $uid => $u) {
        if ($collectionId !== null && !person_sees($u, $collectionId) && $uid !== $selected) {
            continue;
        }
        $out .= '<option value="' . $uid . '"' . ($uid === $selected ? ' selected' : '') . '>' . h($u['name'])
            . (trim((string)$u['email']) === '' ? ' ' . h(t('(no e-mail)')) : '') . '</option>';
    }
    return $out . '</select>';
}
