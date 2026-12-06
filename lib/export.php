<?php
declare(strict_types=1);

/* Data exports of the item list (export.php): CSV and XML. $value($item, $key) returns a string or a list. */

/** CSV value: lists joined, and text that Excel would run as a formula ("=…", "+…", "@…") made harmless. */
function export_csv_cell(string|array $v): string
{
    $s = is_array($v) ? implode(', ', $v) : $v;
    return preg_match('/^[=+\-@\t\r]/', $s) && !is_numeric($s) ? "'" . $s : $s;
}

function export_csv(array $items, array $cols, array $columns, callable $value, string $delimiter, string $filename): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel then reads the file as UTF-8
    fputcsv($out, array_map(fn($k) => export_csv_cell($columns[$k][0]), $cols), $delimiter, '"', '');
    foreach ($items as $it) {
        fputcsv($out, array_map(fn($k) => export_csv_cell($value($it, $k)), $cols), $delimiter, '"', '');
    }
    fclose($out);
}

/** Text that is valid in XML (control characters and broken UTF-8 removed). */
function export_xml_text(string $s): string
{
    return (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($s, 'UTF-8'));
}

function export_xml(array $items, array $cols, array $columns, array $fieldsById, callable $value, string $title, array $filterInfo, string $filename): void
{
    header('Content-Type: application/xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $x = new XMLWriter();
    $x->openURI('php://output');
    $x->setIndent(true);
    $x->setIndentString('  ');
    $x->startDocument('1.0', 'UTF-8');
    $x->startElement('inventory');
    $x->writeAttribute('app', 'PolStock');
    $x->writeAttribute('exported', date('c'));
    $x->writeAttribute('items', (string)count($items));
    $x->writeElement('title', export_xml_text($title));
    foreach ($filterInfo as $line) {
        $x->writeElement('filter', export_xml_text($line));
    }
    foreach ($items as $it) {
        $x->startElement('item');
        $x->writeAttribute('id', (string)$it['id']);
        foreach ($cols as $k) {
            $v = $value($it, $k);
            if (preg_match('/^f(\d+)$/', $k, $m)) {
                // custom field: <field id="3" name="Warranty" type="date">2027-01-01</field>
                $f = $fieldsById[(int)$m[1]] ?? null;
                $x->startElement('field');
                $x->writeAttribute('id', $m[1]);
                $x->writeAttribute('name', export_xml_text($columns[$k][0]));
                $x->writeAttribute('type', (string)($f['field_type'] ?? 'text'));
                $x->text(export_xml_text((string)$v));
                $x->endElement();
            } elseif ($k === 'photo') {
                $x->startElement('photos');
                foreach ((array)$v as $url) {
                    $x->startElement('photo');
                    $x->writeAttribute('url', export_xml_text($url));
                    $x->endElement();
                }
                $x->endElement();
            } elseif ($k === 'tags') {
                $x->startElement('tags');
                foreach ((array)$v as $tag) {
                    $x->writeElement('tag', export_xml_text($tag));
                }
                $x->endElement();
            } else {
                $x->writeElement($k, export_xml_text((string)$v));
            }
        }
        $x->endElement();
    }
    $x->endElement();
    $x->endDocument();
    $x->flush();
}

/**
 * Excel workbook (.xlsx) with one sheet: bold, frozen header row with filter, then the rows.
 * $headers: column titles; $rows: lists of values (int/float become numbers, everything else text);
 * $widths: optional column widths in characters. Built with ZipWriter (lib/zip.php), no zip extension needed.
 */
function export_xlsx(array $headers, array $rows, string $sheetName, string $filename, array $widths = []): void
{
    require_once __DIR__ . '/zip.php';
    $esc = fn($s): string => htmlspecialchars(export_xml_text((string)$s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = function (int $i): string { // 0 → A, 26 → AA
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    };
    $cell = function ($v, string $ref, int $style) use ($esc): string {
        $s = $style ? ' s="' . $style . '"' : '';
        if (is_int($v) || is_float($v)) {
            return '<c r="' . $ref . '"' . $s . '><v>' . $v . '</v></c>';
        }
        return '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . $esc($v) . '</t></is></c>';
    };

    $last = $col(max(0, count($headers) - 1));
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
    if ($widths) {
        $sheet .= '<cols>';
        foreach (array_values($widths) as $i => $w) {
            $sheet .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$w . '" customWidth="1"/>';
        }
        $sheet .= '</cols>';
    }
    $sheet .= '<sheetData><row r="1">';
    foreach (array_values($headers) as $i => $h) {
        $sheet .= $cell((string)$h, $col($i) . '1', 1);
    }
    $sheet .= '</row>';
    foreach (array_values($rows) as $r => $row) {
        $n = $r + 2;
        $sheet .= '<row r="' . $n . '">';
        foreach (array_values($row) as $i => $v) {
            if ($v !== null && $v !== '') {
                $sheet .= $cell($v, $col($i) . $n, 0);
            }
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData><autoFilter ref="A1:' . $last . (count($rows) + 1) . '"/></worksheet>';

    $sheetName = $esc(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $sheetName), 0, 31));
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $sheetName . '" sheetId="1" r:id="rId1"/></sheets>'
            . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'' . str_replace("'", "''", $sheetName) . '\'!$A$1:$' . $last . '$' . (count($rows) + 1) . '</definedName></definedNames>'
            . '</workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '</styleSheet>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ];

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    try {
        $zip = new ZipWriter($tmp);
        foreach ($files as $name => $data) {
            $zip->addString($name, $data);
        }
        $zip->close();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
    } finally {
        @unlink($tmp);
    }
}
