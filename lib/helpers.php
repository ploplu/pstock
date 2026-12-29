<?php
declare(strict_types=1);

// Offered in the icon picker
const LOCATION_ICON_CHOICES = ['🏠', '🏢', '🏚️', '🏭', '🏡', '🧱', '🚪', '🛋️', '🛏️', '🍳', '🛁', '🚗', '🔧', '🧰', '🔨', '🗄️', '📚', '🗃️', '📦', '🧺',
                               '👕', '🎄', '🎮', '💻', '🔌', '🧪', '🌱', '🍷', '❄️', '🔒', '⭐', '🔴', '🟢', '🔵', '🟡'];

// Offered as badge colours for location types (readable on light and dark backgrounds)
const LOCATION_TYPE_COLORS = ['#64748b', '#0d9488', '#0891b2', '#2563eb', '#7c3aed', '#c026d3', '#db2777', '#dc2626', '#d97706', '#65a30d'];

/** Location types (managed in Admin → Location types), ordered from largest to smallest: key => row. */
function location_types(bool $refresh = false): array
{
    static $types = null;
    if ($types === null || $refresh) {
        $types = [];
        foreach (q('SELECT * FROM location_types ORDER BY sort_order, name COLLATE NOCASE')->fetchAll() as $t) {
            $types[$t['key']] = $t;
        }
    }
    return $types;
}

function location_type_name(string $key): string
{
    return location_types()[$key]['name'] ?? $key;
}

/** A location shows the icon of its type. */
function location_icon(array $loc): string
{
    $icon = location_types()[$loc['type']]['icon'] ?? '';
    return $icon !== '' ? $icon : '📍';
}

/** Default type for a new location: the next smaller type than its parent's (or "room" at top level). */
function location_child_type(?string $parentType): string
{
    $keys = array_keys(location_types());
    if (!$keys) {
        return '';
    }
    if ($parentType === null) {
        return in_array('room', $keys, true) ? 'room' : $keys[0];
    }
    $i = array_search($parentType, $keys, true);
    return $i === false ? end($keys) : $keys[min($i + 1, count($keys) - 1)];
}

const FIELD_TYPES = [
    'text'     => 'Text',
    'textarea' => 'Long text',
    'number'   => 'Number',
    'date'     => 'Date',
    'checkbox' => 'Yes / No',
    'select'   => 'Dropdown',
    'url'      => 'URL',
    'currency' => 'Currency',
    'ip'       => 'IP address',
    'mac'      => 'MAC address',
    'nic'      => 'Network interface (NIC)',
];

/** Kinds of custom fields that can hold several values ("Multiple values" in Admin → Custom fields). */
const FIELD_MULTI_TYPES = ['text', 'url', 'ip', 'mac', 'nic'];

/** Types of a network interface (custom field kind NIC). */
const NIC_TYPES = ['LAN', 'WLAN', 'VPN'];

/* ---------- Collection kinds ---------- */

// Food collections: best-before dates, quantities with a unit (also below 1), "use" / "used up" on the item page,
// and their own field layout (Admin → Item fields)
// Books collections: their own field layout (Brand, Model, Type, Best before hidden: the authors are a custom field)
// and the category "Book" with its fields as their default category (lib/ean.php book_category_ensure())
const COLLECTION_KINDS = ['items' => 'Items', 'food' => 'Food', 'books' => 'Books'];

// Suggested quantity units for food (any text is allowed)
const FOOD_UNITS = ['pcs', 'g', 'kg', 'ml', 'l', 'pack', 'can', 'jar', 'bottle', 'bag'];

/** Kind of a collection (items without a collection count as "items"). */
function collection_kind(?int $collectionId): string
{
    static $kinds = null;
    $kinds ??= q('SELECT id, kind FROM collections')->fetchAll(PDO::FETCH_KEY_PAIR);
    $kind = $collectionId !== null ? ($kinds[$collectionId] ?? 'items') : 'items';
    return isset(COLLECTION_KINDS[$kind]) ? $kind : 'items';
}

/** Kind of the collection an item belongs to. */
function item_kind(array $item): string
{
    return collection_kind(isset($item['collection_id']) && $item['collection_id'] !== null ? (int)$item['collection_id'] : null);
}

/** Quantity with its unit, e.g. "2.5 kg". */
function fmt_quantity_unit($q, ?string $unit): string
{
    $unit = trim((string)$unit);
    return fmt_quantity($q) . ($unit !== '' ? ' ' . $unit : '');
}

/** Is the shopping list switched on (Admin → Dashboard → Features)? On by default; switching it off keeps the lists. */
function shopping_enabled(): bool
{
    return setting_get('shopping_enabled', '1') !== '0';
}

/** Can this item be put on the shopping list? Set per item category (Admin → Item categories); items without a category can. */
function item_can_shop(array $item): bool
{
    return shopping_enabled() && ($item['category_id'] === null
        || (bool)q('SELECT shopping FROM item_categories WHERE id = ?', [(int)$item['category_id']])->fetchColumn());
}

/*
 * Item page features that can be switched off per item category (Admin → Item categories): column => [label, hint].
 * Items without a category have all of them. An item that already has sub-items, tasks or loans keeps showing them.
 */
const CATEGORY_FEATURES = [
    'feat_subitems'    => ['Sub-items', 'Items of this category can have sub-items (parts or contents)'],
    'feat_maintenance' => ['Maintenance', 'Recurring maintenance tasks with reminders'],
    'feat_lending'     => ['Lending', 'Items can be lent out and returned'],
    'feat_journal'     => ['Journal', 'Dated notes about the item (repairs, updates, …)'],
    'feat_guest'       => ['Guest page', 'A public read-only page by a secret link (switched off, existing guest links stop working)'],
    'feat_retire'      => ['Retire', 'Items can be retired (sold, given away, broken …)'],
];

/** How many levels of the location tree start expanded (Admin → Site → Features; 0 = all folded). */
function locations_expand_levels(): int
{
    return max(0, min(20, (int)setting_get('locations_expand_levels', '4')));
}

/** Does the item's category offer this feature (a CATEGORY_FEATURES key)? */
function category_feature(?int $categoryId, string $feature): bool
{
    static $cache = [];
    if ($categoryId === null) {
        return true;
    }
    if (!array_key_exists($categoryId, $cache)) {
        $cache[$categoryId] = q('SELECT * FROM item_categories WHERE id = ?', [$categoryId])->fetch() ?: [];
    }
    return !isset($cache[$categoryId][$feature]) || (bool)$cache[$categoryId][$feature];
}

/** Same for an item row (uses its category_id). */
function item_feature(array $item, string $feature): bool
{
    return category_feature(isset($item['category_id']) && $item['category_id'] !== null ? (int)$item['category_id'] : null, $feature);
}

/* ---------- Standard item fields (layout per collection kind: Admin → Item fields) ---------- */

// Orderable standard fields of an item, in the default order.
// "collection" is only shown on the item page (new items go into the active collection).
const ITEM_FIELDS = [
    'name'           => 'Name',
    'code'           => 'ID',
    'active'         => 'Active',
    'brand'          => 'Brand',
    'model'          => 'Model',
    'type'           => 'Type',
    'category'       => 'Category',
    'location'       => 'Location',
    'parent'         => 'Part of',
    'quantity'       => 'Quantity',
    'best_before'    => 'Best before',
    'buy_date'       => 'Purchase date',
    'purchase_from'  => 'Purchased from',
    'purchase_price' => 'Purchase price',
    'insert_date'    => 'Insert date',
    'collection'     => 'Collection',
    'tags'           => 'Tags',
    'comment'        => 'Comment',
];

// Default layout: the fields that start a line => line title ('' = no title). The following fields share the line.
const ITEM_FIELD_LINES_DEFAULT = [
    'name'        => '',
    'brand'       => '',
    'category'    => '',
    'parent'      => '',
    'buy_date'    => 'Purchase',
    'insert_date' => '',
    'tags'        => '',
    'comment'     => '',
];

// Fields that can be hidden per collection kind (the others are always shown). A mandatory field (and the name and
// location, which always are) can only be hidden when it has a default value, see item_field_can_hide().
const ITEM_FIELDS_HIDEABLE = ['name', 'active', 'brand', 'model', 'type', 'category', 'location', 'parent', 'quantity', 'best_before', 'buy_date',
                              'purchase_from', 'purchase_price', 'insert_date', 'tags', 'comment'];

// Fields that can have a default value for new items (Admin → Item fields). Stored as text:
// category/location = id, active = 1/0, buy_date = "today", best_before = days after the insert date, quantity (+ "unit" for food).
const ITEM_FIELDS_DEFAULTABLE = ['name', 'active', 'brand', 'model', 'type', 'category', 'location', 'quantity', 'best_before', 'buy_date',
                                 'purchase_from', 'purchase_price', 'tags', 'comment'];

/** Default values of new items for a collection kind: key => text (only defined ones). */
function item_field_defaults(string $kind = 'items'): array
{
    static $cache = [];
    if (!isset($cache[$kind])) {
        $saved = json_decode((string)setting_get(item_layout_key('item_field_defaults', $kind), ''), true);
        $cache[$kind] = is_array($saved)
            ? array_filter(array_map('strval', array_intersect_key($saved, array_flip([...ITEM_FIELDS_DEFAULTABLE, 'unit']))), fn($v) => $v !== '')
            : [];
    }
    return $cache[$kind];
}

/** Can this field be hidden? Mandatory ones (and name / location) only when they have a default value. */
function item_field_can_hide(string $key, string $kind = 'items'): bool
{
    if (!in_array($key, ITEM_FIELDS_HIDEABLE, true)) {
        return false;
    }
    return !item_field_required($key, $kind) || isset(item_field_defaults($kind)[$key]);
}

/**
 * Put the default value of one field into a new item (array as in item_edit.php; tags separately).
 * best_before counts days from the insert date.
 */
