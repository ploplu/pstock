<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Check now (also sends the mails for new problems)
if (is_post() && ($_POST['action'] ?? '') === 'run') {
    $r = date_alerts_run();
    $msg = "{$r['problems']} date(s) need attention, {$r['new']} new; {$r['mails']} mail(s) sent.";
    if ($r['unassigned']) {
        $msg .= " {$r['unassigned']} new date(s) have no recipient: set recipients on their locations (Admin → Locations).";
    }
    flash($msg . ($r['errors'] ? ' Errors: ' . implode(' · ', $r['errors']) : ''), $r['errors'] ? 'error' : 'success');
    redirect(url('admin/alerts'));
}

// Warning period of best-before dates (food)
if (is_post() && ($_POST['action'] ?? '') === 'best_before') {
    $days = (int)post_str('days');
    if ($days >= 0 && $days <= 365) {
        audit_setting('Best before: warn days', (string)best_before_warn_days(), (string)$days);
        setting_set('best_before_warn_days', (string)$days);
        flash('Best-before warning saved.');
    }
    redirect(url('admin/alerts'));
}

// Warning period before the return date of lent items
if (is_post() && ($_POST['action'] ?? '') === 'loan_warn') {
    $days = (int)post_str('days');
    if ($days >= 0 && $days <= 365) {
        audit_setting('Lent items: warn days', (string)loan_warn_days(), (string)$days);
        setting_set('loan_warn_days', (string)$days);
        flash('Warning for lent items saved.');
    }
    redirect(url('admin/alerts'));
}

$alerts = date_alerts_list();
$sent = q("SELECT item_id || ':' || field AS k, value, state, sent_at FROM date_alerts_sent")->fetchAll(PDO::FETCH_UNIQUE);
// php.exe for the scheduled task (PHP_BINARY is httpd.exe when PHP runs inside Apache)
$phpExe = str_ends_with(strtolower(PHP_BINARY), 'php.exe') ? PHP_BINARY
    : (php_ini_loaded_file() ? dirname(php_ini_loaded_file()) . DIRECTORY_SEPARATOR . 'php.exe' : 'php.exe');
$checkedFields = array_filter(custom_fields_all(), fn($f) => $f['field_type'] === 'date' && $f['validity']);
$last = json_decode((string)setting_get('date_alerts_last', ''), true);
$recLocations = location_recipients_own();
$recNames = fn(array $rows): string => implode(', ', array_map(fn($r) => $r['user_id'] !== null ? $r['name'] : $r['email'], $rows));

layout_header('Date alerts', 'admin-alerts');
?>
<div class="page-head">
    <h1>Date alerts</h1>
    <form method="post" class="inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="run">
        <button class="btn btn-primary" type="submit">Check now &amp; send mails</button>
    </form>
</div>

<p class="muted">Custom date fields are checked once a day: every date field for values that are not real dates, and the fields with
    <em>Check validity</em> and the best-before dates for expired and soon expiring dates (inactive items are skipped). New problems are mailed to the recipients of the
    item's location (or the nearest location above it that has recipients); users only get items of collections they can see.</p>

