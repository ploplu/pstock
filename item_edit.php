<?php
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/ean.php'; // barcode / ISBN fields and lookup

$id = (int)($_GET['id'] ?? 0);
$locations = locations_all();
$categories = item_categories_all();
$categoryIds = array_map(fn($t) => (int)$t['id'], $categories);
$allFields = custom_fields_all();

$item = [
    'code'        => '',
    'name'        => '',
    'active'      => 1,
    'brand'       => '',
    'model'       => '',
    'type'        => '',
    'quantity'    => 1,
    'purchase_from'  => '',
    'purchase_price' => null,
    'location_id' => isset($_GET['location']) ? (int)$_GET['location'] : null,
    'category_id' => null,
    'parent_id'   => null,
    'collection_id' => null,
    'insert_date' => date('Y-m-d'),
    'buy_date'    => '',
    'best_before' => '',
    'unit'        => '',
    'comment'     => '',
];
$values = [];
$tags = [];
$images = []; // existing images (own when editing, the source's when duplicating)

$sourceId = $id ?: (int)($_GET['clone'] ?? 0);
if ($sourceId) {
    $row = q('SELECT * FROM items WHERE id = ?', [$sourceId])->fetch();
    if (!$row) {
        not_found('This item does not exist.');
    }
    if ($id ? !can_edit_collection(item_collection_id($row)) : !can_view_collection(item_collection_id($row))) {
        forbidden('You cannot edit items of this collection.');
    }
    $item = $row;
    $values = q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [$sourceId])->fetchAll(PDO::FETCH_KEY_PAIR);
    $tags = item_tags($sourceId);
    $images = item_images($sourceId);
    if (!$id) { // cloning
        $item['name'] .= ' (copy)';
        $item['code'] = '';
        $item['active'] = 1; // a copy always starts active
        $item['insert_date'] = date('Y-m-d');
    }
}

// New and duplicated items go into the active collection (or the only one the user can edit)
if (!$id) {
    [$ok, $cid, $why] = new_item_collection();
    if (!$ok) {
        forbidden($why);
    }
    $item['collection_id'] = $cid;
}

// "Add sub-item": ?parent=<id> prefills the parent (and with it the location)
if (!$id && !$sourceId && ($pid = (int)($_GET['parent'] ?? 0))) {
    $p = q('SELECT * FROM items WHERE id = ?', [$pid])->fetch();
    if ($p && can_edit_collection(item_collection_id($p))) {
        $item['parent_id'] = (int)$p['id'];
        $item['location_id'] = $p['location_id'];
        $item['collection_id'] = $p['collection_id']; // a sub-item is in its parent's collection
    }
}
$parentCode = $item['parent_id'] ? (string)q('SELECT code FROM items WHERE id = ?', [$item['parent_id']])->fetchColumn() : '';

// A new item (not a copy) starts with the default category of its collection (Admin → Collections)
if (!$sourceId && $item['collection_id'] !== null) {
    $default = q('SELECT c.default_category_id FROM collections c JOIN item_categories t ON t.id = c.default_category_id WHERE c.id = ?',
        [(int)$item['collection_id']])->fetchColumn();
    if ($default) {
        $item['category_id'] = (int)$default;
    }
}

// Default values of new items (Admin → Item fields, per collection kind); a ?location=, the parent's location and the
// collection's default category take precedence
if (!$sourceId) {
    $newKind = item_kind($item);
    foreach (item_field_defaults($newKind) as $k => $v) {
        if (($k === 'location' && $item['location_id']) || ($k === 'category' && $item['category_id']) || ($k === 'unit' && $newKind !== 'food')) {
            continue;
        }
        item_apply_default($item, $tags, $k, $v);
    }
    // food quantities count pieces unless a default unit is set (Admin → Item fields)
    if ($newKind === 'food' && trim((string)$item['unit']) === '') {
        $item['unit'] = 'pcs';
    }
    // default values of custom fields (Admin → Custom fields); fields of other categories stay hidden and unsent
    foreach (custom_fields_all() as $f) {
        if ((string)($f['default_value'] ?? '') !== '' && !isset($values[(int)$f['id']])) {
            $values[(int)$f['id']] = $f['default_value'];
        }
    }
}

// From a scanned barcode (ean.php): the barcode goes into the EAN custom field (the ID is generated as usual), or becomes
// the ID when no EAN field applies to the item; the product name (public databases) becomes the name
$eanNote = '';
if (!$sourceId && !is_post() && isset($_GET['ean'])) {
    require_once __DIR__ . '/lib/ean.php';
    $ean = preg_replace('/\D/', '', (string)$_GET['ean']);
    if (ean_valid($ean)) {
        // every EAN field gets it, so it is still there when another category is chosen in the form
        foreach (ean_fields() as $f) {
            $values[(int)$f['id']] = $ean;
        }
        if (!ean_field_for($item['category_id'] !== null ? (int)$item['category_id'] : null, item_collection_id($item))) {
            if (q('SELECT 1 FROM items WHERE code = ? COLLATE NOCASE', [$ean])->fetchColumn()) {
                $eanNote = "Another item already uses the barcode $ean as its ID, so this one gets a generated ID.";
            } else {
                $item['code'] = $ean;
            }
        }
        if ($product = ean_lookup($ean, true)) {
            $item['name'] = $product['name'];
            $brand = ean_item_brand($product, custom_fields_for_item($item['category_id'] !== null ? (int)$item['category_id'] : null, item_collection_id($item)));
            if ($brand !== '' && trim((string)$item['brand']) === '') {
                $item['brand'] = $brand;
            }
            // custom fields named like Brand, Package quantity or Description
            $values = ean_custom_field_values($product, custom_fields_all()) + $values;
        }
    }
}

