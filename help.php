<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/markdown.php';

// Help: renders the user guide in docs/*.md. /help = docs/index.md, /help/scanner = docs/scanner.md

const HELP_DIR = APP_DIR . '/docs';
// Order of the pages in the side menu (other .md files follow alphabetically)
const HELP_ORDER = ['index', 'getting-started', 'items', 'bulk-edit', 'collections', 'locations', 'labels', 'scanner',
    'network', 'books', 'shopping', 'export', 'date-alerts', 'install-app', 'admin'];

$page = (string)($_GET['id'] ?? 'index');
if (!preg_match('/^[a-z0-9-]{1,40}$/', $page) || !is_file(HELP_DIR . "/$page.md") || ($page === 'shopping' && !shopping_enabled())) {
    not_found('This help page does not exist.');
}

// All pages with their titles (first "# " line)
$pages = [];
foreach (glob(HELP_DIR . '/*.md') as $file) {
    $name = basename($file, '.md');
    if (!preg_match('/^[a-z0-9-]{1,40}$/', $name) || ($name === 'shopping' && !shopping_enabled())) {
        continue;
    }
    preg_match('/^#\s+(.+)$/m', (string)file_get_contents($file, false, null, 0, 2000), $m);
    $pages[$name] = trim($m[1] ?? ucfirst(str_replace('-', ' ', $name)));
}
uksort($pages, function ($a, $b) {
    $ia = array_search($a, HELP_ORDER, true);
    $ib = array_search($b, HELP_ORDER, true);
    return [$ia === false ? 999 : $ia, $a] <=> [$ib === false ? 999 : $ib, $b];
});

// Links: "scanner" or "scanner#section" → that help page; "#section" stays; full URLs stay
$link = function (string $target) use ($pages): string {
    if (preg_match('~^([a-z0-9-]+)(?:\.md)?(#[\w-]*)?$~', $target, $m) && isset($pages[$m[1]])) {
        return url('help', $m[1] === 'index' ? [] : ['id' => $m[1]]) . ($m[2] ?? '');
    }
    return preg_match('~^(https?://|mailto:|#|/)~i', $target) ? $target : '#';
};
$doc = markdown_render((string)file_get_contents(HELP_DIR . "/$page.md"), $link);

layout_header($doc['title'] ?: $pages[$page], 'help', $page === 'index' ? [] : ['Help']);
?>
<div class="help-layout">
    <nav class="help-nav card" aria-label="Help pages">
        <h2>Help</h2>
        <ul>
            <?php foreach ($pages as $name => $label): ?>
                <li><a href="<?= h(url('help', $name === 'index' ? [] : ['id' => $name])) ?>"<?= $name === $page ? ' class="active" aria-current="page"' : '' ?>><?= h($label) ?></a>
                    <?php if ($name === $page && count($doc['toc']) > 1): ?>
                        <ul class="help-toc">
                            <?php foreach ($doc['toc'] as $t): if ($t['level'] === 2): ?>
                                <li><a href="#<?= h($t['id']) ?>"><?= strip_tags(markdown_inline($t['text'], $link)) /* already escaped */ ?></a></li>
                            <?php endif; endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>
    <article class="help-content card">
        <?= $doc['html'] ?>
    </article>
</div>
<?php layout_footer();