<div class="grid-2">
    <div class="card">
        <h2>Status</h2>
        <table class="table">
            <tbody>
            <tr><th scope="row">Last check</th><td><?= $last ? h($last['at']) . ' — ' . (int)$last['problems'] . ' problem(s), ' . (int)$last['new'] . ' new, ' . (int)$last['mails'] . ' mail(s) sent' : '<span class="muted">never</span>' ?>
                    <?php foreach ($last['errors'] ?? [] as $e): ?><div class="alert alert-error small"><?= h($e) ?></div><?php endforeach; ?></td></tr>
            <tr><th scope="row">Mail server</th><td>
                    <?php if (mail_configured()): $ms = mail_settings(); ?>
                        <?= h($ms['host'] !== '' ? $ms['host'] . ':' . $ms['port'] : 'PHP mail()') ?>, from <?= h($ms['from']) ?>
                    <?php else: ?>
                        <span class="badge badge-date-expired">not set up</span> — no mails can be sent.
                    <?php endif; ?>
                    <div class="muted small"><a href="<?= ROOT ?>admin/mail">Settings → Mail</a></div></td></tr>
            <tr><th scope="row">Fields with validity check</th><td>
                    <?php if (!$checkedFields): ?><span class="muted">None yet.</span><?php endif; ?>
                    <?php foreach ($checkedFields as $f): ?>
                        <a class="tag" href="<?= h(url('admin/fields', ['edit' => (int)$f['id']])) ?>"><?= h($f['name']) ?><?= $f['category_name'] ? ' (' . h($f['category_name']) . ')' : '' ?> · <?= (int)$f['warn_days'] ?> days</a>
                    <?php endforeach; ?>
                    <div class="muted small">Turn it on for a date field in <a href="<?= ROOT ?>admin/fields">Custom fields</a>.</div></td></tr>
            <tr><th scope="row">Best before</th><td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="best_before">
                        <label>Warn <input type="number" name="days" min="0" max="365" value="<?= best_before_warn_days() ?>" class="input-num"> days before</label>
                        <button class="btn btn-sm" type="submit">Save</button>
                    </form>
                    <div class="muted small">Best-before dates of items (shown in Food collections) are always checked.</div></td></tr>
            <tr><th scope="row">Lent items</th><td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="loan_warn">
                        <label>Warn <input type="number" name="days" min="0" max="365" value="<?= loan_warn_days() ?>" class="input-num"> days before the return date</label>
                        <button class="btn btn-sm" type="submit">Save</button>
                    </form>
                    <div class="muted small">Loans with a return date (item page → Lending) are checked. Maintenance tasks have their own warning days per task.</div></td></tr>
            <tr><th scope="row">Recipients</th><td>
                    <?php if (!$recLocations): ?><div class="alert alert-warning small">No location has recipients yet: no alerts are mailed.</div><?php endif; ?>
                    <?php foreach ($recLocations as $lid => $rows): ?>
                        <div><a href="<?= h(url('admin/locations', ['edit' => (int)$lid]) . '#recipients') ?>"><?= h(location_path_text((int)$lid)) ?></a>:
                            <span class="muted"><?= h($recNames($rows)) ?></span></div>
                    <?php endforeach; ?>
                    <div class="muted small">Set per location in <a href="<?= ROOT ?>admin/locations">Locations</a> (Edit → Date-alert recipients); sub-locations inherit them unless they have their own.</div></td></tr>
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2>Scheduled check</h2>
        <p class="muted small">The check runs with the first page visit of the day. To send alerts on days nobody uses the site, add a daily Windows task:</p>
        <pre class="small" style="white-space: pre-wrap; word-break: break-all">schtasks /Create /SC DAILY /ST 07:00 /TN "PolStock date alerts" /TR "\"<?= h(str_replace('/', '\\', $phpExe)) ?>\" \"<?= h(str_replace('/', '\\', APP_DIR)) ?>\tools\check_dates.php\""</pre>
        <?php if (setting_get('public_url', '') === ''): ?>
            <div class="alert alert-warning small">Links in the mails use the address you browse with, or <code>localhost</code> for the scheduled task.
                Set the <a href="<?= ROOT ?>admin/#public-url">Public URL</a> so they work everywhere.</div>
        <?php endif; ?>
    </div>

</div>

<div class="card table-wrap">
    <h2>Dates needing attention <span class="count"><?= count($alerts) ?></span></h2>
    <?php if (!$alerts): ?>
        <p class="muted">All dates are fine.</p>
    <?php else: $collections = array_column(collections_all(), 'name', 'id'); ?>
        <table class="table">
            <thead><tr><th>Item</th><th>Collection</th><th>Field</th><th>Date</th><th>State</th><th>Recipients</th><th>Mailed</th></tr></thead>
            <tbody>
            <?php foreach ($alerts as $a): ?>
                <tr>
                    <td><a href="<?= h(url('item', ['id' => (int)$a['item_id']])) ?>"><?= h($a['name']) ?></a> <span class="muted small"><?= h($a['code']) ?></span></td>
                    <td><?= $a['collection_id'] !== null ? h($collections[$a['collection_id']] ?? '?') : '<span class="muted">—</span>' ?></td>
                    <td><?= h($a['field_name']) ?></td>
                    <td class="nowrap"><?= h($a['value']) ?></td>
                    <td><span class="badge badge-date-<?= $a['state'] ?>"><?= h(date_validity_text($a)) ?></span></td>
                    <?php $assigned = array_column(date_alert_assign([$a]), 'email'); ?>
                    <td class="small"><?= $assigned ? h(implode(', ', $assigned)) : '<span class="badge badge-date-soon">none</span>' ?></td>
                    <?php $s = $sent[$a['item_id'] . ':' . $a['field']] ?? null; ?>
                    <td class="muted small nowrap"><?= $s && $s['value'] === $a['value'] && $s['state'] === $a['state'] ? h($s['sent_at']) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php layout_footer();
