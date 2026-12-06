<?php
// Shared list (/share?t=<token>): a read-only page of a packing list or a saved filter, for people without an account
// ("what to bring"). Shows the items' names, brand / model, category and quantity — no locations, photos or other data.
// A saved filter shows what its owner may see. The packing list or the saved filter creates or removes the link.
const PUBLIC_PAGE = true;
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/packing.php';

$token = (string)($_GET['t'] ?? '');
$ok = preg_match('/^[a-f0-9]{32}$/', $token) === 1;
$list = $ok ? q('SELECT * FROM packing_lists WHERE share_token = ?', [$token])->fetch() : false;
$filter = !$list && $ok ? q('SELECT * FROM saved_filters WHERE share_token = ?', [$token])->fetch() : false;
header('X-Robots-Tag: noindex, nofollow');
if (!$list && !$filter) {
    http_response_code(404);
    layout_header(t('Not found'));
    echo '<div class="card empty"><h1>' . h(t('Not found')) . '</h1><p class="muted">' . h(t('This shared list does not exist (any more).')) . '</p></div>';
    layout_footer();
    exit;
}

if ($list) {
    $title = $list['name'];
    $items = q('SELECT i.*, x.packed, t.name AS category_name FROM packing_list_items x JOIN items i ON i.id = x.item_id
                LEFT JOIN item_categories t ON t.id = i.category_id WHERE x.list_id = ? AND i.retired_on IS NULL
                ORDER BY x.sort_order, i.name COLLATE NOCASE', [(int)$list['id']])->fetchAll();
    $note = (string)$list['note'];
} else {
    // what the filter's owner may see
    $owner = q('SELECT * FROM users WHERE id = ?', [(int)$filter['user_id']])->fetch();
    parse_str((string)$filter['query'], $get);
    if (($get['charge'] ?? '') === 'me') {
        $get['charge'] = (string)(int)$filter['user_id'];
    }
    $f = item_filter_input($get);
    $withRetired = in_array($f['status'], ['retired', 'all'], true);
    if ($owner && $owner['is_admin']) {
        $scope = $withRetired ? '1' : 'i.retired_on IS NULL';
    } else {
        $ids = array_map('intval', q('SELECT collection_id FROM user_collections WHERE user_id = ?', [(int)$filter['user_id']])->fetchAll(PDO::FETCH_COLUMN));
        $scope = $ids ? 'i.collection_id IN (' . implode(',', $ids) . ')' . ($withRetired ? '' : ' AND i.retired_on IS NULL') : '0';
    }
    [$where, $params] = item_filter_sql($f, $scope);
    $items = q("SELECT i.*, t.name AS category_name FROM items i LEFT JOIN item_categories t ON t.id = i.category_id $where
                ORDER BY i.name COLLATE NOCASE LIMIT 1000", $params)->fetchAll();
    $title = $filter['name'];
    $note = '';
}

layout_header($title);
?>
<div class="guest-page shared-list">
    <h1><?= h($title) ?> <span class="count"><?= count($items) ?></span></h1>
    <?php if ($note !== ''): ?><p class="muted"><?= nl2br(h($note)) ?></p><?php endif; ?>
    <div class="card table-wrap">
        <?php if (!$items): ?>
            <p class="muted">Nothing here.</p>
        <?php else: ?>
            <table class="table packing-table">
                <thead><tr><?php if ($list): ?><th class="packing-check"><span class="sr-only">Packed</span></th><?php endif; ?><th>Item</th><th>Category</th><th>Qty</th></tr></thead>
                <tbody>
                <?php foreach ($items as $it): ?>
                    <tr class="<?= !empty($it['packed']) ? 'is-packed' : '' ?>">
                        <?php if ($list): ?><td class="packing-check"><?= $it['packed'] ? '☑' : '☐' ?></td><?php endif; ?>
                        <td><strong><?= h($it['name']) ?></strong><?php if (trim($it['brand'] . ' ' . $it['model']) !== ''): ?> <span class="muted small"><?= h(trim($it['brand'] . ' ' . $it['model'])) ?></span><?php endif; ?></td>
                        <td class="muted small"><?= h((string)$it['category_name']) ?></td>
                        <td class="nowrap"><?= h(fmt_quantity_unit($it['quantity'], $it['unit'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <p class="muted small"><?= h(app_icon() . ' ' . cfg('app_name')) ?> · <button class="btn-link" type="button" onclick="window.print()">🖨 Print</button></p>
</div>
<?php layout_footer();
