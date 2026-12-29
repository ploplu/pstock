<?php
declare(strict_types=1);

/*
 * Product barcodes (EAN-8, UPC-A, EAN-13, GTIN-14): checksum and lookup in publicly available databases,
 * first the Open Food Facts family (food, beauty, pet food, other products; open data, no key),
 * then the free UPCitemdb trial API (about 100 lookups a day per server). Answers are cached in ean_cache:
 * found products for 90 days, "not found" for 7 days; network errors are not cached.
 */

const EAN_SOURCES = [
    'Open Food Facts'      => 'https://world.openfoodfacts.org',
    'Open Beauty Facts'    => 'https://world.openbeautyfacts.org',
    'Open Pet Food Facts'  => 'https://world.openpetfoodfacts.org',
    'Open Products Facts'  => 'https://world.openproductsfacts.org',
];

// Books: an ISBN-13 is an EAN-13 starting with 978 or 979. These are asked first for such codes (and only for them).
const EAN_BOOK_SOURCES = [
    'Open Library'                => 'https://openlibrary.org',
    'Deutsche Nationalbibliothek' => 'https://www.dnb.de',
    'Bibliothèque nationale de France' => 'https://www.bnf.fr',
    'Google Books'                => 'https://books.google.com',
];

/** All lookup sites, in the order they are asked: name => home page. */
function ean_sources_all(): array
{
    return EAN_BOOK_SOURCES + EAN_SOURCES + ['UPCitemdb' => 'https://www.upcitemdb.com'];
}

/** Is this (normalized) barcode a book's ISBN-13? */
function ean_is_isbn(string $ean): bool
{
    return strlen($ean) === 13 && (str_starts_with($ean, '978') || str_starts_with($ean, '979'));
}

/** An ISBN-10 (9 digits and a check digit or X) as ISBN-13, or null when it is none. */
function isbn10_to_13(string $code): ?string
{
    $code = strtoupper($code);
    if (!preg_match('/^\d{9}[\dX]$/', $code)) {
        return null;
    }
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $sum += ($code[$i] === 'X' ? 10 : (int)$code[$i]) * (10 - $i);
    }
    if ($sum % 11 !== 0) {
        return null;
    }
    $body = '978' . substr($code, 0, 9);
    $check = 0;
    foreach (str_split($body) as $i => $d) {
        $check += (int)$d * ($i % 2 === 0 ? 1 : 3);
    }
    return $body . ((10 - $check % 10) % 10);
}

/** The lookup sites switched on in Admin → Site → Barcode lookup (setting "ean_sources_off": the names switched off). */
function ean_sources_enabled(): array
{
    $off = json_decode((string)setting_get('ean_sources_off', '[]'), true);
    $off = is_array($off) ? $off : [];
    return array_values(array_filter(array_keys(ean_sources_all()), fn($n) => !in_array($n, $off, true)));
}

/** Is this a product barcode with a valid check digit (8, 12, 13 or 14 digits)? */
function ean_valid(string $code): bool
{
    if (!preg_match('/^(\d{8}|\d{12,14})$/', $code)) {
        return false;
    }
    $digits = array_reverse(str_split($code));
    $check = (int)array_shift($digits);
    $sum = 0;
    foreach ($digits as $i => $d) {
        $sum += (int)$d * ($i % 2 === 0 ? 3 : 1);
    }
    return (10 - $sum % 10) % 10 === $check;
}

/**
 * A typed or scanned barcode as the databases know it: digits only; an 8-digit UPC-E (small packs) becomes the
 * 12-digit UPC-A, a typed ISBN-10 the ISBN-13 (the barcode of the book). Null when it is no valid product barcode.
 */
function ean_normalize(string $code): ?string
{
    $code = preg_replace('/[\s-]/', '', $code);
    if (ean_valid($code)) {
        return $code;
    }
    if ($isbn = isbn10_to_13($code)) {
        return $isbn;
    }
    if (preg_match('/^[01]\d{7}$/', $code)) {
        $d = substr($code, 1, 6);
        $l = $d[5];
        $body = match (true) {
            $l <= '2'  => substr($d, 0, 2) . $l . '0000' . substr($d, 2, 3),
            $l === '3' => substr($d, 0, 3) . '00000' . substr($d, 3, 2),
            $l === '4' => substr($d, 0, 4) . '00000' . $d[4],
            default    => substr($d, 0, 5) . '0000' . $l,
        };
        $upca = $code[0] . $body . $code[7];
        return ean_valid($upca) ? $upca : null;
    }
    return null;
}

/* ---------- The EAN custom field: where an item keeps its product barcode ---------- */

/** Names (lower case, letters and digits only) of custom fields that hold an item's product barcode. */
const EAN_FIELD_NAMES = ['ean', 'ean13', 'eancode', 'gtin', 'upc', 'barcode', 'strichcode', 'codebarres', 'isbn', 'isbn13'];

function ean_field_name_matches(string $name): bool
{
    return in_array(preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($name)), EAN_FIELD_NAMES, true);
}

/** All custom fields that hold a product barcode (Admin → Custom fields, named “EAN”), any category or collection. */
function ean_fields(): array
{
    return array_values(array_filter(custom_fields_all(), fn($f) => ean_field_name_matches((string)$f['name'])));
}

/** The EAN field of an item in this category and collection, or null when none applies (the barcode is then the item's ID). */
function ean_field_for(?int $categoryId, ?int $collectionId): ?array
{
    foreach (ean_fields() as $f) {
        if (custom_field_applies($f, $categoryId, $collectionId)) {
            return $f;
        }
    }
    return null;
}

