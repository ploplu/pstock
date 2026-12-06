<?php
declare(strict_types=1);

/*
 * Interface language (English, German, French), chosen per user in My account; before login the browser language
 * (or the last choice, kept in a cookie) is used. The dictionary lang/translations.php maps the English text to
 * the translation (one file for both: English => [German, French]). Texts in PHP code may use t(); the pages' other texts are translated when the page is sent
 * (i18n_translate_html(): text between tags and the title / placeholder / aria-label / alt / data-confirm / data-title attributes;
 * scripts, styles, <code>, <pre>, <textarea> and elements with translate="no" are left alone).
 * Administrators edit the texts in Admin → Translations (table i18n_texts, it wins over the file). Text that is not in the dictionary stays English.
 * Keys may hold placeholders: {n} matches a number ("{n} more" matches "12 more"), any other {name} any text. Data (item names, …), mails and the help pages stay as they are.
 */

const LANGS = ['en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français'];

/** The language of this request. */
function lang_current(): string
{
    static $lang = null;
    if ($lang === null) {
        $lang = 'en';
        $user = function_exists('current_user') ? current_user() : null;
        if ($user && isset(LANGS[(string)($user['lang'] ?? '')])) {
            $lang = (string)$user['lang'];
        } elseif (!$user && isset(LANGS[(string)($_COOKIE['lang'] ?? '')])) {
            $lang = (string)$_COOKIE['lang'];
        } elseif (!$user) {
            foreach (explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) as $part) {
                $code = strtolower(substr(trim($part), 0, 2));
                if (isset(LANGS[$code])) {
                    $lang = $code;
                    break;
                }
            }
        }
    }
    return $lang;
}

/** Remember the choice for the login page (one year). */
function lang_cookie(string $lang): void
{
    setcookie('lang', $lang, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'secure' => is_https(), 'httponly' => true]);
}

/** The built-in dictionary (lang/translations.php): English => [German, French]. */
function i18n_builtin(): array
{
    static $all = null;
    $file = APP_DIR . '/lang/translations.php';
    return $all ??= is_file($file) ? (array)require $file : [];
}

/** Translations edited in Admin → Translations: English => ['de' => …, 'fr' => …, 'updated_at' => …]. */
function i18n_overrides(): array
{
    static $rows = null;
    if ($rows === null) {
        $rows = [];
        try {
            foreach (q('SELECT en, de, fr, updated_at FROM i18n_texts')->fetchAll() as $r) {
                $rows[(string)$r['en']] = $r;
            }
        } catch (Throwable $e) {
            // before the migration
        }
    }
    return $rows;
}

/** Built-in and edited translations together: English => [German, French] (an empty edited value keeps the built-in one). */
function i18n_merged(): array
{
    $all = i18n_builtin();
    foreach (i18n_overrides() as $en => $r) {
        $all[$en] = [
            trim((string)$r['de']) !== '' ? (string)$r['de'] : (string)($all[$en][0] ?? ''),
            trim((string)$r['fr']) !== '' ? (string)$r['fr'] : (string)($all[$en][1] ?? ''),
        ];
    }
    return $all;
}

/** [exact => translation, patterns => [regex => translation]] of the current language. */
function lang_dict(): array
{
    static $dict = null;
    if ($dict === null) {
        $dict = ['exact' => [], 'patterns' => []];
        $col = array_search(lang_current(), array_keys(LANGS), true) - 1; // de = 0, fr = 1
        if ($col >= 0) {
            foreach (i18n_merged() as $en => $both) {
                $tr = (string)($both[$col] ?? '');
                if ($tr === '') {
                    continue;
                }
                $dict['exact'][(string)$en] = $tr; // also for t(), which fills the placeholders itself
                if (str_contains((string)$en, '{')) {
                    $names = [];
                    $re = preg_replace_callback('/\\\\\{(\w+)\\\\\}/', function ($m) use (&$names) {
                        $names[] = $m[1];
                        return $m[1] === 'n' ? '(\d[\d\s.,]*)' : '(.+?)'; // {n} = a number
                    }, preg_quote((string)$en, '~'));
                    $dict['patterns']['~^' . $re . '$~su'] = [$tr, $names];
                }
            }
        }
    }
    return $dict;
}

