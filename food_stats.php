<?php
require __DIR__ . '/lib/bootstrap.php';

// Food statistics (/food_stats): what is used most, per month, and what was used only after its best-before date or
// is past it now. Based on "Use" / "Used up" on the item pages of food collections (logged in food_usage), last 12 months.

$foodIds = array_map('intval', q("SELECT id FROM collections WHERE kind = 'food'")->fetchAll(PDO::FETCH_COLUMN));
$readable = is_admin() ? $foodIds : array_values(array_intersect($foodIds, readable_collection_ids()));
$ac = active_collection_id();
if ($ac !== null) {
    $readable = array_values(array_intersect($readable, [$ac]));
}
$in = $readable ? implode(',', $readable) : '0';
$since = date('Y-m-01', strtotime('-11 months'));
$today = date('Y-m-d');

// usage rows of these collections (by the item's collection; entries of deleted items count when their collection is unknown only for admins)
$scopeU = "u.used_on >= '$since' AND (i.collection_id IN ($in)" . (is_admin() && $ac === null ? ' OR u.item_id IS NULL' : '') . ')';
$base = "FROM food_usage u LEFT JOIN items i ON i.id = u.item_id WHERE $scopeU";

$perMonth = q("SELECT substr(u.used_on, 1, 7) AS m, COUNT(*) AS n, SUM(u.used_up) AS up $base GROUP BY m ORDER BY m")->fetchAll(PDO::FETCH_UNIQUE);
$months = [];
for ($i = 11; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("first day of -$i months"));
    $months[$m] = ['n' => (int)($perMonth[$m]['n'] ?? 0), 'up' => (int)($perMonth[$m]['up'] ?? 0)];
}
$top = q("SELECT COALESCE(i.name, u.name) AS name, u.item_id, COUNT(*) AS n, SUM(u.amount) AS amount, MAX(u.unit) AS unit, MAX(u.used_on) AS last
          $base GROUP BY COALESCE(u.item_id, u.name), COALESCE(u.unit, '') ORDER BY n DESC, amount DESC LIMIT 15")->fetchAll();
$late = q("SELECT COALESCE(i.name, u.name) AS name, u.item_id, COUNT(*) AS n, MAX(u.used_on) AS last
           $base AND u.best_before IS NOT NULL AND u.used_on > u.best_before GROUP BY COALESCE(u.item_id, u.name) ORDER BY n DESC LIMIT 15")->fetchAll();
$lateCount = (int)q("SELECT COUNT(*) $base AND u.best_before IS NOT NULL AND u.used_on > u.best_before")->fetchColumn();
$total = array_sum(array_column($months, 'n'));
$expiredNow = q("SELECT i.* FROM items i WHERE i.collection_id IN ($in) AND i.retired_on IS NULL AND i.active = 1
                 AND i.best_before IS NOT NULL AND i.best_before <> '' AND i.best_before < ? AND COALESCE(i.quantity, 0) > 0
                 ORDER BY i.best_before", [$today])->fetchAll();

layout_header('Food statistics', 'dashboard');
$maxN = max(1, ...array_column($months, 'n'));
?>
<div class="page-head">
    <div>
        <h1>Food statistics</h1>
        <p class="muted">From “Use” and “Used up” on the food items, in the last 12 months. Usage is recorded from now on, so the numbers grow over time.</p>
    </div>
</div>

<?php if (!$foodIds): ?>
    <div class="card empty"><p class="muted">There is no food collection. Set a collection's kind to Food in Admin → Collections.</p></div>
<?php else: ?>
<div class="stats">
    <div class="card stat"><span class="stat-n"><?= $total ?></span><span class="stat-l">Uses in 12 months</span></div>
    <div class="card stat"><span class="stat-n"><?= array_sum(array_column($months, 'up')) ?></span><span class="stat-l">Used up</span></div>
    <div class="card stat"><span class="stat-n"><?= $lateCount ?></span><span class="stat-l">Used after the best-before date</span></div>
    <a class="card stat" href="#expired"><span class="stat-n"><?= count($expiredNow) ?></span><span class="stat-l">Past best-before now</span></a>
</div>

<div class="card">
    <h2>Uses per month</h2>
    <ul class="bars">
        <?php foreach ($months as $m => $r): ?>
            <li title="<?= h($m . ': ' . $r['n']) ?>"><span class="bar-label"><?= h($m) ?></span>
                <span class="bar-track"><span class="bar" style="width:<?= $r['n'] ? max(2, round($r['n'] / $maxN * 100, 1)) : 0 ?>%"></span></span>
                <span class="bar-val"><?= $r['n'] ?></span></li>
        <?php endforeach; ?>
    </ul>
</div>

<div class="grid-2">
    <div class="card table-wrap">
        <h2>Used most</h2>
        <?php if (!$top): ?><p class="muted">Nothing used yet.</p><?php else: ?>
            <table class="table">
                <thead><tr><th>Item</th><th>Uses</th><th>Amount</th><th>Last</th></tr></thead>
                <tbody>
                <?php foreach ($top as $r): ?>
                    <tr><td><?= $r['item_id'] ? '<a href="' . h(url('item', ['id' => (int)$r['item_id']])) . '">' . h($r['name']) . '</a>' : h($r['name']) ?></td>
                        <td><?= (int)$r['n'] ?></td><td class="nowrap"><?= h(fmt_quantity_unit($r['amount'], $r['unit'])) ?></td><td class="nowrap muted small"><?= h($r['last']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <div class="card table-wrap">
        <h2>Used after the best-before date</h2>
        <?php if (!$late): ?><p class="muted">Nothing — well done.</p><?php else: ?>
            <table class="table">
                <thead><tr><th>Item</th><th>Times</th><th>Last</th></tr></thead>
                <tbody>
                <?php foreach ($late as $r): ?>
                    <tr><td><?= $r['item_id'] ? '<a href="' . h(url('item', ['id' => (int)$r['item_id']])) . '">' . h($r['name']) . '</a>' : h($r['name']) ?></td>
                        <td><?= (int)$r['n'] ?></td><td class="nowrap muted small"><?= h($r['last']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="muted small">Buy these less often or in smaller packs.</p>
        <?php endif; ?>
    </div>
</div>

<div class="card table-wrap" id="expired">
    <h2>Past best-before now <span class="count"><?= count($expiredNow) ?></span></h2>
    <?php if (!$expiredNow): ?><p class="muted">Nothing is past its best-before date.</p><?php else: $bb = best_before_field(); ?>
        <table class="table">
            <thead><tr><th>Item</th><th>Quantity</th><th>Location</th><th>Best before</th></tr></thead>
            <tbody>
            <?php foreach ($expiredNow as $it): ?>
                <tr><td><a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a></td>
                    <td class="nowrap"><?= h(fmt_quantity_unit($it['quantity'], $it['unit'])) ?></td>
                    <td class="muted small"><?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?></td>
                    <td class="nowrap"><?= h($it['best_before']) ?><?= date_validity_badge($bb, $it['best_before']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php layout_footer();
