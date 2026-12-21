<?php
/**
 * Penulis file XLSX minimal tanpa library eksternal (memakai ZipArchive).
 *
 * Dipakai oleh halaman export laporan. Mendukung:
 *  - judul digabung (merge) di baris 1
 *  - header bertingkat: grup di baris 2 (merge horizontal / vertikal), subheader di baris 3
 *  - warna fill, border tipis, format angka & mata uang Rupiah
 *  - freeze pane, auto-filter, pengaturan cetak landscape
 *
 * Parameter $columns: array of ['label'=>..., 'group'=>..., 'width'=>..., 'format'=>'text|number|currency']
 * Parameter $totals : array [index_kolom => nilai], plus '_label' dan '_label_col' (opsional)
 */

function xlsx_escape(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function xlsx_col_letter(int $index): string
{
    $letters = '';
    $n = $index + 1;
    while ($n > 0) {
        $n--;
        $letters = chr(65 + ($n % 26)) . $letters;
        $n = intdiv($n, 26);
    }
    return $letters;
}

function xlsx_cell(string $ref, $value, int $style, bool $numeric = false): string
{
    if ($numeric && is_numeric($value)) {
        return '<c r="' . $ref . '" s="' . $style . '"><v>' . (float) $value . '</v></c>';
    }
    return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
        . xlsx_escape((string) $value) . '</t></is></c>';
}

function export_xlsx(string $title, array $columns, array $rows, array $totals = [], string $filename = 'export'): void
{
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        die('Ekstensi PHP zip tidak tersedia, sehingga export XLSX tidak dapat dibuat.');
    }

    $cols = [];
    foreach ($columns as $c) {
        $format = (string) ($c['format'] ?? 'text');
        $cols[] = [
            'label'  => (string) ($c['label'] ?? ''),
            'group'  => (string) ($c['group'] ?? ''),
            'width'  => (float) ($c['width'] ?? 16),
            'format' => in_array($format, ['text', 'number', 'currency'], true) ? $format : 'text',
        ];
    }
    $colCount = count($cols);
    if ($colCount === 0) {
        http_response_code(500);
        die('Definisi kolom export kosong.');
    }
    $lastCol = xlsx_col_letter($colCount - 1);

    // Group header: indeks awal => indeks akhir (segmen bersebelahan dengan label sama).
    $groups = [];
    $i = 0;
    while ($i < $colCount) {
        $g = $cols[$i]['group'];
        if ($g === '') { $i++; continue; }
        $j = $i + 1;
        while ($j < $colCount && $cols[$j]['group'] === $g) $j++;
        $groups[$i] = $j - 1;
        $i = $j;
    }

    $merges = ['A1:' . $lastCol . '1'];
    foreach ($groups as $start => $end) {
        if ($end > $start) {
            $merges[] = xlsx_col_letter($start) . '2:' . xlsx_col_letter($end) . '2';
        }
    }
    $ungrouped = [];
    foreach ($cols as $idx => $c) {
        $inGroup = false;
        foreach ($groups as $start => $end) {
            if ($idx >= $start && $idx <= $end && $end > $start) { $inGroup = true; break; }
        }
        if (!$inGroup) {
            $ungrouped[$idx] = true;
            $merges[] = xlsx_col_letter($idx) . '2:' . xlsx_col_letter($idx) . '3';
        }
    }

    $rowNum = 1;
    $xml = ''; // potongan baris; deklarasi XML ditulis sekali di $sheetXml

    // Baris 1 — judul.
    $cells = xlsx_cell('A1', $title, 1);
    for ($c = 1; $c < $colCount; $c++) $cells .= '<c r="' . xlsx_col_letter($c) . '1" s="1"/>';
    $xml .= '<row r="1" ht="26" customHeight="1">' . $cells . '</row>';

    // Baris 2 — grup header.
    $rowNum = 2;
    $cells = '';
    foreach ($cols as $idx => $c) {
        $ref = xlsx_col_letter($idx) . '2';
        if (isset($groups[$idx])) $label = $c['group'];           // awal grup
        elseif (isset($ungrouped[$idx])) $label = $c['label'];   // kolom tanpa grup: label di row 2 (merge vertikal)
        else $label = '';                                        // bagian dari grup, sel kosong
        $cells .= xlsx_cell($ref, $label, 2);
    }
    $xml .= '<row r="2" ht="22" customHeight="1">' . $cells . '</row>';

    // Baris 3 — subheader.
    $rowNum = 3;
    $cells = '';
    foreach ($cols as $idx => $c) {
        $ref = xlsx_col_letter($idx) . '3';
        $cells .= isset($ungrouped[$idx]) ? xlsx_cell($ref, '', 2) : xlsx_cell($ref, $c['label'], 3);
    }
    $xml .= '<row r="3" ht="24" customHeight="1">' . $cells . '</row>';

    // Baris data.
    $styleMap = [
        'text'     => [4, 5],
        'number'   => [6, 7],
        'currency' => [8, 9],
    ];
    $dataStart = 4;
    $rowNum = $dataStart;
    foreach ($rows as $ri => $r) {
        $alt = ($ri % 2 === 1);
        $cells = '';
        foreach ($cols as $ci => $c) {
            $value = is_array($r) ? ($r[$ci] ?? '') : '';
            $pair = $styleMap[$c['format']];
            $style = $pair[$alt ? 1 : 0];
            $cells .= xlsx_cell(xlsx_col_letter($ci) . $rowNum, $value, $style, $c['format'] !== 'text');
        }
        $xml .= '<row r="' . $rowNum . '">' . $cells . '</row>';
        $rowNum++;
    }
    $lastDataRow = $rowNum - 1;

    // Baris total.
    if ($totals) {
        $labelCol = (int) ($totals['_label_col'] ?? 0);
        $cells = '';
        foreach ($cols as $ci => $c) {
            $ref = xlsx_col_letter($ci) . $rowNum;
            $value = $totals[$ci] ?? '';
            if (isset($totals['_label']) && $ci === $labelCol) $value = $totals['_label'];
            if ($c['format'] === 'currency') $style = 12;
            elseif ($c['format'] === 'number') $style = 11;
            else $style = 10;
            $cells .= xlsx_cell($ref, $value, $style, $c['format'] !== 'text');
        }
        $xml .= '<row r="' . $rowNum . '" ht="22" customHeight="1">' . $cells . '</row>';
    }
    $lastRow = $rowNum;

    $colsXml = '';
    foreach ($cols as $idx => $c) {
        $n = $idx + 1;
        $colsXml .= '<col min="' . $n . '" max="' . $n . '" width="' . $c['width'] . '" customWidth="1"/>';
    }
    $mergeXml = '<mergeCells count="' . count($merges) . '">';
    foreach ($merges as $range) $mergeXml .= '<mergeCell ref="' . $range . '"/>';
    $mergeXml .= '</mergeCells>';

    $filterXml = '';
    if ($lastDataRow >= $dataStart) {
        $filterXml = '<autoFilter ref="A3:' . $lastCol . $lastDataRow . '"/>';
    }

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:' . $lastCol . $lastRow . '"/>'
        . '<sheetViews><sheetView workbookViewId="0">'
        . '<pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="A4" sqref="A4"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . '<cols>' . $colsXml . '</cols>'
        . '<sheetData>' . $xml . '</sheetData>'
        . $filterXml
        . $mergeXml
        . '<printOptions horizontalCentered="1"/>'
        . '<pageMargins left="0.4" right="0.4" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<workbookPr/><bookViews><workbookView/></bookViews>'
        . '<sheets><sheet name="Laporan" sheetId="1" r:id="rId1"/></sheets>'
        . '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">\'Laporan\'!$1:$3</definedName></definedNames>'
        . '<calcPr calcId="191029"/>'
        . '</workbook>';

    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="2">'
        . '<numFmt numFmtId="164" formatCode="&quot;Rp &quot;#,##0"/>'
        . '<numFmt numFmtId="165" formatCode="#,##0"/>'
        . '</numFmts>'
        . '<fonts count="3">'
        . '<font><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="14"/><color rgb="FF0B4F3E"/><name val="Calibri"/><family val="2"/></font>'
        . '</fonts>'
        . '<fills count="6">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2EFDA"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9EAF7"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFEFF6FC"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border>'
        . '<left style="thin"><color rgb="FFAAB7C4"/></left><right style="thin"><color rgb="FFAAB7C4"/></right>'
        . '<top style="thin"><color rgb="FFAAB7C4"/></top><bottom style="thin"><color rgb="FFAAB7C4"/></bottom><diagonal/>'
        . '</border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="13">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="165" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="165" fontId="1" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="1" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
    if ($tmp === false) {
        http_response_code(500);
        die('Gagal membuat file sementara untuk export XLSX.');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmp);
        http_response_code(500);
        die('Gagal membuka file XLSX untuk ditulis.');
    }
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '-', $filename) ?: 'export';
    $safeName = trim($safeName, '-') ?: 'export';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeName . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: max-age=0');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/**
 * Export khusus "list orderan QMAS" — layout 26 kolom mengikuti sheet Google:
 * judul, PERIODE, header 3 baris (grup produk & penerimaan kas), lalu baris
 * BULAN ..., transaksi, dan TOTAL per bulan.
 *
 * $rows: [ ['type'=>'month','label'=>'BULAN JANUARI'],
 *          ['type'=>'data','cells'=>[26 nilai]],
 *          ['type'=>'total','cells'=>[26 nilai]] ]
 */
