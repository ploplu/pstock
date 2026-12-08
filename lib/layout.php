<?php
declare(strict_types=1);

/** Icons of the main menu entries (and of the "Advanced" bar). */
const NAV_ICONS = [
    'dashboard' => '🏠', 'items' => '📦', 'locations' => '📍', 'shopping' => '🛒',
    'advanced' => '🧰', 'labels' => '🏷️', 'activity' => '🕘', 'network' => '🌐', 'packing' => '🎒', 'batch' => '🔁', 'trash' => '🗑️', 'admin' => '⚙️',
    // admin bar: the groups and their pages
    'Settings' => '⚙️', 'Users' => '👥', 'Locations' => '📍', 'Items' => '📦', 'Import' => '📥',
    'admin-site' => '🏠', 'admin-themes' => '🎨', 'admin-mail' => '✉️', 'admin-backup' => '💾', 'admin-import' => '📥', 'admin-photo-import' => '🖼️', 'admin-network-import' => '🌐','admin-library' => '🗃️', 'admin-translations' => '🌍', 'admin-update' => '🔄',
    'admin-users' => '👤', 'admin-collections' => '🗂️', 'admin-audit' => '📜',
    'admin-locations' => '📍', 'admin-location-types' => '🏷️',
    'admin-categories' => '📁', 'admin-types' => '🔖', 'admin-item-fields' => '📝', 'admin-fields' => '🧩', 'admin-alerts' => '⏰', 'admin-health' => '🩺', 'admin-tags' => '🏷',
];

/** $trail: breadcrumb names between the section and this page (e.g. the parent locations), for the browser title. */
function layout_header(string $title, string $active = '', array $trail = []): void
{
    $r = ROOT;
    $app = h(cfg('app_name'));
    $user = current_user();
    $nav = $user ? ['dashboard' => ['', 'Dashboard'], 'items' => ['items', 'Items'], 'locations' => ['locations', 'Locations']]
        + (shopping_enabled() ? ['shopping' => ['shopping', 'Shopping']] : []) : [];
    // "Advanced" dropdown in the main menu
    $advanced = $user ? ['labels' => ['labels', 'Labels'], 'activity' => ['activity', 'Activity']]
        + (q("SELECT 1 FROM custom_fields WHERE field_type IN ('ip', 'nic') LIMIT 1")->fetchColumn() ? ['network' => ['network', 'Network']] : []) // only with IP or NIC fields
        + ['packing' => ['packing', 'Packing lists']]
        + (can_edit_anything() ? ['batch' => ['batch', 'Batch scan']] : [])
        + (can_edit_anything() ? ['trash' => ['trash', 'Recycle bin']] : []) : [];
    if (is_admin()) {
        $nav['admin'] = ['admin/', 'Admin'];
    } elseif (can_audit()) {
        $nav['admin'] = ['admin/audit', 'Audit log']; // the only admin page open to non-admins
    }
    $section = str_starts_with($active, 'admin') ? 'admin' : $active;
    // Browser title: site name › section › breadcrumbs › page, e.g. "PolStock › Locations › House › Garage"
    $sectionLabel = ($nav + $advanced)[$section][1] ?? null;
    $crumbs = array_merge([cfg('app_name')], $sectionLabel !== null && $sectionLabel !== $title ? [t($sectionLabel)] : [], $trail, [t($title)]);
    i18n_start(); // translate the page (lib/i18n.php)
    ?>
<!doctype html>
<html lang="<?= h(lang_current()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= implode(' › ', array_map('h', $crumbs)) ?></title>
    <?php // installable app: manifest.php, the icons from tools/make_icons.php and the service worker sw.js ?>
    <link rel="manifest" href="<?= $r ?>manifest">
    <meta name="theme-color" content="#ffffff">
    <link rel="apple-touch-icon" href="<?= $r ?>assets/icons/apple-touch-icon.png">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="<?= $app ?>">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register(<?= json_encode($r . 'sw.js') ?>, { scope: <?= json_encode($r) ?> }).catch(function () { /* the site works without it */ });
            });
        }
    </script>
    <?php // ?v=<file time>: a changed file gets a new URL, so browsers and the service worker never use an old copy ?>
    <link rel="stylesheet" href="<?= $r ?>assets/style.css?v=<?= (int)@filemtime(APP_DIR . '/assets/style.css') ?>">
    <?= theme_style_tag() ?>
    <?php // the logo emoji doubles as favicon (inline SVG, no file needed) ?>
    <link rel="icon" href="data:image/svg+xml,<?= rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><text y=".9em" font-size="90">' . htmlspecialchars(app_icon(), ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</text></svg>') ?>">