/** SQL for a stored EAN field value without spaces and dashes (typed by hand as "4 006381 333931"). */
const EAN_VALUE_SQL = "replace(replace(trim(v.value), ' ', ''), '-', '')";

/**
 * Items with this barcode: in an EAN field, or (items from before the EAN field, or in categories without one) as their ID.
 * Only items the user may see; those in an EAN field first, then by name.
 */
function ean_items(string $ean): array
{
    $fieldIds = array_map(fn($f) => (int)$f['id'], ean_fields());
    $rows = q('SELECT i.*, 0 AS by_code FROM items i JOIN item_field_entries v ON v.item_id = i.id
               WHERE v.field_id IN (' . ($fieldIds ? implode(',', $fieldIds) : '0') . ') AND ' . EAN_VALUE_SQL . ' = ?
               UNION SELECT i.*, 1 AS by_code FROM items i WHERE i.code = ? COLLATE NOCASE
               ORDER BY by_code, name COLLATE NOCASE', [$ean, $ean])->fetchAll();
    $seen = [];
    $out = [];
    foreach ($rows as $r) {
        if (!isset($seen[$r['id']]) && can_view_collection(item_collection_id($r))) {
            $seen[$r['id']] = true;
            $out[] = $r;
        }
    }
    return $out;
}

/** Product barcodes of these items: [item id => EAN], from the EAN field, else from an ID that is a barcode. */
function items_eans(array $items): array
{
    $out = [];
    foreach ($items as $it) {
        if (ean_valid((string)$it['code'])) {
            $out[(int)$it['id']] = (string)$it['code'];
        }
    }
    $ids = array_map(fn($it) => (int)$it['id'], $items);
    $fieldIds = array_map(fn($f) => (int)$f['id'], ean_fields());
    if ($ids && $fieldIds) {
        $rows = q('SELECT v.item_id, ' . EAN_VALUE_SQL . ' AS ean FROM item_field_entries v WHERE v.item_id IN (' . implode(',', $ids) . ')
                   AND v.field_id IN (' . implode(',', $fieldIds) . ') ORDER BY v.field_id DESC')->fetchAll();
        foreach ($rows as $r) {
            if (($ean = ean_normalize((string)$r['ean'])) !== null) {
                $out[(int)$r['item_id']] = $ean; // the field wins over the ID
            }
        }
    }
    return $out;
}

/** The product barcode of one item, or null. */
function item_ean(array $item): ?string
{
    return items_eans([$item])[(int)$item['id']] ?? null;
}

/** Custom field names (lower case, letters and digits only) that take product data from a scanned barcode. */
const EAN_CUSTOM_FIELDS = [
    'brand'       => ['brand', 'brandname', 'marke', 'manufacturer', 'hersteller', 'make', 'producer', 'marque', 'fabricant'],
    'quantity'    => ['packagequantity', 'packagingquantity', 'package', 'packagesize', 'packaging', 'packsize', 'size',
                      'contents', 'content', 'netcontent', 'netquantity', 'netweight', 'weight', 'volume',
                      'inhalt', 'füllmenge', 'packungsgröße', 'packungsinhalt', 'nettogewicht', 'contenance', 'poids'],
    'description' => ['description', 'productdescription', 'beschreibung', 'produktbeschreibung', 'details', 'summary', 'zusammenfassung', 'résumé', 'resume'],
    // books (Open Library, Google Books)
    'authors'     => ['author', 'authors', 'autor', 'autoren', 'autorin', 'auteur', 'auteurs', 'writer'],
    'publisher'   => ['publisher', 'verlag', 'editeur', 'éditeur', 'edition', 'éditions', 'maisondédition'],
    'year'        => ['year', 'publicationyear', 'published', 'jahr', 'erscheinungsjahr', 'année', 'annee', 'annéedepublication'],
    'pages'       => ['pages', 'seiten', 'seitenzahl', 'pagecount', 'nombredepages'],
    'language'    => ['language', 'sprache', 'langue'],
    'series'      => ['series', 'reihe', 'serie', 'série'],
    'volume'      => ['volume', 'band', 'bandnummer', 'tome', 'numéro', 'numero', 'nr'], // after 'quantity' ("Volume" of a drink)
    'format'      => ['format', 'bookformat', 'einband', 'bindung', 'ausgabe', 'reliure'],
];

/**
 * Values for the custom fields named like brand, package quantity or description (see EAN_CUSTOM_FIELDS), as
 * [field id => value]. Number fields get the leading number ("400 g" → 400), select fields only a matching option.
 * A list (the authors of a book) goes into a text field with several values as a JSON list, else joined with ", ".
 */
function ean_custom_field_values(array $product, array $fields): array
{
    $out = [];
    foreach ($fields as $f) {
        $key = preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower((string)$f['name']));
        foreach (EAN_CUSTOM_FIELDS as $data => $names) {
            $raw = $product[$data] ?? '';
            $list = array_values(array_filter(array_map(fn($v) => preg_replace('/\s+/u', ' ', trim((string)$v)), is_array($raw) ? $raw : [$raw]), fn($v) => $v !== ''));
            $value = is_array($raw) ? implode(', ', $list) : trim((string)$raw);
            if ($value === '' || !in_array($key, $names, true)) {
                continue;
            }
            switch ($f['field_type']) {
                case 'text':
                case 'textarea':
                    $out[(int)$f['id']] = field_allows_many($f) ? json_encode($list, JSON_UNESCAPED_UNICODE)
                        : ($f['field_type'] === 'text' ? preg_replace('/\s+/', ' ', $value) : $value);
                    break;
                case 'number':
                    if (preg_match('/\d+(?:[.,]\d+)?/', $value, $m)) {
                        $out[(int)$f['id']] = str_replace(',', '.', $m[0]);
                    }
                    break;
                case 'select':
                    foreach (field_options($f) as $opt) {
                        if (mb_strtolower($opt) === mb_strtolower($value)) {
                            $out[(int)$f['id']] = $opt;
                        }
                    }
                    break;
            }
        }
    }
    return $out;
}

/**
 * The product's brand for the item's Brand field: for a book the authors, unless one of these fields (those of the
 * item's category) takes the authors — then the Brand stays empty.
 */
function ean_item_brand(array $product, array $fields): string
{
    if (!empty($product['authors']) && ean_custom_field_values(['authors' => $product['authors']], $fields)) {
        return '';
    }
    return (string)($product['brand'] ?? '');
}

/** GET a document: [body, HTTP status]; the body is null on a network error, an overload (429) or a server error. */
function ean_http_get(string $url, string $accept = 'application/json', int $timeout = 6): array
{
    $ua = 'PolStock/1.0 (self-hosted inventory; ' . parse_url(public_base_url(), PHP_URL_HOST) . ')';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 4,
                                CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_USERAGENT => $ua,
                                CURLOPT_HTTPHEADER => ['Accept: ' . $accept]]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    } else {
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => $ua, 'ignore_errors' => true]]));
        $code = preg_match('~^HTTP/\S+ (\d+)~', $http_response_header[0] ?? '', $m) ? (int)$m[1] : 0;
    }
    if (!is_string($body) || $body === '' || ($code >= 500 || $code === 0 || $code === 429)) {
        return [null, $code];
    }
    return [$body, $code];
}

