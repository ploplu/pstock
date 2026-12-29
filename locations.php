<?php
require __DIR__ . '/lib/bootstrap.php';

$all = locations_all();
$children = locations_children();
// a location with "content in description" counts as 1 item (lib/helpers.php location_item_counts())
$direct = location_item_counts(q('SELECT location_id, COUNT(*) FROM items i WHERE location_id IS NOT NULL AND ' . collection_scope_sql() . ' GROUP BY location_id')->fetchAll(PDO::FETCH_KEY_PAIR));

$totalCount = function (int $id) use ($direct): int {
    $n = 0;
    foreach (location_descendants($id) as $d) {
        $n += (int)($direct[$d] ?? 0);
    }
    return $n;
};

/** $onlyFilled: skip locations without items (counting their sub-locations, so a parent of a filled location stays). */
/**
 * The location tree. A location with sub-locations can be folded (<details>); the first locations_expand_levels()
 * levels start open (Admin → Site). $depth = level of the locations of $parent (1 = the first level shown).
 */
function render_tree(array $children, int $parent, callable $totalCount, bool $onlyFilled = false, int $depth = 1): string
{
    if (empty($children[$parent])) {
        return '';
    }
    $out = '';
    foreach ($children[$parent] as $loc) {
        $id = (int)$loc['id'];
        if ($onlyFilled && $totalCount($id) === 0) {
            continue;
        }
        $label = '<a href="' . url('locations', ['id' => $id]) . '"><span class="loc-icon">' . h(location_icon($loc)) . '</span> ' . h($loc['name']) . '</a>'
            . ' <span class="muted small">' . $totalCount($id) . ' items</span>';
        $sub = render_tree($children, $id, $totalCount, $onlyFilled, $depth + 1);
        $out .= $sub === ''
            ? '<li class="tree-leaf">' . $label . '</li>'
            : '<li><details class="tree-node" data-loc="' . $id . '"' . ($depth < locations_expand_levels() ? ' open' : '') . '><summary>' . $label . '</summary>' . $sub . '</details></li>';
    }
    return $out !== '' ? '<ul class="tree">' . $out . '</ul>' : '';
}

/**
 * Expand / collapse all folded locations of the tree in the card. Each location's open / folded state is remembered
 * in this browser (localStorage "polstock-tree": location id => 1 open / 0 folded) and wins over the default levels.
 */
function tree_buttons(): string
{
    return '<div class="tree-tools"><button type="button" class="btn btn-sm btn-ghost" data-tree="open">Expand all</button>'
        . '<button type="button" class="btn btn-sm btn-ghost" data-tree="close">Collapse all</button></div>'
        . <<<'JS'
<script>
document.addEventListener('DOMContentLoaded', function () {
    const KEY = 'polstock-tree';
    let state = {};
    try { state = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { state = {}; }
    const save = () => { try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) { /* private mode: not remembered */ } };
    const nodes = document.querySelectorAll('details.tree-node[data-loc]');
    nodes.forEach(d => {
        if (d.dataset.loc in state) d.open = state[d.dataset.loc] === 1;
        d.addEventListener('toggle', () => { state[d.dataset.loc] = d.open ? 1 : 0; save(); });
    });
    document.querySelectorAll('[data-tree]').forEach(b => b.addEventListener('click', () => {
        b.closest('.card').querySelectorAll('details.tree-node[data-loc]').forEach(d => { d.open = b.dataset.tree === 'open'; state[d.dataset.loc] = d.open ? 1 : 0; });
        save();
    }));
});
</script>
JS;
}

$id = (int)($_GET['id'] ?? 0);

