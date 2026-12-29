<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Site name (header, browser tab, exports; empty = default from config.php) and logo emoji (empty = 📦)
if (is_post() && ($_POST['action'] ?? '') === 'site_name') {
    $name = mb_substr(post_str('app_name'), 0, 60);
    $icon = mb_substr(post_str('app_icon'), 0, 8);
    audit_setting('Site name', (string)setting_get('app_name', ''), $name);
    audit_setting('Logo', (string)setting_get('app_icon', ''), $icon);
    setting_set('app_name', $name !== '' ? $name : null);
    setting_set('app_icon', $icon !== '' ? $icon : null);
    flash('Site name and logo saved.');
    redirect(url('admin/'));
}

// Currency used by all "Currency" custom fields
if (is_post() && ($_POST['action'] ?? '') === 'currency') {
    $code = post_str('currency');
    $format = post_str('currency_format');
    if (isset(CURRENCIES[$code]) && isset(CURRENCY_FORMATS[$format])) {
        audit_setting('Currency', site_currency()['code'] . ' / ' . site_currency()['format'], $code . ' / ' . $format);
        setting_set('currency', $code);
        setting_set('currency_format', $format);
        flash('Currency saved.');
    }
    redirect(url('admin/') . '#currency');
}

// Barcode lookup (lib/ean.php): which public product databases are asked
require_once __DIR__ . '/../lib/ean.php';
if (is_post() && ($_POST['action'] ?? '') === 'ean_sources') {
    $on = array_map('strval', (array)($_POST['sources'] ?? []));
    $off = array_values(array_diff(array_keys(ean_sources_all()), $on));
    audit_setting('Barcode lookup: sites', implode(', ', ean_sources_enabled()), implode(', ', array_diff(array_keys(ean_sources_all()), $off)) ?: 'none');
    setting_set('ean_sources_off', json_encode($off));
    // forget "not found" answers and products found on sites that are switched off now, so codes are looked up again
    q('DELETE FROM ean_cache WHERE data IS NULL');
    foreach (q('SELECT ean, data FROM ean_cache')->fetchAll() as $c) {
        if (in_array(json_decode((string)$c['data'], true)['source'] ?? '', $off, true)) {
            q('DELETE FROM ean_cache WHERE ean = ?', [$c['ean']]);
        }
    }
    flash(t('Barcode lookup saved.'));
    redirect(url('admin/') . '#ean-sources');
}

// Optional features that can be switched off for the whole site
if (is_post() && ($_POST['action'] ?? '') === 'features') {
    $shop = isset($_POST['shopping']) ? '1' : '0';
    audit_setting('Shopping list', shopping_enabled() ? 'On' : 'Off', $shop === '1' ? 'On' : 'Off');
    setting_set('shopping_enabled', $shop);
    $levels = (string)max(0, min(20, (int)($_POST['expand_levels'] ?? 4)));
    audit_setting('Location tree: expanded levels', (string)locations_expand_levels(), $levels);
    setting_set('locations_expand_levels', $levels);
    flash(t('Features saved.') . ' ' . ($shop === '1' ? 'The shopping list is switched on.' : 'The shopping list is switched off. Existing lists are kept.'));
    redirect(url('admin/') . '#features');
}

$urlError = null;
if (is_post() && ($_POST['action'] ?? '') === 'public_url') {
    $url = post_str('public_url');
    if ($url !== '' && !preg_match('~^https?://~i', $url)) {
        $url = (cfg('force_https') ? 'https://' : 'http://') . $url;
    }
    if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
        $urlError = 'That is not a valid URL.';
    } else {
        audit_setting('Public URL', (string)setting_get('public_url', ''), $url !== '' ? rtrim($url, '/') . '/' : '');
        setting_set('public_url', $url !== '' ? rtrim($url, '/') . '/' : null);
        flash($url !== '' ? 'Public URL saved.' : 'Public URL reset to auto-detect.');
        redirect(url('admin/'));
    }
}

// Suggest this computer's network address, which phones on the same Wi-Fi can reach
$lanIp = gethostbyname((string)gethostname());
$port = $_SERVER['SERVER_PORT'] ?? '80';
$detectedPath = (string)parse_url(detected_base_url(), PHP_URL_PATH);
$suggested = ($lanIp && !str_starts_with($lanIp, '127.'))
    ? (is_https() || cfg('force_https') ? 'https://' : 'http://') . $lanIp . (!in_array($port, ['80', '443'], true) ? ':' . $port : '') . $detectedPath
    : null;

$counts = [
    'Items'           => [url('items'), (int)q('SELECT COUNT(*) FROM items')->fetchColumn()],
    'Users'           => [url('admin/users'), (int)q('SELECT COUNT(*) FROM users')->fetchColumn()],
    'Locations'       => [url('admin/locations'), (int)q('SELECT COUNT(*) FROM locations')->fetchColumn()],
    'Item categories' => [url('admin/categories'), (int)q('SELECT COUNT(*) FROM item_categories')->fetchColumn()],
    'Item types'      => [url('admin/types'), (int)q('SELECT COUNT(*) FROM item_types')->fetchColumn()],
    'Custom fields'   => [url('admin/fields'), (int)q('SELECT COUNT(*) FROM custom_fields')->fetchColumn()],
    'Collections'     => [url('admin/collections'), (int)q('SELECT COUNT(*) FROM collections')->fetchColumn()],
];