/** GET a JSON document; null on any error. */
function ean_http_json(string $url): ?array
{
    [$body, $code] = ean_http_get($url);
    if ($body === null) {
        return null;
    }
    $data = json_decode($body, true);
    return is_array($data) ? $data + ['_http' => $code] : null;
}

/**
 * The first record of an SRU answer in MARC XML (MARC 21 or UNIMARC; $ns = the namespace of the record), as two
 * readers: [fields(tag) → [[code => value, …], …] for each occurrence of a data field, control(tag) → text], or null
 * when there is no record, false when the library didn't answer.
 */
function ean_sru_record(string $url, string $ns, int $timeout = 6): array|false|null
{
    [$body] = ean_http_get($url, 'application/xml', $timeout);
    if ($body === null) {
        return false;
    }
    $prev = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
    libxml_use_internal_errors($prev);
    if ($xml === false) {
        return false;
    }
    $xml->registerXPathNamespace('m', $ns);
    $rec = $xml->xpath('//m:record')[0] ?? null;
    if ($rec === null) {
        return null;
    }
    $rec->registerXPathNamespace('m', $ns);
    $fields = function (string $tag) use ($rec, $ns): array {
        $out = [];
        foreach ($rec->xpath('m:datafield[@tag="' . $tag . '"]') as $df) {
            $sub = [];
            foreach ($df->children($ns) as $sf) {
                $code = (string)$sf->attributes()->code; // a plain attribute of a namespaced element
                $sub[$code] ??= trim(str_replace(["\u{98}", "\u{9C}"], '', (string)$sf)); // without the non-sorting marks
            }
            $out[] = $sub;
        }
        return $out;
    };
    $control = fn(string $tag): string => (string)($rec->xpath('m:controlfield[@tag="' . $tag . '"]')[0] ?? '');
    return [$fields, $control];
}

/** A catalogue value without its trailing punctuation ("Der kleine Hobbit /" → "Der kleine Hobbit"). */
function ean_marc_clean(string $v): string
{
    return trim(preg_replace('/\s*[\/:;,=]\s*$/u', '', $v));
}

/**
 * A book from the Bibliothèque nationale de France (SRU interface, UNIMARC records; free, no key): the book array of
 * ean_book_lookup() without photo, null when it doesn't know the ISBN, false when it didn't answer.
 */