</head>
<body>
<header class="topbar">
    <div class="wrap topbar-inner">
        <?php // installed app (no browser bar): its own back button, shown by CSS only in standalone mode ?>
        <button type="button" class="btn btn-sm btn-ghost app-back" aria-label="Back"
                onclick="history.length > 1 ? history.back() : (location.href = <?= h(json_encode($r)) ?>)">←</button>
        <a class="brand" href="<?= $r ?>"><?= h(app_icon()) ?> <?= $app ?></a>
        <?php $icon = fn(string $key): string => '<span class="menu-icon" aria-hidden="true">' . (NAV_ICONS[$key] ?? '') . '</span>'; ?>
        <nav class="mainnav">
            <?php foreach ($nav as $key => [$href, $label]):
                if ($key === 'admin') continue; // after "Advanced" ?>
                <a href="<?= $r . $href ?>" class="<?= $section === $key ? 'active' : '' ?>"><?= $icon($key) ?><?= h($label) ?></a>
            <?php endforeach; ?>
            <?php if ($advanced): // like Admin: opens the first page, the bar below lists the others ?>
                <a href="<?= $r . reset($advanced)[0] ?>" class="<?= isset($advanced[$section]) ? 'active' : '' ?>"><?= $icon('advanced') ?>Advanced</a>
            <?php endif; ?>
            <?php if (isset($nav['admin'])): ?>
                <a href="<?= $r . $nav['admin'][0] ?>" class="<?= $section === 'admin' ? 'active' : '' ?>"><?= $icon('admin') ?><?= h($nav['admin'][1]) ?></a>
            <?php endif; ?>
        </nav>
        <?php if ($user && ($cols = switchable_collections())): $activeCol = active_collection_id(); ?>
            <form method="get" class="col-switch" title="Active collection">
                <?php foreach ($_GET as $k => $v): if ($k !== 'use_collection' && is_string($v)): ?>
                    <input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>">
                <?php endif; endforeach; ?>
                <select name="use_collection" onchange="this.form.submit()" aria-label="Active collection">
                    <?php if (count($cols) > 1 || is_admin()): ?>
                        <option value="0"><?= is_admin() ? 'All collections' : 'All my collections' ?></option>
                    <?php endif; ?>
                    <?php foreach ($cols as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"<?= $activeCol === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?><?= can_edit_collection((int)$c['id']) ? '' : ' (view)' ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-sm">OK</button></noscript>
            </form>
        <?php endif; ?>
        <?php if ($user): ?>
            <?php // on a location page, scanned new barcodes go into that location (like "+ New item") ?>
            <a class="btn btn-sm" href="<?= h(url('scan', [], $GLOBALS['new_item_query'] ?? [])) ?>" title="Scan a QR code or barcode" data-shortcut="s">📷<span class="hide-sm"> Scan</span></a>
        <?php endif; ?>
        <?php if ($user && new_item_collection()[0]): ?>
            <a class="btn btn-primary btn-sm" href="<?= h(url('item_edit', [], $GLOBALS['new_item_query'] ?? [])) ?>" title="New item" data-shortcut="n">+<span class="hide-sm"> New item</span></a>
        <?php endif; ?>
        <?php if ($user):
            // Help opens the page about the current section
            $helpScripts = ['bulk_edit' => 'bulk-edit', 'export' => 'export', 'ean' => 'scanner', 'account' => 'getting-started'];
            $helpPages = ['items' => 'items', 'scan' => 'scanner', 'labels' => 'labels', 'locations' => 'locations', 'shopping' => 'shopping', 'network' => 'network', 'trash' => 'items',
                'admin-collections' => 'collections', 'admin-alerts' => 'date-alerts', 'admin-locations' => 'locations',
                'admin-location-types' => 'locations', 'dashboard' => 'getting-started'];
            $helpPage = $helpScripts[basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php')]
                ?? $helpPages[$active] ?? (str_starts_with($active, 'admin') ? 'admin' : null);
            if ($helpPage !== null && !is_file(APP_DIR . "/docs/$helpPage.md")) {
                $helpPage = null;
            }
            ?>
            <details class="usermenu">
                <summary title="<?= h($user['username']) ?>"><?= user_avatar($user, 26) ?><span class="hide-sm"><?= h(user_display_name($user)) ?></span></summary>
                <div class="usermenu-pop">
                    <a href="<?= $r ?>account"<?= $active === 'account' ? ' class="active"' : '' ?>><span class="menu-icon" aria-hidden="true">👤</span> My account</a>
                    <a href="<?= h(url('help', $helpPage ? ['id' => $helpPage] : [])) ?>"<?= $active === 'help' ? ' class="active"' : '' ?>><span class="menu-icon" aria-hidden="true">❓</span> Help</a>
                    <a href="<?= h(url('logout', ['t' => csrf_token()])) ?>"><span class="menu-icon" aria-hidden="true">🚪</span> Log out</a>
                </div>
            </details>
        <?php endif; ?>
    </div>
    <?php if (isset($advanced[$section]) && count($advanced) > 1): ?>
        <div class="subbar">
            <div class="wrap subbar-inner">
                <?php foreach ($advanced as $key => [$href, $label]): ?>
                    <a href="<?= $r . $href ?>" class="<?= $section === $key ? 'active' : '' ?>"><?= $icon($key) ?><?= h($label) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($section === 'admin' && is_admin()):
        // Admin pages in groups: the bar shows the groups, a second row the pages of the current group
        $groups = [
            // the site itself
            'Settings'  => ['admin' => ['admin/', 'Site'], 'admin-themes' => ['admin/themes', 'Themes'], 'admin-mail' => ['admin/mail', 'Mail'], 'admin-backup' => ['admin/backup', 'Backup'],
                            'admin-translations' => ['admin/translations', 'Translations'], 'admin-update' => ['admin/update', 'Update']],
            // who may see what, and who did what
            'Users'     => ['admin-users' => ['admin/users', 'Users'], 'admin-collections' => ['admin/collections', 'Collections'],
                            'admin-audit' => ['admin/audit', 'Audit log']],
            'Locations' => ['admin-locations' => ['admin/locations', 'Locations'], 'admin-location-types' => ['admin/location_types', 'Location types']],
            // how items are described (date alerts check the custom date fields)
            'Items'     => ['admin-categories' => ['admin/categories', 'Categories'], 'admin-types' => ['admin/types', 'Types'],
                            'admin-item-fields' => ['admin/item_fields', 'Item fields'], 'admin-fields' => ['admin/fields', 'Custom fields'],
                            'admin-alerts' => ['admin/alerts', 'Date alerts'], 'admin-tags' => ['admin/tags', 'Tags'], 'admin-library' => ['admin/library', 'Picture library'], 'admin-health' => ['admin/health', 'Data check']],
            // data from files: items and locations (CSV), photos (zip), IP and MAC addresses (CSV)
            'Import'    => ['admin-import' => ['admin/import', 'CSV import'], 'admin-photo-import' => ['admin/photo_import', 'Photo import'],
                            'admin-network-import' => ['admin/network_import', 'Network import']],
        ];
        if (!can_audit()) {
            unset($groups['Users']['admin-audit']);
        }
        $current = null;
        foreach ($groups as $g => $pages) {
            if (isset($pages[$active])) {
                $current = $g;
            }
        }
        ?>
        <div class="subbar">
            <div class="wrap subbar-inner">
                <?php foreach ($groups as $g => $pages): ?>
                    <a href="<?= $r . reset($pages)[0] ?>" class="<?= $current === $g ? 'active' : '' ?>"><?= $icon($g) ?><?= h($g) ?></a>
                <?php endforeach; ?>
            </div>
            <?php if ($current !== null && count($groups[$current]) > 1): ?>
                <div class="wrap subbar-inner subtabs">
                    <?php foreach ($groups[$current] as $key => [$href, $label]): ?>
                        <a href="<?= $r . $href ?>" class="<?= $active === $key ? 'active' : '' ?>"><?= $icon($key === 'admin' ? 'admin-site' : $key) ?><?= h($label) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</header>
<main class="wrap">
    <?= flashes_html() ?>
<?php
}

function layout_footer(): void
{
    ?>
</main>
<script src="<?= ROOT ?>assets/vendor/qrcode.min.js?v=<?= (int)@filemtime(APP_DIR . '/assets/vendor/qrcode.min.js') ?>"></script>
<script src="<?= ROOT ?>assets/qr.js?v=<?= (int)@filemtime(APP_DIR . '/assets/qr.js') ?>"></script>
<script src="<?= ROOT ?>assets/copy.js?v=<?= (int)@filemtime(APP_DIR . '/assets/copy.js') ?>"></script>
<?php if (current_user()): ?>
<dialog class="shortcuts-help" id="shortcuts-help" data-items="<?= h(url('items')) ?>">
    <h2>Keyboard shortcuts</h2>
    <dl class="props">
        <dt><kbd>/</kbd></dt><dd>Search items</dd>
        <dt><kbd>n</kbd></dt><dd>New item</dd>
        <dt><kbd>e</kbd></dt><dd>Edit this item or location</dd>
        <dt><kbd>s</kbd></dt><dd>Scanner</dd>
        <dt><kbd>?</kbd></dt><dd>This list</dd>
    </dl>
    <p class="muted small">Not while typing in a field.</p>
    <div class="form-actions"><button type="button" class="btn shortcuts-close">Close</button></div>
</dialog>
<script src="<?= ROOT ?>assets/shortcuts.js?v=<?= (int)@filemtime(APP_DIR . '/assets/shortcuts.js') ?>"></script>
<?php endif; ?>
<script>
    // User menu: closed by a click outside it or Escape
    (function () {
        const menu = document.querySelector('.topbar details.usermenu');
        if (!menu) return;
        document.addEventListener('click', e => { if (!e.target.closest('.usermenu')) menu.open = false; });
        document.addEventListener('keydown', e => { if (e.key === 'Escape') menu.open = false; });
    })();
    // Dropdown menus in the page (details.dropdown, e.g. "Advanced" on the item page): the same
    document.addEventListener('click', e => document.querySelectorAll('details.dropdown[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; }));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('details.dropdown[open]').forEach(d => d.open = false); });
</script>
<script>
    // Confirmation for destructive forms
    document.querySelectorAll('form[data-confirm]').forEach(f => f.addEventListener('submit', e => {
        if (!confirm(f.dataset.confirm)) e.preventDefault();
    }));
</script>
</body>
</html>
<?php
}