if (!$id) {
    // By default only locations with items (in the active collection); ?all=1 / ?all=0 switches, remembered in the session
    if (isset($_GET['all'])) {
        $_SESSION['locations_all'] = $_GET['all'] === '1';
    }
    $showAll = !empty($_SESSION['locations_all']);
    $empty = count(array_filter(array_keys($all), fn($lid) => $totalCount((int)$lid) === 0));
    layout_header('Locations', 'locations');
    ?>
    <div class="page-head">
        <div>
            <h1>Locations</h1>
            <?php if ($all && !$showAll && $empty): ?><p class="muted small"><?= $empty ?> location(s) without items are hidden.</p><?php endif; ?>
        </div>
        <div class="actions">
            <?php if ($empty): ?>
                <a class="btn" href="<?= h(url('locations', [], ['all' => $showAll ? '0' : '1'])) ?>"><?= $showAll ? 'Only locations with items' : 'Show all locations' ?></a>
            <?php endif; ?>
        </div>
    </div>
    <div class="card">
        <?php if (!$all): ?>
            <p class="muted">No locations yet. Create them in the <a href="<?= ROOT ?>admin/locations">admin area</a>.</p>
        <?php else: ?>
            <?php $tree = render_tree($children, 0, $totalCount, !$showAll); ?>
            <?= $tree !== '' ? (str_contains($tree, 'tree-node') ? tree_buttons() : '') . $tree : '<p class="muted">No location has items yet. <a href="' . h(url('locations', [], ['all' => '1'])) . '">Show all locations</a></p>' ?>
        <?php endif; ?>
    </div>
    <?php
    layout_footer();
    exit;
}

$loc = $all[$id] ?? null;
if (!$loc) {
    not_found('This location does not exist.');
}

// "Scan items to move here" (assets/scan-pick.js): one scanned item label per request, answered as JSON.
// code = item code (SL:ITE:<code>, /item/CODE, product barcode), item = item id (old /item/<id> links).
// Like "Move here" on the barcode page: the item and its sub-items move; a sub-item leaves its parent.
if (is_post() && ($_POST['action'] ?? '') === 'scan_move') {
    header('Content-Type: application/json');
    $code = trim((string)($_POST['code'] ?? ''));
    $it = $code !== '' ? item_by_code($code) : (q('SELECT * FROM items WHERE id = ?', [(int)($_POST['item'] ?? 0)])->fetch() ?: null);
    $answer = function (bool $ok, string $msg, ?array $it = null, bool $moved = false): never {
        echo json_encode(['ok' => $ok, 'moved' => $moved, 'message' => $msg, 'name' => $it['name'] ?? null], JSON_UNESCAPED_UNICODE);
        exit;
    };
    if (!$it || !can_view_collection(item_collection_id($it))) {
        $answer(false, 'No item ' . ($code !== '' ? '“' . $code . '”' : 'with this label') . '.');
    }
    if (!can_edit_collection(item_collection_id($it))) {
        $answer(false, '“' . $it['name'] . '” is in a collection you can only view.', $it);
    }
    if (!location_takes_items($id)) {
        $answer(false, location_no_items_message($id), $it);
    }
    if ((int)$it['location_id'] === $id && $it['parent_id'] === null) {
        if ($it['missing_since'] !== null) { // scanned where it belongs: found again
            $before = item_snapshot((int)$it['id']);
            q('UPDATE items SET missing_since = NULL, missing_by = NULL WHERE id = ?', [(int)$it['id']]);
            audit_item_update((int)$it['id'], $before);
            $answer(true, '“' . $it['name'] . '” is here — no longer missing.', $it);
        }
        $answer(true, '“' . $it['name'] . '” is already here.', $it);
    }
    $before = item_snapshot((int)$it['id']);
    $from = $it['location_id'] !== null ? location_path_text((int)$it['location_id']) : '';
    q("UPDATE items SET location_id = ?, parent_id = NULL, missing_since = NULL, missing_by = NULL, updated_at = datetime('now', 'localtime') WHERE id = ?", [$id, (int)$it['id']]);
    audit_item_update((int)$it['id'], $before);
    item_sync_locations((int)$it['id']);
    $answer(true, '“' . $it['name'] . '” moved here' . ($from !== '' ? ' (was in ' . $from . ')' : '') . '.', $it, true);
}