layout_header('Admin', 'admin');
?>
<div class="page-head"><h1>Admin</h1></div>

<div class="stats">
    <?php foreach ($counts as $label => [$href, $n]): ?>
        <a class="card stat" href="<?= $href ?>">
            <span class="stat-n"><?= $n ?></span>
            <span class="stat-l"><?= h($label) ?></span>
        </a>
    <?php endforeach; ?>
    <?php $backupTimes = array_map('filemtime', glob(data_dir() . '/backups/*.zip') ?: []); ?>
    <a class="card stat" href="<?= ROOT ?>admin/backup">
        <span class="stat-n"><?= count($backupTimes) ?></span>
        <span class="stat-l">Backups<?= $backupTimes ? ' · last ' . h(date('Y-m-d', max($backupTimes))) : ' · none yet' ?></span>
    </a>
</div>
<?php if (!function_exists('imagecreatetruecolor')): ?>
    <div class="alert alert-warning">The PHP extension <strong>GD</strong> is not enabled: no thumbnails are made, so lists load the full photos
        and the PDF export embeds them (large PDFs with photos can fail). Enable <code>extension=gd</code> in <code>php.ini</code> and restart the web server.</div>
<?php endif; ?>

<?php if ($addressDups = address_duplicates_all()): ?>
    <div class="card narrow" id="duplicate-addresses">
        <h2>Duplicate addresses <span class="count"><?= count($addressDups) ?></span></h2>
        <p class="muted small">These IP / MAC addresses are saved on more than one item. Usually one of them is a copy mistake.</p>
        <ul class="dup-list">
            <?php foreach ($addressDups as $d): ?>
                <li><span class="tag tag-sm"><?= $d['kind'] ?></span> <code><?= h($d['value']) ?></code> —
                    <?= implode(', ', array_map(fn($o) => '<a href="' . h(url('item', ['id' => (int)$o['id']])) . '">' . h($o['name']) . '</a>', $d['items'])) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="card narrow" id="site-name">
    <?php $defaultName = (string)($GLOBALS['config']['app_name'] ?? 'PolStock'); ?>
    <h2>Site name &amp; logo</h2>
    <p class="muted small">Shown in the header and the browser tab; the name also in exports.</p>
    <p class="brand-preview" id="brand-preview"><span></span> <strong></strong></p>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="site_name">
        <label>Name
            <input type="text" name="app_name" id="app-name" value="<?= h((string)setting_get('app_name', '')) ?>" maxlength="60"
                   placeholder="<?= h($defaultName) ?>">
        </label>
        <p class="muted small hint-under">Leave empty to use the default “<?= h($defaultName) ?>”.</p>
        <label>Logo
            <input type="text" name="app_icon" id="app-icon" value="<?= h((string)setting_get('app_icon', '')) ?>" maxlength="8"
                   placeholder="📦" class="icon-input">
        </label>
        <div class="icon-picker" id="logo-picker">
            <?php foreach (LOCATION_ICON_CHOICES as $ic): ?>
                <button type="button" class="icon-choice" data-icon="<?= h($ic) ?>"><?= h($ic) ?></button>
            <?php endforeach; ?>
        </div>
        <p class="muted small hint-under">Pick one or type any emoji; leave empty for 📦.</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</div>
<script>
    // Live preview of logo + name; the picker fills the logo field
    (function () {
        const icon = document.getElementById('app-icon'), name = document.getElementById('app-name');
        const prev = document.getElementById('brand-preview'), picker = document.getElementById('logo-picker');
        const sync = () => {
            prev.querySelector('span').textContent = icon.value.trim() || '📦';
            prev.querySelector('strong').textContent = name.value.trim() || name.placeholder;
            picker.querySelectorAll('.icon-choice').forEach(b => b.classList.toggle('on', b.dataset.icon === icon.value.trim()));
        };
        picker.addEventListener('click', e => {
            const b = e.target.closest('.icon-choice');
            if (b) { icon.value = b.dataset.icon; sync(); }
        });
        [icon, name].forEach(el => el.addEventListener('input', sync));
        sync();
    })();
</script>