function ean_bnf_book(string $isbn): array|false|null
{
    $rec = ean_sru_record('https://catalogue.bnf.fr/api/SRU?version=1.2&operation=searchRetrieve&recordSchema=unimarcXchange&maximumRecords=1&query='
        . rawurlencode('bib.isbn adj "' . $isbn . '"'), 'info:lc/xmlns/marcxchange-v2', 20); // it often takes 10 s and more
    if (!is_array($rec)) {
        return $rec;
    }
    [$fields, $control] = $rec;
    $title = $fields('200')[0] ?? [];
    $name = ean_marc_clean($title['a'] ?? '');
    if ($name === '') {
        return null;
    }
    if (($title['e'] ?? '') !== '') {
        $name .= ': ' . ean_marc_clean($title['e']);
    }
    // authors: the main and the added personal names with the role 070 (author); "Saint-Exupéry" + "Antoine de"
    $authors = [];
    foreach ([...$fields('700'), ...array_filter($fields('701'), fn($p) => ($p['4'] ?? '070') === '070')] as $p) {
        $n = trim(ean_marc_clean($p['b'] ?? '') . ' ' . ean_marc_clean($p['a'] ?? ''));
        if ($n !== '') {
            $authors[] = $n;
        }
    }
    $pub = $fields('214')[0] ?? $fields('210')[0] ?? []; // 214: newer records
    $coded = $fields('100')[0]['a'] ?? '';
    $year = preg_match('/\b(1[4-9]\d\d|20\d\d)\b/', $pub['d'] ?? '', $m) ? $m[1]
        : (preg_match('/^(1[4-9]\d\d|20\d\d)$/', substr($coded, 9, 4)) ? substr($coded, 9, 4) : '');
    $pages = preg_match('/(\d+)\s*(?:p\.|pages|S\.)/iu', $fields('215')[0]['a'] ?? '', $m) ? $m[1] : '';
    $langCode = $fields('101')[0]['a'] ?? '';
    $series = $fields('225')[0] ?? [];
    $binding = mb_strtolower($fields('010')[0]['b'] ?? ''); // "br." (broché), "rel." (relié)
    $format = match (true) {
        str_starts_with($binding, 'rel') || str_contains($binding, 'cart') => 'Hardcover',
        str_starts_with($binding, 'br') || str_contains($binding, 'poche') => 'Paperback',
        default => '',
    };
    $url = preg_replace('~^http://~i', 'https://', $control('003'));
    return [
        'name'        => $name,
        'authors'     => array_values(array_unique($authors)),
        'publisher'   => ean_marc_clean($pub['c'] ?? ''),
        'year'        => $year,
        'pages'       => $pages,
        'language'    => $langCode !== '' ? (EAN_BOOK_LANGUAGES[strtolower($langCode)] ?? $langCode) : '',
        'series'      => ean_marc_clean($series['a'] ?? ''),
        'volume'      => preg_match('/\d+/', $series['v'] ?? '', $m) ? $m[0] : '',
        'description' => trim($fields('330')[0]['a'] ?? ''),
        'image'       => '',
        'photo'       => '',
        'source'      => 'Bibliothèque nationale de France',
        'url'         => str_starts_with($url, 'https://catalogue.bnf.fr/') ? $url : 'https://catalogue.bnf.fr/rechercher.do?motRecherche=' . $isbn,
        'format'      => $format,
    ];
}

/**
 * A book from the Deutsche Nationalbibliothek (SRU interface, MARC 21 records; free, no key): the book array of
 * ean_book_lookup() without photo and description, null when it doesn't know the ISBN, false when it didn't answer.
 */
function ean_dnb_book(string $isbn): array|false|null
{
    $rec = ean_sru_record('https://services.dnb.de/sru/dnb?version=1.1&operation=searchRetrieve&recordSchema=MARC21-xml&maximumRecords=1&query='
        . rawurlencode('num=' . $isbn), 'http://www.loc.gov/MARC21/slim');
    if (!is_array($rec)) {
        return $rec;
    }
    [$fields, $controlField] = $rec;
    $clean = 'ean_marc_clean';
    $control = $controlField('008');
    $id = $controlField('001');

    $title = $fields('245')[0] ?? [];
    $name = $clean($title['a'] ?? '');
    if ($name === '') {
        return null;
    }
    if (($title['b'] ?? '') !== '') {
        $name .= ': ' . $clean($title['b']);
    }
    // authors: the main entry and the added entries with the role "aut" ("Tolkien, J. R. R." → "J. R. R. Tolkien")
    $authors = [];
    foreach ([...$fields('100'), ...array_filter($fields('700'), fn($p) => ($p['4'] ?? '') === 'aut')] as $p) {
        $n = $clean($p['a'] ?? '');
        if ($n !== '') {
            $authors[] = preg_match('/^([^,]+),\s*(.+)$/u', $n, $m) ? $m[2] . ' ' . $m[1] : $n;
        }
    }
    $pub = $fields('264')[0] ?? $fields('260')[0] ?? [];
    $year = preg_match('/\b(1[4-9]\d\d|20\d\d)\b/', $pub['c'] ?? '', $m) ? $m[1]
        : (preg_match('/^(1[4-9]\d\d|20\d\d)$/', substr($control, 7, 4)) ? substr($control, 7, 4) : '');
    $pages = preg_match('/(\d+)\s*(?:S\.|Seiten|p\.|pages)/iu', $fields('300')[0]['a'] ?? '', $m) ? $m[1] : '';
    $langCode = $fields('041')[0]['a'] ?? trim(substr($control, 35, 3));
    $series = $fields('490')[0] ?? [];
    // format from the trade data ("(Produktform)Paperback / softback")
    $format = '';
    foreach ($fields('653') as $p) {
        $v = mb_strtolower($p['a'] ?? '');
        if (str_starts_with($v, '(produktform)')) {
            $format = match (true) {
                str_contains($v, 'hardback') || str_contains($v, 'hardcover') => 'Hardcover',
                str_contains($v, 'paperback') || str_contains($v, 'softback') => 'Paperback',
                str_contains($v, 'audio') => 'Audiobook',
                str_contains($v, 'digital') || str_contains($v, 'e-book') || str_contains($v, 'ebook') => 'E-book',
                default => '',
            };
            break;
        }
    }
    return [
        'name'        => $name,
        'authors'     => array_values(array_unique($authors)),
        'publisher'   => $clean($pub['b'] ?? ''),
        'year'        => $year,
        'pages'       => $pages,
        'language'    => $langCode !== '' && $langCode !== '|||' ? (EAN_BOOK_LANGUAGES[strtolower($langCode)] ?? $langCode) : '',
        'series'      => $clean($series['a'] ?? ''),
        'volume'      => preg_match('/\d+/', $series['v'] ?? '', $m) ? $m[0] : '',
        'description' => '',
        'image'       => '',
        'photo'       => '',
        'source'      => 'Deutsche Nationalbibliothek',
        'url'         => 'https://d-nb.info/' . rawurlencode($id !== '' ? $id : $isbn),
        'format'      => $format,
    ];
}

