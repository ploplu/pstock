<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Data check: incomplete or odd records, each with links to fix them. Retired items are left out.

const HEALTH_SHOW = 25; // rows listed per check

$live = 'i.retired_on IS NULL';
$itemRows = fn(string $where, array $params = []) => q("SELECT i.id, i.name, i.code, i.location_id FROM items i WHERE $live AND ($where)
                                                        ORDER BY i.name COLLATE NOCASE LIMIT " . HEALTH_SHOW, $params)->fetchAll();
$itemCount = fn(string $where, array $params = []) => (int)q("SELECT COUNT(*) FROM items i WHERE $live AND ($where)", $params)->fetchColumn();

$checks = [];
$add = function (string $key, string $title, string $hint, int $count, array $rows, ?string $all = null, string $kind = 'item') use (&$checks) {
    $checks[$key] = compact('title', 'hint', 'count', 'rows', 'all', 'kind');
};

$w = 'i.location_id IS NULL';
$add('no-location', 'Items without a location', 'They cannot be found on the shelf: edit them and choose a location.', $itemCount($w), $itemRows($w));

$w = 'i.category_id IS NULL';
$add('no-category', 'Items without a category', 'Without a category they get no category fields, defaults or tasks.', $itemCount($w), $itemRows($w),
    url('items', [], ['category' => 'none']));

$w = 'NOT EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)';
$add('no-photo', 'Items without a photo', 'A photo makes an item easy to recognise.', $itemCount($w), $itemRows($w), url('items', [], ['photo' => 'no']));

$w = 'i.collection_id IS NULL';
$add('no-collection', 'Items without a collection', 'Only administrators see them. Move them into a collection (Admin → Collections).', $itemCount($w), $itemRows($w));

// mandatory custom fields that apply to the item but have no value
$req = "EXISTS (SELECT 1 FROM custom_fields f WHERE f.required = 1 AND " . custom_field_applies_sql('f', 'i') . "
               AND NOT EXISTS (SELECT 1 FROM item_field_values v WHERE v.item_id = i.id AND v.field_id = f.id AND trim(COALESCE(v.value, '')) <> ''))";