// Floor plan of this location (lib/plans.php): upload / remove the image, save the pins — administrators only
if (is_post() && is_admin() && (PLAN_LOCATION_TYPE === null || $loc['type'] === PLAN_LOCATION_TYPE) && in_array($_POST['action'] ?? '', ['plan_upload', 'plan_delete', 'plan_pins'], true)) {
    $back = url('locations', ['id' => $id]) . '#plan';
    if ($_POST['action'] === 'plan_upload') {
        $had = plan_get($id) !== null;
        $err = plan_upload($id, $_FILES['plan_image'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
        if ($err) {
            flash($err, 'error');
        } else {
            audit('update', 'location', $id, $loc['name'], ['Floor plan' => [$had ? 'image' : '', $had ? 'new image' : 'image']]);
            flash($had ? 'Plan image replaced; the pins stay where they were.' : 'Plan uploaded. Now place the sub-locations on it: Edit pins.');
        }
    } elseif ($_POST['action'] === 'plan_delete') {
        plan_delete($id);
        audit('update', 'location', $id, $loc['name'], ['Floor plan' => ['image', '']]);
        flash('Floor plan removed.');
    } elseif (plan_get($id)) {
        $pins = json_decode((string)($_POST['pins'] ?? '[]'), true);
        $n = plan_save_pins($id, is_array($pins) ? $pins : []);
        audit('update', 'location', $id, $loc['name'], ['Floor plan' => ['', "$n pin(s) placed"]]);
        flash("Plan saved with $n pin(s).");
    }
    redirect($back);
}

// Favourite (any user); person in charge of this location and its sub-locations (administrators, lib/people.php)
if (is_post() && ($_POST['action'] ?? '') === 'fav_toggle') {
    flash(fav_toggle('location', $id) ? t('Added to your favourites: it is shown on the dashboard.') : t('Removed from your favourites.'));
    redirect(url('locations', ['id' => $id]));
}
if (is_post() && is_admin() && ($_POST['action'] ?? '') === 'charge_set') {
    $uid = (int)($_POST['owner_id'] ?? 0);
    if ($uid && !isset(people_all()[$uid])) {
        $uid = 0;
    }
    $old = !empty($loc['owner_id']) ? (string)(people_all()[(int)$loc['owner_id']]['name'] ?? '') : '';
    q('UPDATE locations SET owner_id = ? WHERE id = ?', [$uid ?: null, $id]);
    audit('update', 'location', $id, $loc['name'], ['In charge' => [$old, $uid ? people_all()[$uid]['name'] : '']]);
    flash($uid ? t('{name} is now in charge of this location.', ['name' => people_all()[$uid]['name']]) : t('The location has no own person in charge now.'));
    redirect(url('locations', ['id' => $id]));
}

$items = q('SELECT i.*, t.name AS category_name, c.name AS collection_name FROM items i
            LEFT JOIN item_categories t ON t.id = i.category_id LEFT JOIN collections c ON c.id = i.collection_id
            WHERE i.location_id = ? AND ' . collection_scope_sql() . ' ORDER BY i.name COLLATE NOCASE', [$id])->fetchAll();
$items = items_nest($items); // sub-items right below their parent, indented
$total = $totalCount($id);
$thumbs = item_first_images(array_column($items, 'id'));
$family = item_family_info($items); // "part of" / sub-item hints
$photos = location_images($id);
$described = !location_takes_items($id); // "content in description": no items here, the description says what is in it

// the header's "+ New item" adds the item to this location, like "+ Add item here"
if (!$described) {
    $GLOBALS['new_item_query'] = ['location' => $id];
}
layout_header($loc['name'], 'locations', array_map(fn($pid) => $all[$pid]['name'], array_slice(location_path_ids($id), 0, -1)));
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= ROOT ?>locations">Locations</a> › <?= location_path($id) ?></p>
        <h1><span class="loc-icon"><?= h(location_icon($loc)) ?></span> <?= h($loc['name']) ?></h1>
        <?php if ($loc['description'] && !$described): ?><p class="muted"><?= nl2br(h($loc['description'])) ?></p><?php endif; ?>
    </div>
    <div class="actions">
        <?= fav_button('location', $id) ?>
        <?php if (is_admin()): ?><a class="btn" href="<?= h(url('admin/locations', ['edit' => $id])) ?>" data-shortcut="e">Edit location</a><?php endif; ?>
        <a class="btn" href="<?= h(url('labels', ['kind' => 'locations', 'id' => $id])) ?>">QR label</a>
        <a class="btn" href="<?= h(url('sheet', ['id' => $id])) ?>" title="Printable list of what is in here, with the QR code">🖨 Contents sheet</a>
        <?php if (can_edit_anything() && !$described): ?>
            <button type="button" class="btn" data-scan-move="<?= h(url('locations', ['id' => $id])) ?>" data-csrf="<?= h(csrf_token()) ?>"
                    data-jsqr="<?= h(ROOT) ?>assets/vendor/jsQR.min.js" data-title="Scan items to move into <?= h($loc['name']) ?>">📷 Scan items to move here</button>
        <?php endif; ?>
        <?php if (new_item_collection()[0] && !$described): ?><a class="btn btn-primary" href="<?= h(url('item_edit', ['location' => $id])) ?>">+ Add item here</a><?php endif; ?>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <h2>Sub-locations</h2>
        <?php if (empty($children[$id])): ?>
            <p class="muted">None.</p>
        <?php else: ?>
            <?php $tree = render_tree($children, $id, $totalCount); ?>
            <?= (str_contains($tree, 'tree-node') ? tree_buttons() : '') . $tree ?>
        <?php endif; ?>
    </div>
    <div class="card">
        <h2>Summary</h2>
        <dl class="props">
            <dt>Items directly here</dt>
            <dd><?= $described ? '1 <span class="muted small">(' . h(t('content in description')) . ')</span>' : count($items) ?></dd>
            <dt>Items incl. sub-locations</dt>
            <dd><?= $total ?> <?php if ($total): ?>· <a href="<?= h(url('items', [], ['location' => $id])) ?>">view all</a><?php endif; ?></dd>
            <?php $charge = location_charge($id); ?>
            <dt>In charge</dt>
            <dd><?= $charge['user_id'] !== null ? h(people_all()[$charge['user_id']]['name'])
                    . ($charge['from'] !== $id ? ' <span class="muted small">' . h(t('from')) . ' <a href="' . h(url('locations', ['id' => $charge['from']])) . '">' . h($all[$charge['from']]['name'] ?? '?') . '</a></span>' : '')
                    : '<span class="muted">—</span>' ?>
                <?php if (is_admin()): ?>
                    <details class="charge-edit"><summary class="small">Change</summary>
                        <form method="post" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="charge_set">
                            <?= charge_select('owner_id', !empty($loc['owner_id']) ? (int)$loc['owner_id'] : null, null, t('Same as the location above')) ?>
                            <button class="btn btn-sm" type="submit">Save</button>
                        </form>
                        <p class="muted small">Also for the sub-locations and the items in them (unless they have their own). Gets their date alerts and maintenance reminders by mail.</p>
                    </details>
                <?php endif; ?></dd>
        </dl>
        <div class="qr-card">
            <?= qr_tag(location_qr($id)) ?>
            <p class="muted small">Scan<?= label_qr_mode('locations') === 'code' ? ' with the PolStock scanner (<code>' . h(location_qr_code($id)) . '</code>)' : '' ?> to open this location.<br>
                <a href="<?= h(url('labels', ['kind' => 'locations', 'loc' => $id])) ?>">Print labels for sub-locations</a> ·
                <a href="<?= h(url('labels', ['kind' => 'items', 'loc' => $id])) ?>">Print item labels</a></p>
        </div>
    </div>
</div>

<?php
// Floor plans (lib/plans.php): this location's own plan, and where it is on a plan further up
$planType = PLAN_LOCATION_TYPE === null || $loc['type'] === PLAN_LOCATION_TYPE; // floor plans only on floors (lib/plans.php)
$plan = $planType ? plan_get($id) : null;
$where = plan_where($id);
if ($planType && ($plan || is_admin())):
    $candidates = [];
    foreach (location_descendants($id) as $d) {
        if ($d !== $id) {
            $candidates[] = ['id' => $d, 'label' => location_icon($all[$d]) . ' ' . substr(location_path_text($d), strlen(location_path_text($id)) + strlen(' › '))];
        }
    }
    ?>
    <?php // collapsed by default, so the items below stay in view; opened after saving (#plan in the address) ?>
    <details class="card plan-card" id="plan">
        <summary class="plan-summary"><h2>Floor plan</h2>
            <span class="muted small"><?= $plan ? h(t('{n} pin(s)', ['n' => count(plan_pins($id))])) : h(t('none yet')) ?></span></summary>
        <?php if (is_admin() && $plan): ?>
            <div class="plan-actions">
                <button type="button" class="btn btn-sm" id="plan-edit-btn">Edit pins</button>
                <form method="post" class="inline" data-confirm="Delete the floor plan and its pins?">
                    <?= csrf_field() ?><input type="hidden" name="action" value="plan_delete">
                    <button class="btn-link plan-delete" type="submit">Delete floor plan</button>
                </form>
            </div>
        <?php endif; ?>
        <?php if ($plan): ?>
            <?php if (is_admin()): $pinned = array_flip(array_column(plan_pins($id), 'location_id')); ?>
                <div class="plan-editor" id="plan-editor" hidden>
                    <p class="plan-help"><strong>1.</strong> Pick a location below &nbsp; <strong>2.</strong> Click on the plan where it is
                        &nbsp; <strong>3.</strong> Save. Drag a pin to move it.</p>
                    <?php if (!$candidates): ?>
                        <p class="alert alert-warning small">This location has no sub-locations to place. Create them in Admin → Locations first.</p>
                    <?php endif; ?>
                    <div class="plan-chips" role="listbox" aria-label="Location to place">
                        <?php foreach ($candidates as $c): [$cIcon, $cName] = array_pad(explode(' ', $c['label'], 2), 2, ''); ?>
                            <button type="button" class="plan-chip<?= isset($pinned[$c['id']]) ? ' placed' : '' ?>" data-location="<?= (int)$c['id'] ?>" role="option"
                                    data-icon="<?= h($cIcon) ?>" data-name="<?= h(preg_replace('/^.* › /', '', $cName)) ?>">
                                <span aria-hidden="true"><?= h($cIcon) ?></span> <?= h($cName) ?><span class="plan-chip-state"></span></button>
                        <?php endforeach; ?>
                    </div>
                    <form method="post" id="plan-save-form" class="plan-editor-actions">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="plan_pins">
                        <input type="hidden" name="pins" id="plan-pins-json">
                        <button class="btn btn-primary btn-sm" type="submit">Save pins</button>
                        <button class="btn btn-ghost btn-sm" type="button" id="plan-remove" disabled>Remove pin of the selected location</button>
                        <button class="btn btn-ghost btn-sm" type="button" id="plan-cancel">Cancel</button>
                        <span class="muted small" id="plan-status" aria-live="polite"></span>
                    </form>
                </div>
            <?php endif; ?>
            <?= plan_html($plan) ?>
        <?php elseif (is_admin()): ?>
            <p class="muted small">Upload a picture of this <?= h(mb_strtolower(location_type_name($loc['type']))) ?> (a floor plan, a sketch or a photo)
                and place its sub-locations on it. Everyone then sees where things are, and each sub-location shows its spot.</p>
        <?php endif; ?>
        <?php if (is_admin() && !$plan): // with a plan: only "Delete floor plan" above; upload a new one after deleting ?>
            <form method="post" enctype="multipart/form-data" class="inline-form plan-upload">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="plan_upload">
                <input type="file" name="plan_image" accept="image/*" required aria-label="Plan image">
                <button class="btn btn-sm" type="submit">Upload</button>
            </form>
        <?php endif; ?>
    </details>
<?php endif; ?>
<?php if ($where): ?>
    <details class="card plan-card" id="plan-where">
        <summary class="plan-summary"><h2>Where is it?</h2>
            <span class="muted small">On the plan of <?= h($all[(int)$where['plan']['location_id']]['name'] ?? '') ?></span></summary>
        <p class="muted small">On the plan of <a href="<?= h(url('locations', ['id' => (int)$where['plan']['location_id']])) ?>"><?= h(location_path_text((int)$where['plan']['location_id'])) ?></a><?= $where['pin'] !== $id ? ' (inside ' . h($all[$where['pin']]['name']) . ')' : '' ?>.</p>
        <?= plan_html($where['plan'], $where['pin']) ?>
    </details>
<?php endif; ?>
<?php if ($plan || $where): ?>
    <script>
    // open the plan when the address points to it (after saving pins or uploading: …#plan)
    (function () { const d = location.hash && document.getElementById(location.hash.slice(1)); if (d && d.tagName === 'DETAILS') d.open = true; })();
    </script>
<?php endif; ?>
<?php if ($plan && is_admin()): ?><script src="<?= ROOT ?>assets/plan.js?v=<?= (int)@filemtime(__DIR__ . '/assets/plan.js') ?>"></script><?php endif; ?>

<?= photo_gallery($photos) ?>

<div class="card table-wrap">
    <h2><?= $described ? 'Content of' : 'Items in' ?> <?= h($loc['name']) ?></h2>
    <?php if ($described): ?>
        <p><?= $loc['description'] !== null && $loc['description'] !== '' ? nl2br(h($loc['description'])) : '<span class="muted">—</span>' ?></p>
        <p class="muted small">The content of this location is in its description: no items can be added here.</p>
    <?php elseif (!$items): ?>
        <p class="muted">No items stored directly in this location.</p>
    <?php else: ?>
        <?php // brand and type only while they are shown for the kind of at least one listed item (Admin → Item fields)
        $kinds = array_unique(array_map('item_kind', $items));
        $col = array_filter(['brand' => 0, 'type' => 0], fn($v, $k) => (bool)array_filter($kinds, fn($kind) => !item_field_hidden($k, $kind)), ARRAY_FILTER_USE_BOTH); ?>
        <table class="table">
            <thead><tr><th>Name</th><?php if (isset($col['brand'])): ?><th>Brand</th><?php endif; ?><?php if (isset($col['type'])): ?><th>Type</th><?php endif; ?><th>Category</th><?php if (!active_collection_id()): ?><th>Collection</th><?php endif; ?><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr<?= $it['active'] ? '' : ' class="is-inactive"' ?>>
                    <td class="name-cell"<?= nest_indent_attr($it) ?>>
                        <?= nest_marker($it) ?>
                        <a class="thumb-link" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= isset($thumbs[$it['id']]) ? image_tag($thumbs[$it['id']]) : '<span class="item-thumb item-thumb-empty"></span>' ?></a>
                        <div><a class="strong" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a><?= item_nested_family_hint($it, $family) ?></div></td>
                    <?php if (isset($col['brand'])): ?><td><?= h($it['brand']) ?></td><?php endif; ?>
                    <?php if (isset($col['type'])): ?><td><?= h((string)$it['type']) ?></td><?php endif; ?>
                    <td><?= $it['category_name'] ? '<span class="tag">' . h($it['category_name']) . '</span>' : '' ?></td>
                    <?php if (!active_collection_id()): ?><td><?= $it['collection_name'] ? '<span class="tag tag-col">' . h($it['collection_name']) . '</span>' : '' ?></td><?php endif; ?>
                    <td><?= $it['active'] ? 'Active' : '<span class="badge badge-inactive">Inactive</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<script src="<?= ROOT ?>assets/scan-pick.js?v=<?= (int)@filemtime(__DIR__ . '/assets/scan-pick.js') ?>"></script>
<?php layout_footer();