// "not found" answers for ISBNs cached before this date were asked without (all) the book sources: asked again
const EAN_BOOKS_SINCE = '2026-12-29';

// Book languages as the sources give them (ISO 639-1 / -2 codes) => name
const EAN_BOOK_LANGUAGES = ['de' => 'German', 'ger' => 'German', 'deu' => 'German', 'en' => 'English', 'eng' => 'English',
    'fr' => 'French', 'fre' => 'French', 'fra' => 'French', 'lb' => 'Luxembourgish', 'ltz' => 'Luxembourgish',
    'it' => 'Italian', 'ita' => 'Italian', 'es' => 'Spanish', 'spa' => 'Spanish', 'nl' => 'Dutch', 'dut' => 'Dutch', 'nld' => 'Dutch',
    'pt' => 'Portuguese', 'por' => 'Portuguese', 'la' => 'Latin', 'lat' => 'Latin'];

/**
 * A book by its ISBN-13 from Open Library, then the Deutsche Nationalbibliothek and the Bibliothèque nationale de France, then Google Books (those switched on): the product array of ean_lookup()
 * with the book's data: name = title (: subtitle), brand = the authors, plus 'authors' (list), 'publisher', 'year',
 * 'pages', 'language', 'series', 'volume', 'format'. The first source that knows the book is the source; data it lacks (often the summary
 * and the language) is taken from the other one. $reachedAll is set to false when a source did not answer.
 */