/** Translation of a text, or the text itself. With a pattern key, the matched parts are put into the translation. */
function lang_lookup(string $text): ?string
{
    $dict = lang_dict();
    if (isset($dict['exact'][$text])) {
        return $dict['exact'][$text];
    }
    foreach ($dict['patterns'] as $re => [$tr, $names]) {
        if (preg_match($re, $text, $m)) {
            $parts = [];
            foreach ($names as $i => $name) {
                $parts['{' . $name . '}'] = lang_lookup($m[$i + 1]) ?? $m[$i + 1];
            }
            return strtr($tr, $parts);
        }
    }
    return null;
}

/** Translate a text; {name} placeholders are filled from $vars after translating. */
function t(string $text, array $vars = []): string
{
    $out = $text;
    if (lang_current() !== 'en') {
        $exact = lang_dict()['exact'];
        if (isset($exact[$text])) {
            $out = $exact[$text];
        } elseif (preg_match('/^(.*?)([.:…]+)$/su', $text, $m) && isset($exact[$m[1]])) {
            $out = $exact[$m[1]] . $m[2];
        }
    }
    return $vars ? strtr($out, array_combine(array_map(fn($k) => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars))) : $out;
}

/** Start translating the page output (layout_header()). */
function i18n_start(): void
{
    static $started = false;
    if (!$started && lang_current() !== 'en') {
        $started = true;
        ob_start('i18n_translate_html');
    }
}