function item_apply_default(array &$item, array &$tags, string $key, string $value): void
{
    switch ($key) {
        case 'category':
            if (q('SELECT 1 FROM item_categories WHERE id = ?', [(int)$value])->fetchColumn()) {
                $item['category_id'] = (int)$value;
            }
            break;
        case 'location':
            if (isset(locations_all()[(int)$value]) && location_takes_items((int)$value)) {
                $item['location_id'] = (int)$value;
            }
            break;
        case 'active':
            $item['active'] = $value === '0' ? 0 : 1;
            break;
        case 'buy_date':
            $item['buy_date'] = $value === 'today' ? date('Y-m-d') : '';
            break;
        case 'best_before':
            $base = valid_date((string)($item['insert_date'] ?? '')) ? $item['insert_date'] : date('Y-m-d');
            $item['best_before'] = date('Y-m-d', strtotime($base . ' +' . max(0, (int)$value) . ' days'));
            break;
        case 'tags':
            $tags = tags_parse($value);
            break;
        default: // name, brand, model, type, quantity, unit, purchase_from, purchase_price, comment
            $item[$key] = $value;
    }
}

// Hidden by default: best-before dates for ordinary items; models and sub-items for food; brand (the authors are a
// custom field), model, type, best-before dates and sub-items for books
const ITEM_FIELDS_HIDDEN_DEFAULT = ['items' => ['best_before'], 'food' => ['model', 'parent'], 'books' => ['brand', 'model', 'type', 'best_before', 'parent']];

/** Settings key of a layout setting for a collection kind: item_field_order, item_field_order_food, … */
function item_layout_key(string $base, string $kind): string
{
    return $kind === 'items' ? $base : $base . '_' . $kind;
}

// The custom fields as one block in the field order (Admin → Item fields): it is a line of its own, the field after it
// starts a new line. Not a standard field: no default, not hideable, not on the item page (own card there).
const ITEM_LAYOUT_CUSTOM = 'custom';

/** Label of a key of the field order: a standard field or the custom-fields block. */
function item_layout_label(string $key): string
{
    return $key === ITEM_LAYOUT_CUSTOM ? 'Custom fields' : (ITEM_FIELDS[$key] ?? $key);
}

/** Does the field at this position of the order start a line (the first one, one after the custom fields, or set so)? */
function item_field_starts_line(array $order, int $i, array $starts): bool
{
    return $i === 0 || $order[$i] === ITEM_LAYOUT_CUSTOM || ($order[$i - 1] ?? '') === ITEM_LAYOUT_CUSTOM || array_key_exists($order[$i], $starts);
}

/** Fields that start a line => title, as set in Admin → Item fields (or the default layout). */
function item_field_line_starts(string $kind = 'items'): array
{
    static $cache = [];
    if (!isset($cache[$kind])) {
        $saved = json_decode((string)setting_get(item_layout_key('item_field_lines', $kind), ''), true);
        $cache[$kind] = is_array($saved) ? array_map('strval', $saved) : ITEM_FIELD_LINES_DEFAULT;
    }
    return $cache[$kind];
}

/**
 * Standard fields grouped into lines: [['title' => '', 'keys' => [...]], ...] in the chosen order.
 * Hidden fields are left out (unless $withHidden); a line keeps its title when its first field is hidden.
 * The custom fields are a line of their own: ['title' => '', 'keys' => ['custom'], 'custom' => true].
 */
function item_field_lines(string $kind = 'items', bool $withHidden = false): array
{
    $starts = item_field_line_starts($kind);
    $order = item_field_order($kind);
    $lines = [];
    foreach ($order as $i => $key) {
        if ($key === ITEM_LAYOUT_CUSTOM) {
            $lines[] = ['title' => '', 'keys' => [ITEM_LAYOUT_CUSTOM], 'custom' => true];
            continue;
        }
        if (item_field_starts_line($order, $i, $starts)) {
            $lines[] = ['title' => $starts[$key] ?? '', 'keys' => []];
        }
        if ($withHidden || !item_field_hidden($key, $kind)) {
            $lines[count($lines) - 1]['keys'][] = $key;
        }
    }
    return $lines;
}

/**
 * Standard item fields (and the custom-fields block, by default at the end) in the order chosen in Admin → Item fields
 * (a field missing there goes after the field it follows by default).
 */
function item_field_order(string $kind = 'items'): array
{
    static $cache = [];
    if (!isset($cache[$kind])) {
        $saved = json_decode((string)setting_get(item_layout_key('item_field_order', $kind), ''), true);
        $all = [...array_keys(ITEM_FIELDS), ITEM_LAYOUT_CUSTOM];
        $order = array_values(array_unique(array_intersect(is_array($saved) ? $saved : [], $all)));
        foreach ($all as $i => $key) {
            if (!in_array($key, $order, true)) {
                $pos = $i > 0 ? array_search($all[$i - 1], $order, true) : -1;
                array_splice($order, $pos === false ? count($order) : $pos + 1, 0, [$key]);
            }
        }
        $cache[$kind] = $order;
    }
    return $cache[$kind];
}

/** Is this standard field hidden in collections of this kind? */
function item_field_hidden(string $key, string $kind = 'items'): bool
{
    static $cache = [];
    if (!isset($cache[$kind])) {
        $saved = json_decode((string)setting_get(item_layout_key('item_field_hidden', $kind), ''), true);
        $cache[$kind] = array_values(array_intersect(is_array($saved) ? $saved : (ITEM_FIELDS_HIDDEN_DEFAULT[$kind] ?? []), ITEM_FIELDS_HIDEABLE));
    }
    return in_array($key, $cache[$kind], true);
}

// Standard fields that can be made mandatory in Admin → Item fields (name and location always are;
// ID and insert date are filled automatically, the quantity defaults to 1).
const ITEM_FIELDS_REQUIRABLE = [
    'brand'          => 'Brand',
    'model'          => 'Model',
    'category'       => 'Category',
    'type'           => 'Type',
    'best_before'    => 'Best before',
    'buy_date'       => 'Purchase date',
    'purchase_from'  => 'Purchased from',
    'purchase_price' => 'Purchase price',
    'tags'           => 'Tags',
    'comment'        => 'Comment',
];

/**
 * Is this standard item field mandatory (in collections of this kind)? A hidden mandatory field is filled with its
 * default value instead of being asked for.
 */
function item_field_required(string $key, string $kind = 'items'): bool
{
    static $cache = [];
    if (!isset($cache[$kind])) {
        $saved = json_decode((string)setting_get(item_layout_key('item_field_required', $kind), ''), true);
        $cache[$kind] = array_values(array_intersect(is_array($saved) ? $saved : [], array_keys(ITEM_FIELDS_REQUIRABLE)));
    }
    return in_array($key, ['name', 'location'], true) || in_array($key, $cache[$kind], true);
}

/** Quantity for display: "2", "2.5" (no trailing zeros). */
function fmt_quantity($q): string
{
    if ($q === null || $q === '' || !is_numeric($q)) {
        return (string)$q; // unchanged (e.g. an invalid entry shown again in the form)
    }
    return rtrim(rtrim(number_format((float)$q, 3, '.', ''), '0'), '.');
}

/* ---------- Currency (Admin → Dashboard → Currency) ---------- */

// ISO code => [symbol, decimals]
const CURRENCIES = [
    'EUR' => ['€', 2], 'USD' => ['$', 2], 'GBP' => ['£', 2], 'CHF' => ['CHF', 2], 'JPY' => ['¥', 0], 'SEK' => ['kr', 2],
    'NOK' => ['kr', 2], 'DKK' => ['kr', 2], 'PLN' => ['zł', 2], 'CZK' => ['Kč', 2], 'CAD' => ['$', 2], 'AUD' => ['$', 2],
];

// Number format presets: [decimal separator, thousands separator, pattern] (%a = amount, %s = symbol; \u{00A0} = no-break space)
const CURRENCY_FORMATS = [
    'de' => [',', '.', "%a\u{00A0}%s"],       // 1.234,56 €
    'fr' => [',', "\u{00A0}", "%a\u{00A0}%s"], // 1 234,56 €
    'sp' => ['.', "\u{00A0}", "%a\u{00A0}%s"], // 1 234.56 €
    'en' => ['.', ',', '%s%a'],               // €1,234.56
    'ch' => ['.', "'", "%s\u{00A0}%a"],        // € 1'234.56
];

/** The site currency: ['code', 'symbol', 'decimals', 'format']. */
function site_currency(): array
{
    static $cur = null;
    if ($cur === null) {
        $code = (string)setting_get('currency', 'EUR');
        $code = isset(CURRENCIES[$code]) ? $code : 'EUR';
        $format = (string)setting_get('currency_format', 'de');
        $cur = ['code' => $code, 'symbol' => CURRENCIES[$code][0], 'decimals' => CURRENCIES[$code][1],
                'format' => isset(CURRENCY_FORMATS[$format]) ? $format : 'de'];
    }
    return $cur;
}

/**
 * Format a stored amount ("1234.5") for display, e.g. "1.234,50 €" (plain text).
 * $pdfSafe: use the currency code when the symbol can't be shown by the PDF fonts.
 */
function format_money(?string $amount, ?array $cur = null, bool $pdfSafe = false): string
{
    if ($amount === null || $amount === '' || !is_numeric($amount)) {
        return (string)$amount;
    }
    $cur ??= site_currency();
    [$dec, $thou, $pattern] = CURRENCY_FORMATS[$cur['format']];
    $symbol = $pdfSafe && !in_array($cur['symbol'], ['€', '$', '£', '¥', 'CHF', 'kr'], true) ? $cur['code'] : $cur['symbol'];
    $number = number_format((float)$amount, $cur['decimals'], $dec, $thou);
    return strtr($pattern, ['%a' => $number, '%s' => $symbol]);
}

