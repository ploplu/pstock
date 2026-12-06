<?php
require __DIR__ . '/lib/bootstrap.php';

// Dashboard (landing page). Everything is limited to the active collection / the collections the user may see.
// The statistics only count active items; the item lists below show all items.
$allScope = collection_scope_sql();
$scope = "$allScope AND i.active = 1";

$allItems = (int)q("SELECT COUNT(*) FROM items i WHERE $allScope")->fetchColumn();
$totalItems = (int)q("SELECT COUNT(*) FROM items i WHERE $scope")->fetchColumn();
$inactiveItems = $allItems - $totalItems;
$added30 = (int)q("SELECT COUNT(*) FROM items i WHERE $scope AND i.insert_date >= date('now', 'localtime', '-30 days')")->fetchColumn();
// open shopping-list entries of the collections in view (same scope as the items)
$shoppingOn = shopping_enabled();
$shoppingCount = $shoppingOn ? (int)q('SELECT COUNT(*) FROM shopping_items s WHERE s.done = 0 AND ' . collection_scope_sql('s', true))->fetchColumn() : 0;
$shopping = $shoppingCount ? q('SELECT s.*, c.name AS collection_name FROM shopping_items s JOIN collections c ON c.id = s.collection_id
                               WHERE s.done = 0 AND ' . collection_scope_sql('s', true) . ' ORDER BY s.created_at DESC, s.id DESC LIMIT 10')->fetchAll() : [];
$photoCount = (int)q("SELECT COUNT(*) FROM item_images im JOIN items i ON i.id = im.item_id WHERE $scope")->fetchColumn();
$usedLocations = (int)q("SELECT COUNT(DISTINCT i.location_id) FROM items i WHERE $scope AND i.location_id IS NOT NULL")->fetchColumn();
$allLocations = count(locations_all());
$tagCounts = q("SELECT t.name, COUNT(i.id) AS n FROM tags t JOIN item_tags it ON it.tag_id = t.id
                 JOIN items i ON i.id = it.item_id AND $scope GROUP BY t.id")->fetchAll(PDO::FETCH_KEY_PAIR);

$latest = q("SELECT i.*, t.name AS category_name FROM items i LEFT JOIN item_categories t ON t.id = i.category_id
             WHERE $allScope ORDER BY i.insert_date DESC, i.id DESC LIMIT 5")->fetchAll();
$updated = q("SELECT i.* FROM items i WHERE $allScope AND i.updated_at IS NOT NULL ORDER BY i.updated_at DESC LIMIT 5")->fetchAll();
$thumbs = item_first_images(array_merge(array_column($latest, 'id'), array_column($updated, 'id')));
require_once __DIR__ . '/lib/ean.php';
$productThumbs = ean_list_thumbs(array_merge($latest, $updated), $thumbs); // no own photo, barcode ID: the product photo

// Locations holding the most items (directly), items per category and per type
$topLocations = q("SELECT i.location_id, COUNT(*) AS n FROM items i WHERE $scope AND i.location_id IS NOT NULL
                   GROUP BY i.location_id ORDER BY n DESC LIMIT 8")->fetchAll();
$byCategory = q("SELECT i.category_id, t.name, COUNT(*) AS n FROM items i LEFT JOIN item_categories t ON t.id = i.category_id
             WHERE $scope GROUP BY i.category_id ORDER BY n DESC LIMIT 8")->fetchAll();
$byType = q("SELECT MIN(NULLIF(TRIM(i.type), '')) AS name, COUNT(*) AS n FROM items i
             WHERE $scope GROUP BY LOWER(TRIM(COALESCE(i.type, ''))) ORDER BY n DESC LIMIT 8")->fetchAll();
arsort($tagCounts);
$topTags = array_slice($tagCounts, 0, 15, true);

/** Horizontal bar list: one series, one hue, the value written next to every bar. */
function bar_list(array $rows): string
{
    if (!$rows) {
        return '<p class="muted">Nothing yet.</p>';
    }
    $max = max(array_column($rows, 'n')) ?: 1;
    $out = '<ul class="bars">';
    foreach ($rows as $r) {
        $pct = max(2, round($r['n'] / $max * 100, 1));
        $out .= '<li title="' . h(strip_tags($r['label_text']) . ': ' . $r['n'] . ' item(s)') . '">'
            . '<a class="bar-label" href="' . h($r['href']) . '">' . $r['label'] . '</a>'
            . '<span class="bar-track"><span class="bar" style="width:' . $pct . '%"></span></span>'
            . '<span class="bar-val">' . (int)$r['n'] . '</span></li>';
    }
    return $out . '</ul>';
}

$all = locations_all();
$locRows = array_map(fn($r) => [
    'n'          => (int)$r['n'],
    'href'       => url('items', [], ['location' => (int)$r['location_id']]),
    'label'      => '<span class="loc-icon">' . h(location_icon($all[(int)$r['location_id']] ?? ['type' => ''])) . '</span> ' . h($all[(int)$r['location_id']]['name'] ?? '?')
        . ' <span class="muted small">' . h(location_path_text(isset($all[(int)$r['location_id']]['parent_id']) ? (int)$all[(int)$r['location_id']]['parent_id'] : null)) . '</span>',
    'label_text' => location_path_text((int)$r['location_id']),
], $topLocations);
$categoryRows = array_map(fn($r) => [
    'n'          => (int)$r['n'],
    'href'       => url('items', [], ['category' => $r['category_id'] === null ? 'none' : (int)$r['category_id']]),
    'label'      => $r['name'] !== null ? h($r['name']) : '<span class="muted">(no category)</span>',
    'label_text' => $r['name'] ?? '(no category)',
], $byCategory);
$typeRows = array_map(fn($r) => [
    'n'          => (int)$r['n'],
    'href'       => $r['name'] !== null ? item_type_url($r['name']) : url('items', [], ['ff' => ['type'], 'op' => ['empty']]),
    'label'      => $r['name'] !== null ? h($r['name']) : '<span class="muted">(no type)</span>',
    'label_text' => $r['name'] ?? '(no type)',
], $byType);

// Expired, soon expiring and invalid dates (custom date fields, see lib/date_alerts.php)
$dateAlerts = date_alerts_list($allScope);

// Items lent out (lib/maintenance.php), the earliest return date first, open-ended loans last
$loansOpen = q("SELECT l.*, i.name, i.code, i.collection_id FROM item_loans l JOIN items i ON i.id = l.item_id
                WHERE l.returned_on IS NULL AND $allScope ORDER BY l.due_on IS NULL, l.due_on, l.lent_on")->fetchAll();

// Food collections in scope: their active items, the soonest best-before date first (items without a date last)
$foodIds = array_map('intval', q("SELECT id FROM collections WHERE kind = 'food'")->fetchAll(PDO::FETCH_COLUMN));
$food = [];
$foodCount = 0;
if ($foodIds) {
    $foodScope = "$scope AND i.collection_id IN (" . implode(',', $foodIds) . ')';
    $foodCount = (int)q("SELECT COUNT(*) FROM items i WHERE $foodScope")->fetchColumn();
    $food = q("SELECT i.* FROM items i WHERE $foodScope
               ORDER BY i.best_before IS NULL, i.best_before, i.name COLLATE NOCASE LIMIT 12")->fetchAll();
    // photos: the item's own, else the product photo of a barcode ID (cached lookup, lib/ean.php)
    $foodThumbs = item_first_images(array_column($food, 'id'));
    require_once __DIR__ . '/lib/ean.php';
    $foodProductThumbs = ean_list_thumbs($food, $foodThumbs);
}

// Reservations from today to 14 days ahead (lib/maintenance.php)
$reservations = q("SELECT r.*, i.name, i.code FROM reservations r JOIN items i ON i.id = r.item_id
                    WHERE $allScope AND r.to_date >= date('now', 'localtime') AND r.from_date <= date('now', 'localtime', '+14 days')
                    ORDER BY r.from_date, i.name COLLATE NOCASE")->fetchAll();

// Missing items (lib/journal.php)
$missing = q("SELECT i.*, COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS missing_by_name FROM items i LEFT JOIN users u ON u.id = i.missing_by
               WHERE $allScope AND i.missing_since IS NOT NULL ORDER BY i.missing_since")->fetchAll();

// Favourites (lib/people.php) and the items the user is in charge of (own or through a location)
$favs = fav_list();
$favThumbs = item_first_images(array_column($favs['items'], 'id'));
$myScope = $allScope . ' AND ' . charge_sql((int)current_user()['id']);
$myCount = (int)q("SELECT COUNT(*) FROM items i WHERE $myScope")->fetchColumn();
$myItems = $myCount ? q("SELECT i.* FROM items i WHERE $myScope ORDER BY i.name COLLATE NOCASE LIMIT 8")->fetchAll() : [];
$myAlerts = $myCount ? count(date_alerts_list($myScope)) : 0;

$ac = active_collection();
$user = current_user();
$canAdd = new_item_collection()[0];

layout_header('Dashboard', 'dashboard');
?>
<div class="page-head">
    <div>
        <h1 class="greeting"><?= user_avatar($user, 40) ?> Hello, <?= h(user_display_name($user)) ?></h1>
        <p class="muted"><?= $ac ? 'Collection <strong>' . h($ac['name']) . '</strong>' : (is_admin() ? 'All collections' : 'All your collections') ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= ROOT ?>labels">QR labels</a>
        <a class="btn" href="<?= ROOT ?>export">Export</a>
        <?php if ($canAdd): ?><a class="btn btn-primary" href="<?= ROOT ?>item_edit">+ New item</a><?php endif; ?>
    </div>
</div>

<?php if (!$allItems): ?>
    <div class="card empty">
        <h2>No items yet</h2>
        <?php if (!$allLocations && is_admin()): ?>
            <p class="muted">Start by creating locations in <a href="<?= ROOT ?>admin/locations">Admin → Locations</a>, then add items.</p>
        <?php elseif ($canAdd): ?>
            <p><a class="btn btn-primary" href="<?= ROOT ?>item_edit">+ Add your first item</a></p>
        <?php endif; ?>
        <?php if (is_admin()): ?><p class="muted small">Have a PolStock backup? <a href="<?= ROOT ?>admin/backup">Restore it in Admin → Backup</a>.</p><?php endif; ?>
    </div>
<?php endif; ?>

<div class="stats">
    <a class="card stat" href="<?= h(url('items', [], ['status' => 'active'])) ?>">
        <span class="stat-n"><?= number_format($totalItems, 0, '.', ' ') ?><span class="stat-of"> / <?= number_format($allItems, 0, '.', ' ') ?></span></span>
        <span class="stat-l">Active items</span>
    </a>
    <a class="card stat" href="<?= h(url('items', [], ['status' => 'inactive'])) ?>">
        <span class="stat-n"><?= number_format($inactiveItems, 0, '.', ' ') ?></span>
        <span class="stat-l">Inactive items</span>
    </a>
    <a class="card stat" href="<?= h(url('items', [], ['sort' => 'insert_date', 'dir' => 'desc'])) ?>">
        <span class="stat-n"><?= $added30 ?></span>
        <span class="stat-l">Added in the last 30 days</span>
    </a>
    <a class="card stat" href="<?= ROOT ?>locations">
        <span class="stat-n"><?= $usedLocations ?><span class="stat-of"> / <?= $allLocations ?></span></span>
        <span class="stat-l">Locations in use</span>
    </a>
    <?php if ($shoppingOn): ?>
    <a class="card stat" href="<?= ROOT ?>shopping">
        <span class="stat-n"><?= $shoppingCount ?></span>
        <span class="stat-l">On the shopping list</span>
    </a>
    <?php endif; ?>
    <div class="card stat">
        <span class="stat-n"><?= count($tagCounts) ?></span>
        <span class="stat-l">Tags</span>
    </div>
    <div class="card stat">
        <span class="stat-n"><?= $photoCount ?></span>
        <span class="stat-l">Photos</span>
    </div>
</div>

<?php if ($favs['items'] || $favs['locations']): ?>
    <div class="card" id="favourites">
        <h2>★ Favourites</h2>
        <div class="fav-row">
            <?php foreach ($favs['locations'] as $l): ?>
                <a class="fav-chip" href="<?= h(url('locations', ['id' => (int)$l['id']])) ?>" title="<?= h(location_path_text((int)$l['id'])) ?>">
                    <span class="fav-icon"><?= h(location_icon($l)) ?></span><span class="fav-name"><?= h($l['name']) ?></span></a>
            <?php endforeach; ?>
            <?php foreach ($favs['items'] as $it): ?>
                <a class="fav-chip" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>" title="<?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?>">
                    <?= isset($favThumbs[$it['id']]) ? image_tag($favThumbs[$it['id']]) : '<span class="fav-icon">📦</span>' ?><span class="fav-name"><?= h($it['name']) ?></span></a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php $dashFilters = array_values(array_filter(saved_filters(), fn($f) => $f['on_dashboard'] && (int)$f['user_id'] === (int)$user['id']
          || $f['on_dashboard'] && $f['shared']));
if ($dashFilters): ?>
    <div class="card" id="saved-filters">
        <div class="card-head"><h2>Saved filters</h2><a class="small" href="<?= ROOT ?>items">Items →</a></div>
        <div class="fav-row">
            <?php foreach ($dashFilters as $sf): ?>
                <a class="fav-chip" href="<?= h(saved_filter_url($sf)) ?>"><span class="fav-name"><?= $sf['shared'] ? '👥 ' : '' ?><?= h($sf['name']) ?></span>
                    <span class="count"><?= saved_filter_count($sf) ?></span></a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($myCount): ?>
    <div class="card" id="my-items">
        <div class="card-head"><h2>My items <span class="count"><?= $myCount ?></span></h2>
            <a class="small" href="<?= h(url('items', [], ['charge' => 'me'])) ?>">All →</a></div>
        <p class="muted small">You are in charge of these<?= $myAlerts ? ' — <a href="#date-alerts">' . $myAlerts . ' date(s) need attention</a>' : '' ?>.</p>
        <div class="fav-row">
            <?php foreach ($myItems as $it): ?>
                <a class="fav-chip" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>" title="<?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?>">
                    <span class="fav-name"><?= h($it['name']) ?></span></a>
            <?php endforeach; ?>
            <?php if ($myCount > count($myItems)): ?><a class="fav-chip fav-more" href="<?= h(url('items', [], ['charge' => 'me'])) ?>">+<?= $myCount - count($myItems) ?></a><?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($dateAlerts): $shownAlerts = array_slice($dateAlerts, 0, 10); ?>
    <div class="card table-wrap" id="date-alerts">
        <div class="card-head"><h2>Dates needing attention <span class="count"><?= count($dateAlerts) ?></span></h2>
            <?php if (is_admin()): ?><a class="small" href="<?= ROOT ?>admin/alerts">Date alerts →</a><?php endif; ?></div>
        <table class="table">
            <thead><tr><th>Item</th><th>Field</th><th>Date</th><th>State</th></tr></thead>
            <tbody>
            <?php foreach ($shownAlerts as $a): ?>
                <tr>
                    <td><a href="<?= h(url('item', ['id' => (int)$a['item_id']])) ?>"><?= h($a['name']) ?></a> <span class="muted small"><?= h($a['code']) ?></span></td>
                    <td><?= h($a['field_name']) ?></td>
                    <td class="nowrap"><?= h($a['value']) ?></td>
                    <td><span class="badge badge-date-<?= $a['state'] ?>"><?= h(date_validity_text($a)) ?></span>
                        <?php if (in_array($a['kind'] ?? '', ['task', 'loan'], true) && can_edit_collection($a['collection_id'] !== null ? (int)$a['collection_id'] : null)): ?>
                            <form method="post" action="<?= h(url('item', ['id' => (int)$a['item_id']])) ?>" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="back" value="dashboard">
                                <?php if ($a['kind'] === 'task'): ?>
                                    <input type="hidden" name="action" value="task_done">
                                    <input type="hidden" name="task_id" value="<?= (int)$a['task_id'] ?>">
                                    <button class="btn btn-sm" type="submit" title="Done today; the next due date moves one interval on">✓ Done</button>
                                <?php else: ?>
                                    <input type="hidden" name="action" value="loan_return">
                                    <button class="btn btn-sm" type="submit" title="Returned today">✓ Returned</button>
                                <?php endif; ?>
                            </form>
                        <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if (count($dateAlerts) > count($shownAlerts)): ?>
            <p class="muted small"><?= count($dateAlerts) - count($shownAlerts) ?> more<?= is_admin() ? ' — <a href="' . ROOT . 'admin/alerts">see all</a>' : '' ?>.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($reservations): ?>
    <div class="card table-wrap" id="reservations">
        <div class="card-head"><h2>Reservations <span class="count"><?= count($reservations) ?></span></h2><span class="muted small">next 14 days</span></div>
        <table class="table">
            <thead><tr><th>Item</th><th>For</th><th>When</th></tr></thead>
            <tbody>
            <?php foreach ($reservations as $r): ?>
                <tr>
                    <td><a href="<?= h(url('item', ['id' => (int)$r['item_id']]) . '#lending') ?>"><?= h($r['name']) ?></a> <span class="muted small"><?= h($r['code']) ?></span></td>
                    <td><?= h($r['who']) ?></td>
                    <td class="nowrap"><?= h(reservation_range($r)) ?><?= $r['from_date'] <= date('Y-m-d') ? ' <span class="badge badge-date-soon">' . h(t('now')) . '</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($missing): ?>
    <div class="card table-wrap" id="missing">
        <div class="card-head"><h2>Missing <span class="count"><?= count($missing) ?></span></h2>
            <a class="small" href="<?= h(url('items', [], ['status' => 'missing'])) ?>">All →</a></div>
        <table class="table">
            <thead><tr><th>Item</th><th>Should be in</th><th>Missing since</th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($missing, 0, 10) as $it): ?>
                <tr>
                    <td><a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a> <span class="muted small"><?= h($it['code']) ?></span></td>
                    <td class="muted small"><?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?></td>
                    <td class="nowrap"><?= h(substr((string)$it['missing_since'], 0, 10)) ?><?= $it['missing_by_name'] ? ' <span class="muted small">' . h($it['missing_by_name']) . '</span>' : '' ?></td>
                    <td><?php if (can_edit_collection(item_collection_id($it))): ?>
                        <form method="post" action="<?= h(url('item', ['id' => (int)$it['id']])) ?>" class="inline">
                            <?= csrf_field() ?><input type="hidden" name="back" value="dashboard"><input type="hidden" name="action" value="missing_off">
                            <button class="btn btn-sm" type="submit">✓ Found it</button>
                        </form>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($loansOpen): ?>
    <div class="card table-wrap" id="loans">
        <div class="card-head"><h2>Lent out <span class="count"><?= count($loansOpen) ?></span></h2></div>
        <table class="table">
            <thead><tr><th>Item</th><th>Lent to</th><th>Since</th><th>Return by</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($loansOpen as $l): ?>
                <tr>
                    <td><a href="<?= h(url('item', ['id' => (int)$l['item_id']])) ?>"><?= h($l['name']) ?></a> <span class="muted small"><?= h($l['code']) ?></span></td>
                    <td><?= h($l['borrower']) ?></td>
                    <td class="nowrap"><?= h($l['lent_on']) ?></td>
                    <td class="nowrap"><?= $l['due_on'] ? h($l['due_on']) . loan_badge($l) : '<span class="muted">—</span>' ?></td>
                    <td class="nowrap"><?php if (can_edit_collection($l['collection_id'] !== null ? (int)$l['collection_id'] : null)): ?>
                        <form method="post" action="<?= h(url('item', ['id' => (int)$l['item_id']])) ?>" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="back" value="dashboard">
                            <input type="hidden" name="action" value="loan_return">
                            <button class="btn btn-sm" type="submit" title="Returned today">✓ Returned</button>
                        </form>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($food):
    // the full list: the active food collection, or every item with a best-before date ("All collections")
    $foodAll = active_collection_id() !== null
        ? url('items', [], ['status' => 'active', 'sort' => 'best_before'])
        : url('items', [], ['status' => 'active', 'sort' => 'best_before', 'ff' => ['best_before'], 'op' => ['set']]);
    $bbField = best_before_field(); ?>
    <div class="card table-wrap" id="food">
        <div class="card-head"><h2>Food by best-before date <span class="count"><?= $foodCount ?></span></h2>
            <span class="small"><a href="<?= h(url('food_stats')) ?>">Statistics</a> · <a href="<?= h($foodAll) ?>">All →</a></span></div>
        <table class="table">
            <thead><tr><th>Item</th><th>Quantity</th><th>Location</th><th>Best before</th></tr></thead>
            <tbody>
            <?php foreach ($food as $it): ?>
                <tr>
                    <td class="name-cell name-cell-center"><a class="thumb-link" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= isset($foodThumbs[$it['id']]) ? image_tag($foodThumbs[$it['id']]) : ($foodProductThumbs[$it['id']] ?? '<span class="item-thumb item-thumb-empty"></span>') ?></a>
                        <a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a></td>
                    <td class="nowrap"><?= h(fmt_quantity_unit($it['quantity'], $it['unit'])) ?></td>
                    <td class="muted small"><?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?></td>
                    <td class="nowrap"><?= fmt_date($it['best_before']) ?><?= date_validity_badge($bbField, $it['best_before']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($foodCount > count($food)): ?><p class="muted small"><?= $foodCount - count($food) ?> more — <a href="<?= h($foodAll) ?>">see all</a>.</p><?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($shopping): $severalLists = count(array_unique(array_column($shopping, 'collection_id'))) > 1; ?>
    <div class="card" id="shopping">
        <div class="card-head"><h2>Shopping list <span class="count"><?= $shoppingCount ?></span></h2>
            <a class="small" href="<?= ROOT ?>shopping">Open the list →</a></div>
        <ul class="shop-list">
            <?php foreach ($shopping as $e): $amount = trim(fmt_quantity_unit($e['amount'] ?? '', $e['unit'])); ?>
                <li class="shop-row">
                    <?php if (can_edit_collection((int)$e['collection_id'])): ?>
                        <form method="post" action="<?= ROOT ?>shopping" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
                            <input type="hidden" name="back" value="dashboard">
                            <button class="shop-tick" type="submit" title="Bought<?= $e['item_id'] ? ' (adds the amount to the item)' : '' ?>" aria-label="Bought">☐</button>
                        </form>
                    <?php else: ?><span class="shop-tick">☐</span><?php endif; ?>
                    <span class="shop-name"><?= $e['item_id'] ? '<a href="' . h(url('item', ['id' => (int)$e['item_id']])) . '">' . h($e['name']) . '</a>' : h($e['name']) ?>
                        <?php if ($amount !== ''): ?><span class="shop-amount"><?= h($amount) ?></span><?php endif; ?>
                        <?php if ($severalLists): ?><span class="tag tag-sm tag-col"><?= h($e['collection_name']) ?></span><?php endif; ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($shoppingCount > count($shopping)): ?><p class="muted small"><?= $shoppingCount - count($shopping) ?> more — <a href="<?= ROOT ?>shopping">open the list</a>.</p><?php endif; ?>
    </div>
<?php endif; ?>

<div class="grid-2">
    <div class="card">
        <div class="card-head"><h2>Last added</h2><a class="small" href="<?= h(url('items', [], ['sort' => 'insert_date', 'dir' => 'desc'])) ?>">All items →</a></div>
        <?php if (!$latest): ?>
            <p class="muted">Nothing yet.</p>
        <?php else: ?>
            <ul class="item-list">
                <?php foreach ($latest as $it): ?>
                    <li>
                        <a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= isset($thumbs[$it['id']]) ? image_tag($thumbs[$it['id']]) : ($productThumbs[$it['id']] ?? '<span class="item-thumb item-thumb-empty"></span>') ?></a>
                        <div class="item-list-main">
                            <a class="strong" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a>
                            <?php if ($it['category_name']): ?><span class="tag tag-sm"><?= h($it['category_name']) ?></span><?php endif; ?>
                            <div class="muted small"><?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?></div>
                        </div>
                        <span class="muted small nowrap"><?= h($it['insert_date']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-head"><h2>Locations with the most items</h2><a class="small" href="<?= ROOT ?>locations">All locations →</a></div>
        <?= bar_list($locRows) ?>
    </div>

    <div class="card">
        <h2>Items per category</h2>
        <?= bar_list($categoryRows) ?>
    </div>

    <div class="card">
        <h2>Items per type</h2>
        <?= bar_list($typeRows) ?>
    </div>

    <div class="card">
        <h2>Recently edited</h2>
        <?php if (!$updated): ?>
            <p class="muted">No edits yet.</p>
        <?php else: ?>
            <ul class="item-list">
                <?php foreach ($updated as $it): ?>
                    <li>
                        <a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= isset($thumbs[$it['id']]) ? image_tag($thumbs[$it['id']]) : ($productThumbs[$it['id']] ?? '<span class="item-thumb item-thumb-empty"></span>') ?></a>
                        <div class="item-list-main">
                            <a class="strong" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a>
                            <div class="muted small"><?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?></div>
                        </div>
                        <span class="muted small nowrap"><?= h(substr((string)$it['updated_at'], 0, 16)) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<?php if ($topTags): ?>
    <div class="card">
        <h2>Popular tags</h2>
        <div class="tag-cloud">
            <?php foreach ($topTags as $name => $n): ?>
                <a class="tag tag-label" href="<?= h(url('items', [], ['tag' => $name])) ?>">#<?= h($name) ?> <span class="tag-n"><?= (int)$n ?></span></a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
<?php layout_footer();