<div class="card narrow" id="currency">
    <?php $cur = site_currency(); ?>
    <h2>Currency</h2>
    <p class="muted small">Used by all custom fields of the kind <em>Currency</em> (e.g. purchase price).
        Current: <strong><?= h($cur['code']) ?></strong> · example <strong id="money-example"><?= h(format_money('1234.56')) ?></strong></p>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="currency">
        <label>Currency
            <select name="currency" id="currency-code">
                <?php foreach (CURRENCIES as $code => [$symbol, $decimals]): ?>
                    <option value="<?= $code ?>" data-symbol="<?= h($symbol) ?>" data-decimals="<?= $decimals ?>"<?= $cur['code'] === $code ? ' selected' : '' ?>><?= $code ?> (<?= h($symbol) ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Number format
            <select name="currency_format" id="currency-format">
                <?php foreach (CURRENCY_FORMATS as $key => $fmt): ?>
                    <option value="<?= $key ?>"<?= $cur['format'] === $key ? ' selected' : '' ?>><?= h(format_money('1234.56', ['code' => $cur['code'], 'symbol' => $cur['symbol'], 'decimals' => 2, 'format' => $key])) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <p class="muted small hint-under">Changing the currency only changes how amounts are shown; stored amounts are not converted.</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</div>
<script>
    // Live example; the format list shows the chosen currency symbol
    (function () {
        const code = document.getElementById('currency-code'), format = document.getElementById('currency-format');
        const example = document.getElementById('money-example');
        const formats = <?= json_encode(array_map(fn($f) => ['dec' => $f[0], 'thou' => $f[1], 'pattern' => $f[2]], CURRENCY_FORMATS), JSON_UNESCAPED_UNICODE) ?>;
        const fmt = (key, symbol, decimals) => {
            const f = formats[key];
            let [int, frac] = (1234.56).toFixed(decimals).split('.');
            int = int.replace(/\B(?=(\d{3})+(?!\d))/g, f.thou);
            return f.pattern.replace('%a', frac ? int + f.dec + frac : int).replace('%s', symbol);
        };
        const sync = () => {
            const o = code.options[code.selectedIndex];
            [...format.options].forEach(opt => opt.textContent = fmt(opt.value, o.dataset.symbol, 2));
            example.textContent = fmt(format.value, o.dataset.symbol, +o.dataset.decimals);
        };
        code.addEventListener('change', sync);
        format.addEventListener('change', sync);
        sync();
    })();
</script>

<div class="card narrow" id="features">
    <h2>Features</h2>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="features">
        <label class="check"><input type="checkbox" name="shopping" value="1"<?= shopping_enabled() ? ' checked' : '' ?>> Shopping list</label>
        <p class="muted small hint-under">Switched off, the shopping list disappears from the menu, the dashboard, the item pages,
            the app shortcuts and the help. The lists are kept and come back when it is switched on again.</p>
        <label>Location tree: levels shown expanded
            <input type="number" name="expand_levels" min="0" max="20" value="<?= locations_expand_levels() ?>" class="input-num"></label>
        <p class="muted small hint-under">On the Locations page and under Sub-locations, deeper levels start folded (▸ opens them).
            0 = everything folded.</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</div>

<div class="card narrow" id="ean-sources">
    <h2>Barcode lookup</h2>
    <p class="muted small">When a product barcode (EAN/UPC) is scanned that no item has (in its EAN field or as its ID), these public databases are asked,
        from top to bottom, for the product's name, brand and photo. Each lookup sends the barcode to that site.</p>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="ean_sources">
        <?php $enabled = ean_sources_enabled(); foreach (ean_sources_all() as $name => $home): ?>
            <label class="check"><input type="checkbox" name="sources[]" value="<?= h($name) ?>"<?= in_array($name, $enabled, true) ? ' checked' : '' ?>>
                <?= h($name) ?> <a class="muted small" href="<?= h($home) ?>" target="_blank" rel="noopener noreferrer"><?= h(parse_url($home, PHP_URL_HOST)) ?></a></label>
        <?php endforeach; ?>
        <p class="muted small hint-under">Open Library, Deutsche Nationalbibliothek, Bibliothèque nationale de France and Google Books are asked only for books (ISBN barcodes starting with 978 or 979), first;
            they give the title, authors, publisher, year, pages, series and cover (the BnF only for French-language ISBNs: it is slow).</p>
        <p class="muted small hint-under">UPCitemdb allows about 100 free lookups a day. With all sites off, barcodes are not looked up; you can still create items with a barcode as ID.</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</div>

<div class="card narrow" id="public-url">
    <h2>Public URL for QR codes</h2>
    <p class="muted small">QR labels link to this address, so it must be reachable from your phone.
        Leave empty to use the address you are browsing with (<code><?= h(detected_base_url()) ?></code>).</p>
    <?php if ($urlError): ?><div class="alert alert-error"><?= h($urlError) ?></div><?php endif; ?>
    <?php if (is_local_url(public_base_url())): ?>
        <div class="alert alert-warning">The current address <strong><?= h(public_base_url()) ?></strong> only works on this computer. Phones can't open it.</div>
    <?php elseif (cfg('force_https') && str_starts_with(strtolower(public_base_url()), 'http://')): ?>
        <div class="alert alert-warning">The site only allows HTTPS, but QR labels link to <strong><?= h(public_base_url()) ?></strong>. They still work (they are redirected), but enter an <code>https://</code> address here for new labels.</div>
    <?php endif; ?>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="public_url">
        <label>Public URL
            <input type="text" name="public_url" value="<?= h(setting_get('public_url', '')) ?>" placeholder="<?= h($suggested ?? 'http://192.168.1.20:8000/') ?>">
        </label>
        <?php if ($suggested): ?><p class="muted small">Suggestion from this computer's network address: <code><?= h($suggested) ?></code></p><?php endif; ?>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</div>

<?php layout_footer();