// The product photo of a scanned barcode is offered as the item's first photo; the server downloads it on save
// (from the cached lookup, never from a URL sent by the browser; usually prefetched already by the barcode page)
// "🔎 Look up" in the form (ISBN / EAN field, see the script below) sends the looked-up code as ean_code, so the
// photo of a new item is offered again after a form error and downloaded on save
$eanPhoto = null;
$eanFrom = !$id && !$sourceId && isset($_GET['ean']) ? (string)$_GET['ean'] : (!$id && is_post() ? trim((string)($_POST['ean_code'] ?? '')) : '');
if ($eanFrom !== '') {
    require_once __DIR__ . '/lib/ean.php';
    $eanCode = ean_normalize($eanFrom);
    $eanProduct = $eanCode !== null ? ean_lookup($eanCode, true) : null;
    if ($eanProduct && ean_photo_url($eanProduct) !== '') {
        $eanPhoto = ['ean' => $eanCode, 'url' => ean_photo_url($eanProduct), 'preview' => $eanProduct['image'] ?: ean_photo_url($eanProduct),
                     'source' => $eanProduct['source']];
    }
}

// The collection kind (items / food) decides the field layout; hidden fields keep their stored values
$kind = item_kind($item);
$shown = fn(string $k): bool => !item_field_hidden($k, $kind);

$errors = [];

