<?php
require __DIR__ . '/lib/bootstrap.php';

// Item sheet (/item_sheet/<item id>): one item on an A4 page to print or save as PDF — for insurance, a warranty claim
// or when selling it: photos, all fields, journal, maintenance with costs, loans. Same look as the contents sheet (sheet.php).

$id = (int)($_GET['id'] ?? 0);
$item = q('SELECT i.*, t.name AS category_name, c.name AS collection_name, p.name AS parent_name FROM items i
           LEFT JOIN item_categories t ON t.id = i.category_id LEFT JOIN collections c ON c.id = i.collection_id
           LEFT JOIN items p ON p.id = i.parent_id WHERE i.id = ?', [$id])->fetch();
if (!$item) {
    not_found('This item does not exist.');
}
if (!can_view_collection(item_collection_id($item))) {
    forbidden('This item belongs to a collection you have no access to.');
}
$parts = ['photos', 'journal', 'maintenance', 'loans'];
$show = isset($_GET['show']) ? array_values(array_intersect($parts, (array)$_GET['show'])) : $parts;
$on = fn(string $p) => in_array($p, $show, true);

$categoryId = $item['category_id'] !== null ? (int)$item['category_id'] : null;
$fields = custom_fields_for_item($categoryId, item_collection_id($item));
$values = q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
$images = $on('photos') ? array_slice(item_images($id), 0, 4) : [];
$journal = $on('journal') ? journal_entries($id) : [];
$tasks = $on('maintenance') ? maint_tasks($id) : [];
$costs = maint_costs($id);
$loans = $on('loans') ? loans_of_item($id) : [];
$tags = item_tags($id);

// rows of the details table: label => plain text (empty values left out)
$details = [
    'Brand' => (string)$item['brand'], 'Model' => (string)$item['model'], 'Type' => (string)$item['type'],
    'Category' => (string)$item['category_name'],
    'Location' => location_path_text($item['location_id'] !== null ? (int)$item['location_id'] : null),
    'Part of' => (string)$item['parent_name'],
    'Quantity' => $item['quantity'] !== null ? fmt_quantity_unit($item['quantity'], $item['unit']) : '',
    'Purchase date' => (string)$item['buy_date'], 'Purchased from' => (string)$item['purchase_from'],
    'Purchase price' => $item['purchase_price'] !== null ? format_money((string)$item['purchase_price']) : '',
    'Best before' => (string)$item['best_before'], 'Insert date' => (string)$item['insert_date'],
    'In charge' => charge_text(item_charge($item), false),
    'Tags' => implode(', ', $tags),
];
$custom = [];
foreach ($fields as $f) {
    $v = trim(field_is_list($f) ? str_replace('; ', "
", field_text($f, $values[$f['id']] ?? null)) : (string)($values[$f['id']] ?? '')); // one value per line
    if ($v === '' && $f['field_type'] !== 'ip') {
        continue;
    }
    $custom[$f['name']] = match ($f['field_type']) {
        'checkbox' => $v === '1' ? t('Yes') : t('No'),
        'currency' => format_money($v),
        'ip'       => $v === '' ? 'DHCP' : $v,
        default    => $v,
    };
}
$kv = fn(array $rows) => implode('', array_map(fn($k, $v) => '<tr><th>' . h(t($k)) . '</th><td>' . nl2br(h($v)) . '</td></tr>',
    array_keys(array_filter($rows, fn($v) => $v !== '')), array_filter($rows, fn($v) => $v !== '')));

layout_header('Item sheet: ' . $item['name'], 'items', [$item['name']]);
?>
<form method="get" class="card no-print sheet-options" action="<?= h(url('item_sheet', ['id' => $id])) ?>">
    <div class="sheet-options-row">
        <a class="btn btn-ghost btn-sm" href="<?= h(url('item', ['id' => $id])) ?>">← <?= h($item['name']) ?></a>
        <input type="hidden" name="show[]" value="">
        <?php foreach (['photos' => 'Photos', 'journal' => 'Journal', 'maintenance' => 'Maintenance', 'loans' => 'Lending'] as $k => $label): ?>
            <label class="check"><input type="checkbox" name="show[]" value="<?= $k ?>"<?= $on($k) ? ' checked' : '' ?> onchange="this.form.submit()"> <?= h($label) ?></label>
        <?php endforeach; ?>
        <button class="btn btn-primary" type="button" onclick="window.print()">🖨 Print / PDF</button>
    </div>
</form>

<article class="sheet item-sheet">
    <header class="sheet-head">
        <div class="sheet-icon" aria-hidden="true">📦</div>
        <div class="sheet-title">
            <p class="sheet-path"><?= h(location_path_text($item['location_id'] !== null ? (int)$item['location_id'] : null)) ?></p>
            <h1><?= h($item['name']) ?></h1>
            <p class="sheet-meta">
                <span class="sheet-chip">ID <strong><?= h($item['code']) ?></strong></span>
                <?php if ($item['category_name']): ?><span class="sheet-chip"><?= h($item['category_name']) ?></span><?php endif; ?>
                <?php if ($item['collection_name']): ?><span class="sheet-chip"><?= h($item['collection_name']) ?></span><?php endif; ?>
                <?php if (item_retired($item)): ?><span class="sheet-chip"><strong><?= h(retire_text($item)) ?></strong></span>
                <?php elseif (!$item['active']): ?><span class="sheet-chip">Inactive</span><?php endif; ?>
                <?php if ($item['missing_since']): ?><span class="sheet-chip"><strong>Missing</strong></span><?php endif; ?>
            </p>
        </div>
        <figure class="sheet-qr">
            <?= qr_tag(item_qr($item), 'qr sheet-qr-code') ?>
            <figcaption>Scan to open<br><code><?= h($item['code']) ?></code></figcaption>
        </figure>
    </header>

    <?php if ($images): ?>
        <div class="item-sheet-photos">
            <?php foreach ($images as $im): ?><img src="<?= h(image_url($im)) ?>" alt="<?= h((string)($im['label'] ?: $item['name'])) ?>"><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <section class="sheet-section">
        <h2 class="sheet-group"><span class="sheet-group-name">Details</span></h2>
        <table class="sheet-table item-sheet-kv"><tbody><?= $kv($details) ?><?= $kv($custom) ?></tbody></table>
        <?php if ((string)$item['comment'] !== ''): ?><p class="sheet-desc"><?= nl2br(h($item['comment'])) ?></p><?php endif; ?>
    </section>

    <?php if ($tasks): ?>
        <section class="sheet-section">
            <h2 class="sheet-group"><span class="sheet-group-name">Maintenance</span>
                <?php if ($costs['count']): ?><span class="sheet-group-note">Maintenance costs so far: <strong><?= h(format_money((string)$costs['total'])) ?></strong></span><?php endif; ?></h2>
            <table class="sheet-table">
                <thead><tr><th>Task</th><th>Done on</th><th>Note</th><th class="sheet-col-qty">Cost</th></tr></thead>
                <tbody>
                <?php foreach ($tasks as $t): $hist = maint_log((int)$t['id'], 50); ?>
                    <tr><td><strong><?= h($t['name']) ?></strong> <span class="sheet-group-note"><?= h(maint_interval_text($t)) ?> · <span>Next due</span> <?= h($t['next_due']) ?></span></td><td></td><td></td><td></td></tr>
                    <?php foreach ($hist as $l): ?>
                        <tr class="sheet-sub"><td class="sheet-name" style="--depth:1"><span class="sheet-arrow">↳</span><?= h((string)$l['user_name']) ?></td>
                            <td class="nowrap"><?= h($l['done_on']) ?></td>
                            <td><?= h(trim((string)$l['note'] . ($l['supplier'] ? ' (' . $l['supplier'] . ')' : ''))) ?></td>
                            <td class="sheet-col-qty"><?= $l['cost'] !== null ? h(format_money((string)$l['cost'])) : '' ?></td></tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($journal): ?>
        <section class="sheet-section">
            <h2 class="sheet-group"><span class="sheet-group-name">Journal</span><span class="sheet-count"><?= count($journal) ?></span></h2>
            <table class="sheet-table">
                <tbody>
                <?php foreach ($journal as $j): ?>
                    <tr><td class="nowrap" style="width:24mm"><?= h($j['entry_date']) ?></td><td><?= nl2br(h($j['text'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($loans): ?>
        <section class="sheet-section">
            <h2 class="sheet-group"><span class="sheet-group-name">Lending</span></h2>
            <table class="sheet-table">
                <thead><tr><th>Lent to</th><th>Since</th><th>Returned</th><th>Note</th></tr></thead>
                <tbody>
                <?php foreach ($loans as $l): ?>
                    <tr><td><?= h($l['borrower']) ?></td><td class="nowrap"><?= h($l['lent_on']) ?></td><td class="nowrap"><?= h((string)($l['returned_on'] ?? '—')) ?></td><td><?= h((string)$l['note']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <footer class="sheet-foot">
        <span><?= h(app_icon() . ' ' . cfg('app_name')) ?></span>
        <span>Printed <?= date('Y-m-d') ?></span>
        <span><?= h($item['code']) ?></span>
    </footer>
</article>
<?php layout_footer();
