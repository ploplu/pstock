<?php
// Guest page of an item (/guest/t/<token>): public and read-only, for people without an account (a holiday flat, the
// office kitchen, shared tools). Shows the item's name, its photos, the guest text (Markdown) and the custom fields
// marked "Show on guest pages" — nothing else (no location, history or other items). The item page creates, renews or
// removes the secret link; retired items and items of a category with guest pages switched off have no guest page. ?img=<photo id> serves one of that item's photos.
const PUBLIC_PAGE = true;
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/markdown.php';

$token = (string)($_GET['t'] ?? '');
$item = preg_match('/^[a-f0-9]{32}$/', $token)
    ? q('SELECT * FROM items WHERE guest_token = ? AND retired_on IS NULL', [$token])->fetch()
    : false;
if ($item && !item_feature($item, 'feat_guest')) {
    $item = false; // switched off for its category (Admin → Item categories)
}
if (!$item) {
    http_response_code(404);
    layout_header(t('Not found'));
    echo '<div class="card empty"><h1>' . h(t('Not found')) . '</h1><p class="muted">' . h(t('This guest page does not exist (any more).')) . '</p></div>';
    layout_footer();
    exit;
}
$id = (int)$item['id'];
header('X-Robots-Tag: noindex, nofollow');

// a photo of this item
if (isset($_GET['img'])) {
    $img = q('SELECT file FROM item_images WHERE id = ? AND item_id = ?', [(int)$_GET['img'], $id])->fetch();
    $path = $img ? image_dir() . '/' . basename($img['file']) : '';
    if (!empty($_GET['th']) && $img && ($thumb = image_thumb_path($img['file']))) {
        $path = $thumb;
    }
    $mime = $path !== '' && is_file($path) ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : '';
    if (!isset(IMAGE_MIMES[$mime])) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

$images = item_images($id);
$fields = array_values(array_filter(custom_fields_for_item($item['category_id'] !== null ? (int)$item['category_id'] : null, item_collection_id($item)),
    fn($f) => !empty($f['guest_visible'])));
$values = q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
// links in the guest text: only web, mail and phone links
$safeLink = fn(string $href): string => preg_match('~^(https?://|mailto:|tel:)~i', $href) ? $href : '#';
$text = trim((string)$item['guest_text']) !== '' ? markdown_render((string)$item['guest_text'], $safeLink)['html'] : '';
$imgUrl = fn(array $im, bool $thumb = false) => url('guest', [], ['t' => $token, 'img' => (int)$im['id']] + ($thumb ? ['th' => 1] : []));

layout_header($item['name']);
?>
<div class="guest-page">
    <h1><?= h($item['name']) ?></h1>
    <?php if ($item['brand'] || $item['model']): ?><p class="muted"><?= h(trim($item['brand'] . ' ' . $item['model'])) ?></p><?php endif; ?>

    <?php if ($images): ?>
        <div class="guest-photos">
            <?php foreach ($images as $im): ?>
                <a href="<?= h($imgUrl($im)) ?>" target="_blank" rel="noopener"><img src="<?= h($imgUrl($im, true)) ?>" alt="<?= h((string)($im['label'] ?: $item['name'])) ?>" loading="lazy"></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($text !== ''): ?><div class="card guest-text help-body"><?= $text ?></div><?php endif; ?>

    <?php if ($fields): ?>
        <div class="card">
            <dl class="props">
                <?php foreach ($fields as $f): if (trim((string)($values[$f['id']] ?? '')) === '' && $f['field_type'] !== 'ip') continue; ?>
                    <dt><?= h($f['name']) ?></dt>
                    <dd><?= field_display($f, $values[$f['id']] ?? null) ?></dd>
                <?php endforeach; ?>
            </dl>
        </div>
    <?php endif; ?>

    <?php if ($text === '' && !$fields && !$images): ?><p class="muted"><?= h(t('No information for guests yet.')) ?></p><?php endif; ?>
</div>
<?php layout_footer();