$reqRows = $itemRows($req);
foreach ($reqRows as &$r) {
    $r['note'] = implode(', ', q("SELECT f.name FROM custom_fields f JOIN items i ON i.id = ? WHERE f.required = 1 AND " . custom_field_applies_sql('f', 'i') . "
                                  AND NOT EXISTS (SELECT 1 FROM item_field_values v WHERE v.item_id = i.id AND v.field_id = f.id AND trim(COALESCE(v.value, '')) <> '')
                                  ORDER BY f.sort_order, f.name", [(int)$r['id']])->fetchAll(PDO::FETCH_COLUMN));
}
unset($r);
$add('required-empty', 'Mandatory fields left empty', 'These fields are marked “required” but have no value (e.g. from an import or set before the field became required).',
    $itemCount($req), $reqRows);

// values of date fields that are not real dates (from imports)
$invalid = array_values(array_filter(date_alerts_list($live), fn($a) => $a['state'] === 'invalid'));
$add('invalid-dates', 'Invalid dates', 'Values of date fields that are not real dates. Active items only.', count($invalid),
    array_map(fn($a) => ['id' => $a['item_id'], 'name' => $a['name'], 'code' => $a['code'], 'location_id' => $a['location_id'],
                         'note' => $a['field_name'] . ': “' . $a['value'] . '”'], array_slice($invalid, 0, HEALTH_SHOW)));

// locations with no item in them or below (any collection)
$direct = location_item_counts(q("SELECT location_id, COUNT(*) FROM items i WHERE $live AND location_id IS NOT NULL GROUP BY location_id")->fetchAll(PDO::FETCH_KEY_PAIR)); // "content in description" = 1 item
$emptyLocs = [];
$hasChildren = array_flip(array_filter(array_map(fn($l) => $l['parent_id'], locations_all())));
foreach (locations_all() as $lid => $l) {
    if (isset($hasChildren[$lid])) {
        continue; // only the innermost places; a parent is empty only if all its children are
    }
    $n = 0;
    foreach (location_descendants((int)$lid) as $d) {
        $n += (int)($direct[$d] ?? 0);
    }
    if ($n === 0) {
        $emptyLocs[] = ['id' => (int)$lid, 'name' => $l['name']];
    }
}
$add('empty-locations', 'Locations without items', 'Locations without sub-locations that hold nothing. Fine for new places; old ones can be deleted.',
    count($emptyLocs), array_slice($emptyLocs, 0, HEALTH_SHOW), url('locations', [], ['all' => '1']), 'location');

$dups = address_duplicates_all();
$add('duplicates', 'Duplicate IP / MAC addresses', 'The same address on more than one item; usually a copy mistake.', count($dups),
    array_map(fn($g) => ['id' => (int)$g['items'][0]['id'], 'name' => $g['kind'] . ' ' . $g['value'],
                         'note' => implode(', ', array_column($g['items'], 'name'))], array_slice($dups, 0, HEALTH_SHOW)), url('admin/') . '#duplicate-addresses');

// people who should get mails but cannot
$noMail = q("SELECT u.id, COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS name,
                    (SELECT COUNT(*) FROM items i WHERE i.owner_id = u.id) + (SELECT COUNT(*) FROM locations l WHERE l.owner_id = u.id) AS charge,
                    (SELECT COUNT(*) FROM location_alert_recipients r WHERE r.user_id = u.id) AS recipient, u.weekly_digest
             FROM users u WHERE trim(COALESCE(u.email, '')) = '' ORDER BY name COLLATE NOCASE")->fetchAll();
$add('no-email', 'Users without an e-mail address', 'They get no date alerts, reminders or weekly summaries, even when they are in charge or a recipient.',
    count($noMail), array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name'],
        'note' => implode(', ', array_filter([$u['charge'] ? 'in charge of ' . $u['charge'] . ' item(s) / location(s)' : '',
                                               $u['recipient'] ? 'date-alert recipient' : '', $u['weekly_digest'] ? 'weekly summary on' : '']))], $noMail),
    url('admin/users'), 'user');

$problems = count(array_filter($checks, fn($c) => $c['count'] > 0));
layout_header('Data check', 'admin-health');
?>
<div class="page-head">
    <div>
        <h1>Data check</h1>
        <p class="muted"><?= $problems ? $problems . ' of ' . count($checks) . ' checks found something.' : 'Everything looks fine.' ?> Retired items are not checked.</p>
    </div>
</div>

<div class="health-summary">
    <?php foreach ($checks as $key => $c): ?>
        <a class="health-pill<?= $c['count'] ? ' has-issues' : '' ?>" href="#<?= h($key) ?>"><?= $c['count'] ? '⚠' : '✓' ?> <?= h($c['title']) ?> <span class="count"><?= $c['count'] ?></span></a>
    <?php endforeach; ?>
</div>

<?php foreach ($checks as $key => $c): if (!$c['count']) continue; ?>
    <div class="card" id="<?= h($key) ?>">
        <div class="card-head"><h2><?= h($c['title']) ?> <span class="count"><?= $c['count'] ?></span></h2>
            <?php if ($c['all']): ?><a class="small" href="<?= h($c['all']) ?>">Show them all →</a><?php endif; ?></div>
        <p class="muted small"><?= h($c['hint']) ?></p>
        <ul class="health-list">
            <?php foreach ($c['rows'] as $r): ?>
                <li>
                    <?php if ($c['kind'] === 'item'): ?>
                        <a href="<?= h(url('item', ['id' => (int)$r['id']])) ?>"><?= h($r['name']) ?></a>
                        <?php if (!empty($r['code'])): ?><code class="code code-sm"><?= h($r['code']) ?></code><?php endif; ?>
                        <?php if ($key === 'duplicates'): ?><span class="muted small"><?= h($r['note']) ?></span>
                        <?php else: ?>
                            <?php if (!empty($r['note'])): ?><span class="muted small">— <?= h($r['note']) ?></span><?php endif; ?>
                            <a class="small" href="<?= h(url('item_edit', ['id' => (int)$r['id']])) ?>">Edit</a>
                        <?php endif; ?>
                    <?php elseif ($c['kind'] === 'location'): ?>
                        <a href="<?= h(url('locations', ['id' => $r['id']])) ?>"><?= h(location_path_text($r['id'])) ?></a>
                        <a class="small" href="<?= h(url('admin/locations', ['edit' => $r['id']])) ?>">Edit</a>
                    <?php else: ?>
                        <a href="<?= h(url('admin/users', ['edit' => $r['id']])) ?>"><?= h($r['name']) ?></a>
                        <?php if ($r['note'] !== ''): ?><span class="muted small">— <?= h($r['note']) ?></span><?php endif; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($c['count'] > count($c['rows'])): ?><p class="muted small"><?= $c['count'] - count($c['rows']) ?> more<?= $c['all'] ? ' — <a href="' . h($c['all']) . '">show them all</a>' : '' ?>.</p><?php endif; ?>
    </div>
<?php endforeach; ?>
<?php layout_footer();