/** Parse a typed amount ("1.234,5", "1234.50", "1 234,5 €") into a normalised string ("1234.50"), or null. */
function money_parse(string $input, ?array $cur = null): ?string
{
    $cur ??= site_currency();
    $s = preg_replace('/[^\d,.\-]/u', '', $input); // drop symbols, spaces, apostrophes
    if ($s === '' || $s === '-') {
        return null;
    }
    $lastComma = strrpos($s, ',');
    $lastDot = strrpos($s, '.');
    if ($lastComma !== false && $lastDot !== false) {
        $decimal = $lastComma > $lastDot ? ',' : '.';           // the last separator is the decimal one
    } elseif ($lastComma !== false) {
        $decimal = substr_count($s, ',') === 1 ? ',' : '';        // "12,5" vs "1,234,567"
    } else {
        $decimal = substr_count($s, '.') === 1 ? '.' : '';
    }
    $thousands = $decimal === ',' ? '.' : ($decimal === '.' ? ',' : '');
    $s = str_replace($thousands !== '' ? $thousands : [',', '.'], '', $s);
    if ($decimal === ',') {
        $s = str_replace(',', '.', $s);
    }
    return is_numeric($s) ? number_format((float)$s, $cur['decimals'], '.', '') : null;
}

/** Folder with the database, photos, sessions and backups (config data_dir; best outside the web root). */
function data_dir(): string
{
    return rtrim((string)(cfg('data_dir') ?: APP_DIR . '/data'), '/\\');
}

function cfg(string $key)
{
    // The site name can be changed in Admin → Dashboard; config.php holds the default
    if ($key === 'app_name') {
        static $appName = null;
        $appName ??= trim((string)setting_get('app_name', '')) ?: ($GLOBALS['config']['app_name'] ?? 'PolStock');
        return $appName;
    }
    return $GLOBALS['config'][$key] ?? null;
}

/** Logo emoji shown before the site name (Admin → Dashboard), default 📦. */
function app_icon(): string
{
    static $icon = null;
    $icon ??= trim((string)setting_get('app_icon', '')) ?: '📦';
    return $icon;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function not_found(string $msg = 'Not found'): never
{
    http_response_code(404);
    layout_header('Not found');
    echo '<div class="card"><h1>404</h1><p>' . h($msg) . '</p><p><a href="' . ROOT . 'items">Back to items</a></p></div>';
    layout_footer();
    exit;
}

function is_post(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

function post_str(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

function valid_date(string $s): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['_csrf'] ?? '';
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // PHP drops the whole request body when it exceeds post_max_size
        http_response_code(413);
        exit('The upload is larger than this server accepts (post_max_size = ' . ini_get('post_max_size') . ', upload_max_filesize = '
            . ini_get('upload_max_filesize') . '). Go back and use a smaller file, or copy it into the data/backups/ folder on the server.');
    }
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('Invalid or expired form token. Go back, reload the page and try again.');
    }
}

/* ---------- Flash messages ---------- */

function flash(string $msg, string $type = 'success'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function flashes_html(): string
{
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as [$type, $msg]) {
        $out .= '<div class="alert alert-' . h($type) . '">' . h($msg) . '</div>';
    }
    unset($_SESSION['flash']);
    return $out;
}

/* ---------- Locations ---------- */

/** All locations keyed by id. */
function locations_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        foreach (q('SELECT * FROM locations ORDER BY sort_order, name COLLATE NOCASE')->fetchAll() as $row) {
            $cache[(int)$row['id']] = $row;
        }
    }
    return $cache;
}

/** parent_id (0 = root) => list of child locations. */
function locations_children(): array
{
    $map = [];
    foreach (locations_all() as $loc) {
        $map[(int)($loc['parent_id'] ?? 0)][] = $loc;
    }
    return $map;
}

/** Ids from the root down to $id. */
function location_path_ids(int $id): array
{
    $all = locations_all();
    $path = [];
    $guard = 0;
    while ($id && isset($all[$id]) && $guard++ < 100) {
        array_unshift($path, $id);
        $id = (int)($all[$id]['parent_id'] ?? 0);
    }
    return $path;
}

function location_path(?int $id, bool $links = true): string
{
    if (!$id) {
        return '<span class="muted">—</span>';
    }
    $all = locations_all();
    $parts = [];
    foreach (location_path_ids($id) as $pid) {
        $name = h($all[$pid]['name']);
        $parts[] = $links ? '<a href="' . url('locations', ['id' => $pid]) . '">' . $name . '</a>' : $name;
    }
    return '<span class="path">' . implode(' <span class="sep">›</span> ', $parts) . '</span>';
}

function location_path_text(?int $id): string
{
    $all = locations_all();
    return implode(' › ', array_map(fn($pid) => $all[$pid]['name'], location_path_ids((int)$id)));
}

/** $id plus all its descendant ids. */
function location_descendants(int $id): array
{
    $children = locations_children();
    $ids = [];
    $stack = [$id];
    while ($stack) {
        $cur = array_pop($stack);
        if (in_array($cur, $ids, true)) {
            continue;
        }
        $ids[] = $cur;
        foreach ($children[$cur] ?? [] as $c) {
            $stack[] = (int)$c['id'];
        }
    }
    return $ids;
}

/** False for a location with "content in description" (Admin → Locations): its content is described, it takes no items. */
function location_takes_items(?int $id): bool
{
    return empty(locations_all()[(int)$id]['content_in_description']);
}

/** Message for an item put into a location that takes no items. */
function location_no_items_message(int $id): string
{
    return t('“{name}” takes no items: its content is in the description.', ['name' => location_path_text($id)]);
}

/** Item counts per location (location id => n): a location with "content in description" counts as 1 item. */
function location_item_counts(array $direct): array
{
    foreach (locations_all() as $id => $loc) {
        if (!empty($loc['content_in_description'])) {
            $direct[$id] = 1;
        }
    }
    return $direct;
}

/**
 * <option> list of the location tree, optionally hiding one subtree (to prevent cycles).
 * $forItems: the list picks an item's location, so locations with "content in description" can't be chosen.
 */
function location_options(?int $selected, ?int $excludeSubtree = null, int $parent = 0, int $depth = 0, bool $forItems = false): string
{
    static $children = null;
    if ($depth === 0) {
        $children = locations_children();
    }
    $out = '';
    foreach ($children[$parent] ?? [] as $loc) {
        $id = (int)$loc['id'];
        if ($excludeSubtree !== null && $id === $excludeSubtree) {
            continue;
        }
        $closed = $forItems && !empty($loc['content_in_description']);
        $label = str_repeat('    ', $depth) . ($depth ? '└ ' : '') . location_icon($loc) . ' ' . $loc['name'] . ($closed ? ' (' . t('content in description') . ')' : '');
        $out .= '<option value="' . $id . '"' . ($selected === $id ? ' selected' : '') . ($closed ? ' disabled' : '') . '>'
            . str_replace(' ', '&nbsp;', h($label)) . '</option>';
        $out .= location_options($selected, $excludeSubtree, $id, $depth + 1, $forItems);
    }
    return $out;
}

function type_badge(string $type): string
{
    $color = location_types()[$type]['color'] ?? '';
    $style = preg_match('/^#[0-9a-f]{6}$/i', $color) ? ' style="color:' . $color . '"' : '';
    return '<span class="badge"' . $style . '>' . h(location_type_name($type)) . '</span>';
}

/* ---------- Item categories, collections, custom fields ---------- */

/* ---------- Item images ---------- */

const IMAGE_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const IMAGE_MAX_BYTES = 10 * 1024 * 1024;

/** Uploaded images live outside the web root and are served by image.php (with permission check). */
function image_dir(): string
{
    return data_dir() . '/uploads/items';
}

/** Photos of an item, the default photo first. */
function item_images(int $itemId): array
{
    return q('SELECT * FROM item_images WHERE item_id = ? ORDER BY is_default DESC, sort_order, id', [$itemId])->fetchAll();
}

/** Default photo per item (thumbnail in lists): item_id => image row. */
function item_first_images(array $itemIds): array
{
    $ids = array_map('intval', $itemIds);
    if (!$ids) {
        return [];
    }
    $map = [];
    foreach (q('SELECT * FROM item_images WHERE item_id IN (' . implode(',', $ids) . ') ORDER BY is_default, sort_order DESC, id DESC')->fetchAll() as $img) {
        $map[(int)$img['item_id']] = $img; // last one written wins = the default (or first) photo
    }
    return $map;
}

/** Make sure an item with photos has exactly one default photo (e.g. after the default was removed). */
function item_images_fix_default(int $itemId): void
{
    $defaults = q('SELECT id FROM item_images WHERE item_id = ? AND is_default = 1 ORDER BY sort_order, id', [$itemId])->fetchAll(PDO::FETCH_COLUMN);
    if (count($defaults) === 1) {
        return;
    }
    $keep = $defaults[0] ?? q('SELECT id FROM item_images WHERE item_id = ? ORDER BY sort_order, id LIMIT 1', [$itemId])->fetchColumn();
    if ($keep) {
        q('UPDATE item_images SET is_default = (id = ?) WHERE item_id = ?', [$keep, $itemId]);
    }
}

/** URL of an item photo, or of a location photo (rows from location_images have a location_id); $thumb: its thumbnail. */
function image_url(array $img, bool $thumb = false): string
{
    // v changes with the file, so browsers can cache each version
    return h(url('image', ['id' => (int)$img['id']] + (isset($img['location_id']) ? ['loc' => 1] : []) + ($thumb ? ['t' => 1] : [])
        + ['v' => substr(md5($img['file']), 0, 8)]));
}