/** Translate one piece of text (HTML-escaped), keeping the white space around it. */
function i18n_text(string $html): string
{
    $trim = trim($html);
    if ($trim === '' || !preg_match('/\p{L}/u', $trim)) {
        return $html;
    }
    $plain = html_entity_decode($trim, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $tr = i18n_lookup_loose($plain);
    if ($tr === null) {
        i18n_collect($plain);
        return $html;
    }
    $start = strlen($html) - strlen(ltrim($html));
    return substr($html, 0, $start) . htmlspecialchars($tr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . substr($html, $start + strlen($trim));
}

/**
 * Look up a text as it appears on a page: white space runs count as one space, and a trailing ":" "." "…" "→"
 * or a leading "+" "✓" "★" … is kept around the translation ("Location:" → "Ort:", "+ New item" → "+ Neuer Artikel").
 */
function i18n_lookup_loose(string $plain): ?string
{
    $plain = preg_replace('/\s+/u', ' ', trim($plain));
    if (($tr = lang_lookup($plain)) !== null) {
        return $tr;
    }
    $pre = $post = '';
    if (preg_match('/^([+✓★☆⚠↻↺←✕×📷🖨🔁]\s*|[.,;)]\s+)(.+)$/su', $plain, $m)) { // also ". Users pick…" after a <code>
        [$pre, $plain] = [$m[1], $m[2]];
    }
    if (preg_match('/^(.*?)(\s*[:.…→›?!·]+)$/su', $plain, $m) && $m[1] !== '') {
        [$plain, $post] = [$m[1], $m[2]];
    }
    if (lang_current() === 'fr' && preg_match('/^\s*([:?!;])(.*)$/su', $post, $p)) {
        $post = "\u{202F}" . $p[1] . $p[2]; // French: a (narrow) space before : ? ! ;
    }
    if (($pre !== '' || $post !== '') && ($tr = lang_lookup($plain)) !== null) {
        // a translation that already ends with the same punctuation keeps just one
        return $pre . ($post !== '' && str_ends_with($tr, trim($post)) ? $tr : $tr . $post);
    }
    return null;
}

/** Output buffer callback: translate a whole HTML page. */
function i18n_translate_html(string $html): string
{
    if ($html === '' || !str_contains($html, '<')) {
        return $html;
    }
    // keep scripts, styles, code, pre, textareas and elements marked translate="no" as they are (only the
    // attributes of a textarea / code / pre opening tag are translated); they are put back after translating
    $kept = [];
    $keep = function (string $block) use (&$kept): string {
        $kept[] = $block;
        return "\x01" . (count($kept) - 1) . "\x02";
    };
    $html = preg_replace_callback('~<(\w+)\b[^>]*\stranslate="no"[^>]*>.*?</\1\s*>~si', fn($m) => $keep($m[0]), $html);
    $html = preg_replace_callback('~<(script|style|textarea|pre|code)\b[^>]*>.*?</\1\s*>~si',
        fn($m) => $keep(preg_match('~^<(script|style)~i', $m[0]) ? $m[0] : i18n_attrs_only($m[0])), $html);
    // tags | kept-block markers (left as they are) | text
    $out = preg_replace_callback('~(<!--.*?-->|<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|\x01\d+\x02)|([^<\x01]+)~s', function ($m) {
        if ($m[1] !== '') {
            return $m[1][0] === "\x01" || str_starts_with($m[1], '<!--') ? $m[1] : i18n_tag($m[1]);
        }
        return i18n_text($m[2]);
    }, $html);
    $out = preg_replace_callback('~\x01(\d+)\x02~', fn($m) => $kept[(int)$m[1]], $out);
    i18n_collect_save();
    return $out;
}

/* ---------- Collecting untranslated texts (Admin → Translations → Collected) ----------
 * While switched on, texts of the pages that have no translation are recorded with the page they were seen on.
 * That also catches data (item names, …): the administrator ignores those in the list. */

function i18n_collecting(): bool
{
    static $on = null;
    return $on ??= (function_exists('setting_get') && setting_get('i18n_collect', '0') === '1');
}

/** Remember an untranslated text of this page (saved by i18n_collect_save()). */
function i18n_collect(string $plain, bool $save = false): void
{
    static $texts = [];
    if ($save) {
        if ($texts) {
            $page = mb_substr((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), 0, 200);
            try {
                foreach (array_keys($texts) as $t) {
                    q("INSERT INTO i18n_missing (en, page) VALUES (?, ?)
                       ON CONFLICT(en) DO UPDATE SET seen = seen + 1, page = excluded.page, last_seen = datetime('now', 'localtime')", [$t, $page]);
                }
            } catch (Throwable $e) {
                // before the migration, or the database is busy: try again on another page
            }
            $texts = [];
        }
        return;
    }
    if (!i18n_collecting()) {
        return;
    }
    $plain = preg_replace('/\s+/u', ' ', trim($plain));
    $plain = trim(preg_replace('/^[+✓★☆⚠↻↺←✕×📷🖨🔁]\s*|\s*[:.…→›?!·]+$/u', '', $plain));
    // skip what is clearly not interface text: numbers, codes, addresses, very long texts
    if (mb_strlen($plain) < 2 || mb_strlen($plain) > 300 || !preg_match('/\p{L}{2}/u', $plain)
        || preg_match('/^[\p{Lu}\d\-_:.\/#@]+$/u', $plain) || preg_match('~^(https?://|www\.)~i', $plain)
        || isset(i18n_builtin()[$plain]) || isset(i18n_overrides()[$plain]) || i18n_looks_like_data($plain)) {
        return;
    }
    $texts[$plain] = true;
}

/** Data or already translated text, not worth collecting: names, paths ("A › B"), "Name (Category)", e-mail addresses, … */
function i18n_looks_like_data(string $plain): bool
{
    static $translated = null;
    if ($translated === null) {
        $translated = [];
        foreach (i18n_merged() as $both) {
            foreach ($both as $tr) {
                $translated[mb_strtolower((string)$tr)] = true;
            }
        }
    }
    $names = i18n_data_names();
    $low = mb_strtolower($plain);
    if (isset($names[$low]) || isset($translated[$low]) || str_contains($plain, ' › ') || str_contains($plain, '@')
        || preg_match('/^[A-Z]{3} \(.+\)$/u', $plain)) {
        return true;
    }
    // strip tree marks, icons, "#", counts and a trailing "·": "└ 🚪 Atelier (Room)", "#IOT (103)", "admin ·"
    $core = trim(preg_replace(['/^[^\p{L}\d]+/u', '/\s*\(\d+\)$/u', '/\s*·$/u'], '', $plain));
    if (isset($names[mb_strtolower($core)])) {
        return true;
    }
    // "Serial number (IT Device)", "Atelier (Room)": a name with a name in brackets
    return (bool)preg_match('/^(.+?) \((.+)\)$/u', $core, $m)
        && (isset($names[mb_strtolower($m[1])]) || isset(i18n_builtin()[$m[1]]))
        && (isset($names[mb_strtolower($m[2])]) || isset(i18n_builtin()[$m[2]]));
}

/** Names that are data, not interface text (items, locations, categories, users, …), lower-cased; skipped when collecting. */
function i18n_data_names(): array
{
    static $names = null;
    if ($names === null) {
        $names = [mb_strtolower((string)cfg('app_name')) => true, mb_strtolower('📦 ' . cfg('app_name')) => true];
        $sql = ['SELECT name FROM items', 'SELECT type FROM items WHERE type IS NOT NULL', 'SELECT brand FROM items WHERE brand IS NOT NULL',
                'SELECT model FROM items WHERE model IS NOT NULL', 'SELECT name FROM locations', 'SELECT name FROM item_categories',
                'SELECT name FROM collections', 'SELECT name FROM custom_fields', 'SELECT name FROM tags', 'SELECT name FROM item_types',
                'SELECT name FROM location_types', 'SELECT name FROM themes', 'SELECT username FROM users', 'SELECT display_name FROM users WHERE display_name IS NOT NULL',
                'SELECT value FROM item_field_values WHERE length(value) < 100', 'SELECT name FROM saved_filters'];
        foreach ($sql as $s) {
            try {
                foreach (q($s)->fetchAll(PDO::FETCH_COLUMN) as $v) {
                    $names[mb_strtolower(trim((string)$v))] = true;
                }
            } catch (Throwable $e) {
                // a table of an older schema
            }
        }
    }
    return $names;
}

function i18n_collect_save(): void
{
    if (i18n_collecting()) {
        i18n_collect('', true);
    }
}

/** Translate the attributes of the opening tag of a kept block (e.g. a textarea's placeholder). */
function i18n_attrs_only(string $block): string
{
    return preg_replace_callback('~^<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~', fn($m) => i18n_tag($m[0]), $block, 1);
}

/** Translate the readable attributes of one tag. */
function i18n_tag(string $tag): string
{
    if ($tag[1] === '/' || $tag[1] === '!' || !preg_match('~\s(title|placeholder|aria-label|alt|data-confirm|data-title|label|value|content)=~i', $tag)) {
        return $tag;
    }
    $isButton = (bool)preg_match('~^<input\b[^>]*\stype="(submit|button|reset)"~i', $tag);
    $isMeta = (bool)preg_match('~^<meta\b[^>]*name="(description|apple-mobile-web-app-title)"~i', $tag);
    return preg_replace_callback('~(\s)(title|placeholder|aria-label|alt|data-confirm|data-title|label|value|content)="([^"]*)"~i',
        function ($m) use ($isButton, $isMeta) {
            $attr = strtolower($m[2]);
            if (($attr === 'value' && !$isButton) || ($attr === 'content' && !$isMeta) || trim($m[3]) === '') {
                return $m[0];
            }
            $plain = html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $tr = i18n_lookup_loose($plain);
            if ($tr === null) {
                i18n_collect($plain);
            }
            return $tr === null ? $m[0] : $m[1] . $m[2] . '="' . htmlspecialchars($tr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }, $tag);
}