function export_xlsx_orderan(string $title, string $period, array $rows, string $filename): void
{
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        die('Ekstensi PHP zip tidak tersedia, sehingga export XLSX tidak dapat dibuat.');
    }

    $cols = [
        ['w' => 4,  'f' => 'text'],     // A (penanda)
        ['w' => 14, 'f' => 'text'],     // B TANGGAL
        ['w' => 24, 'f' => 'text'],     // C NAMA PELANGGAN
        ['w' => 11, 'f' => 'text'],     // D TGL LUNAS
        ['w' => 11, 'f' => 'text'],     // E TGL SETOR
        ['w' => 7,  'f' => 'number'], ['w' => 11, 'f' => 'currency'], ['w' => 11, 'f' => 'currency'], // F-H GL
        ['w' => 7,  'f' => 'number'], ['w' => 11, 'f' => 'currency'], ['w' => 11, 'f' => 'currency'], // I-K 240ML
        ['w' => 7,  'f' => 'number'], ['w' => 11, 'f' => 'currency'], ['w' => 11, 'f' => 'currency'], // L-N 330ML
        ['w' => 7,  'f' => 'number'], ['w' => 11, 'f' => 'currency'], ['w' => 11, 'f' => 'currency'], // O-Q 600ML
        ['w' => 7,  'f' => 'number'], ['w' => 11, 'f' => 'currency'], ['w' => 11, 'f' => 'currency'], // R-T 1.5L
        ['w' => 15, 'f' => 'currency'], // U LABA/RUGI
        ['w' => 15, 'f' => 'currency'], // V CASH
        ['w' => 15, 'f' => 'currency'], // W BANK
        ['w' => 15, 'f' => 'currency'], // X TAGIHAN
        ['w' => 3,  'f' => 'text'],     // Y
        ['w' => 18, 'f' => 'text'],     // Z KET
    ];
    $n = count($cols);
    $lastCol = xlsx_col_letter($n - 1);
    $merges = ['A1:' . $lastCol . '1', 'B3:B5', 'C3:C5', 'D3:D5', 'E3:E5',
        'F3:T3', 'V3:X3', 'Z3:Z5', 'F4:H4', 'I4:K4', 'L4:N4', 'O4:Q4', 'R4:T4'];

    $xml = '';
    $headerRow = function (int $r, array $labels, int $style, int $height) use (&$xml, $cols): void {
        $cells = '';
        foreach ($cols as $ci => $c) {
            $cells .= xlsx_cell(xlsx_col_letter($ci) . $r, $labels[$ci] ?? '', $style);
        }
        $xml .= '<row r="' . $r . '" ht="' . $height . '" customHeight="1">' . $cells . '</row>';
    };

    // Baris 1 — judul.
    $cells = xlsx_cell('A1', $title, 1);
    for ($c = 1; $c < $n; $c++) $cells .= '<c r="' . xlsx_col_letter($c) . '1" s="1"/>';
    $xml .= '<row r="1" ht="26" customHeight="1">' . $cells . '</row>';

    // Baris 2 — periode.
    $cells = '';
    for ($c = 0; $c < $n; $c++) $cells .= xlsx_cell(xlsx_col_letter($c) . '2', $c === 1 ? $period : '', 1);
    $xml .= '<row r="2" ht="22" customHeight="1">' . $cells . '</row>';

    // Baris 3 — grup.
    $h3 = [1 => 'TANGGAL', 2 => 'NAMA PELANGGAN', 3 => 'TGL LUNAS', 4 => 'TGL SETOR',
           5 => 'PRODUK', 21 => 'PENERIMAAN KAS', 25 => 'KET'];
    $headerRow(3, $h3, 2, 22);

    // Baris 4 — nama produk & cash/bank/tagihan.
    $h4 = [5 => 'QMAS GL 19L', 8 => 'QMAS 240 ML', 11 => 'QMAS 330ML',
           14 => 'QMAS 600 ML', 17 => 'QMAS 1.5L', 21 => 'CASH', 22 => 'BANK', 23 => 'TAGIHAN'];
    $headerRow(4, $h4, 3, 22);

    // Baris 5 — QTT/PRICE/HPP & LABA/RUGI.
    $h5 = [];
    for ($base = 5; $base <= 17; $base += 3) {
        $h5[$base] = 'QTT'; $h5[$base + 1] = 'PRICE'; $h5[$base + 2] = 'HPP';
    }
    $h5[20] = 'LABA/RUGI';
    $headerRow(5, $h5, 3, 22);

    // Baris data / pemisah bulan / subtotal.
    $rowNum = 6;
    $styleMap = ['text' => [4, 5], 'number' => [6, 7], 'currency' => [8, 9]];
    foreach ($rows as $ri => $spec) {
        $type = $spec['type'] ?? 'data';
        $cells = '';
        if ($type === 'month') {
            for ($ci = 0; $ci < $n; $ci++) {
                $cells .= xlsx_cell(xlsx_col_letter($ci) . $rowNum, $ci === 1 ? ($spec['label'] ?? '') : '', 10);
            }
        } else {
            $vals = $spec['cells'] ?? [];
            for ($ci = 0; $ci < $n; $ci++) {
                $format = $cols[$ci]['f'];
                $value = $vals[$ci] ?? '';
                if ($type === 'total') {
                    $style = $format === 'currency' ? 12 : ($format === 'number' ? 11 : 10);
                } else {
                    $pair = $styleMap[$format];
                    $style = $pair[($ri % 2 === 1) ? 1 : 0];
                }
                $cells .= xlsx_cell(xlsx_col_letter($ci) . $rowNum, $value, $style, $format !== 'text' && is_numeric($value));
            }
        }
        $xml .= '<row r="' . $rowNum . '">' . $cells . '</row>';
        $rowNum++;
    }
    $lastRow = $rowNum - 1;

    $colsXml = '';
    foreach ($cols as $ci => $c) {
        $p = $ci + 1;
        $colsXml .= '<col min="' . $p . '" max="' . $p . '" width="' . $c['w'] . '" customWidth="1"/>';
    }
    $mergeXml = '<mergeCells count="' . count($merges) . '">';
    foreach ($merges as $m) $mergeXml .= '<mergeCell ref="' . $m . '"/>';
    $mergeXml .= '</mergeCells>';

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:' . $lastCol . $lastRow . '"/>'
        . '<sheetViews><sheetView workbookViewId="0">'
        . '<pane ySplit="5" topLeftCell="A6" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="A6" sqref="A6"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . '<cols>' . $colsXml . '</cols>'
        . '<sheetData>' . $xml . '</sheetData>'
        . $mergeXml
        . '<printOptions horizontalCentered="1"/>'
        . '<pageMargins left="0.3" right="0.3" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<workbookPr/><bookViews><workbookView/></bookViews>'
        . '<sheets><sheet name="List Orderan" sheetId="1" r:id="rId1"/></sheets>'
        . '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">\'List Orderan\'!$1:$5</definedName></definedNames>'
        . '<calcPr calcId="191029"/>'
        . '</workbook>';

    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="2">'
        . '<numFmt numFmtId="164" formatCode="&quot;Rp &quot;#,##0"/>'
        . '<numFmt numFmtId="165" formatCode="#,##0"/>'
        . '</numFmts>'
        . '<fonts count="3">'
        . '<font><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/></font>'
        . '<font><b/><sz val="14"/><color rgb="FF0B4F3E"/><name val="Calibri"/><family val="2"/></font>'
        . '</fonts>'
        . '<fills count="6">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2EFDA"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9EAF7"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFEFF6FC"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFAAB7C4"/></left><right style="thin"><color rgb="FFAAB7C4"/></right>'
        . '<top style="thin"><color rgb="FFAAB7C4"/></top><bottom style="thin"><color rgb="FFAAB7C4"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="13">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="165" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="165" fontId="1" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '<xf numFmtId="164" fontId="1" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';
    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';
    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
    if ($tmp === false) { http_response_code(500); die('Gagal membuat file sementara untuk export XLSX.'); }
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) { @unlink($tmp); http_response_code(500); die('Gagal membuka file XLSX untuk ditulis.'); }
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '-', $filename) ?: 'export';
    $safeName = trim($safeName, '-') ?: 'export';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeName . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: max-age=0');
    readfile($tmp);
    @unlink($tmp);
    exit;
}