/** "Photos" card with a lightbox (click a photo to view it large, arrows to browse); used for items and locations. */
/** Photos with a lightbox; $inCard = only the gallery, to put inside another card (item page: above the custom fields). */
function photo_gallery(array $images, bool $inCard = false): string
{
    if (!$images) {
        return '';
    }
    ob_start(); ?>
    <?php if (!$inCard): ?><div class="card">
        <h2>Photos <span class="count"><?= count($images) ?></span></h2><?php endif; ?>
        <div class="gallery<?= $inCard ? ' gallery-in-card' : '' ?>">
            <?php foreach ($images as $img): $label = trim((string)$img['label']); ?>
                <figure class="gallery-item">
                    <a href="<?= image_url($img) ?>" class="gallery-link" target="_blank" data-label="<?= h($label) ?>"><?= image_tag($img, 'item-thumb item-thumb-xl') ?></a>
                    <?php if ($img['is_default']): ?><span class="photo-badge" title="Default photo">★ Default</span><?php endif; ?>
                    <?php if ($label !== ''): ?><figcaption><?= h($label) ?></figcaption><?php endif; ?>
                </figure>
            <?php endforeach; ?>
        </div>
    <?php if (!$inCard): ?></div><?php endif; ?>
    <dialog class="lightbox" id="lightbox">
        <img alt="">
        <p class="lb-caption" hidden></p>
        <button type="button" class="lb-prev" aria-label="Previous">‹</button>
        <button type="button" class="lb-next" aria-label="Next">›</button>
        <button type="button" class="lb-close" aria-label="Close">✕</button>
    </dialog>
    <script>
        (function () {
            const links = [...document.querySelectorAll('.gallery-link')], dlg = document.getElementById('lightbox');
            if (!dlg.showModal) return;
            const img = dlg.querySelector('img');
            let i = 0;
            const caption = dlg.querySelector('.lb-caption');
            const show = n => {
                i = (n + links.length) % links.length;
                img.src = links[i].href;
                img.alt = caption.textContent = links[i].dataset.label || '';
                caption.hidden = !caption.textContent;
            };
            links.forEach((a, n) => a.addEventListener('click', e => { e.preventDefault(); show(n); dlg.showModal(); }));
            dlg.querySelector('.lb-prev').onclick = () => show(i - 1);
            dlg.querySelector('.lb-next').onclick = () => show(i + 1);
            dlg.querySelector('.lb-close').onclick = () => dlg.close();
            dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });
            document.addEventListener('keydown', e => {
                if (!dlg.open) return;
                if (e.key === 'ArrowLeft') show(i - 1);
                if (e.key === 'ArrowRight') show(i + 1);
            });
            if (links.length < 2) dlg.querySelectorAll('.lb-prev, .lb-next').forEach(b => b.hidden = true);
        })();
    </script>
    <?php
    return ob_get_clean();
}

/* ---------- Picture library (default images for items, Admin → Picture library) ---------- */

/** All library images, by name; with the name of their category (NULL = offered for every category). */
function library_images(): array
{
    return q('SELECT l.*, c.name AS category_name FROM library_images l LEFT JOIN item_categories c ON c.id = l.category_id
              ORDER BY l.name COLLATE NOCASE, l.id')->fetchAll();
}

/** URL of a library image (served by image.php to every logged-in user). */
function library_image_url(array $img, bool $thumb = false): string
{
    return h(url('image', ['id' => (int)$img['id'], 'lib' => 1] + ($thumb ? ['t' => 1] : []) + ['v' => substr(md5($img['file']), 0, 8)]));
}

/**
 * "Choose from the picture library" button with its dialog (assets/library.js), inside a photo form: ticked pictures
 * are posted as library[] and can be chosen as default photo ("lib:<id>"). $categoryId: the item's category when the
 * form has no #category_id select. Empty when the library has no pictures.
 */
function library_picker(?int $categoryId = null): string
{
    $library = library_images();
    if (!$library) {
        return '';
    }
    $picked = array_map('intval', (array)($_POST['library'] ?? []));
    ob_start(); ?>
    <?php // the chosen library pictures (built by assets/library.js from the ticked pictures in the dialog) ?>
    <div class="image-edit-grid" id="library-chosen" data-default="<?= h((string)($_POST['default_image'] ?? '')) ?>"></div>
    <button type="button" class="btn library-open" id="library-open">🗃️ Choose from the picture library <span class="muted small">(<?= count($library) ?>)</span></button>
    <dialog class="library-dialog" id="library-dialog" aria-labelledby="library-title" data-category="<?= $categoryId === null ? '' : $categoryId ?>"
            data-t-default="<?= h(t('Default photo')) ?>" data-t-remove="<?= h(t('Remove')) ?>">
        <div class="library-dialog-head">
            <h2 id="library-title">Picture library</h2>
            <input type="search" id="library-search" placeholder="Search" aria-label="Search">
            <button type="button" class="btn btn-ghost library-close" aria-label="Close">✕</button>
        </div>
        <div class="library-dialog-grid">
            <?php foreach ($library as $lib): ?>
                <label class="library-pick-item" data-category="<?= $lib['category_id'] === null ? '' : (int)$lib['category_id'] ?>" data-name="<?= h(mb_strtolower($lib['name'])) ?>">
                    <input type="checkbox" name="library[]" value="<?= (int)$lib['id'] ?>" data-name="<?= h($lib['name']) ?>"<?= in_array((int)$lib['id'], $picked, true) ? ' checked' : '' ?>>
                    <img src="<?= library_image_url($lib, true) ?>" alt="" loading="lazy">
                    <span><?= h($lib['name']) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <p class="muted" id="library-none" hidden>No pictures found.</p>
        <div class="library-dialog-foot">
            <label class="check small" id="library-all-wrap"><input type="checkbox" id="library-all"> Show the pictures of other categories too</label>
            <button type="button" class="btn btn-primary library-close">Done</button>
        </div>
    </dialog>
    <script src="<?= ROOT ?>assets/library.js?v=<?= (int)@filemtime(APP_DIR . '/assets/library.js') ?>" defer></script>
    <?php
    return ob_get_clean();
}

/** The library pictures ticked in a photo form (posted as library[]), as library_images rows. */
function library_picks(): array
{
    $ids = array_map('intval', (array)($_POST['library'] ?? []));
    return $ids ? array_values(array_filter(library_images(), fn($l) => in_array((int)$l['id'], $ids, true))) : [];
}

/* ---------- Location images (same files folder as item photos) ---------- */

/** Photos of a location, the default photo first. */
function location_images(int $locationId): array
{
    return q('SELECT * FROM location_images WHERE location_id = ? ORDER BY is_default DESC, sort_order, id', [$locationId])->fetchAll();
}

/**
 * Apply the photo part of a location form: remove ticked photos, save labels, store checked uploads
 * ([upload, ext, n] from image_check()) and set the default ("<photo id>" or "new:<n>").
 * Returns [stored new files, files to delete after commit].
 */
function location_images_save(int $locationId, array $removeIds, array $labels, array $uploads, array $newLabels, string $defaultChoice): array
{
    $newFiles = $deleteFiles = [];
    $order = 0;
    $defaultId = null;
    foreach (location_images($locationId) as $img) {
        if (in_array((int)$img['id'], $removeIds, true)) {
            q('DELETE FROM location_images WHERE id = ?', [$img['id']]);
            $deleteFiles[] = $img['file'];
            continue;
        }
        $label = array_key_exists($img['id'], $labels) ? $labels[$img['id']] : (string)$img['label'];
        q('UPDATE location_images SET label = ? WHERE id = ?', [$label !== '' ? $label : null, $img['id']]);
        $order = max($order, (int)$img['sort_order']);
        if ($defaultChoice === (string)$img['id']) {
            $defaultId = (int)$img['id'];
        }
    }
    foreach ($uploads as [$upload, $ext, $n]) {
        $newFiles[] = $file = image_save($upload, $ext);
        $label = $newLabels[$n] ?? '';
        q('INSERT INTO location_images (location_id, file, sort_order, label) VALUES (?, ?, ?, ?)', [$locationId, $file, ++$order, $label !== '' ? $label : null]);
        if ($defaultChoice === 'new:' . $n) {
            $defaultId = (int)db()->lastInsertId();
        }
    }
    if ($defaultId) {
        q('UPDATE location_images SET is_default = (id = ?) WHERE location_id = ?', [$defaultId, $locationId]);
    }
    // exactly one default photo (e.g. when the default was removed)
    $defaults = q('SELECT id FROM location_images WHERE location_id = ? AND is_default = 1 ORDER BY sort_order, id', [$locationId])->fetchAll(PDO::FETCH_COLUMN);
    if (count($defaults) !== 1 && ($keep = $defaults[0] ?? q('SELECT id FROM location_images WHERE location_id = ? ORDER BY sort_order, id LIMIT 1', [$locationId])->fetchColumn())) {
        q('UPDATE location_images SET is_default = (id = ?) WHERE location_id = ?', [$keep, $locationId]);
    }
    return [$newFiles, $deleteFiles];
}

function image_tag(array $img, string $class = 'item-thumb'): string
{
    $label = trim((string)($img['label'] ?? ''));
    return '<img class="' . h($class) . '" src="' . image_url($img, true) . '" alt="' . h($label) . '"'
        . ($label !== '' ? ' title="' . h($label) . '"' : '') . ' loading="lazy">';
}

/** $_FILES['x'] with multiple files → list of single-file arrays. */
function uploaded_files(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'])) {
        return $f ? [$f] : [];
    }
    $out = [];
    foreach (array_keys($f['name']) as $i) {
        $out[] = ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $out;
}

/** Check an uploaded image. Returns [extension|null, error|null]; [null, null] when no file was sent. */
function image_check(array $upload): array
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    $name = '“' . ($upload['name'] ?? 'image') . '”';
    if ($upload['error'] !== UPLOAD_ERR_OK) {
        return [null, "Upload of $name failed (too large?)."];
    }
    if ($upload['size'] > IMAGE_MAX_BYTES) {
        return [null, "$name is larger than 10 MB."];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    if (!isset(IMAGE_MIMES[$mime]) || @getimagesize($upload['tmp_name']) === false) {
        return [null, "$name is not a JPG, PNG, GIF or WebP image."];
    }
    return [IMAGE_MIMES[$mime], null];
}

/** Move a checked upload into the image folder; returns the stored file name. */
function image_save(array $upload, string $ext): string
{
    $dir = image_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($upload['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save the uploaded image.');
    }
    image_thumb_path($name);
    return $name;
}

/** Move a checked local file (e.g. a downloaded product photo) into the image folder; returns the stored file name. */
function image_save_file(string $path, string $ext): string
{
    $dir = image_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!@rename($path, $dir . '/' . $name) && !(@copy($path, $dir . '/' . $name) && @unlink($path) !== null)) {
        throw new RuntimeException('Could not save the image.');
    }
    image_thumb_path($name);
    return $name;
}

