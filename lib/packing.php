<?php
declare(strict_types=1);

/*
 * Packing lists: named lists of items ("Camping trip", "Server room toolkit"). Tick the items while packing, untick them
 * all when everything is back. Everyone sees the lists (each user only the items they may see); editors change them.
 */

/** All lists with their numbers: id, name, note, total, packed. */
function packing_lists(): array
{
    return q('SELECT p.*, (SELECT COUNT(*) FROM packing_list_items x WHERE x.list_id = p.id) AS total,
                     (SELECT COUNT(*) FROM packing_list_items x WHERE x.list_id = p.id AND x.packed = 1) AS packed
              FROM packing_lists p ORDER BY p.name COLLATE NOCASE')->fetchAll();
}

function packing_list(int $id): ?array
{
    return q('SELECT * FROM packing_lists WHERE id = ?', [$id])->fetch() ?: null;
}

/** Items of a list the current user may see, in list order: item row + packed. */
function packing_items(int $listId): array
{
    $rows = q('SELECT i.*, x.packed FROM packing_list_items x JOIN items i ON i.id = x.item_id
               WHERE x.list_id = ? ORDER BY x.sort_order, i.name COLLATE NOCASE', [$listId])->fetchAll();
    return array_values(array_filter($rows, fn($i) => can_view_collection(item_collection_id($i))));
}

/** Add an item to a list (at the end); false if it is already on it. */
function packing_add(int $listId, int $itemId): bool
{
    $order = (int)q('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM packing_list_items WHERE list_id = ?', [$listId])->fetchColumn();
    return q('INSERT OR IGNORE INTO packing_list_items (list_id, item_id, sort_order) VALUES (?, ?, ?)', [$listId, $itemId, $order])->rowCount() > 0;
}
