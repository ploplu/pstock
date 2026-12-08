<?php
require __DIR__ . '/lib/bootstrap.php';

// Network: every IP address saved in an IP or NIC custom field (several per field possible), per IPv4 /24 network, with the item, its MAC addresses and
// location, plus the addresses still free. Networks (/prefix) and IPv6 addresses are listed separately.
// Only items of the active collection (or of all collections the user can see), like the item list.

$ipFields = array_filter(custom_fields_all(), fn($f) => in_array($f['field_type'], ['ip', 'nic'], true));
if (!$ipFields) {
    not_found('There are no IP address fields yet' . (is_admin() ? ' (Admin → Custom fields, kind “IP address” or “Network interface (NIC)”).' : '.'));
}
$fieldsById = array_column(custom_fields_all(), null, 'id');

// one row per address (see the view item_addresses); nic: the type of the NIC the address belongs to
$rows = q("SELECT a.item_id, a.field_id, a.value, a.nic, i.name, i.code, i.active, i.location_id FROM item_addresses a
           JOIN items i ON i.id = a.item_id
           WHERE a.kind = 'ip' AND " . collection_scope_sql())->fetchAll();

// MAC addresses of these items (all MAC and NIC fields), shown next to the address
$macs = [];
if ($rows) {
    $ids = implode(',', array_unique(array_map(fn($r) => (int)$r['item_id'], $rows)));
    foreach (q("SELECT a.item_id, f.name, a.value, a.nic FROM item_addresses a JOIN custom_fields f ON f.id = a.field_id
                WHERE a.kind = 'mac' AND a.item_id IN ($ids) ORDER BY f.sort_order, f.name")->fetchAll() as $m) {
        // a NIC's MAC without label (its field and type are in the Field column); a MAC field's MAC with the field name
        $macs[(int)$m['item_id']][] = ['field' => $m['nic'] !== null ? '' : $m['name'], 'value' => $m['value']];
    }
}

// Group: IPv4 single addresses by /24, everything else (networks, IPv6, unreadable text) in "other"
$nets = [];
$other = [];
$count = [];
foreach ($rows as $r) {
    $count[$r['value']] = ($count[$r['value']] ?? 0) + 1;
    if (filter_var($r['value'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $parts = explode('.', $r['value']);
        $r['host'] = (int)$parts[3];
        $nets[$parts[0] . '.' . $parts[1] . '.' . $parts[2]][] = $r;
    } else {
        $other[] = $r;
    }
}
uksort($nets, fn($a, $b) => ip2long("$a.0") <=> ip2long("$b.0"));
foreach ($nets as &$list) {
    usort($list, fn($a, $b) => $a['host'] <=> $b['host'] ?: strnatcasecmp($a['name'], $b['name']));
}
unset($list);
usort($other, fn($a, $b) => strnatcasecmp($a['value'], $b['value']));

/** Free host numbers 1–254 as compact ranges, e.g. ".1–.9, .11, .13–.254". Returns [ranges text, first free or null, count]. */
function free_ranges(array $used): array
{
    $used = array_flip($used);
    $ranges = [];
    $first = null;
    $n = 0;
    for ($h = 1; $h <= 254; $h++) {
        if (isset($used[$h])) {
            continue;
        }
        $n++;
        $first ??= $h;
        $start = $h;
        while ($h < 254 && !isset($used[$h + 1])) {
            $h++;
            $n++;
        }
        $ranges[] = $start === $h ? ".{$start}" : ".{$start}–.{$h}";
    }
    return [implode(', ', $ranges), $first, $n];
}

$row = function (array $r) use ($fieldsById, $macs, $count): string {
    $f = ['field_type' => 'ip', 'multiple' => 0] + $fieldsById[(int)$r['field_id']]; // one address (of a list or a NIC)
    $dup = $count[$r['value']] > 1 ? ' <span class="tag tag-sm tag-warn" title="This address is saved more than once">⚠ duplicate</span>' : '';
    $mac = implode('<br>', array_map(fn($m) => '<code class="nowrap">' . h($m['value']) . '</code>' . copy_button($m['value'])
        . ($m['field'] !== '' ? ' <span class="muted small">' . h($m['field']) . '</span>' : ''), $macs[(int)$r['item_id']] ?? []));
    return '<tr' . ($r['active'] ? '' : ' class="muted"') . '>'
        . '<td class="nowrap">' . field_display($f, $r['value']) . $dup . '</td>'
        . '<td class="small">' . h($f['name']) . ($r['nic'] !== null ? ' <span class="tag tag-sm">' . h($r['nic']) . '</span>' : '') . '</td>'
        . '<td><a href="' . h(url('item', ['id' => (int)$r['item_id']])) . '">' . h($r['name']) . '</a>' . ($r['active'] ? '' : ' <span class="muted small">(inactive)</span>') . '</td>'
        . '<td>' . ($mac !== '' ? $mac : '<span class="muted">—</span>') . '</td>'
        . '<td class="small">' . h(location_path_text($r['location_id'] !== null ? (int)$r['location_id'] : null)) . '</td>'
        . '</tr>';
};
$head = '<thead><tr><th>Address</th><th>Field</th><th>Item</th><th>MAC</th><th>Location</th></tr></thead>';

layout_header('Network', 'network');
?>
<div class="page-head">
    <div>
        <h1>Network <span class="count"><?= count($rows) ?></span></h1>
        <p class="muted small">IP addresses saved on items<?= ($ac = active_collection()) ? ' of ' . h($ac['name']) : '' ?>, per network, with the addresses still free.
            Items without an address use DHCP and are not listed.</p>
    </div>
    <div class="actions">
        <input type="search" id="net-filter" placeholder="Filter: address, item, MAC…" aria-label="Filter the addresses" autocomplete="off">
        <?php if (is_admin()): ?><a class="btn btn-sm" href="<?= h(url('admin/network_import')) ?>">📥 Network import</a><?php endif; ?>
    </div>
</div>

<?php if (!$rows): ?>
    <div class="card empty"><p>No IP addresses saved yet.</p></div>
<?php endif; ?>

<?php foreach ($nets as $net => $list):
    [$ranges, $first, $freeCount] = free_ranges(array_column($list, 'host')); ?>
    <div class="card table-wrap net-card">
        <div class="card-head">
            <h2><code><?= h($net) ?>.0/24</code> <span class="count"><?= count($list) ?> used · <?= $freeCount ?> free</span></h2>
            <?php if ($first !== null): ?>
                <span class="small">Next free: <code><?= h("$net.$first") ?></code><?= copy_button("$net.$first") ?></span>
            <?php endif; ?>
        </div>
        <table class="table net-table"><?= $head ?><tbody>
            <?php foreach ($list as $r) echo $row($r); ?>
        </tbody></table>
        <details class="net-free">
            <summary class="small">Free addresses (<?= $freeCount ?>)</summary>
            <p class="small"><code><?= h($net) ?></code><?= h($ranges !== '' ? ' ' . $ranges : ' — none') ?></p>
        </details>
    </div>
<?php endforeach; ?>

<?php if ($other): ?>
    <div class="card table-wrap net-card">
        <h2>Other addresses <span class="count"><?= count($other) ?></span></h2>
        <p class="muted small">Networks (with /prefix) and IPv6 addresses.</p>
        <table class="table net-table"><?= $head ?><tbody>
            <?php foreach ($other as $r) echo $row($r); ?>
        </tbody></table>
    </div>
<?php endif; ?>

<script>
    // Filter rows by any text in them (address, item, MAC, location); empty networks are hidden
    (function () {
        const input = document.getElementById('net-filter');
        if (!input) return;
        const norm = s => s.toLowerCase().replace(/[:\-.\s]/g, '');
        input.addEventListener('input', () => {
            const q = input.value.trim().toLowerCase(), qn = norm(q);
            document.querySelectorAll('.net-card').forEach(card => {
                let shown = 0;
                card.querySelectorAll('.net-table tbody tr').forEach(tr => {
                    const t = tr.textContent.toLowerCase();
                    const hit = !q || t.includes(q) || (qn.length >= 4 && norm(t).includes(qn)); // MACs in any notation
                    tr.hidden = !hit;
                    if (hit) shown++;
                });
                card.hidden = q !== '' && shown === 0;
            });
        });
    })();
</script>
<?php layout_footer();
