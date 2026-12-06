<?php
declare(strict_types=1);

// Small Markdown → HTML renderer for the help pages (docs/*.md, see help.php).
// Supports: # headings (with id anchors), paragraphs, **bold**, *italic*, `code`, ``` fenced code ```,
// [links](target), - / 1. lists (nested by indentation), | tables |, > quotes and --- rules.
// All text is escaped; $link turns a link target into an href (e.g. help page names into URLs).

function markdown_slug(string $text): string
{
    $s = strtolower(trim(preg_replace('/[^\pL\pN]+/u', '-', strip_tags($text)), '-'));
    return $s !== '' ? $s : 'section';
}

function markdown_inline(string $text, callable $link): string
{
    // code spans first, so their content is left alone
    $codes = [];
    $text = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codes) {
        $codes[] = '<code>' . h($m[1]) . '</code>';
        return "\x00" . (count($codes) - 1) . "\x00";
    }, $text);
    $links = [];
    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) use (&$links, $link) {
        $href = $link($m[2]);
        $ext = preg_match('~^https?://~i', $href) ? ' target="_blank" rel="noopener"' : '';
        $links[] = ['<a href="' . h($href) . '"' . $ext . '>', '</a>'];
        $i = count($links) - 1;
        return "\x01" . $i . "\x01" . $m[1] . "\x02" . $i . "\x02";
    }, $text);
    $html = h($text);
    $html = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html);
    $html = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<em>$1</em>', $html);
    $html = preg_replace_callback("/\x01(\d+)\x01/", fn($m) => $links[(int)$m[1]][0], $html);
    $html = preg_replace_callback("/\x02(\d+)\x02/", fn($m) => $links[(int)$m[1]][1], $html);
    return preg_replace_callback("/\x00(\d+)\x00/", fn($m) => $codes[(int)$m[1]], $html);
}

/** @return array{html: string, title: string, toc: list<array{level: int, id: string, text: string}>} */
function markdown_render(string $md, ?callable $link = null): array
{
    $link ??= fn(string $t): string => $t;
    $lines = preg_split('/\r\n|\r|\n/', $md);
    $out = [];
    $title = '';
    $toc = [];
    $ids = [];
    $para = [];
    $n = count($lines);

    $flush = function () use (&$para, &$out, $link) {
        if ($para) {
            $out[] = '<p>' . markdown_inline(implode(' ', $para), $link) . '</p>';
            $para = [];
        }
    };

    for ($i = 0; $i < $n; $i++) {
        $line = $lines[$i];
        $trim = trim($line);

        if ($trim === '') {
            $flush();
            continue;
        }
        // fenced code
        if (str_starts_with($trim, '```')) {
            $flush();
            $code = [];
            for ($i++; $i < $n && !str_starts_with(trim($lines[$i]), '```'); $i++) {
                $code[] = $lines[$i];
            }
            $out[] = '<pre><code>' . h(implode("\n", $code)) . '</code></pre>';
            continue;
        }
        // heading
        if (preg_match('/^(#{1,4})\s+(.+?)\s*#*$/', $trim, $m)) {
            $flush();
            $level = strlen($m[1]);
            $id = markdown_slug($m[2]);
            $base = $id;
            for ($k = 2; isset($ids[$id]); $k++) {
                $id = $base . '-' . $k;
            }
            $ids[$id] = true;
            $inner = markdown_inline($m[2], $link);
            if ($level === 1 && $title === '') {
                $title = $m[2];
            } elseif ($level <= 3) {
                $toc[] = ['level' => $level, 'id' => $id, 'text' => $m[2]];
            }
            $out[] = "<h$level id=\"" . h($id) . "\">$inner</h$level>";
            continue;
        }
        // rule
        if (preg_match('/^(-{3,}|\*{3,})$/', $trim)) {
            $flush();
            $out[] = '<hr>';
            continue;
        }
        // table: a | row followed by a |---| row
        if (str_starts_with($trim, '|') && $i + 1 < $n && preg_match('/^\|?\s*:?-+/', trim($lines[$i + 1]))) {
            $flush();
            $cells = fn(string $row): array => array_map('trim', explode('|', trim(trim($row), '|')));
            $html = '<div class="table-wrap"><table><thead><tr>';
            foreach ($cells($trim) as $c) {
                $html .= '<th>' . markdown_inline($c, $link) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            for ($i += 2; $i < $n && str_starts_with(trim($lines[$i]), '|'); $i++) {
                $html .= '<tr>';
                foreach ($cells($lines[$i]) as $c) {
                    $html .= '<td>' . markdown_inline($c, $link) . '</td>';
                }
                $html .= '</tr>';
            }
            $i--;
            $out[] = $html . '</tbody></table></div>';
            continue;
        }
        // quote
        if (str_starts_with($trim, '>')) {
            $flush();
            $quote = [];
            for (; $i < $n && str_starts_with(trim($lines[$i]), '>'); $i++) {
                $quote[] = ltrim(substr(trim($lines[$i]), 1));
            }
            $i--;
            $out[] = '<blockquote>' . markdown_render(implode("\n", $quote), $link)['html'] . '</blockquote>';
            continue;
        }
        // list (nested by indentation; continuation lines belong to the item above)
        if (preg_match('/^(\s*)([-*+]|\d+\.)\s+/', $line)) {
            $flush();
            $items = [];
            for (; $i < $n; $i++) {
                $l = $lines[$i];
                if (trim($l) === '') {
                    // a blank line ends the list unless the next line continues it
                    if ($i + 1 < $n && preg_match('/^(\s*)([-*+]|\d+\.)\s+/', $lines[$i + 1])) {
                        continue;
                    }
                    break;
                }
                if (preg_match('/^(\s*)([-*+]|\d+\.)\s+(.*)$/', $l, $m)) {
                    $items[] = ['indent' => strlen(str_replace("\t", '    ', $m[1])), 'ordered' => ctype_digit(rtrim($m[2], '.')), 'text' => $m[3]];
                } elseif ($items && preg_match('/^\s+\S/', $l)) {
                    $items[count($items) - 1]['text'] .= ' ' . trim($l);
                } else {
                    break;
                }
            }
            $i--;
            $out[] = markdown_list($items, $link);
            continue;
        }
        $para[] = $trim;
    }
    $flush();
    return ['html' => implode("\n", $out), 'title' => $title, 'toc' => $toc];
}

/** Builds nested <ul>/<ol> from list items with their indentation. */
function markdown_list(array $items, callable $link): string
{
    $html = '';
    $stack = []; // [indent, tag]
    foreach ($items as $it) {
        while ($stack && $it['indent'] < end($stack)[0]) {
            $html .= '</li></' . array_pop($stack)[1] . '>';
        }
        if (!$stack || $it['indent'] > end($stack)[0]) {
            $tag = $it['ordered'] ? 'ol' : 'ul';
            $html .= "<$tag>";
            $stack[] = [$it['indent'], $tag];
        } else {
            $html .= '</li>';
        }
        $html .= '<li>' . markdown_inline($it['text'], $link);
    }
    while ($stack) {
        $html .= '</li></' . array_pop($stack)[1] . '>';
    }
    return $html;
}