/** Copy an existing image file (for duplicated items); returns the new file name. */
function image_copy(string $file): ?string
{
    $src = image_dir() . '/' . basename($file);
    if (!is_file($src)) {
        return null;
    }
    $name = bin2hex(random_bytes(12)) . '.' . pathinfo($file, PATHINFO_EXTENSION);
    if (!copy($src, image_dir() . '/' . $name)) {
        return null;
    }
    image_thumb_path($name);
    return $name;
}

function image_delete_file(?string $file): void
{
    if ($file && is_file($path = image_dir() . '/' . basename($file))) {
        unlink($path);
    }
    if ($file && is_file($thumb = image_dir() . '/thumbs/' . basename($file) . '.jpg')) {
        unlink($thumb);
    }
}

/* ---------- Thumbnails (JPEG, longest side 400 px, in data/uploads/items/thumbs; needs the GD extension) ---------- */

const THUMB_MAX_SIDE = 400;
const THUMB_MAX_PIXELS = 50_000_000; // larger originals are not decoded (memory)

/**
 * Thumbnail of a photo file, made when missing or older than the photo. Used by lists, forms and the PDF export.
 * Returns null without GD or when the image cannot be read; callers then use the original.
 */
function image_thumb_path(string $file): ?string
{
    $src = image_dir() . '/' . basename($file);
    if (!is_file($src) || !function_exists('imagecreatetruecolor')) {
        return null;
    }
    $dst = image_dir() . '/thumbs/' . basename($file) . '.jpg';
    if (is_file($dst) && filemtime($dst) >= filemtime($src)) {
        return $dst;
    }
    return image_make_thumb($src, $dst) ? $dst : null;
}

/** Make all thumbnails again (Admin → Backup), also removing thumbnails of deleted photos. Returns [made, failed]. */
function image_thumbs_rebuild(): array
{
    set_time_limit(0);
    $r = image_thumbs_rebuild_batch(0, 0);
    return [$r['made'], $r['failed']];
}

/**
 * One step of re-generating the thumbnails (the progress bar in Admin → Backup calls it repeatedly):
 * the first step ($offset 0) removes all thumbnails; each step works through the photos (sorted by name) from
 * $offset until $seconds have passed (0 = all). Returns ['total', 'next' (offset of the next step), 'made', 'failed'].
 */
function image_thumbs_rebuild_batch(int $offset, float $seconds = 2.0): array
{
    $thumbDir = image_dir() . '/thumbs';
    if ($offset === 0) {
        foreach (glob($thumbDir . '/*') ?: [] as $old) {
            @unlink($old);
        }
    }
    $photos = array_values(array_filter(glob(image_dir() . '/*') ?: [], 'is_file'));
    $start = microtime(true);
    $made = $failed = 0;
    $i = max(0, $offset);
    while ($i < count($photos) && ($seconds <= 0 || $i === $offset || microtime(true) - $start < $seconds)) {
        image_make_thumb($photos[$i], $thumbDir . '/' . basename($photos[$i]) . '.jpg') ? $made++ : $failed++;
        $i++;
    }
    return ['total' => count($photos), 'next' => $i, 'made' => $made, 'failed' => $failed];
}

/** Scale an image down to a JPEG of at most $max px (upright per EXIF, transparency on white). */
function image_make_thumb(string $src, string $dst, int $max = THUMB_MAX_SIDE): bool
{
    $info = @getimagesize($src);
    if (!$info || !$info[0] || !$info[1] || $info[0] * $info[1] > THUMB_MAX_PIXELS) {
        return false;
    }
    $img = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
        IMAGETYPE_PNG  => @imagecreatefrompng($src),
        IMAGETYPE_GIF  => @imagecreatefromgif($src),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
        default        => false,
    };
    if (!$img) {
        return false;
    }
    // Phone photos are often stored sideways with an EXIF orientation tag
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $orientation = (int)(@exif_read_data($src)['Orientation'] ?? 1);
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        }
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle && ($rotated = imagerotate($img, $angle, 0))) {
            imagedestroy($img);
            $img = $rotated;
        }
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $scale = min(1, $max / max($w, $h));
    $tw = max(1, (int)round($w * $scale));
    $th = max(1, (int)round($h * $scale));
    $thumb = imagecreatetruecolor($tw, $th);
    imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
    imagecopyresampled($thumb, $img, 0, 0, 0, 0, $tw, $th, $w, $h);
    imagedestroy($img);

    $dir = dirname($dst);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $tmp = $dst . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $ok = imagejpeg($thumb, $tmp, 80) && rename($tmp, $dst);
    imagedestroy($thumb);
    @unlink($tmp);
    return $ok;
}

/** Delete the image files of these items (call before deleting the items; rows go by cascade). */
function item_images_delete_files(array $itemIds): void
{
    $ids = array_map('intval', $itemIds);
    if ($ids) {
        foreach (q('SELECT file FROM item_images WHERE item_id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_COLUMN) as $file) {
            image_delete_file($file);
        }
    }
}

function item_categories_all(): array
{
    return q('SELECT * FROM item_categories ORDER BY name COLLATE NOCASE')->fetchAll();
}

/* ---------- Item types (free text; the predefined ones are suggestions) ---------- */

function item_types_all(): array
{
    return q('SELECT * FROM item_types ORDER BY name COLLATE NOCASE')->fetchAll();
}

/** Suggestions for the type field: predefined types first, then other types used on items the user can see. */
function item_type_suggestions(): array
{
    $predefined = array_column(item_types_all(), 'name');
    $known = array_flip(array_map('mb_strtolower', $predefined));
    $ids = readable_collection_ids();
    $scope = is_admin() ? '1' : ($ids ? 'collection_id IN (' . implode(',', array_map('intval', $ids)) . ')' : '0');
    $used = [];
    foreach (q("SELECT DISTINCT type FROM items WHERE $scope AND TRIM(COALESCE(type, '')) <> '' ORDER BY type COLLATE NOCASE")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!isset($known[mb_strtolower($t)])) {
            $known[mb_strtolower($t)] = true;
            $used[] = $t;
        }
    }
    return array_merge($predefined, $used);
}

/** Type as stored: trimmed, null when empty, spelled like the predefined type it matches (case-insensitive). */
function item_type_normalize(string $type): ?string
{
    $type = trim($type);
    if ($type === '') {
        return null;
    }
    $predefined = q('SELECT name FROM item_types WHERE name = ? COLLATE NOCASE', [$type])->fetchColumn();
    return $predefined !== false ? $predefined : $type;
}

/** <datalist> for type inputs (list="item-type-list"). */
function item_type_datalist(): string
{
    return '<datalist id="item-type-list">'
        . implode('', array_map(fn($t) => '<option value="' . h($t) . '">', item_type_suggestions()))
        . '</datalist>';
}

/** Item list URL filtered on one type. */
function item_type_url(string $type): string
{
    return url('items', [], ['ff' => ['type'], 'op' => ['eq'], 'fv' => [$type]]);
}

function collections_all(): array
{
    return q('SELECT * FROM collections ORDER BY name COLLATE NOCASE')->fetchAll();
}

/* ---------- Tags ---------- */

