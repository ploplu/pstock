<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();
require_once __DIR__ . '/../lib/network_import.php';

// Network import (lib/network_import.php): upload a CSV with MAC / IP addresses → review the proposed changes,
// tick the ones to make → apply. Nothing is written before "Apply".

$plan = $_SESSION['network_import'] ?? null; // ['name', 'plan']
$error = null;

if (is_post()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'cancel') {
        unset($_SESSION['network_import']);
        redirect(url('admin/network_import'));
    }
    if ($action === 'preview') {
        $up = $_FILES['file'] ?? null;
        if (!$up || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            $error = t('Choose a CSV file.');
        } elseif ($up['size'] > 10 * 1024 * 1024) {
            $error = t('The file is too large (at most 10 MB).');
        } else {
            try {
                $plan = $_SESSION['network_import'] = ['name' => mb_substr(basename((string)$up['name']), 0, 120), 'plan' => network_import_plan($up['tmp_name'])];
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
                $plan = null;
                unset($_SESSION['network_import']);
            }
        }
    }
    if ($action === 'apply' && $plan) {
        $selected = array_flip(array_filter((array)($_POST['apply'] ?? []), 'is_string'));
        $approved = array_values(array_filter($plan['plan']['changes'], fn($c) => isset($selected[$c['key']])));
        // new NICs: the type chosen in the preview
        $types = (array)($_POST['type'] ?? []);
        foreach ($approved as &$c) {
            if (!empty($c['new_nic']) && in_array($types[$c['key']] ?? null, NIC_TYPES, true)) {
                $c['type'] = $types[$c['key']];
            }
        }
        unset($c);
        if (!$approved) {
            $error = t('Tick at least one change.');
        } else {
            $result = network_import_apply($approved);
            unset($_SESSION['network_import']);
            audit('import', 'setting', null, 'Network import', ['File' => ['', $plan['name']],
                'Result' => ['', $result['applied'] . ' NIC(s) of ' . $result['items'] . ' item(s) updated']]);
            flash(t('Network import done: {n} NIC(s) of {k} item(s) updated.', ['n' => $result['applied'], 'k' => $result['items']]));
            foreach ($result['skipped'] as $msg) {
                flash($msg, 'warning');
            }
            redirect(url('network'));
        }
    }
}

$addr = fn(string $v, string $empty = ''): string => $v !== '' ? '<code class="nowrap">' . h($v) . '</code>' : '<span class="muted">' . h($empty) . '</span>';
$change = function (string $old, string $new, string $empty) use ($addr): string {
    return $old === $new ? $addr($new, $empty) : $addr($old, $empty) . ' <span class="muted">→</span> <strong>' . $addr($new, $empty) . '</strong>';
};