function ean_book_lookup(string $isbn, bool &$reachedAll): ?array
{
    @set_time_limit(90); // up to four libraries, the BnF alone can take 20 s (PHP on Windows counts the waiting)
    $enabled = ean_sources_enabled();
    $https = fn(string $url): string => preg_replace('~^http://~i', 'https://', trim($url));
    $year = fn($date): string => preg_match('/\b(1[4-9]\d\d|20\d\d)\b/', (string)$date, $m) ? $m[1] : '';
    $lang = fn(string $code): string => EAN_BOOK_LANGUAGES[strtolower($code)] ?? $code;
    $found = [];

    if (in_array('Open Library', $enabled, true)) {
        $data = ean_http_json('https://openlibrary.org/api/books?bibkeys=ISBN:' . $isbn . '&format=json&jscmd=data');
        $b = $data['ISBN:' . $isbn] ?? null;
        if ($data === null) {
            $reachedAll = false;
        } elseif (is_array($b) && trim((string)($b['title'] ?? '')) !== '') {
            $notes = $b['notes'] ?? '';
            $found[] = [
                'name'      => trim($b['title'] . (trim((string)($b['subtitle'] ?? '')) !== '' ? ': ' . $b['subtitle'] : '')),
                'authors'   => array_values(array_filter(array_map(fn($a) => trim((string)($a['name'] ?? '')), (array)($b['authors'] ?? [])))),
                'publisher' => trim((string)($b['publishers'][0]['name'] ?? '')),
                'year'      => $year($b['publish_date'] ?? ''),
                'pages'     => (string)($b['number_of_pages'] ?? ''),
                'language'  => '',
                'series'    => '',
                'volume'    => '',
                'description' => is_array($notes) ? (string)($notes['value'] ?? '') : (string)$notes,
                'image'     => $https((string)($b['cover']['medium'] ?? $b['cover']['small'] ?? '')),
                'photo'     => $https((string)($b['cover']['large'] ?? $b['cover']['medium'] ?? '')),
                'source'    => 'Open Library',
                'url'       => $https((string)($b['url'] ?? 'https://openlibrary.org/isbn/' . $isbn)),
                'format'    => '',
            ];
            // the edition record has what the data API leaves out: language, series, format, often the back-cover text
            $e = ean_http_json('https://openlibrary.org/isbn/' . $isbn . '.json');
            if (is_array($e)) {
                $desc = $e['description'] ?? '';
                $desc = trim(is_array($desc) ? (string)($desc['value'] ?? '') : (string)$desc);
                $code = basename((string)($e['languages'][0]['key'] ?? ''));
                $found[0]['language'] = $code !== '' ? $lang($code) : '';
                $found[0]['series'] = trim((string)(is_array($e['series'] ?? null) ? ($e['series'][0] ?? '') : ($e['series'] ?? '')));
                $found[0]['format'] = ucfirst(mb_strtolower(trim((string)($e['physical_format'] ?? ''))));
                if ($found[0]['description'] === '' && $desc !== '') {
                    $found[0]['description'] = $desc;
                }
            }
        }
    }

    // What the sources so far leave empty (merged in the order of the sources)
    $missing = function (array $keys) use (&$found): bool {
        foreach ($keys as $k) {
            if (!array_filter($found, fn($b) => $b[$k] !== '' && $b[$k] !== [])) {
                return true;
            }
        }
        return false;
    };

    // Deutsche Nationalbibliothek: every book published in Germany (and many in German); series, volume, format, no covers
    if ($missing(['name', 'authors', 'publisher', 'year', 'pages', 'language', 'series', 'volume', 'format']) && in_array('Deutsche Nationalbibliothek', $enabled, true)) {
        $dnb = ean_dnb_book($isbn);
        if ($dnb === false) {
            $reachedAll = false;
        } elseif ($dnb !== null) {
            $found[] = $dnb;
        }
    }

    // Bibliothèque nationale de France: every book published in France (and many in French); series, volume, summary.
    // It is slow (10 s and more), so only for French-language ISBNs (978-2, 979-10) or books the others don't know
    $french = str_starts_with($isbn, '9782') || str_starts_with($isbn, '97910');
    if (($french || !$found) && $missing(['name', 'authors', 'publisher', 'year', 'pages', 'language', 'series', 'volume', 'format', 'description']) && in_array('Bibliothèque nationale de France', $enabled, true)) {
        $bnf = ean_bnf_book($isbn);
        if ($bnf === false) {
            $reachedAll = false;
        } elseif ($bnf !== null) {
            $found[] = $bnf;
        }
    }

    // Google Books: when the others don't know the book, or to fill in what they lack (often the summary)
    if ($missing(['name', 'authors', 'description', 'language', 'pages', 'publisher', 'year', 'photo']) && in_array('Google Books', $enabled, true)) {
        $data = ean_http_json('https://www.googleapis.com/books/v1/volumes?q=isbn:' . $isbn);
        $v = $data['items'][0]['volumeInfo'] ?? null;
        if ($data === null) {
            $reachedAll = false;
        } elseif (is_array($v) && trim((string)($v['title'] ?? '')) !== '') {
            $thumb = $https(str_replace('&edge=curl', '', (string)($v['imageLinks']['thumbnail'] ?? '')));
            $found[] = [
                'name'      => trim($v['title'] . (trim((string)($v['subtitle'] ?? '')) !== '' ? ': ' . $v['subtitle'] : '')),
                'authors'   => array_values(array_filter(array_map(fn($a) => trim((string)$a), (array)($v['authors'] ?? [])))),
                'publisher' => trim((string)($v['publisher'] ?? '')),
                'year'      => $year($v['publishedDate'] ?? ''),
                'pages'     => (string)($v['pageCount'] ?? ''),
                'language'  => $lang((string)($v['language'] ?? '')),
                'series'    => '',
                'volume'    => '',
                'description' => trim(html_entity_decode(strip_tags((string)($v['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'image'     => $https(str_replace('&edge=curl', '', (string)($v['imageLinks']['smallThumbnail'] ?? ''))) ?: $thumb,
                'photo'     => $thumb,
                'source'    => 'Google Books',
                'url'       => $https((string)($v['infoLink'] ?? 'https://books.google.com/books?vid=ISBN' . $isbn)),
                'format'    => '',
            ];
        }
    }
    if (!$found) {
        return null;
    }
    $book = array_shift($found);
    foreach ($found as $other) {
        foreach ($other as $k => $v) {
            if (!in_array($k, ['name', 'source', 'url'], true) && (($book[$k] ?? '') === '' || $book[$k] === [])) {
                $book[$k] = $v; // what the sources before lack
            }
        }
    }
    $book['pages'] = $book['pages'] !== '0' ? $book['pages'] : '';
    $book['brand'] = implode(', ', $book['authors']);
    $book['quantity'] = '';
    return $book;
}

/**
 * Product data for a barcode: ['name', 'brand', 'quantity', 'description', 'image' (small), 'photo' (larger, for the item photo), 'source', 'url'], or null when no database knows it.
 * $cachedOnly: never go online (item form prefill).
 */
function ean_lookup(string $ean, bool $cachedOnly = false): ?array
{
    $row = q('SELECT data, fetched_at FROM ean_cache WHERE ean = ?', [$ean])->fetch();
    if ($row) {
        $age = time() - strtotime($row['fetched_at']);
        $cached = $row['data'] !== null ? json_decode($row['data'], true) : null;
        $stale = is_array($cached) && !array_key_exists('description', $cached); // cached before descriptions were kept
        // books: asked again once when cached before the book sources (the last: the DNB, with 'volume') were added
        $stale = $stale || (ean_is_isbn($ean) && (is_array($cached) ? !array_key_exists('volume', $cached) : $row['fetched_at'] < EAN_BOOKS_SINCE));
        if ($cachedOnly || (!$stale && $age < ($cached !== null ? 90 : 7) * 86400)) {
            return is_array($cached) ? $cached + ['description' => ''] : null;
        }
    }
    if ($cachedOnly) {
        return null;
    }
    $product = null;
    $reachedAll = true; // were all sources answering? (otherwise "not found" isn't cached)
    if (ean_is_isbn($ean)) {
        $product = ean_book_lookup($ean, $reachedAll);
    }
    // The Open … Facts databases share one product list: for a code of another database they answer
    // "product found with a different product type: petfood", so the right database is asked next
    $byType = ['food' => 'Open Food Facts', 'beauty' => 'Open Beauty Facts', 'petfood' => 'Open Pet Food Facts', 'product' => 'Open Products Facts'];
    $enabled = ean_sources_enabled();
    $queue = array_values(array_intersect(array_keys(EAN_SOURCES), $enabled));
    $asked = [];
    while (!$product && $queue) {
        $source = array_shift($queue);
        if (isset($asked[$source])) {
            continue;
        }
        $asked[$source] = true;
        $base = EAN_SOURCES[$source];
        $data = ean_http_json($base . '/api/v2/product/' . $ean . '.json?fields=product_name,generic_name,generic_name_en,product_name_en,brands,quantity,image_front_small_url,image_small_url,image_front_url,image_url');
        if ($data === null) {
            $reachedAll = false;
            continue;
        }
        if (preg_match('/different product type: (\w+)/', (string)($data['status_verbose'] ?? ''), $m) && isset($byType[$m[1]]) && !isset($asked[$byType[$m[1]]]) && in_array($byType[$m[1]], $enabled, true)) {
            array_unshift($queue, $byType[$m[1]]);
            continue;
        }
        $p = $data['product'] ?? null;
        $name = is_array($p) ? trim((string)($p['product_name'] ?? '') ?: (string)($p['generic_name'] ?? '') ?: (string)($p['product_name_en'] ?? '')) : '';
        if (($data['status'] ?? 0) == 1 && $name !== '') {
            $product = [
                'name'     => $name,
                'brand'    => trim(explode(',', (string)($p['brands'] ?? ''))[0]),
                'quantity' => trim((string)($p['quantity'] ?? '')),
                'description' => $p['generic_name'] ?? '' ?: ($p['generic_name_en'] ?? ''),
                'image'    => (string)($p['image_front_small_url'] ?? $p['image_small_url'] ?? ''),
                'photo'    => (string)($p['image_front_url'] ?? $p['image_url'] ?? ''),
                'source'   => $source,
                'url'      => $base . '/product/' . $ean,
            ];
            break;
        }
    }
    if (!$product && in_array('UPCitemdb', $enabled, true)) {
        $data = ean_http_json('https://api.upcitemdb.com/prod/trial/lookup?upc=' . $ean);
        if ($data === null) {
            $reachedAll = false;
        } elseif (!empty($data['items'][0]['title'])) {
            $it = $data['items'][0];
            $product = [
                'name'     => trim((string)$it['title']),
                'brand'    => trim((string)($it['brand'] ?? '')),
                'quantity' => trim((string)($it['size'] ?? '')),
                'description' => (string)($it['description'] ?? ''),
                'image'    => (string)($it['images'][0] ?? ''),
                'photo'    => (string)($it['images'][0] ?? ''),
                'source'   => 'UPCitemdb',
                'url'      => 'https://www.upcitemdb.com/upc/' . $ean,
            ];
        }
    }
    if ($product) {
        foreach ($product as $k => $v) {
            $product[$k] = is_array($v) // the authors of a book
                ? array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 300), $v), fn($x) => $x !== ''))
                : mb_substr(trim((string)$v), 0, $k === 'description' ? 2000 : 300);
        }
        $product['quantity'] = preg_replace('/\s+(?:e|℮)$/u', '', $product['quantity']); // "400 g e": the ℮ (estimated) sign
        if ($product['description'] === $product['name']) {
            $product['description'] = ''; // OFF falls back to generic_name for the name
        }
        foreach (['image', 'photo'] as $k) {
            if (!preg_match('~^https://~i', $product[$k])) {
                $product[$k] = ''; // only https images (CSP, mixed content)
            }
        }
    }
    if ($product || $reachedAll) {
        q('INSERT INTO ean_cache (ean, data, fetched_at) VALUES (?, ?, ?)
           ON CONFLICT(ean) DO UPDATE SET data = excluded.data, fetched_at = excluded.fetched_at',
            [$ean, $product ? json_encode($product, JSON_UNESCAPED_UNICODE) : null, date('Y-m-d H:i:s')]);
    }
    return $product;
}

/** The product photo to store with a new item: the larger one, else the small one ('' when there is none). */
function ean_photo_url(array $product): string
{
    return (string)(($product['photo'] ?? '') ?: ($product['image'] ?? ''));
}

/**
 * Download a product photo for an item: https only, public hosts only (no redirects, the checked address is pinned),
 * at most IMAGE_MAX_BYTES, and it must be a JPG/PNG/GIF/WebP image. Returns [temp file, extension] or null.
 */
function ean_photo_download(string $url, int $redirects = 3): ?array
{
    $parts = parse_url($url);
    $host = $parts['host'] ?? '';
    if (strtolower($parts['scheme'] ?? '') !== 'https' || $host === '' || !function_exists('curl_init')) {
        return null;
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null; // a host in the local network
        }
    }
    if (!$ips) {
        return null; // unknown host
    }
    $port = (int)($parts['port'] ?? 443);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 15, // the OFF image server can take 5-7 s for TLS
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => ["$host:$port:" . $ips[0]],
        CURLOPT_USERAGENT => 'PolStock/1.0 (self-hosted inventory)', CURLOPT_MAXFILESIZE => IMAGE_MAX_BYTES,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_XFERINFOFUNCTION => fn($c, $dlTotal, $dl) => $dl > IMAGE_MAX_BYTES ? 1 : 0, // abort oversized downloads
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);
    // a redirect (Open Library covers → archive.org) is followed by hand, so each address is checked like the first
    if (in_array($code, [301, 302, 303, 307, 308], true) && $next !== '' && $redirects > 0) {
        return ean_photo_download($next, $redirects - 1);
    }
    if (!is_string($body) || $code !== 200 || $body === '' || strlen($body) > IMAGE_MAX_BYTES) {
        return null;
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($body);
    if (!isset(IMAGE_MIMES[$mime]) || @getimagesizefromstring($body) === false) {
        return null;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'pse');
    if ($tmp === false || file_put_contents($tmp, $body) === false) {
        return null;
    }
    return [$tmp, IMAGE_MIMES[$mime]];
}