function tags_all(): array
{
    // Only tags used in the active collection
    return q('SELECT t.name, COUNT(i.id) AS n FROM tags t
              JOIN item_tags it ON it.tag_id = t.id
              JOIN items i ON i.id = it.item_id AND ' . collection_scope_sql() . '
              GROUP BY t.id ORDER BY t.name COLLATE NOCASE')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function item_tags(int $itemId): array
{
    return q('SELECT t.name FROM tags t JOIN item_tags it ON it.tag_id = t.id
              WHERE it.item_id = ? ORDER BY t.name COLLATE NOCASE', [$itemId])->fetchAll(PDO::FETCH_COLUMN);
}

/** Tag names for many items at once: item_id => [names]. */
function tags_for_items(array $itemIds): array
{
    $ids = array_map('intval', $itemIds);
    if (!$ids) {
        return [];
    }
    $map = [];
    $rows = q('SELECT it.item_id, t.name FROM item_tags it JOIN tags t ON t.id = it.tag_id
               WHERE it.item_id IN (' . implode(',', $ids) . ') ORDER BY t.name COLLATE NOCASE')->fetchAll();
    foreach ($rows as $r) {
        $map[(int)$r['item_id']][] = $r['name'];
    }
    return $map;
}

/** Split "a, b, B ,c" into unique (case-insensitive) tag names. */
function tags_parse(string $input): array
{
    $out = [];
    foreach (explode(',', $input) as $t) {
        $t = trim(preg_replace('/\s+/', ' ', $t));
        if ($t !== '') {
            $out[mb_strtolower($t)] ??= mb_substr($t, 0, 50);
        }
    }
    return array_values($out);
}

function tags_save(int $itemId, array $names): void
{
    q('DELETE FROM item_tags WHERE item_id = ?', [$itemId]);
    foreach ($names as $name) {
        q('INSERT OR IGNORE INTO tags (name) VALUES (?)', [$name]);
        $tagId = (int)q('SELECT id FROM tags WHERE name = ?', [$name])->fetchColumn();
        q('INSERT OR IGNORE INTO item_tags (item_id, tag_id) VALUES (?, ?)', [$itemId, $tagId]);
    }
    tags_cleanup();
}

/** Remove tags no item uses anymore. */
function tags_cleanup(): void
{
    q('DELETE FROM tags WHERE id NOT IN (SELECT tag_id FROM item_tags)');
}

function tag_chips(array $names): string
{
    $out = '';
    foreach ($names as $n) {
        $out .= '<a class="tag tag-label" href="' . ROOT . 'items?tag=' . urlencode($n) . '">#' . h($n) . '</a>';
    }
    return $out;
}

function custom_fields_all(): array
{
    return q('SELECT f.*, t.name AS category_name, c.name AS collection_name FROM custom_fields f
              LEFT JOIN item_categories t ON t.id = f.item_category_id
              LEFT JOIN collections c ON c.id = f.collection_id
              ORDER BY f.item_category_id IS NOT NULL, t.name COLLATE NOCASE, f.sort_order, f.name COLLATE NOCASE')->fetchAll();
}

/**
 * Does a custom field apply to an item of this category and collection? Category fields apply to their category
 * (in every collection); fields for all categories apply to all collections or only to the one set in Admin → Custom fields.
 */
function custom_field_applies(array $f, ?int $categoryId, ?int $collectionId): bool
{
    if ($f['item_category_id'] !== null) {
        return $categoryId !== null && (int)$f['item_category_id'] === $categoryId;
    }
    return ($f['collection_id'] ?? null) === null || ($collectionId !== null && (int)$f['collection_id'] === $collectionId);
}

/** Custom fields that apply to an item of the given category and collection. */
function custom_fields_for_item(?int $categoryId, ?int $collectionId): array
{
    return array_values(array_filter(custom_fields_all(), fn($f) => custom_field_applies($f, $categoryId, $collectionId)));
}

/**
 * Custom fields as list columns (items list, contents sheet): fields of the same name (in different categories) share
 * one column. Returns [key => ['name', 'fields' => [field id => field]]] sorted by name, for the given fields; the key
 * ("f<id>", the first field of that name over all fields) stays the same whatever fields are passed.
 */
function custom_field_columns(array $fields): array
{
    $keyOfName = [];
    foreach (custom_fields_all() as $f) {
        $keyOfName[mb_strtolower(trim((string)$f['name']))] ??= 'f' . (int)$f['id'];
    }
    $cols = [];
    foreach ($fields as $f) {
        $key = $keyOfName[mb_strtolower(trim((string)$f['name']))] ?? 'f' . (int)$f['id'];
        $cols[$key]['name'] ??= trim((string)$f['name']);
        $cols[$key]['fields'][(int)$f['id']] = $f;
    }
    uasort($cols, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $cols;
}

/** Stored values of these fields for these items: [item id => [field id => value]]. */
function custom_field_values_for(array $itemIds, array $fieldIds): array
{
    $itemIds = array_map('intval', $itemIds);
    $fieldIds = array_map('intval', $fieldIds);
    $out = [];
    if ($itemIds && $fieldIds) {
        foreach (q('SELECT item_id, field_id, value FROM item_field_values WHERE field_id IN (' . implode(',', $fieldIds) . ')
                    AND item_id IN (' . implode(',', $itemIds) . ')')->fetchAll() as $v) {
            $out[(int)$v['item_id']][(int)$v['field_id']] = $v['value'];
        }
    }
    return $out;
}

/** The field of a column that applies to this item, with its value: [field, value|null], or null when none applies. */
function custom_field_column_cell(array $col, array $item, array $values): ?array
{
    foreach ($col['fields'] as $fid => $f) {
        if (custom_field_applies($f, $item['category_id'] !== null ? (int)$item['category_id'] : null, item_collection_id($item))) {
            return [$f, $values[(int)$item['id']][$fid] ?? null];
        }
    }
    return null;
}

/** SQL condition (custom field alias $f, item alias $i): the field applies to the item, see custom_field_applies(). */
function custom_field_applies_sql(string $f = 'f', string $i = 'i'): string
{
    return "(CASE WHEN $f.item_category_id IS NOT NULL THEN $f.item_category_id IS $i.category_id
            ELSE ($f.collection_id IS NULL OR $f.collection_id IS $i.collection_id) END)"; // IS: never NULL
}

function field_options(array $field): array
{
    // /u: without it \R also matches the byte 0x85, which is part of many UTF-8 characters (★ = E2 98 85)
    $lines = preg_split('/\R/u', (string)$field['options']);
    return array_values(array_filter(array_map('trim', $lines), fn($s) => $s !== ''));
}

/**
 * Form input of a custom field. $value: the stored value, or (list fields, re-shown after an error) the posted array.
 * $name / $id: for one entry of a list field.
 */
function field_input(array $f, string|array|null $value, ?string $name = null, ?string $id = null): string
{
    if (field_is_list($f) && $name === null) {
        return field_list_input($f, $value);
    }
    $value = is_array($value) ? null : $value;
    $id ??= 'cf_' . (int)$f['id'];
    $name ??= 'cf[' . (int)$f['id'] . ']';    $req = $f['required'] && $f['field_type'] !== 'checkbox' ? ' required' : '';
    $v = h($value);

    switch ($f['field_type']) {
        case 'textarea':
            return "<textarea id=\"$id\" name=\"$name\" rows=\"3\"$req>$v</textarea>";
        case 'number':
            return "<input type=\"number\" step=\"any\" id=\"$id\" name=\"$name\" value=\"$v\"$req>";
        case 'currency':
            // shown with the site's decimal separator, e.g. "129,90"; money_parse() accepts both separators
            $cur = site_currency();
            $shown = $value !== null && is_numeric($value)
                ? number_format((float)$value, $cur['decimals'], CURRENCY_FORMATS[$cur['format']][0], '') : (string)$value;
            return "<span class=\"money-input\"><input type=\"text\" inputmode=\"decimal\" id=\"$id\" name=\"$name\" value=\"" . h($shown) . "\" placeholder=\"0" . ($cur['decimals'] ? CURRENCY_FORMATS[$cur['format']][0] . str_repeat('0', $cur['decimals']) : '') . "\"$req>"
                . '<span class="money-symbol">' . h($cur['symbol']) . '</span></span>';
        case 'date':
            return "<input type=\"date\" id=\"$id\" name=\"$name\" value=\"$v\"$req>";
        case 'url':
            return "<input type=\"url\" id=\"$id\" name=\"$name\" value=\"$v\" placeholder=\"https://\"$req>";
        case 'ip':
            return "<input type=\"text\" id=\"$id\" name=\"$name\" value=\"$v\" placeholder=\"DHCP (or e.g. 192.168.1.20)\""
                . " autocomplete=\"off\" autocapitalize=\"off\" spellcheck=\"false\" maxlength=\"50\"$req>";
        case 'mac':
            return "<input type=\"text\" id=\"$id\" name=\"$name\" value=\"$v\" placeholder=\"AA:BB:CC:DD:EE:FF\""
                . " autocomplete=\"off\" autocapitalize=\"characters\" spellcheck=\"false\" maxlength=\"20\"$req>";
        case 'checkbox':
            return "<input type=\"hidden\" name=\"$name\" value=\"0\">"
                . "<label class=\"check\"><input type=\"checkbox\" id=\"$id\" name=\"$name\" value=\"1\""
                . ($value === '1' ? ' checked' : '') . "> Yes</label>";
        case 'select':
            $out = "<select id=\"$id\" name=\"$name\"$req><option value=\"\">—</option>";
            foreach (field_options($f) as $opt) {
                $out .= '<option' . ($value === $opt ? ' selected' : '') . '>' . h($opt) . '</option>';
            }
            return $out . '</select>';
        default:
            return "<input type=\"text\" id=\"$id\" name=\"$name\" value=\"$v\"$req>";
    }
}

function field_display(array $f, ?string $value): string
{
    if (field_is_list($f)) {
        $entries = field_entries($f, $value);
        if (!$entries) {
            return field_display(['multiple' => 0, 'field_type' => $f['field_type'] === 'nic' ? 'text' : $f['field_type']] + $f, null);
        }
        $one = ['multiple' => 0] + $f;
        $parts = array_map(fn($e) => is_array($e) ? nic_display($f, $e) : field_display($one, $e), $entries);
        return count($parts) === 1 ? $parts[0] : '<ul class="cf-values"><li>' . implode('</li><li>', $parts) . '</li></ul>';
    }    if ($f['field_type'] === 'checkbox') {
        return $value === '1' ? 'Yes' : 'No';
    }
    if ($value === null || $value === '') {
        // an IP field without address: the device gets one by DHCP
        return $f['field_type'] === 'ip' ? '<span class="muted" title="No fixed IP address">DHCP</span>' : '<span class="muted">—</span>';
    }
    switch ($f['field_type']) {
        case 'textarea':
            return nl2br(h($value));
        case 'currency':
            return '<span class="nowrap">' . h(format_money($value)) . '</span>';
        case 'ip':
            // a single address opens the device's web page (http://, IPv6 in brackets); a network (/prefix) is just shown
            // (https:// when ticked for the field in Admin → Custom fields)
            if (filter_var($value, FILTER_VALIDATE_IP)) {
                $host = str_contains($value, ':') ? '[' . $value . ']' : $value;
                $scheme = trim((string)($f['options'] ?? '')) === 'https' ? 'https' : 'http';
                return '<a href="' . h($scheme . '://' . $host . '/') . '" target="_blank" rel="noopener noreferrer"><code class="nowrap">' . h($value) . '</code></a>'
                    . copy_button($value);
            }
            return '<code class="nowrap">' . h($value) . '</code>' . copy_button($value);
        case 'mac':
            return '<code class="nowrap">' . h($value) . '</code>' . copy_button($value);
        case 'url':
            if (preg_match('~^https?://~i', $value)) {
                return '<a href="' . h($value) . '" target="_blank" rel="noopener noreferrer">' . h($value) . '</a>';
            }
            return h($value);
        default:
            return h($value);
    }
}

/** Small "copy to clipboard" button (assets/copy.js, loaded on every page). */
function copy_button(string $text): string
{
    return ' <button type="button" class="copy-btn" data-copy="' . h($text) . '" title="Copy" aria-label="Copy ' . h($text) . '">📋</button>';
}

/**
 * Validate a submitted custom field value. Returns [normalizedValue, errorOrNull].
 */
function field_validate(array $f, $raw): array
{
    if (field_is_list($f)) {
        return field_list_validate($f, $raw);
    }    $v = is_string($raw) ? trim($raw) : '';
    $label = $f['name'];
    if ($f['field_type'] === 'ip' && strcasecmp($v, 'DHCP') === 0) {
        $v = ''; // "DHCP" = no fixed address, shown as DHCP when empty
    }

    if ($f['field_type'] === 'checkbox') {
        return [$v === '1' ? '1' : '0', null];
    }
    if ($v === '') {
        return [null, $f['required'] ? "“{$label}” is required." : null];
    }
    switch ($f['field_type']) {
        case 'number':
            if (!is_numeric($v)) {
                return [$v, "“{$label}” must be a number."];
            }
            break;
        case 'currency':
            $amount = money_parse($v);
            if ($amount === null) {
                return [$v, "“{$label}” must be an amount, e.g. 129,90."];
            }
            return [$amount, null];
        case 'date':
            if (!valid_date($v)) {
                return [$v, "“{$label}” must be a valid date."];
            }
            break;
        case 'url':
            if (!filter_var($v, FILTER_VALIDATE_URL)) {
                return [$v, "“{$label}” must be a valid URL."];
            }
            break;
        case 'ip':
            $ip = ip_normalize($v);
            if ($ip === null) {
                return [$v, "“{$label}” must be an IP address, e.g. 192.168.1.20 or 2001:db8::1 (optionally with /prefix)."];
            }
            return [$ip, null];
        case 'mac':
            $mac = mac_normalize($v);
            if ($mac === null) {
                return [$v, "“{$label}” must be a MAC address, e.g. AA:BB:CC:DD:EE:FF."];
            }
            return [$mac, null];
        case 'select':
            if (!in_array($v, field_options($f), true)) {
                return [$v, "“{$label}” has an invalid choice."];
            }
            break;
    }
    return [$v, null];
}

/* ---------- Custom fields with several values, and network interfaces (NIC) ---------- */

/** May this field hold several values (Admin → Custom fields, "Multiple values")? */
function field_allows_many(array $f): bool
{
    return !empty($f['multiple']) && in_array($f['field_type'], FIELD_MULTI_TYPES, true);
}

/** Is the value of this field stored as a JSON list (several values, or a NIC)? */
function field_is_list(array $f): bool
{
    return ($f['field_type'] ?? '') === 'nic' || field_allows_many($f);
}

/**
 * The entries of a stored value: a list of strings, or for a NIC of ['type' => 'LAN'|'WLAN'|'VPN', 'ip' => '', 'mac' => '']
 * (empty ip = DHCP). Fields with one value give [] or [value].
 */
function field_entries(array $f, ?string $raw): array
{
    $raw = (string)$raw;
    if (trim($raw) === '') {
        return [];
    }
    if (!field_is_list($f)) {
        return [$raw];
    }
    $list = json_decode($raw, true);
    if (!is_array($list) || !array_is_list($list)) {
        // a plain value, written before the field had several values (or by the barcode lookup); a NIC as text
        $list = $f['field_type'] === 'nic' ? (is_array($list) ? [$list] : array_column(array_map('nic_parse', preg_split('/[;\n]+/', $raw)), 0)) : [$raw];
    }
    if ($f['field_type'] === 'nic') {
        return array_values(array_map('nic_entry', array_filter($list, 'is_array')));
    }
    return array_values(array_filter(array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', $list), fn($v) => $v !== ''));
}

/** The stored value for these entries (see field_entries()); null when there are none. */
function field_encode(array $f, array $entries): ?string
{
    if (!$entries) {
        return null;
    }
    if (!field_is_list($f)) {
        return (string)$entries[0];
    }
    return json_encode(array_values($entries), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** A stored value as plain text: lists as "a; b", a NIC as "WLAN, 192.168.1.20, AA:BB:CC:DD:EE:FF" (lists, exports, history). */
function field_text(array $f, ?string $raw): string
{
    if (field_is_list($f)) {
        return implode('; ', array_map(fn($e) => is_array($e) ? nic_text($e) : $e, field_entries($f, $raw)));
    }
    return match ($f['field_type']) {
        'checkbox' => $raw === '1' ? 'Yes' : 'No',
        'currency' => $raw === null || $raw === '' ? '' : format_money($raw),
        default    => (string)$raw,
    };
}

/** A NIC entry with all three parts. */
function nic_entry(array $e): array
{
    $type = strtoupper(trim((string)($e['type'] ?? '')));
    return ['type' => in_array($type, NIC_TYPES, true) ? $type : NIC_TYPES[0], 'ip' => trim((string)($e['ip'] ?? '')), 'mac' => trim((string)($e['mac'] ?? ''))];
}

function nic_text(array $e): string
{
    return implode(', ', array_filter([$e['type'], $e['ip'] !== '' ? $e['ip'] : 'DHCP', $e['mac']], fn($v) => $v !== ''));
}

/** A NIC typed as text, e.g. "WLAN, 192.168.1.20, AA:BB:CC:DD:EE:FF" (any order; DHCP or no IP = DHCP): [entry or null, unreadable part or null]. */
function nic_parse(string $text): array
{
    $e = ['type' => NIC_TYPES[0], 'ip' => '', 'mac' => ''];
    $any = false;
    foreach (preg_split('/[,\s]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $part) {
        $any = true;
        if (in_array(strtoupper($part), NIC_TYPES, true)) {
            $e['type'] = strtoupper($part);
        } elseif (strcasecmp($part, 'DHCP') === 0) {
            $e['ip'] = '';
        } elseif (($ip = ip_normalize($part)) !== null) {
            $e['ip'] = $ip;
        } elseif (($mac = mac_normalize($part)) !== null) {
            $e['mac'] = $mac;
        } else {
            return [null, $part];
        }
    }
    return [$any ? $e : null, null];
}

/** One NIC on the item page: type, IP address (DHCP when empty) and MAC address. */
function nic_display(array $f, array $e): string
{
    $ip = field_display(['field_type' => 'ip', 'multiple' => 0] + $f, $e['ip'] !== '' ? $e['ip'] : null);
    $mac = $e['mac'] !== '' ? field_display(['field_type' => 'mac', 'multiple' => 0] + $f, $e['mac']) : '';
    return '<span class="nic"><span class="tag tag-sm nic-type">' . h($e['type']) . '</span> ' . $ip . ($mac !== '' ? ' <span class="muted">·</span> ' . $mac : '') . '</span>';
}

/** Form input of a list field: one row per entry, "+ Add" for fields with several values (assets/fields.js). */
function field_list_input(array $f, string|array|null $value): string
{
    $fid = (int)$f['id'];
    if (is_array($value)) { // posted, shown again after an error
        $entries = $f['field_type'] === 'nic'
            ? array_map('nic_entry', array_values(array_filter($value, 'is_array')))
            : array_values(array_filter($value, 'is_string'));
    } else {
        $entries = field_entries($f, $value);
    }
    $many = field_allows_many($f);
    if (!$entries || !$many) {
        $entries = array_slice($entries, 0, 1) ?: [$f['field_type'] === 'nic' ? ['type' => NIC_TYPES[0], 'ip' => '', 'mac' => ''] : ''];
    }
    $row = function ($e, string $n) use ($f, $fid, $many): string {
        $base = "cf[$fid][$n]";
        $domId = $n === '0' ? "cf_$fid" : null; // the label points to the first input
        if ($f['field_type'] === 'nic') {
            $opts = implode('', array_map(fn($t) => '<option' . ($e['type'] === $t ? ' selected' : '') . '>' . $t . '</option>', NIC_TYPES));
            $in = '<span class="nic-input">'
                . '<select name="' . $base . '[type]"' . ($domId ? ' id="' . $domId . '"' : '') . ' aria-label="' . h(t('Type')) . '">' . $opts . '</select>'
                . '<input type="text" name="' . $base . '[ip]" value="' . h($e['ip']) . '" placeholder="IP: DHCP" aria-label="IP" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="50">'
                . '<input type="text" name="' . $base . '[mac]" value="' . h($e['mac']) . '" placeholder="MAC" aria-label="MAC" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="20">'
                . '</span>';
        } else {
            $in = str_replace(' required', '', field_input(['multiple' => 0] + $f, (string)$e, $base, $domId));
        }
        return '<div class="cf-list-row">' . $in . ($many ? '<button type="button" class="btn btn-sm btn-ghost cf-list-remove" title="' . h(t('Remove')) . '" aria-label="' . h(t('Remove')) . '">✕</button>' : '') . '</div>';
    };
    $out = '<div class="cf-list' . ($f['field_type'] === 'nic' ? ' cf-list-nic' : '') . '" data-next="' . count($entries) . '">';
    foreach ($entries as $n => $e) {
        $out .= $row($e, (string)$n);
    }
    if ($many) {
        $blank = $f['field_type'] === 'nic' ? ['type' => NIC_TYPES[0], 'ip' => '', 'mac' => ''] : '';
        $out .= '<template>' . str_replace(' id="cf_' . $fid . '"', '', $row($blank, '__N__')) . '</template>'
            . '<button type="button" class="btn btn-sm cf-list-add">+ ' . h(t('Add')) . '</button>';
        static $script = false;
        if (!$script) {
            $script = true;
            $out .= '<script src="' . ROOT . 'assets/fields.js?v=' . (int)@filemtime(APP_DIR . '/assets/fields.js') . '" defer></script>';
        }
    }
    return $out . '</div>';
}

/** Check the entries of a list field: posted rows, or text (import, bulk move: "a; b", a NIC as "WLAN, 192.168.1.20, AA:…"). */
function field_list_validate(array $f, $raw): array
{
    $label = $f['name'];
    $one = ['multiple' => 0, 'required' => 0] + $f;
    $errors = [];
    $valid = [];
    $typed = []; // what was entered, shown again when there are errors
    if ($f['field_type'] === 'nic') {
        $rows = [];
        if (is_array($raw)) {
            $rows = array_values(array_filter($raw, 'is_array'));
        } else {
            foreach (preg_split('/[;\n]+/', (string)$raw) as $part) {
                [$e, $bad] = nic_parse($part);
                if ($bad !== null) {
                    $errors[] = "“{$label}”: “{$bad}” is not a type (" . implode(', ', NIC_TYPES) . '), an IP or a MAC address.';
                } elseif ($e) {
                    $rows[] = $e;
                }
            }
        }
        foreach ($rows as $r) {
            $e = nic_entry($r);
            if (strcasecmp($e['ip'], 'DHCP') === 0) {
                $e['ip'] = '';
            }
            if ($e['ip'] === '' && $e['mac'] === '') {
                continue; // an empty row
            }
            $typed[] = $e;
            $ip = $e['ip'] === '' ? '' : ip_normalize($e['ip']);
            $mac = $e['mac'] === '' ? '' : mac_normalize($e['mac']);
            if ($ip === null) {
                $errors[] = "“{$label}”: “{$e['ip']}” is not an IP address, e.g. 192.168.1.20 (empty = DHCP).";
            }
            if ($mac === null) {
                $errors[] = "“{$label}”: “{$e['mac']}” is not a MAC address, e.g. AA:BB:CC:DD:EE:FF.";
            }
            if ($ip !== null && $mac !== null) {
                $valid[] = ['type' => $e['type'], 'ip' => $ip, 'mac' => $mac];
            }
        }
    } else {
        $vals = is_array($raw) ? array_filter($raw, 'is_string') : preg_split('/[;\n]+/', (string)$raw);
        foreach ($vals as $v) {
            if (trim($v) === '' || ($f['field_type'] === 'ip' && strcasecmp(trim($v), 'DHCP') === 0)) {
                continue;
            }
            $typed[] = trim($v);
            [$nv, $err] = field_validate($one, $v);
            if ($err) {
                $errors[] = $err;
            } elseif ($nv !== null && $nv !== '') {
                $valid[] = (string)$nv;
            }
        }
    }
    if (count($typed) > 1 && !field_allows_many($f)) {
        $errors[] = "“{$label}” takes only one value.";
    }
    if (!$typed && !empty($f['required'])) {
        $errors[] = "“{$label}” is required.";
    }
    return $errors ? [field_encode($f, $typed), implode(' ', array_unique($errors))] : [field_encode($f, $valid), null];
}

/** IPv4 / IPv6 address, optionally with a /prefix (network), in standard form (IPv6 compressed, lower case); null if invalid. */
function ip_normalize(string $v): ?string
{
    if (!preg_match('~^\[?([0-9A-Fa-f:.]+)\]?(?:/(\d{1,3}))?$~', trim($v), $m)) {
        return null;
    }
    $bin = filter_var($m[1], FILTER_VALIDATE_IP) ? @inet_pton($m[1]) : false;
    if ($bin === false) {
        return null;
    }
    $ip = inet_ntop($bin);
    if (isset($m[2])) {
        if ((int)$m[2] > (strlen($bin) === 4 ? 32 : 128)) {
            return null;
        }
        $ip .= '/' . (int)$m[2];
    }
    return $ip;
}

/** Is the single address $ip inside $value (an address or a network with /prefix)? Both as saved by ip_normalize(). */
function ip_matches(string $ip, string $value): bool
{
    [$net, $prefix] = array_pad(explode('/', $value, 2), 2, null);
    $a = @inet_pton($ip);
    $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) {
        return false;
    }
    $bits = $prefix === null ? strlen($a) * 8 : (int)$prefix;
    $bytes = intdiv($bits, 8);
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
        return false;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

/** MAC address in any common form (AA:BB:…, aa-bb-…, aabb.ccdd.eeff, aabbccddeeff) → AA:BB:CC:DD:EE:FF; null if invalid. */
function mac_normalize(string $v): ?string
{
    $hex = preg_replace('/[\s:.\-]/', '', $v);
    if (!preg_match('/^[0-9A-Fa-f]{12}$/', $hex)) {
        return null;
    }
    return implode(':', str_split(strtoupper($hex), 2));
}

/* ---------- HTTPS & security headers ---------- */

/** Was this request made over HTTPS (directly, or via a trusted TLS proxy)? */
function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }
    return !empty($GLOBALS['config']['trust_proxy'])
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** Does the request come from this computer (loopback client address)? */
function is_local_client(): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip === '::1' || str_starts_with($ip, '127.') || $ip === '::ffff:127.0.0.1';
}

/**
 * HTTPS only (config force_https): plain-HTTP GET/HEAD requests are redirected to HTTPS, anything else
 * (form posts) is refused. Requests from this computer to localhost stay allowed, for php -S development.
 */
function enforce_https(): void
{
    if (PHP_SAPI === 'cli' || empty($GLOBALS['config']['force_https']) || is_https()) {
        return;
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (is_local_client() && is_local_url('http://' . $host)) {
        return;
    }
    if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('HTTPS required. Open this site with https://');
}

/** Headers sent with every page (HSTS only over HTTPS). */
function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=()');
    // Inline scripts and style attributes are still used by the pages, hence 'unsafe-inline'.
    // Images, styles and fonts may come from any https: source, because admin themes can reference them.
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https:; "
        . "img-src 'self' data: blob: https:; font-src 'self' data: https:; connect-src 'self'; object-src 'none'; "
        . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'" . (is_https() ? '; upgrade-insecure-requests' : ''));
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

/* ---------- URLs ---------- */

/**
 * Link to a page of the app: url('item', ['id' => 5]) = /item/5, url('admin/users', ['edit' => 3]) = /admin/users/edit/3.
 * Identifiers go into the path (read back into $_GET by bootstrap.php); $query is for filters, sorting and paging.
 */
function url(string $page = '', array $args = [], array $query = []): string
{
    $seg = fn($v): string => in_array((string)$v, ['.', '..'], true) ? str_replace('.', '%2E', (string)$v) : rawurlencode((string)$v);
    $url = ROOT . $page;
    if (isset($args['id'])) { // the id leads: /image/12/t/1
        $url .= '/' . $seg($args['id']);
        unset($args['id']);
    }
    foreach ($args as $k => $v) {
        $url .= '/' . $seg($k) . '/' . $seg($v);
    }
    $query = array_filter($query, fn($v) => $v !== null && $v !== '');
    return $url . ($query ? '?' . http_build_query($query) : '');
}

/* ---------- Public URLs & QR codes ---------- */

/** Base URL auto-detected from the current request, e.g. http://192.168.1.20:8000/PolStock/ */
function detected_base_url(): string
{
    $https = is_https();
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ROOT;
}

/** Base URL encoded in QR codes: the admin setting if present, otherwise auto-detected. */
function public_base_url(): string
{
    $url = trim((string)setting_get('public_url', ''));
    $url = $url !== '' ? rtrim($url, '/') . '/' : detected_base_url();
    // HTTPS only (config force_https): no plain-HTTP links in labels, except for localhost
    if (!empty($GLOBALS['config']['force_https']) && str_starts_with(strtolower($url), 'http://') && !is_local_url($url)) {
        $url = 'https://' . substr($url, 7);
    }
    return $url;
}

function is_local_url(string $url): bool
{
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    return $host === 'localhost' || $host === '::1' || str_starts_with($host, '127.') || $host === '[::1]';
}

// URLs in the QR labels (and the scanner): /locations/ID and /item/CODE
function location_url(int $id): string
{
    return public_base_url() . 'locations/' . $id;
}

function item_url(string $code): string
{
    // /item/5 means item id 5, so an all-digit code goes as /item/c/12345
    return public_base_url() . 'item/' . (ctype_digit($code) ? 'c/' : '') . rawurlencode($code);
}

/** Short QR content read by the PolStock scanner (assets/scan.js): SL:LOC:<location id> / SL:ITE:<item code>. */
function location_qr_code(int $id): string
{
    return 'SL:LOC:' . $id;
}

function item_qr_code(string $code): string
{
    return 'SL:ITE:' . $code;
}

/** Saved label design's QR content for 'locations' / 'items': 'code' (SL:… short code, default) or 'url' (link). */
function label_qr_mode(string $kind): string
{
    $d = json_decode((string)setting_get('label_design_' . $kind, ''), true);
    return is_array($d) && ($d['qr'] ?? '') === 'url' ? 'url' : 'code';
}

/** What a location's / item's QR code contains, following the saved label design. */
function location_qr(int $id): string
{
    return label_qr_mode('locations') === 'url' ? location_url($id) : location_qr_code($id);
}

function item_qr(array $item): string
{
    return label_qr_mode('items') === 'url' ? item_url($item['code']) : item_qr_code($item['code']);
}

/** Placeholder that assets/qr.js turns into a QR code. */
function qr_tag(string $data, string $class = 'qr'): string
{
    return '<div class="' . h($class) . '" data-qr="' . h($data) . '" title="' . h($data) . '"></div>';
}

function valid_item_code(string $code): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{1,32}$/', $code);
}

/* ---------- Misc ---------- */

/** Current query string with some parameters replaced (path arguments stay in the path). */
function query_with(array $changes): string
{
    $params = array_merge(array_diff_key($_GET, PATH_ARGS), $changes);
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    return '?' . http_build_query($params);
}

function fmt_date(?string $d): string
{
    return $d ? h($d) : '<span class="muted">—</span>';
}