// "🔎 Look up" next to an ISBN / EAN field (script below): the product or book from the public databases (lib/ean.php),
// answered as JSON — the name, the brand and the custom field values; the script fills in only empty fields
if (is_post() && ($_POST['action'] ?? '') === 'isbn_lookup') {
    require_once __DIR__ . '/lib/ean.php';
    header('Content-Type: application/json; charset=utf-8');
    $answer = function (array $data): never {
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    $typed = trim((string)($_POST['code'] ?? ''));
    $code = ean_normalize($typed);
    if ($code === null) {
        $answer(['ok' => false, 'message' => t('“{name}” is no valid ISBN or barcode: check the digits.', ['name' => mb_substr($typed, 0, 40)])]);
    }
    session_write_close(); // the lookup can take a few seconds: other pages don't wait for it
    $product = ean_lookup($code);
    if (!$product) {
        $answer(['ok' => false, 'ean' => $code, 'message' => t('Not found in {list}.', ['list' => implode(', ', ean_sources_enabled()) ?: '—'])]);
    }
    $category = (int)($_POST['category_id'] ?? 0) ?: null;
    $fieldsById = array_column(custom_fields_all(), null, 'id');
    $fill = [];
    foreach (ean_custom_field_values($product, $fieldsById) as $fid => $v) {
        $fill[$fid] = field_is_list($fieldsById[$fid]) ? field_entries($fieldsById[$fid], $v) : $v; // a list field: its entries
    }
    $photo = ean_photo_url($product);
    $answer(['ok' => true, 'ean' => $code, 'name' => $product['name'],
        'brand' => ean_item_brand($product, custom_fields_for_item($category, item_collection_id($item))),
        'fields' => $fill, 'photo' => $photo !== '' ? ['preview' => $product['image'] ?: $photo, 'source' => $product['source']] : null,
        'message' => t('Filled in from {source}.', ['source' => $product['source']])]);
}

if (is_post()) {
    $auditBefore = $id ? item_snapshot($id) : []; // for the audit log
    if (($_POST['action'] ?? '') === 'delete' && $id) {
        // into the recycle bin (lib/trash.php); its sub-items become top-level items
        $pdo = db();
        $pdo->beginTransaction();
        trash_items([$id]);
        $pdo->commit();
        flash('Item “' . $item['name'] . '” moved to the recycle bin. It can be restored there for ' . TRASH_DAYS . ' days.');
        redirect(url('items'));
    }

    $item['code']        = post_str('code');
    if ($shown('name')) {
        $item['name'] = post_str('name');
    }
    if ($shown('active')) {
        $item['active'] = post_str('active') === '0' ? 0 : 1;
    }
    // hidden fields (Admin → Item fields) are not in the form: they keep their value
    foreach (['brand', 'model', 'purchase_from', 'buy_date', 'insert_date', 'comment', 'best_before'] as $k) {
        if ($shown($k)) {
            $item[$k] = post_str($k);
        } else {
            $item[$k] = (string)($item[$k] ?? '');
        }
    }
    if ($shown('location')) {
        $item['location_id'] = (int)post_str('location_id') ?: null;
    }
    // Part of another item: the location is then the parent's
    $parentCode = $shown('parent') ? post_str('parent_code') : $parentCode;
    $keptParent = $item['parent_id'];
    $item['parent_id'] = null;
    if (!$shown('parent') && $keptParent) {
        // hidden "Part of": the item stays a sub-item, in its parent's location
        $item['parent_id'] = (int)$keptParent;
        $loc = q('SELECT location_id FROM items WHERE id = ?', [$keptParent])->fetchColumn();
        $item['location_id'] = $loc !== false && $loc !== null ? (int)$loc : null;
    } elseif ($parentCode !== '') {
        $parent = item_by_code($parentCode);
        if ($parent && !$id && can_edit_collection(item_collection_id($parent))) {
            $item['collection_id'] = $parent['collection_id']; // a new sub-item goes into its parent's collection
        }
        $err = $parent ? item_parent_error($id, $parent, item_collection_id($item)) : 'No item has the ID “' . $parentCode . '” (Part of).';
        if ($err) {
            $errors[] = $err;
        } else {
            $item['parent_id'] = (int)$parent['id'];
            $item['location_id'] = $parent['location_id'] !== null ? (int)$parent['location_id'] : null;
        }
    }
    if ($shown('category')) {
        $item['category_id'] = (int)post_str('category_id') ?: null;
    }
    if ($shown('type')) {
        $item['type'] = item_type_normalize(post_str('type')) ?? '';
    }
    $item['type'] = (string)($item['type'] ?? '');
    if ($shown('quantity')) {
        $quantityRaw = str_replace(',', '.', post_str('quantity'));
        $item['quantity'] = $quantityRaw;
        if ($kind === 'food') {
            // food: any amount (0 = used up), with a unit
            $item['unit'] = mb_substr(post_str('unit'), 0, 20);
            if ($quantityRaw === '') {
                $item['quantity'] = 1;
            } elseif (!is_numeric($quantityRaw) || (float)$quantityRaw < 0) {
                $errors[] = 'Quantity must be a number (0 or more).';
            }
        } elseif ($quantityRaw === '') {
            $item['quantity'] = 1; // the quantity is at least 1, empty means 1
        } elseif (!is_numeric($quantityRaw) || (float)$quantityRaw < 1) {
            $errors[] = 'Quantity must be a number of at least 1.';
        }
    }
    $priceRaw = $shown('purchase_price') ? post_str('purchase_price') : '';
    if ($shown('purchase_price')) {
        $item['purchase_price'] = $priceRaw;
    }
    if ($priceRaw !== '') {
        $parsedPrice = money_parse($priceRaw);
        if ($parsedPrice === null) {
            $errors[] = 'Purchase price must be an amount, e.g. 129,90.';
        } else {
            $item['purchase_price'] = $parsedPrice;
        }
    }
    if ($shown('tags')) {
        $tags = tags_parse(post_str('tags'));
    }
    // A hidden field that is still empty gets its default value (so hidden mandatory fields are always filled)
    foreach (item_field_defaults($kind) as $k => $v) {
        if ($k === 'unit' || $shown($k)) {
            continue;
        }
        $empty = match ($k) {
            'category'           => $item['category_id'] === null,
            'location'           => !$item['location_id'] && !$item['parent_id'],
            'tags'               => !$tags,
            'active', 'quantity' => false,
            default              => trim((string)($item[$k] ?? '')) === '',
        };
        if ($empty) {
            item_apply_default($item, $tags, $k, $v);
        }
    }

    // Mandatory standard fields (Admin → Item fields, for this collection kind)
    $filled = [
        'brand'          => $item['brand'] !== '',
        'model'          => $item['model'] !== '',
        'type'           => $item['type'] !== '',
        'category'       => $item['category_id'] !== null,
        'best_before'    => $item['best_before'] !== '',
        'buy_date'       => $item['buy_date'] !== '',
        'purchase_from'  => $item['purchase_from'] !== '',
        'purchase_price' => $item['purchase_price'] !== '' && $item['purchase_price'] !== null,
        'tags'           => (bool)$tags,
        'comment'        => $item['comment'] !== '',
    ];
    foreach (ITEM_FIELDS_REQUIRABLE as $rk => $rlabel) {
        // a hidden mandatory field without a default (older layouts) can't be filled in the form: not checked
        if (item_field_required($rk, $kind) && !$filled[$rk] && ($shown($rk) || isset(item_field_defaults($kind)[$rk]))) {
            $errors[] = "“{$rlabel}” is required.";
        }
    }
    if ($item['name'] === '') {
        $errors[] = 'Name is required.';
    }
    if ($item['code'] === '') {
        $item['code'] = item_code_generate();
    } elseif (!valid_item_code($item['code'])) {
        $errors[] = 'The ID may only contain letters, digits, - and _ (max. 32 characters).';
    } elseif (q('SELECT 1 FROM items WHERE code = ? COLLATE NOCASE AND id != ?', [$item['code'], $id])->fetchColumn()) {
        $errors[] = 'Another item already uses the ID “' . $item['code'] . '”.';
    }
    if ($parentCode === '' && (!$item['location_id'] || !isset($locations[$item['location_id']]))) {
        $errors[] = 'Please choose a location.';
    } elseif ($parentCode === '' && !location_takes_items((int)$item['location_id'])) {
        $errors[] = location_no_items_message((int)$item['location_id']);
    }
    if ($item['category_id'] !== null && !in_array($item['category_id'], $categoryIds, true)) {
        $errors[] = 'Invalid item category.';
    }
    if ($item['insert_date'] === '') {
        $item['insert_date'] = date('Y-m-d');
    } elseif (!valid_date($item['insert_date'])) {
        $errors[] = 'Insert date is not a valid date.';
    }
    if ($item['buy_date'] !== '' && !valid_date($item['buy_date'])) {
        $errors[] = 'Purchase date is not a valid date.';
    }
    if ($item['best_before'] !== '' && !valid_date($item['best_before'])) {
        $errors[] = 'Best before is not a valid date.';
    }

    // Images: newly uploaded ones are checked here, ticked existing ones get removed
    $removeImages = array_map('intval', (array)($_POST['remove_images'] ?? []));
    $uploads = [];
    foreach (uploaded_files('images') as $n => $upload) {
        [$ext, $err] = image_check($upload);
        if ($err) {
            $errors[] = $err;
        } elseif ($ext) {
            $uploads[] = [$upload, $ext, $n];
        }
    }
    // Photo labels (optional) and the chosen default photo ("<photo id>" or "new:<n>")
    $imageLabels = array_map(fn($v) => mb_substr(trim((string)$v), 0, 100), (array)($_POST['image_label'] ?? []));
    $newLabels = array_map(fn($v) => mb_substr(trim((string)$v), 0, 100), (array)($_POST['new_label'] ?? []));
    $defaultChoice = (string)($_POST['default_image'] ?? '');
    $libraryPicks = $id ? [] : library_picks(); // pictures of the picture library (Admin → Picture library), for a new item
    if (count($uploads) > 20) {
        $errors[] = 'Please upload at most 20 images at once.';
    }
    if ($errors && $uploads) {
        $errors[] = 'Please select the new images again.';
    }

    // Only fields that apply to the selected category are validated and saved
    $cfPosted = (array)($_POST['cf'] ?? []);
    $newValues = [];
    foreach (custom_fields_for_item($item['category_id'] !== null ? (int)$item['category_id'] : null, item_collection_id($item)) as $f) {
        [$val, $err] = field_validate($f, $cfPosted[$f['id']] ?? '');
        $newValues[(int)$f['id']] = $val;
        if ($err) {
            $errors[] = $err;
        }
    }
    $values = $newValues;

    if (!$errors) {
        // the product photo (barcode scan), downloaded before the transaction
        $eanDownload = $eanPhoto && !empty($_POST['ean_photo']) ? ean_photo_for_item($eanPhoto['ean'], $eanPhoto['url']) : null; // prefetched by the barcode page
        $eanPhotoFailed = $eanPhoto && !empty($_POST['ean_photo']) && !$eanDownload;
        $pdo = db();
        $pdo->beginTransaction();
        $wasNew = !$id;
        $oldCategory = $id ? q('SELECT category_id FROM items WHERE id = ?', [$id])->fetchColumn() : null; // default tasks when it changes
        $addedTasks = [];
        $newFiles = [];
        $data = [
            $item['code'],
            $item['name'],
            $item['brand'] !== '' ? $item['brand'] : null,
            $item['location_id'],
            $item['collection_id'],
            $item['category_id'],
            $item['insert_date'],
            $item['buy_date'] !== '' ? $item['buy_date'] : null,
            $item['comment'] !== '' ? $item['comment'] : null,
            $item['model'] !== '' ? $item['model'] : null,
            (float)$item['quantity'],
            $item['purchase_from'] !== '' ? $item['purchase_from'] : null,
            $item['purchase_price'] !== '' && $item['purchase_price'] !== null ? (float)$item['purchase_price'] : null,
            $item['type'] !== '' ? $item['type'] : null,
            $item['parent_id'],
            (int)$item['active'],
            $item['best_before'] !== '' ? $item['best_before'] : null,
            trim((string)$item['unit']) !== '' ? trim((string)$item['unit']) : null,
        ];
        if ($id) {
            q("UPDATE items SET code = ?, name = ?, brand = ?, location_id = ?, collection_id = ?, category_id = ?, insert_date = ?, buy_date = ?, comment = ?,
               model = ?, quantity = ?, purchase_from = ?, purchase_price = ?, type = ?, parent_id = ?, active = ?, best_before = ?, unit = ?,
               updated_at = datetime('now', 'localtime') WHERE id = ?", [...$data, $id]);
        } else {
            q('INSERT INTO items (code, name, brand, location_id, collection_id, category_id, insert_date, buy_date, comment, model, quantity, purchase_from, purchase_price, type, parent_id, active, best_before, unit)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', $data);
            $id = (int)$pdo->lastInsertId();
        }

        q('DELETE FROM item_field_values WHERE item_id = ?', [$id]);
        foreach ($newValues as $fid => $val) {
            if ($val !== null) {
                q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)', [$id, $fid, $val]);
            }
        }
        tags_save($id, $tags);

        try {
            $order = 0;
            $deleteFiles = [];
            $defaultId = null; // id (in this item) of the photo chosen as default
            foreach ($images as $img) {
                $remove = in_array((int)$img['id'], $removeImages, true);
                $label = array_key_exists($img['id'], $imageLabels) ? $imageLabels[$img['id']] : (string)$img['label'];
                if (!$wasNew) { // editing: drop ticked images, save labels
                    if ($remove) {
                        q('DELETE FROM item_images WHERE id = ? AND item_id = ?', [$img['id'], $id]);
                        $deleteFiles[] = $img['file'];
                    } else {
                        q('UPDATE item_images SET label = ? WHERE id = ?', [$label !== '' ? $label : null, $img['id']]);
                        $order = max($order, (int)$img['sort_order']);
                        if ($defaultChoice === (string)$img['id']) {
                            $defaultId = (int)$img['id'];
                        }
                    }
                } elseif (!$remove && ($copy = image_copy($img['file']))) { // duplicating: copy the kept images with their labels
                    $newFiles[] = $copy;
                    q('INSERT INTO item_images (item_id, file, sort_order, label) VALUES (?, ?, ?, ?)', [$id, $copy, ++$order, $label !== '' ? $label : null]);
                    if ($defaultChoice === (string)$img['id'] || ($defaultChoice === '' && $img['is_default'])) {
                        $defaultId = (int)$pdo->lastInsertId();
                    }
                }
            }
            if ($eanDownload) {
                $newFiles[] = $file = image_save_file($eanDownload[0], $eanDownload[1]);
                q('INSERT INTO item_images (item_id, file, sort_order) VALUES (?, ?, ?)', [$id, $file, ++$order]);
                if ($defaultChoice === 'ean') {
                    $defaultId = (int)$pdo->lastInsertId();
                }
            }
            foreach ($libraryPicks as $pick) { // the item gets its own copy of a library picture
                if ($copy = image_copy($pick['file'])) {
                    $newFiles[] = $copy;
                    q('INSERT INTO item_images (item_id, file, sort_order) VALUES (?, ?, ?)', [$id, $copy, ++$order]);
                    if ($defaultChoice === 'lib:' . $pick['id']) {
                        $defaultId = (int)$pdo->lastInsertId();
                    }
                }
            }
            foreach ($uploads as [$upload, $ext, $n]) {
                $newFiles[] = $file = image_save($upload, $ext);
                $label = $newLabels[$n] ?? '';
                q('INSERT INTO item_images (item_id, file, sort_order, label) VALUES (?, ?, ?, ?)', [$id, $file, ++$order, $label !== '' ? $label : null]);
                if ($defaultChoice === 'new:' . $n) {
                    $defaultId = (int)$pdo->lastInsertId();
                }
            }
            if ($defaultId) {
                q('UPDATE item_images SET is_default = (id = ?) WHERE item_id = ?', [$defaultId, $id]);
            }
            item_images_fix_default($id); // exactly one default (e.g. when the default photo was removed)
            if ($wasNew) {
                $initial = audit_initial(item_snapshot($id));
                if ($sourceId) {
                    $initial = ['Duplicated from' => ['', (string)q('SELECT name FROM items WHERE id = ?', [$sourceId])->fetchColumn()]] + $initial;
                }
                audit('create', 'item', $id, $item['name'], $initial, $item['collection_id'] !== null ? (int)$item['collection_id'] : null);
            } else {
                audit_item_update($id, $auditBefore);
            }
            // a new item, or one moved into another category, gets the category's default maintenance tasks
            if ($item['category_id'] !== null && ($wasNew || (int)$oldCategory !== (int)$item['category_id'])) {
                $addedTasks = category_tasks_apply($id, (int)$item['category_id']);
            }
            item_sync_locations($id); // sub-items follow the item's location
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            array_map('image_delete_file', $newFiles);
            if ($eanDownload && is_file($eanDownload[0])) {
                unlink($eanDownload[0]);
            }
            throw $e;
        }
        array_map('image_delete_file', $deleteFiles);
        if ($addedTasks) {
            flash('Maintenance task(s) added from the category: ' . implode('; ', $addedTasks) . '.');
        }
        if ($eanPhotoFailed) {
            flash('The product photo could not be downloaded; you can add a photo by hand.', 'warning');
        }
        // Saved anyway, but point out IP / MAC addresses that other items already use
        $fieldNames = array_column(custom_fields_all(), 'name', 'id');
        foreach (item_address_duplicates($id) as $fid => $others) {
            flash('“' . ($fieldNames[$fid] ?? 'Address') . '” is also used by ' . implode(', ', array_column($others, 'name')) . '.', 'warning');
        }

        // New items: "Save & go to location" / "Save & add next here" (same location, or same parent for sub-items)
        $after = $wasNew ? post_str('after') : '';
        $loc = $item['location_id'] ? (int)$item['location_id'] : null;
        if ($after === 'next') {
            flash('Item “' . $item['name'] . '” saved. Add the next one.');
            redirect(url('item_edit', [], $item['parent_id'] ? ['parent' => (int)$item['parent_id']] : ['location' => $loc]));
        }
        flash($wasNew ? 'Item “' . $item['name'] . '” saved.' : 'Item saved.');
        redirect($after === 'location' && $loc ? url('locations', ['id' => $loc]) : url('item', ['id' => $id]));
    }
}

layout_header($id ? 'Edit' : 'New item', 'items', $id ? [$item['name']] : []);
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= ROOT ?>items">Items</a><?php if ($id): ?> › <a href="<?= h(url('item', ['id' => $id])) ?>"><?= h($item['name']) ?></a><?php endif; ?></p>
        <h1><?= $id ? 'Edit item' : 'New item' ?></h1>
        <?php if (!$id && $item['collection_id']): ?><p class="muted">Will be added to collection <strong><?= h(q('SELECT name FROM collections WHERE id = ?', [$item['collection_id']])->fetchColumn()) ?></strong>.</p><?php endif; ?>
    </div>
</div>

<?php if (!$locations): ?>
    <div class="alert alert-warning">There are no locations yet. An admin must <a href="<?= ROOT ?>admin/locations">create locations</a> before items can be added.</div>
<?php endif; ?>

<?php foreach ($errors as $e): ?>
    <div class="alert alert-error"><?= h($e) ?></div>
<?php endforeach; ?>
<?php if ($eanNote !== ''): ?><div class="alert alert-warning"><?= h($eanNote) ?></div><?php endif; ?>

<form method="post" class="card form" enctype="multipart/form-data" id="item-form">
    <?= csrf_field() ?>
    <?php
    // Standard fields, one block per field, laid out in the lines chosen in Admin → Item fields
    $star = fn(string $k): string => item_field_required($k, $kind) ? ' *' : '';          // label marker for mandatory fields
    $req = fn(string $k): string => item_field_required($k, $kind) ? ' required' : '';     // browser-side check
    $cur = site_currency();
    $decSep = CURRENCY_FORMATS[$cur['format']][0];
    $priceShown = $item['purchase_price'] !== null && $item['purchase_price'] !== '' && is_numeric($item['purchase_price'])
        ? number_format((float)$item['purchase_price'], $cur['decimals'], $decSep, '') : (string)($item['purchase_price'] ?? '');
    $categoryOptions = '<option value="">— none —</option>';
    foreach ($categories as $t) {
        $categoryOptions .= '<option value="' . (int)$t['id'] . '"' . ((int)$item['category_id'] === (int)$t['id'] ? ' selected' : '') . '>' . h($t['name']) . '</option>';
    }
    $blocks = [
        'name'           => '<label>Name * <input type="text" name="name" value="' . h($item['name']) . '" required autofocus></label>',
        'code'           => '<label>ID <input type="text" name="code" value="' . h($item['code']) . '" maxlength="32" pattern="[A-Za-z0-9_\-]+" placeholder="generated automatically"></label>',
        'active'         => '<label>Status <select name="active"><option value="1">Active</option><option value="0"' . ($item['active'] ? '' : ' selected') . '>Inactive</option></select></label>',
        'brand'          => '<label>Brand' . $star('brand') . ' <input type="text" name="brand" value="' . h($item['brand']) . '"' . $req('brand') . '></label>',
        'model'          => '<label>Model' . $star('model') . ' <input type="text" name="model" value="' . h($item['model'] ?? '') . '"' . $req('model') . '></label>',
        'category'       => '<label>Category' . $star('category') . ' <select name="category_id" id="category_id"' . $req('category') . '>' . $categoryOptions . '</select></label>',
        'type'           => '<label>Type' . $star('type') . ' <input type="text" name="type" list="item-type-list" autocomplete="off" value="' . h($item['type'] ?? '') . '"' . $req('type') . '>' . item_type_datalist() . '</label>',
        'location'       => '<label>Location * <select name="location_id" id="location_id" required' . ($parentCode !== '' ? ' disabled' : '') . '><option value="">— choose —</option>'
            . location_options($item['location_id'] ? (int)$item['location_id'] : null, forItems: true) . '</select>'
            . '<button type="button" class="btn btn-sm scan-pick-btn" id="location-scan" data-scan-location="location_id"'
            . ' data-jsqr="' . h(ROOT) . 'assets/vendor/jsQR.min.js"' . ($parentCode !== '' ? ' hidden' : '') . '>📷 Scan location</button>'
            . '<span class="muted small scan-pick-note" id="location-scan-note" hidden></span>'
            . '<span class="muted small" id="location-parent-note"' . ($parentCode === '' ? ' hidden' : '') . '>same as the parent item</span></label>',
        'parent'         => '<label>Part of <input type="text" name="parent_code" id="parent_code" list="item-parent-list" autocomplete="off" value="' . h($parentCode) . '" placeholder="ID of the parent item">'
            . item_parent_datalist($id ? item_collection_id($item) : false, $id) // a new item can join any visible item (and its collection)
            . ($item['parent_id'] ? '<span class="muted small">' . h(implode(' › ', array_column(item_ancestors((int)$item['parent_id']), 'name'))) . '</span>' : '') . '</label>',
        'quantity'       => $kind === 'food'
            ? '<label>Quantity <span class="qty-unit"><input type="number" name="quantity" min="0" step="any" class="input-num" value="' . h(fmt_quantity($item['quantity'] ?? null)) . '" placeholder="1">'
                . '<input type="text" name="unit" list="unit-list" class="input-unit" maxlength="20" value="' . h((string)($item['unit'] ?? '')) . '" placeholder="unit" aria-label="Unit">'
                . '<datalist id="unit-list">' . implode('', array_map(fn($u) => '<option value="' . h($u) . '">', FOOD_UNITS)) . '</datalist></span></label>'
            : '<label>Quantity <input type="number" name="quantity" min="1" step="any" class="input-num" value="' . h(fmt_quantity($item['quantity'] ?? null)) . '" placeholder="1"></label>',
        'best_before'    => '<label>Best before' . $star('best_before') . ' <input type="date" name="best_before" value="' . h((string)($item['best_before'] ?? '')) . '"' . $req('best_before') . '></label>',
        'insert_date'    => '<label>Insert date <input type="date" name="insert_date" value="' . h($item['insert_date']) . '"></label>',
        'buy_date'       => '<label>Purchase date' . $star('buy_date') . ' <input type="date" name="buy_date" value="' . h($item['buy_date']) . '"' . $req('buy_date') . '></label>',
        'purchase_from'  => '<label>Purchased from' . $star('purchase_from') . ' <input type="text" name="purchase_from" value="' . h($item['purchase_from'] ?? '') . '"' . $req('purchase_from') . '></label>',
        'purchase_price' => '<label>Purchase price' . $star('purchase_price') . ' <span class="money-input"><input type="text" inputmode="decimal" name="purchase_price" value="' . h($priceShown) . '"' . $req('purchase_price') . ' placeholder="0'
            . ($cur['decimals'] ? $decSep . str_repeat('0', $cur['decimals']) : '') . '"><span class="money-symbol">' . h($cur['symbol']) . '</span></span></label>',
    ];
    $tagSuggest = '';
    foreach (array_keys(tags_all()) as $t) {
        $tagSuggest .= '<button type="button" class="tag tag-label" data-tag="' . h($t) . '">#' . h($t) . '</button>';
    }
    $blocks['tags'] = '<label>Tags' . $star('tags') . ' <input type="text" name="tags" id="tags" value="' . h(implode(', ', $tags)) . '" placeholder="comma separated, e.g. fragile, winter, gift" autocomplete="off"' . $req('tags') . '></label>'
        . ($tagSuggest !== '' ? '<div class="tag-suggest" id="tag-suggest">' . $tagSuggest . '</div>' : '');
    $blocks['comment'] = '<label>Comment' . $star('comment') . ' <textarea name="comment" rows="3"' . $req('comment') . '>' . h($item['comment']) . '</textarea></label>';

    // The custom fields: placed in the order of Admin → Item fields (by default after the comment)
    ob_start();
    ?>
    <?php // category fields are switched by the script below; fields for all categories only of this item's collection
    $formFields = array_filter($allFields, fn($f) => $f['item_category_id'] !== null || custom_field_applies($f, null, item_collection_id($item)));
    if ($formFields): ?>
        <fieldset>
            <legend>Custom fields</legend>
            <p class="muted" id="no-fields" hidden>No custom fields for this category.</p>
            <div class="form-grid">
                <?php foreach ($formFields as $f): ?>
                    <div class="cf" data-for-category="<?= $f['item_category_id'] === null ? '' : (int)$f['item_category_id'] ?>">
                        <label for="cf_<?= (int)$f['id'] ?>"><?= h($f['name']) ?><?= $f['required'] && $f['field_type'] !== 'checkbox' ? ' *' : '' ?>
                            <?php if ($f['item_category_id'] !== null): ?><span class="tag tag-sm"><?= h($f['category_name']) ?></span><?php endif; ?>
                        </label>
                        <?= field_input($f, isset($values[$f['id']]) ? (string)$values[$f['id']] : null) ?>
                        <?php if (ean_field_name_matches((string)$f['name'])): // ISBN / EAN field: fill in the item from the public databases ?>
                            <div class="isbn-lookup"><button type="button" class="btn btn-sm" data-lookup="cf_<?= (int)$f['id'] ?>">🔎 Look up</button>
                                <span class="muted small" aria-live="polite"></span></div>
                        <?php endif; ?>
                        <?php if (($f['comment'] ?? '') !== ''): ?><div class="muted small field-comment"><?= nl2br(h($f['comment'])) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </fieldset>
    <?php endif; ?>
    <?php
    $customBlock = ob_get_clean();

    // One row per line (Admin → Item fields); a titled line is a framed group
    foreach (item_field_lines($kind) as $line) {
        if (!empty($line['custom'])) {
            echo $customBlock;
            continue;
        }
        $cells = array_values(array_filter(array_map(fn($k) => $blocks[$k] ?? null, $line['keys'])));
        if (!$cells) {
            continue; // e.g. a line with only the collection (item page only)
        }
        $row = '<div class="field-line" style="--cols:' . count($cells) . '"><div>' . implode('</div><div>', $cells) . '</div></div>';
        echo $line['title'] !== '' ? '<fieldset class="field-group"><legend>' . h($line['title']) . '</legend>' . $row . '</fieldset>' : $row;
    }
    ?>

    <?php if (!$id): // a new item gets its first photos here; an existing item's photos: "Edit photos" on the item page (item_photos.php) ?>
    <fieldset>
        <legend>Photos</legend>
        <?php if ($images): ?>
            <div class="image-edit-grid">
                <?php $chosenDefault = (string)($_POST['default_image'] ?? ''); ?>
                <?php foreach ($images as $img): ?>
                    <div class="image-edit">
                        <?= image_tag($img, 'item-thumb item-thumb-lg') ?>
                        <input type="text" class="image-label" name="image_label[<?= (int)$img['id'] ?>]" maxlength="100" placeholder="Label (optional)"
                               value="<?= h((string)($_POST['image_label'][$img['id']] ?? $img['label'] ?? '')) ?>">
                        <label class="check"><input type="radio" name="default_image" value="<?= (int)$img['id'] ?>"
                                <?= ($chosenDefault !== '' ? $chosenDefault === (string)$img['id'] : (bool)$img['is_default']) ? ' checked' : '' ?>> Default photo</label>
                        <label class="check"><input type="checkbox" name="remove_images[]" value="<?= (int)$img['id'] ?>"> <?= $id ? 'Remove' : 'Don\'t copy' ?></label>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php // the product photo of a scanned barcode, or of "🔎 Look up" (the script below fills in and shows this block) ?>
        <div class="image-edit-grid" id="ean-photo"<?= $eanPhoto ? '' : ' hidden' ?>>
            <div class="image-edit ean-photo">
                <img src="<?= h($eanPhoto['preview'] ?? '') ?>" alt="Product photo" class="item-thumb item-thumb-lg" referrerpolicy="no-referrer">
                <label class="check"><input type="checkbox" name="ean_photo" value="1"<?= !is_post() || !empty($_POST['ean_photo']) ? ' checked' : '' ?><?= $eanPhoto ? '' : ' disabled' ?>> Use the product photo</label>
                <label class="check"><input type="radio" name="default_image" value="ean"<?= (string)($_POST['default_image'] ?? ($images ? '' : 'ean')) === 'ean' ? ' checked' : '' ?><?= $eanPhoto ? '' : ' disabled' ?>> Default photo</label>
                <span class="muted small">from <span class="ean-photo-source"><?= h($eanPhoto['source'] ?? '') ?></span></span>
                <input type="hidden" name="ean_code" value="<?= h($eanPhoto['ean'] ?? '') ?>"<?= $eanPhoto ? '' : ' disabled' ?>>
            </div>
        </div>
        <?= library_picker($item['category_id'] !== null ? (int)$item['category_id'] : null) ?>
        <label class="file-drop">
            <input type="file" name="images[]" id="images" accept="image/*" multiple>
            <span>📷 Add photos <span class="muted small">(JPG, PNG, GIF, WebP; large photos are shrunk before upload)</span></span>
        </label>
        <div class="image-edit-grid" id="image-preview"></div>
    </fieldset>
    <?php endif; ?>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit">Save</button>
        <?php if (!$id): ?>
            <button class="btn" type="submit" name="after" value="location" title="Save and open the item's location">Save &amp; go to location</button>
            <button class="btn" type="submit" name="after" value="next" title="Save and start a new item in the same location">Save &amp; add next here</button>
        <?php endif; ?>
        <a class="btn btn-ghost" href="<?= h($id ? url('item', ['id' => $id]) : url('items')) ?>">Cancel</a>
    </div>
</form>

<?php if ($id): ?>
    <form method="post" class="danger-zone" data-confirm="Move this item to the recycle bin? It can be restored there for <?= TRASH_DAYS ?> days.<?= ($subCount = (int)q('SELECT COUNT(*) FROM items WHERE parent_id = ?', [$id])->fetchColumn()) ? ' Its ' . $subCount . ' sub-item(s) become independent items (same location).' : '' ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <button class="btn btn-danger" type="submit">Delete item</button>
    </form>
<?php endif; ?>

<script>
    // Show only the custom fields that apply to the selected category; hidden ones are disabled so they aren't submitted.
    (function () {
        const sel = document.getElementById('category_id');
        const blocks = document.querySelectorAll('.cf');

        const none = document.getElementById('no-fields');
        function sync() {
            let visible = 0;

            // the category field can be hidden (Admin → Item fields): then the item keeps its category
            const category = sel ? sel.value : <?= json_encode($item['category_id'] !== null ? (string)(int)$item['category_id'] : '') ?>;
            blocks.forEach(b => {
                const show = b.dataset.forCategory === '' || b.dataset.forCategory === category;
                b.hidden = !show;
                b.querySelectorAll('input, select, textarea').forEach(i => i.disabled = !show);
                if (show) visible++;
            });
            if (none) none.hidden = visible > 0;
        }
        if (sel) sel.addEventListener('change', sync);
        sync();
    })();

    // "🔎 Look up" next to an ISBN / EAN field: the book or product from the public databases fills in the fields that
    // are still empty (name, brand, custom fields like Author, Publisher, Year); a new item is offered the cover / photo.
    (function () {
        const T = <?= json_encode(['enter' => t('Enter the ISBN or barcode first.'), 'busy' => t('Looking up…'), 'failed' => t('The lookup failed: try again.'),
                                   'nothing' => t('Nothing to fill in: the fields are filled already.')], JSON_UNESCAPED_UNICODE) ?>;
        document.querySelectorAll('[data-lookup]').forEach(btn => btn.addEventListener('click', async () => {
            const input = document.getElementById(btn.dataset.lookup), form = btn.closest('form'), status = btn.nextElementSibling;
            const code = input ? input.value.trim() : '';
            if (!code) { status.textContent = T.enter; if (input) input.focus(); return; }
            btn.disabled = true;
            status.textContent = T.busy;
            const body = new FormData();
            body.append('_csrf', form.querySelector('[name="_csrf"]').value);
            body.append('action', 'isbn_lookup');
            body.append('code', code);
            const cat = document.getElementById('category_id');
            if (cat) body.append('category_id', cat.value);
            try {
                const d = await (await fetch(location.href, {method: 'POST', body, credentials: 'same-origin'})).json();
                status.textContent = d.message || '';
                if (!d.ok) return;
                input.value = d.ean; // as the databases know it (an ISBN-10 becomes the ISBN-13)
                const fill = (el, v) => {
                    if (!el || el.disabled || el.value.trim() !== '' || v === null || v === '') return 0;
                    el.value = v;
                    el.dispatchEvent(new Event('input', {bubbles: true}));
                    return el.value === String(v) ? 1 : 0; // a dropdown without this option stays empty
                };
                let n = fill(form.querySelector('[name="name"]'), d.name) + fill(form.querySelector('[name="brand"]'), d.brand);
                Object.entries(d.fields || {}).forEach(([fid, v]) => {
                    const el = document.getElementById('cf_' + fid);
                    if (!Array.isArray(v)) { n += fill(el, v); return; }
                    // several values (e.g. the authors): only into an empty list, one row each
                    const list = el && !el.disabled ? el.closest('.cf-list') : null;
                    if (!list || [...list.querySelectorAll('.cf-list-row input')].some(i => i.value.trim() !== '')) return;
                    v.forEach((val, i) => {
                        if (i > 0 && list.querySelector('.cf-list-add')) list.querySelector('.cf-list-add').click();
                        const row = list.querySelectorAll('.cf-list-row input')[i];
                        if (row) row.value = val;
                    });
                    n++;
                });
                const box = document.getElementById('ean-photo');
                if (box && d.photo && box.hidden) {
                    box.querySelector('img').src = d.photo.preview;
                    box.querySelector('.ean-photo-source').textContent = d.photo.source;
                    box.querySelectorAll('input').forEach(i => i.disabled = false);
                    box.querySelector('[name="ean_code"]').value = d.ean;
                    box.hidden = false;
                    n++;
                }
                if (!n) status.textContent = d.message + ' ' + T.nothing;
            } catch (e) {
                status.textContent = T.failed;
            } finally {
                btn.disabled = false;
            }
        }));
    })();

    // A sub-item has the location of its parent: the location select is only used for top-level items.
    (function () {
        const parent = document.getElementById('parent_code'), loc = document.getElementById('location_id'), note = document.getElementById('location-parent-note');
        if (!parent || !loc) return;
        function sync() {
            const sub = parent.value.trim() !== '';
            loc.disabled = sub;
            if (note) note.hidden = !sub;
            const scan = document.getElementById('location-scan');
            if (scan) scan.hidden = sub;
        }
        parent.addEventListener('input', sync);
        sync();
    })();

    // Click a suggested tag to add/remove it.
    (function () {
        const input = document.getElementById('tags');
        const box = document.getElementById('tag-suggest');
        if (!box) return;
        const current = () => input.value.split(',').map(s => s.trim()).filter(Boolean);
        function mark() {
            const set = new Set(current().map(s => s.toLowerCase()));
            box.querySelectorAll('[data-tag]').forEach(b => b.classList.toggle('on', set.has(b.dataset.tag.toLowerCase())));
        }
        box.addEventListener('click', e => {
            const b = e.target.closest('[data-tag]');
            if (!b) return;
            const t = b.dataset.tag, list = current();
            const i = list.findIndex(s => s.toLowerCase() === t.toLowerCase());
            if (i >= 0) list.splice(i, 1); else list.push(t);
            input.value = list.join(', ');
            mark();
        });
        input.addEventListener('input', mark);
        mark();
    })();
</script>

<script src="<?= ROOT ?>assets/images.js?v=<?= (int)@filemtime(APP_DIR . '/assets/images.js') ?>"></script>
<script src="<?= ROOT ?>assets/scan-pick.js?v=<?= (int)@filemtime(__DIR__ . '/assets/scan-pick.js') ?>"></script>

<?php layout_footer();