/* ---------- Photo cache: the barcode page prefetches the product photo, the item form takes it from here ---------- */

const EAN_PHOTO_CACHE_DAYS = 30;

function ean_photo_cache_dir(): string
{
    return data_dir() . '/cache/ean';
}

/** The cached photo of this barcode and photo URL: [path, extension] or null. */
function ean_photo_cached(string $ean, string $url): ?array
{
    $base = ean_photo_cache_dir() . '/' . $ean . '-' . substr(md5($url), 0, 10) . '.';
    foreach (IMAGE_MIMES as $ext) {
        if (is_file($base . $ext)) {
            return [$base . $ext, $ext];
        }
    }
    return null;
}

/** Download the product photo into the cache (if not there yet); true when it is cached. Old cache files are removed. */
function ean_photo_prefetch(string $ean, string $url): bool
{
    if (ean_photo_cached($ean, $url)) {
        return true;
    }
    $dir = ean_photo_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false;
    }
    foreach (glob($dir . '/*') ?: [] as $old) {
        if (is_file($old) && filemtime($old) < time() - EAN_PHOTO_CACHE_DAYS * 86400) {
            @unlink($old);
        }
    }
    if (!$dl = ean_photo_download($url)) {
        return false;
    }
    $target = $dir . '/' . $ean . '-' . substr(md5($url), 0, 10) . '.' . $dl[1];
    $ok = @rename($dl[0], $target) || (@copy($dl[0], $target) && @unlink($dl[0]));
    if (is_file($dl[0])) {
        @unlink($dl[0]);
    }
    return $ok;
}