layout_header('Network import', 'admin-network-import');
?>
<div class="page-head">
    <div>
        <h1>Network import</h1>
        <p class="muted">Update the IP and MAC addresses of hosts with a network interface (NIC) from a CSV file, e.g. the client list of your router or DHCP server.</p>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<?php if ($plan): $p = $plan['plan']; ?>
    <div class="card">
        <h2>Preview of “<?= h($plan['name']) ?>”</h2>
        <p><?= h(t('{n} row(s): {c} change(s) to approve, {u} already up to date, {k} not matched, {e} unreadable.', ['n' => (int)$p['rows'], 'c' => count($p['changes']), 'u' => (int)$p['unchanged'], 'k' => count($p['unknown']), 'e' => count($p['errors'])])) ?></p>
        <p class="muted small"><span>Columns used</span>: <?= h(implode(', ', $p['columns'])) ?><?php if ($p['ignored']): ?><br><span>Ignored columns</span>: <?= h(implode(', ', $p['ignored'])) ?><?php endif; ?></p>

        <?php if ($p['changes']): ?>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="apply">
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr>
                            <th><input type="checkbox" data-check-all checked title="All / none" aria-label="All / none"></th>
                            <th>Row</th><th>Item</th><th>NIC</th><th>IP address</th><th>MAC address</th><th>Found by</th><th>Notes</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($p['changes'] as $c): ?>
                            <tr<?= $c['active'] ? '' : ' class="muted"' ?>>
                                <td><input type="checkbox" name="apply[]" value="<?= h($c['key']) ?>"<?= $c['checked'] ? ' checked' : '' ?> aria-label="Apply"></td>
                                <td class="nowrap"><?= (int)$c['line'] ?></td>
                                <td><a href="<?= h(url('item', ['id' => (int)$c['item_id']])) ?>" translate="no"><?= h($c['item']) ?></a></td>
                                <td class="nowrap"><?php if (!empty($c['new_nic'])): ?>
                                    <select name="type[<?= h($c['key']) ?>]" aria-label="NIC type">
                                        <?php foreach (NIC_TYPES as $nt): ?><option<?= $nt === $c['type'] ? ' selected' : '' ?>><?= h($nt) ?></option><?php endforeach; ?>
                                    </select> <span class="tag tag-sm">new NIC</span>
                                <?php else: ?><span class="tag tag-sm"><?= h($c['type']) ?></span><?php endif; ?></td>
                                <?php $isNew = !empty($c['new_nic']); // a new NIC: only its values ?>
                                <td><?= $isNew ? '<strong>' . $addr($c['new']['ip'], 'DHCP') . '</strong>' : $change($c['old']['ip'], $c['new']['ip'], 'DHCP') ?></td>
                                <td><?= $isNew ? '<strong>' . $addr($c['new']['mac'], '—') . '</strong>' : $change($c['old']['mac'], $c['new']['mac'], '—') ?></td>
                                <td class="nowrap"><?= $c['by'] === 'mac' ? 'MAC address' : 'Name' ?></td>
                                <td class="small"><?= implode('<br>', array_map(fn($n) => h($n), $c['notes'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="muted small">Unticked changes are left out. Changes that replace a MAC address are unticked at first: check them.</p>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Apply the ticked changes</button>
                </div>
            </form>
        <?php else: ?>
            <p class="muted">Nothing to change.</p>
        <?php endif; ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn-ghost" type="submit">Cancel</button></form>
    </div>

    <?php if ($p['unknown']): ?>
        <details class="card">
            <summary><strong><?= count($p['unknown']) ?> row(s) not matched</strong> <span class="muted small">(left out)</span></summary>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Row</th><th>Name</th><th>IP address</th><th>MAC address</th><th>Why</th></tr></thead>
                    <tbody>
                    <?php foreach ($p['unknown'] as $u): ?>
                        <tr>
                            <td class="nowrap"><?= (int)$u['line'] ?></td>
                            <td translate="no"><?= h($u['name']) ?></td>
                            <td><?= $addr((string)$u['ip']) ?></td>
                            <td><?= $addr((string)$u['mac']) ?></td>
                            <td class="small"><?= h($u['reason']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    <?php endif; ?>

    <?php if ($p['errors']): ?>
        <details class="card">
            <summary><strong><?= count($p['errors']) ?> row(s) unreadable</strong> <span class="muted small">(left out)</span></summary>
            <table class="table">
                <thead><tr><th>Row</th><th>Problem</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($p['errors'], 0, 200, true) as $line => $msg): ?>
                    <tr><td class="nowrap"><?= (int)$line ?></td><td><?= h($msg) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
    <?php endif; ?>
<?php endif; ?>

<div class="card">
    <h2>Upload a CSV file</h2>
    <form method="post" enctype="multipart/form-data" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <label>File <input type="file" name="file" accept=".csv,text/csv,text/plain" required></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Upload and check</button></div>
        <p class="muted small">Nothing is changed yet: you see the proposed changes first and tick the ones to make.</p>
    </form>
</div>

<div class="card">
    <h2>How rows are matched</h2>
    <ul class="small">
        <li>Columns: “MAC Address”, “IP Address” and “Name”, or “Hostname” when no item has the name (the first row holds the column names; other columns are ignored), separated by “,”, “;” or tabs.</li>
        <li>No items are created. An item that can have a NIC (its category has the NIC field) but has none yet gets a new NIC when a row has its name; choose LAN, WLAN or VPN in the preview.</li>
        <li>A row is matched by its MAC address first: that NIC gets the row's IP address.</li>
        <li>Otherwise by the name of the item (“nas.home.lan” also finds “NAS”): the NIC with the row's IP address gets the MAC address, else the item's only NIC without a MAC address, else its only NIC.</li>
        <li>A NIC that uses DHCP gets the row's IP address as a fixed address. Every change is recorded in the audit log.</li>
    </ul>
</div>
<script>
// "All / none" in the header row
(function () {
    const all = document.querySelector('[data-check-all]');
    if (!all) return;
    const boxes = () => document.querySelectorAll('input[name="apply[]"]');
    const sync = () => { const b = [...boxes()]; all.checked = b.every(x => x.checked); all.indeterminate = !all.checked && b.some(x => x.checked); };
    all.addEventListener('change', () => boxes().forEach(b => { b.checked = all.checked; }));
    boxes().forEach(b => b.addEventListener('change', sync));
    sync();
})();
</script>
<?php layout_footer();