/** The product photo for a new item: a temp copy of the cached file, else a fresh download. [temp file, extension] or null. */
function ean_photo_for_item(string $ean, string $url): ?array
{
    if ($cached = ean_photo_cached($ean, $url)) {
        $tmp = tempnam(sys_get_temp_dir(), 'pse');
        if ($tmp !== false && @copy($cached[0], $tmp)) {
            return [$tmp, $cached[1]];
        }
    }
    return ean_photo_download($url);
}

/**
 * Product photos for items without a photo of their own that have a product barcode (EAN field or ID; item list):
 * [item id => <img> tag], from the cached lookups only (no network). $haveOwn: item ids that have their own photo.
 */
function ean_list_thumbs(array $items, array $haveOwn): array
{
    $byCode = [];
    foreach (items_eans(array_filter($items, fn($it) => !isset($haveOwn[$it['id']]))) as $id => $code) {
        $byCode[$code][] = $id;
    }
    if (!$byCode) {
        return [];
    }
    $codes = array_map('strval', array_keys($byCode));
    $rows = q('SELECT ean, data FROM ean_cache WHERE data IS NOT NULL AND ean IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', $codes)->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $p = json_decode($r['data'], true);
        $src = is_array($p) ? (string)($p['image'] ?? '') : '';
        if (!preg_match('~^https://~i', $src)) {
            continue;
        }
        $tag = '<img class="item-thumb item-thumb-product" src="' . h($src) . '" alt="" title="Product photo (' . h((string)($p['source'] ?? '')) . ')"'
            . ' loading="lazy" referrerpolicy="no-referrer">';
        foreach ($byCode[$r['ean']] as $id) {
            $out[$id] = $tag;
        }
    }
    return $out;
}

/* ---------- Books ---------- */

/**
 * The item category "Book" with its custom fields (Admin → Item categories → + Book category, and a new collection of the
 * kind Books): created when missing; fields the category (or every category) already has by name are skipped, so it
 * can run again. Returns [category id, names of the fields added].
 */
function book_category_ensure(): array
{
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    $catId = (int)q("SELECT id FROM item_categories WHERE name = 'Book' COLLATE NOCASE")->fetchColumn();
    if (!$catId) {
        $features = ['feat_subitems' => 0, 'feat_maintenance' => 0] + array_fill_keys(array_keys(CATEGORY_FEATURES), 1);
        $feat = array_keys(CATEGORY_FEATURES);
        q('INSERT INTO item_categories (name, description, shopping, ' . implode(', ', $feat) . ') VALUES (?, ?, 1' . str_repeat(', ?', count($feat)) . ')',
            ['Book', 'Books: scan or type the ISBN to fill in the title, authors, publisher and cover.', ...array_map(fn($k) => $features[$k], $feat)]);
        $catId = (int)$pdo->lastInsertId();
        audit_record('item_category', $catId, 'Book', []);
    }
    $have = array_map('mb_strtolower', q('SELECT name FROM custom_fields WHERE item_category_id = ? OR (item_category_id IS NULL AND collection_id IS NULL)', [$catId])->fetchAll(PDO::FETCH_COLUMN));
    $presetFields = [ // name, kind, options, several values, comment
        ['ISBN', 'text', null, 0, 'The barcode on the back (978… / 979…); an ISBN-10 is converted.'],
        ['Author', 'text', null, 1, null],
        ['Publisher', 'text', null, 0, null],
        ['Year', 'number', null, 0, null],
        ['Pages', 'number', null, 0, null],
        ['Language', 'text', null, 0, null],
        ['Series', 'text', null, 0, null],
        ['Volume', 'number', null, 0, 'Number in the series'],
        ['Format', 'select', "Hardcover\nPaperback\nE-book\nAudiobook", 0, null],
        ['Read status', 'select', "Unread\nReading\nRead", 0, null],
        ['Rating', 'select', "★\n★★\n★★★\n★★★★\n★★★★★", 0, null],
        ['Summary', 'textarea', null, 0, null],
    ];
    $added = [];
    foreach ($presetFields as $i => [$fname, $kind, $options, $many, $comment]) {
        if (in_array(mb_strtolower($fname), $have, true)) {
            continue;
        }
        q('INSERT INTO custom_fields (name, field_type, options, required, sort_order, item_category_id, collection_id, validity, warn_days, default_value, guest_visible, comment, multiple)
           VALUES (?, ?, ?, 0, ?, ?, NULL, 0, 30, NULL, 0, ?, ?)', [$fname, $kind, $options, ($i + 1) * 10, $catId, $comment, $many]);
        audit_record('custom_field', (int)$pdo->lastInsertId(), $fname, []);
        $added[] = $fname;
    }
    if ($own) {
        $pdo->commit();
    }
    return [$catId, $added];
}
