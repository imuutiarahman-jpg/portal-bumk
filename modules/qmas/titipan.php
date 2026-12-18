<?php
/**
 * Titipan Qmas di Daqam Caffe.
 * Alur: titip barang (stok Qmas turun) -> lapor penjualan (omzet/laba di menu ini)
 *       -> setor hasil penjualan (tunai/transfer) sampai lunas.
 */
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('qmas');

$title = 'Titipan ke Daqam – Qmas';
$activeUnit = 'qmas';
$errors = [];

$tableOk = (bool) row("SHOW TABLES LIKE 'qmas_consignments'");
if (!$tableOk) {
    $errors[] = 'Tabel titipan belum tersedia. Jalankan sql/update_qmas_titipan.sql terlebih dahulu.';
}
$hasBatch = false;
if ($tableOk) {
    try { $hasBatch = (bool) row("SHOW COLUMNS FROM qmas_consignments LIKE 'import_batch'"); } catch (Throwable $e) { $hasBatch = false; }
}

$sheetUrlDefault = 'https://docs.google.com/spreadsheets/d/13ufO9fdmayOt6KXWSIniyKbr9BBNl89l/edit?pli=1&gid=897898318#gid=897898318';
$products = $tableOk ? all('SELECT * FROM qmas_products WHERE is_active=1 ORDER BY name') : [];

function titipan_totals(int $id): array
{
    $jual = (float) val('SELECT COALESCE(SUM(subtotal),0) FROM qmas_consignment_sales WHERE consignment_id=?', [$id]);
    $setor = (float) val('SELECT COALESCE(SUM(amount),0) FROM qmas_consignment_settlements WHERE consignment_id=?', [$id]);
    return ['jual' => $jual, 'setor' => $setor, 'sisa' => max(0, $jual - $setor)];
}

function titipan_status(array $tot): array
{
    if ($tot['jual'] <= 0.009) return ['Belum terjual', 'secondary'];
    if ($tot['sisa'] <= 0.009) return ['Lunas', 'success'];
    if ($tot['setor'] <= 0.009) return ['Belum disetor', 'warning'];
    return ['Setor sebagian', 'info'];
}

/* ---------- Helper impor Google Sheets ---------- */

/** Nomor TP/TPS mengikuti tanggal transaksi (bukan tanggal hari ini). */
function titipan_nomor(string $prefix, string $table, string $column, string $ymd): string
{
    $base = $prefix . '-' . $ymd . '-';
    $last = (int) val(
        "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX($column, '-', -1) AS UNSIGNED)), 0)
         FROM $table WHERE $column LIKE ?",
        [$base . '%']
    );
    for ($i = 1; $i <= 100; $i++) {
        $no = $base . str_pad((string) ($last + $i), 4, '0', STR_PAD_LEFT);
        if ((int) val("SELECT COUNT(*) FROM $table WHERE $column = ?", [$no]) === 0) return $no;
    }
    return $base . str_pad((string) ($last + 101), 4, '0', STR_PAD_LEFT);
}

/** Angka Rupiah dari sel ("Rp 17.000", " Rp - ", 17000, "1.000,5"). */
function titipan_angka($raw): float
{
    $s = trim((string) $raw);
    if ($s === '' || $s === '-' || strcasecmp(str_replace(' ', '', $s), 'Rp-') === 0) return 0;
    $s = str_replace(['Rp', ' ', "\u{00A0}"], '', $s);
    $s = str_replace('.', '', $s);
    $s = str_replace(',', '.', $s);
    return is_numeric($s) ? (float) $s : 0;
}

function titipan_bulan(string $nama): ?int
{
    $map = [
        'JANUARI' => 1, 'FEBRUARI' => 2, 'MARET' => 3, 'APRIL' => 4, 'MEI' => 5, 'JUNI' => 6,
        'JULI' => 7, 'AGUSTUS' => 8, 'SEPTEMBER' => 9, 'OKTOBER' => 10, 'NOVEMBER' => 11, 'DESEMBER' => 12,
    ];
    return $map[strtoupper(trim($nama))] ?? null;
}

/** "19 Jan 2026", "16 Des 26", "05 Okt 2026" -> YYYY-MM-DD. */
function titipan_tanggal(string $raw, int $tahun, ?string $bulanBerjalan): ?string
{
    $raw = trim(str_replace(['"', "'"], '', $raw));
    if ($raw === '') return null;
    $bulan = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'jun' => 6,
              'jul' => 7, 'agu' => 8, 'ags' => 8, 'sep' => 9, 'okt' => 10, 'nov' => 11, 'des' => 12];
    if (preg_match('/^(\d{1,2})\s+([A-Za-z]+)\s+(\d{4}|\d{2})(?!\d)/u', $raw, $m)) {
        $bl = $bulan[substr(strtolower($m[2]), 0, 3)] ?? null;
        if ($bl) {
            $th = (int) $m[3];
            if ($th < 100) $th += 2000;
            return sprintf('%04d-%02d-%02d', $th, $bl, min(31, max(1, (int) $m[1])));
        }
    }
    if ($bulanBerjalan) return $bulanBerjalan . '-' . date('t', strtotime($bulanBerjalan . '-01'));
    return null;
}

/**
 * Parse sheet "REKAPAN TAGIHAN QMAS – DAQAM COFFE".
 * Sumber kebenaran titipan = kolom STOK MASUK + harga per produk.
 */
function titipan_parse_sheet(string $csv, array $products): array
{
    $bySku = [];
    foreach ($products as $p) $bySku[strtoupper($p['sku'])] = $p;
    $labelProduk = [
        'GL PERDANA' => $bySku['QMS-G19'] ?? null,
        'GL REFIL'   => $bySku['QMS-G19'] ?? null,
        'GL'         => $bySku['QMS-G19'] ?? null,
        '240 MIL'    => $bySku['QMS-G22'] ?? null,
        '240ML'      => $bySku['QMS-G22'] ?? null,
        '330 MIL'    => $bySku['QMS-330'] ?? null,
        '330ML'      => $bySku['QMS-330'] ?? null,
        '600 MIL'    => $bySku['QMS-B60'] ?? null,
        '600ML'      => $bySku['QMS-B60'] ?? null,
        '1,5 LITER'  => $bySku['QMS-B15'] ?? null,
    ];
    $skuStok = ['QMS-G19', 'QMS-G22', 'QMS-330', 'QMS-B60'];

    $rows = [];
    $tmp = fopen('php://temp', 'r+');
    fwrite($tmp, $csv);
    rewind($tmp);
    while (($r = fgetcsv($tmp, 0, ',', '"', '\\')) !== false) {
        $rows[] = array_map(static fn($v) => trim((string) $v), $r);
    }
    fclose($tmp);

    $hIdx = -1;
    foreach ($rows as $i => $r) {
        if (in_array('TANGGAL', $r, true) && in_array('STOK MASUK', $r, true)) { $hIdx = $i; break; }
    }
    if ($hIdx < 0) return ['error' => 'Header TANGGAL / STOK MASUK tidak ditemukan pada sheet.'];

    $header = $rows[$hIdx];
    $labelRow = $rows[$hIdx + 1] ?? [];
    $subRow = $rows[$hIdx + 2] ?? [];
    for ($k = $hIdx + 1; $k <= min($hIdx + 4, count($rows) - 1); $k++) {
        if (in_array('QTT', $rows[$k], true)) {
            $labelRow = $rows[$k - 1] ?? [];
            $subRow = $rows[$k];
            break;
        }
    }
    $hMap = [];
    foreach ($header as $i => $v) if ($v !== '') $hMap[$v] = $i;
    $groups = [];
    foreach (['STOK MASUK' => 'masuk', 'STOK KELUAR' => 'keluar', 'STOK DAQAM' => 'daqam'] as $label => $key) {
        if (!isset($hMap[$label])) return ['error' => 'Kolom ' . $label . ' tidak ditemukan.'];
        $s = $hMap[$label];
        $groups[$key] = [$s, $s + 1, $s + 2, $s + 3];
    }
    $tglIdx = $hMap['TANGGAL'] ?? 0;
    $ketIdx = $hMap['KETERANGAN'] ?? 1;
    $tagIdx = $hMap['TAGIHAN'] ?? null;
    $bayarIdx = $hMap['PELUNASAN'] ?? null;
    $sisaIdx = $hMap['SISA TAGIHAN'] ?? null;

    $pairs = [];
    for ($i = 0; $i < count($subRow) - 1; $i++) {
        if (strtoupper($subRow[$i]) === 'QTT' && strtoupper($subRow[$i + 1]) === 'PRICE') {
            $label = strtoupper(trim($labelRow[$i] ?? ''));
            if (!empty($labelProduk[$label])) {
                $pairs[] = ['qty' => $i, 'price' => $i + 1, 'product' => $labelProduk[$label]];
            }
        }
    }
    if (!$pairs) return ['error' => 'Pasangan QTT/PRICE produk tidak ditemukan.'];

    $tahun = 0;
    foreach ($rows as $r) {
        $raw = (string) ($r[$tglIdx] ?? '');
        if (preg_match('/\b(\d{4})\b/', $raw, $m)) $tahun = max($tahun, (int) $m[1]);
        elseif (preg_match('/\b\d{1,2}\s+[A-Za-z]+\s+(\d{2})\b/u', $raw, $m)) $tahun = max($tahun, 2000 + (int) $m[1]);
    }
    if ($tahun < 2000) $tahun = (int) date('Y');

    $titipan = []; $penjualan = []; $setoran = []; $peringatan = [];
    $bulanJalan = null; $tanggalTerakhir = null; $sisaSheet = 0; $tanpaTanggal = 0;

    foreach ($rows as $ri => $r) {
        if ($ri <= $hIdx + 2) continue;
        $rawTgl = (string) ($r[$tglIdx] ?? '');
        $ket = (string) ($r[$ketIdx] ?? '');

        if (preg_match('/^\W*(JANUARI|FEBRUARI|MARET|APRIL|MEI|JUNI|JULI|AGUSTUS|SEPTEMBER|OKTOBER|NOVEMBER|DESEMBER)\W*$/iu', $rawTgl, $m)) {
            $bl = titipan_bulan($m[1]);
            if ($bl) $bulanJalan = sprintf('%04d-%02d', $tahun, $bl);
            continue;
        }

        $tgl = titipan_tanggal($rawTgl, $tahun, $bulanJalan);
        if ($tgl) { $tanggalTerakhir = $tgl; $bulanJalan = substr($tgl, 0, 7); }
        $tglPakai = $tgl ?: ($bulanJalan ? $bulanJalan . '-' . date('t', strtotime($bulanJalan . '-01')) : date('Y-m-d'));

        $item = [];
        foreach ($pairs as $pair) {
            $qty = (int) round(titipan_angka($r[$pair['qty']] ?? ''));
            if ($qty <= 0) continue;
            $harga = titipan_angka($r[$pair['price']] ?? '');
            if ($harga <= 0) $harga = (float) $pair['product']['price'];
            $item[] = ['product' => $pair['product'], 'qty' => $qty, 'price' => $harga];
        }
        if ($item) {
            $tagihan = 0;
            foreach ($item as $it) $tagihan += $it['qty'] * $it['price'];
            $sheetTag = $tagIdx !== null ? titipan_angka($r[$tagIdx] ?? '') : 0;
            if ($sheetTag > 0 && abs($sheetTag - $tagihan) > 1) {
                $peringatan[] = ($tgl ?: ($ket ?: 'baris ' . ($ri + 1))) . ': tagihan sheet ' . rupiah($sheetTag) . ' != qty × harga ' . rupiah($tagihan);
            }
            if (!$tgl) $tanpaTanggal++;
            $titipan[] = ['date' => $tglPakai, 'items' => $item, 'tagihan' => $tagihan, 'ket' => $ket];
        }

        foreach ($groups['keluar'] as $k => $col) {
            $qty = (int) round(titipan_angka($r[$col] ?? ''));
            if ($qty <= 0) continue;
            $p = $bySku[$skuStok[$k]] ?? null;
            if ($p) $penjualan[] = ['date' => $tglPakai, 'product' => $p, 'qty' => $qty];
        }

        $bayar = $bayarIdx !== null ? titipan_angka($r[$bayarIdx] ?? '') : 0;
        if ($bayar > 0) $setoran[] = ['date' => $tglPakai, 'amount' => $bayar, 'ket' => $ket];
        if ($sisaIdx !== null) {
            $v = titipan_angka($r[$sisaIdx] ?? '');
            if ($v > 0) $sisaSheet = $v;
        }
    }

    $totalTag = 0;
    foreach ($titipan as $t) $totalTag += $t['tagihan'];
    $totalBayar = 0;
    foreach ($setoran as $s) $totalBayar += $s['amount'];
    $hitung = max(0, $totalTag - $totalBayar);
    if ($sisaSheet > 0 && abs($sisaSheet - $hitung) > 1) {
        $peringatan[] = 'Sisa tagihan di sheet ' . rupiah($sisaSheet) . ' vs hitungan dari STOK MASUK − PELUNASAN ' . rupiah($hitung)
            . ' (selisih ' . rupiah(abs($sisaSheet - $hitung)) . '). Import memakai hitungan dari baris.';
    }
    if ($tanpaTanggal) $peringatan[] = $tanpaTanggal . ' baris tidak bertanggal; tanggal diisi akhir bulan sesuai pembagian bulan di sheet.';

    return [
        'titipan' => $titipan, 'penjualan' => $penjualan, 'setoran' => $setoran,
        'peringatan' => $peringatan, 'total_tag' => $totalTag, 'total_bayar' => $totalBayar,
        'sisa' => $hitung, 'sisa_sheet' => $sisaSheet, 'tanggal_terakhir' => $tanggalTerakhir,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if (!$tableOk) {
        $errors[] = 'Migrasi titipan belum dijalankan, data tidak bisa disimpan.';

    /* ---------- Titip barang baru ---------- */
    } elseif ($action === 'tambah') {
        $dateRaw = trim((string) ($_POST['consignment_date'] ?? ''));
        $notes   = clean($_POST['notes'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) $errors[] = 'Tanggal titip tidak valid.';

        $pids = $_POST['product_id'] ?? [];
        $qtys = $_POST['quantity'] ?? [];
        $prices = $_POST['unit_price'] ?? [];
        $items = []; $seen = [];
        foreach ($pids as $i => $pid) {
            $pid = (int) $pid;
            $qty = (int) ($qtys[$i] ?? 0);
            $price = max(0, (float) ($prices[$i] ?? 0));
            if ($pid < 1 || $qty < 1) continue;
            if (isset($seen[$pid])) { $errors[] = 'Produk tidak boleh duplikat dalam satu titipan.'; break; }
            $seen[$pid] = true;
            $p = row('SELECT * FROM qmas_products WHERE id=? AND is_active=1', [$pid]);
            if (!$p) { $errors[] = 'Produk tidak ditemukan.'; continue; }
            if ($price <= 0) $price = (float) $p['price'];
            $items[] = ['product' => $p, 'qty' => $qty, 'price' => $price];
        }
        if (!$items) $errors[] = 'Tambahkan minimal satu produk dengan jumlah lebih dari 0.';

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $no = transaction_no('TP', 'qmas_consignments', 'consignment_no');
                $tanggal = $dateRaw . ' ' . date('H:i:s');
                run('INSERT INTO qmas_consignments (consignment_no,consignment_date,party,notes,user_id,created_at) VALUES (?,?,?,?,?,NOW())',
                    [$no, $tanggal, 'Daqam Caffe', $notes, current_user()['id']]);
                $cid = last_id();
                foreach ($items as $it) {
                    run('INSERT INTO qmas_consignment_items (consignment_id,product_id,quantity,unit_price,unit_cost,sold_quantity) VALUES (?,?,?,?,?,0)',
                        [$cid, $it['product']['id'], $it['qty'], $it['price'], $it['product']['cost']]);
                }
                qmas_recalc_stock();
                $pdo->commit();
                activity('qmas', 'Titip ' . count($items) . ' produk ke Daqam (' . $no . ')');
                flash_set('success', 'Titipan ' . $no . ' berhasil. Stok Qmas berkurang; omzet akan tercatat saat penjualan dilaporkan.');
                redirect('/modules/qmas/titipan.php?detail=' . $cid);
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal menyimpan titipan: ' . $e->getMessage();
            }
        }

    /* ---------- Lapor penjualan ---------- */
    } elseif ($action === 'jual') {
        $cid = (int) ($_POST['consignment_id'] ?? 0);
        $itemId = (int) ($_POST['item_id'] ?? 0);
        $qty = (int) ($_POST['quantity'] ?? 0);
        $priceRaw = trim((string) ($_POST['unit_price'] ?? ''));
        $dateRaw = trim((string) ($_POST['sale_date'] ?? ''));

        $item = $itemId > 0 ? row('SELECT i.*, p.name product_name, p.size FROM qmas_consignment_items i JOIN qmas_products p ON p.id=i.product_id WHERE i.id=?', [$itemId]) : null;
        if (!$item || (int) $item['consignment_id'] !== $cid) {
            $errors[] = 'Item titipan tidak ditemukan.';
        } else {
            $sisaQty = (int) $item['quantity'] - (int) $item['sold_quantity'];
            if ($qty < 1) $errors[] = 'Jumlah terjual minimal 1.';
            if ($qty > $sisaQty) $errors[] = 'Jumlah melebihi sisa titipan (' . angka($sisaQty) . ').';
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) $errors[] = 'Tanggal penjualan tidak valid.';
            $price = is_numeric($priceRaw) ? max(0, (float) $priceRaw) : (float) $item['unit_price'];
            if ($price <= 0) $price = (float) $item['unit_price'];
        }

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $saleAt = $dateRaw . ' ' . date('H:i:s');
                run('INSERT INTO qmas_consignment_sales (consignment_id,item_id,sale_date,quantity,unit_price,subtotal,user_id,created_at) VALUES (?,?,?,?,?,?,?,NOW())',
                    [$cid, $itemId, $saleAt, $qty, $price, $qty * $price, current_user()['id']]);
                run('UPDATE qmas_consignment_items SET sold_quantity=sold_quantity+? WHERE id=?', [$qty, $itemId]);
                $pdo->commit();
                activity('qmas', 'Lapor ' . angka($qty) . ' ' . $item['product_name'] . ' terjual di Daqam (' . rupiah($qty * $price) . ')');
                flash_set('success', 'Penjualan ' . angka($qty) . ' ' . $item['product_name'] . ' (' . rupiah($qty * $price) . ') berhasil dicatat.');
                redirect('/modules/qmas/titipan.php?detail=' . $cid);
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal mencatat penjualan: ' . $e->getMessage();
            }
        }

    /* ---------- Setor hasil penjualan ---------- */
    } elseif ($action === 'setor') {
        $cid = (int) ($_POST['consignment_id'] ?? 0);
        $nominal = parse_nominal($_POST['nominal'] ?? '');
        $dateRaw = trim((string) ($_POST['tanggal_setor'] ?? ''));
        $method = $_POST['pay_method'] ?? 'tunai';
        if (!in_array($method, ['tunai', 'transfer'], true)) $method = 'tunai';
        $bank = $method === 'transfer' ? payment_bank('transfer', $_POST['bank'] ?? null) : null;
        $notes = clean($_POST['notes'] ?? '');

        $c = $cid > 0 ? row('SELECT * FROM qmas_consignments WHERE id=?', [$cid]) : null;
        $tot = $c ? titipan_totals($cid) : null;
        if (!$c) $errors[] = 'Titipan tidak ditemukan.';
        if ($tot && $tot['sisa'] <= 0.009) $errors[] = 'Tidak ada sisa penjualan yang belum disetor pada titipan ini.';
        if ($nominal === null) $errors[] = 'Nominal setor tidak valid. Contoh: 1000000, 1.000.000, atau 1jt.';
        if ($nominal !== null && $tot && $nominal > $tot['sisa'] + 0.009) $errors[] = 'Nominal melebihi sisa belum disetor (' . rupiah($tot['sisa']) . ').';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) $errors[] = 'Tanggal setor tidak valid.';
        if ($method === 'transfer' && $bank === null) $errors[] = 'Bank tujuan wajib dipilih (BSI / Muamalat).';

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $no = transaction_no('TPS', 'qmas_consignment_settlements', 'settlement_no');
                run('INSERT INTO qmas_consignment_settlements (settlement_no,consignment_id,setor_date,amount,method,bank,notes,user_id,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())',
                    [$no, $cid, $dateRaw . ' ' . date('H:i:s'), $nominal, $method, $bank, $notes, current_user()['id']]);
                $pdo->commit();
                activity('qmas', 'Setor titipan ' . $c['consignment_no'] . ' ' . rupiah($nominal) . ' via ' . payment_label($method, $bank) . ' (' . $no . ')');
                flash_set('success', 'Setoran ' . rupiah($nominal) . ' berhasil (' . $no . '). Status lunas dihitung otomatis.');
                redirect('/modules/qmas/titipan.php?detail=' . $cid);
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal menyimpan setoran: ' . $e->getMessage();
            }
        }

    /* ---------- Batalkan setoran ---------- */
    } elseif ($action === 'batal_setor') {
        $no = clean($_POST['settlement_no'] ?? '');
        $typed = strtoupper(clean($_POST['confirm_no'] ?? ''));
        $s = $no !== '' ? row('SELECT * FROM qmas_consignment_settlements WHERE settlement_no=?', [$no]) : null;
        if (!$s) {
            $errors[] = 'Setoran tidak ditemukan.';
        } elseif ($typed !== strtoupper($no)) {
            $errors[] = 'Nomor setoran yang diketik tidak sesuai. Pembatalan dibatalkan.';
        } else {
            run('DELETE FROM qmas_consignment_settlements WHERE id=?', [$s['id']]);
            activity('qmas', 'Batalkan setoran titipan ' . $no . ' (' . rupiah($s['amount']) . ')');
            flash_set('success', 'Setoran ' . $no . ' dibatalkan. Status lunas dihitung ulang.');
            redirect('/modules/qmas/titipan.php?detail=' . $s['consignment_id']);
        }

    /* ---------- Hapus titipan ---------- */
    } elseif ($action === 'hapus') {
        $cid = (int) ($_POST['id'] ?? 0);
        $typed = clean($_POST['confirm_no'] ?? '');
        $c = $cid > 0 ? row('SELECT * FROM qmas_consignments WHERE id=?', [$cid]) : null;
        if (!$c) {
            $errors[] = 'Titipan tidak ditemukan.';
        } elseif ($typed !== (string) $c['consignment_no']) {
            $errors[] = 'Nomor titipan yang diketik tidak sesuai. Hapus dibatalkan.';
        } else {
            $jual = (int) val('SELECT COUNT(*) FROM qmas_consignment_sales WHERE consignment_id=?', [$cid]);
            $setor = (int) val('SELECT COUNT(*) FROM qmas_consignment_settlements WHERE consignment_id=?', [$cid]);
            if ($jual || $setor) {
                $errors[] = 'Titipan sudah memiliki penjualan/setoran dan tidak bisa dihapus. Batalkan setoran & penjualan lebih dulu.';
            } else {
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    run('DELETE FROM qmas_consignments WHERE id=?', [$cid]);
                    qmas_recalc_stock();
                    $pdo->commit();
                    activity('qmas', 'Hapus titipan ' . $c['consignment_no'] . '; stok dihitung ulang');
                    flash_set('success', 'Titipan ' . $c['consignment_no'] . ' dihapus. Stok dihitung ulang.');
                    redirect('/modules/qmas/titipan.php');
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    $errors[] = 'Gagal menghapus titipan: ' . $e->getMessage();
                }
            }
        }

    /* ---------- Pratinjau import Google Sheets ---------- */
    } elseif ($action === 'preview_titipan') {
        $url = trim((string) ($_POST['sheet_url'] ?? ''));
        [$exportUrl, $batch, $urlError] = sheet_export_url($url);
        if ($urlError !== '' || !$exportUrl) {
            $errors[] = $urlError !== '' ? $urlError : 'Masukkan link Google Sheets.';
        } else {
            [$csv, $fetchError] = sheet_fetch_content($exportUrl);
            if ($fetchError !== '') {
                $errors[] = $fetchError;
            } else {
                $parsed = titipan_parse_sheet($csv, $products);
                if (!empty($parsed['error'])) {
                    $errors[] = $parsed['error'];
                } else {
                    $parsed['batch'] = $batch;
                    $parsed['sheet_url'] = $url;
                    $_SESSION['titipan_import'] = $parsed;
                    flash_set('success', 'Pratinjau siap: ' . count($parsed['titipan']) . ' titipan, '
                        . count($parsed['penjualan']) . ' penjualan, ' . count($parsed['setoran']) . ' setoran.');
                }
            }
        }

    /* ---------- Commit import ---------- */
    } elseif ($action === 'import_titipan') {
        if (!$hasBatch) $errors[] = 'Kolom import_batch belum ada. Jalankan sql/update_qmas_titipan_import_batch.sql terlebih dahulu.';
        $imp = $_SESSION['titipan_import'] ?? null;
        if (!$imp) $errors[] = 'Pratinjau tidak ditemukan. Klik Pratinjau lagi sebelum mengimpor.';

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                // Timpa batch yang sama (kaskade: item, penjualan, setoran ikut terhapus).
                run('DELETE FROM qmas_consignments WHERE import_batch=?', [$imp['batch']]);
                $inserted = []; $insertedItems = [];

                foreach ($imp['titipan'] as $t) {
                    $no = titipan_nomor('TP', 'qmas_consignments', 'consignment_no', str_replace('-', '', $t['date']));
                    run('INSERT INTO qmas_consignments (consignment_no,consignment_date,party,import_batch,notes,user_id,created_at) VALUES (?,?,?,?,?,?,NOW())',
                        [$no, $t['date'] . ' ' . date('H:i:s'), 'Daqam Caffe', $imp['batch'], 'Import sheet: ' . ($t['ket'] ?: '-'), current_user()['id']]);
                    $cid = last_id();
                    $tagih = 0;
                    foreach ($t['items'] as $it) {
                        run('INSERT INTO qmas_consignment_items (consignment_id,product_id,quantity,unit_price,unit_cost,sold_quantity) VALUES (?,?,?,?,?,0)',
                            [$cid, $it['product']['id'], $it['qty'], $it['price'], $it['product']['cost']]);
                        $insertedItems[] = [
                            'id' => last_id(), 'cid' => $cid, 'pid' => $it['product']['id'],
                            'qty' => $it['qty'], 'price' => $it['price'],
                        ];
                        $tagih += $it['qty'] * $it['price'];
                    }
                    $inserted[] = ['id' => $cid, 'tagihan' => $tagih, 'date' => $t['date']];
                }

                // Penjualan: alokasi FIFO per produk ke item titipan tertua.
                $stock = [];
                foreach ($insertedItems as $it) {
                    $stock[$it['pid']][] = ['id' => $it['id'], 'cid' => $it['cid'], 'remaining' => $it['qty'], 'price' => $it['price']];
                }
                $sales = $imp['penjualan'];
                usort($sales, static fn($a, $b) => strcmp($a['date'], $b['date']));
                foreach ($sales as $s) {
                    $sisaQty = $s['qty'];
                    $pid = $s['product']['id'];
                    $slots = $stock[$pid] ?? [];
                    foreach ($slots as &$slot) {
                        if ($slot['remaining'] <= 0 || $sisaQty <= 0) continue;
                        $ambil = min($sisaQty, $slot['remaining']);
                        $subtotal = $ambil * $slot['price'];
                        run('INSERT INTO qmas_consignment_sales (consignment_id,item_id,sale_date,quantity,unit_price,subtotal,user_id,created_at) VALUES (?,?,?,?,?,?,?,NOW())',
                            [$slot['cid'], $slot['id'], $s['date'] . ' ' . date('H:i:s'), $ambil, $slot['price'], $subtotal, current_user()['id']]);
                        run('UPDATE qmas_consignment_items SET sold_quantity=sold_quantity+? WHERE id=?', [$ambil, $slot['id']]);
                        $slot['remaining'] -= $ambil;
                        $sisaQty -= $ambil;
                        if ($sisaQty <= 0) break;
                    }
                    unset($slot);
                    $stock[$pid] = $slots;
                }

                // Setoran: alokasi FIFO ke tagihan titipan tertua.
                $due = [];
                foreach ($inserted as $c) $due[$c['id']] = $c['tagihan'];
                $setoran = $imp['setoran'];
                usort($setoran, static fn($a, $b) => strcmp($a['date'], $b['date']));
                foreach ($setoran as $s) {
                    $sisaNominal = $s['amount'];
                    foreach ($due as $cid => $tagihan) {
                        if ($tagihan <= 0.009 || $sisaNominal <= 0.009) continue;
                        $ambil = min($sisaNominal, $tagihan);
                        $no = titipan_nomor('TPS', 'qmas_consignment_settlements', 'settlement_no', str_replace('-', '', $s['date']));
                        run('INSERT INTO qmas_consignment_settlements (settlement_no,consignment_id,setor_date,amount,method,bank,notes,user_id,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())',
                            [$no, $cid, $s['date'] . ' ' . date('H:i:s'), $ambil, 'tunai', null, 'Import sheet: ' . ($s['ket'] ?: 'Pembayaran'), current_user()['id']]);
                        $due[$cid] -= $ambil;
                        $sisaNominal -= $ambil;
                        if ($sisaNominal <= 0.009) break;
                    }
                }

                qmas_recalc_stock();
                $pdo->commit();
                unset($_SESSION['titipan_import']);
                activity('qmas', 'Import titipan dari Google Sheets: ' . count($inserted) . ' titipan, '
                    . rupiah($imp['total_tag']) . ' tagihan, ' . rupiah($imp['total_bayar']) . ' setoran');
                flash_set('success', 'Import berhasil: ' . count($inserted) . ' titipan, ' . count($sales) . ' penjualan, '
                    . count($setoran) . ' setoran. Stok Qmas sudah dihitung ulang.');
                redirect('/modules/qmas/titipan.php');
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal mengimpor titipan: ' . $e->getMessage();
            }
        }
    }
}

/* ---------- Data tampilan ---------- */
$preview = $_SESSION['titipan_import'] ?? null;

$kpiTitip = $tableOk ? (float) val('SELECT COALESCE(SUM(quantity*unit_price),0) FROM qmas_consignment_items') : 0;
$kpiJual  = $tableOk ? (float) val('SELECT COALESCE(SUM(subtotal),0) FROM qmas_consignment_sales') : 0;
$kpiLaba  = $tableOk ? (float) val('SELECT COALESCE(SUM(s.subtotal - s.quantity*i.unit_cost),0) FROM qmas_consignment_sales s JOIN qmas_consignment_items i ON i.id=s.item_id') : 0;
$kpiSetor = $tableOk ? (float) val('SELECT COALESCE(SUM(amount),0) FROM qmas_consignment_settlements') : 0;
$kpiSisa  = $tableOk ? (float) val('SELECT COALESCE(SUM(quantity-sold_quantity),0) FROM qmas_consignment_items') : 0;
$kpiBelum = max(0, $kpiJual - $kpiSetor);

$list = $tableOk ? all('SELECT c.*, u.full_name user_name,
        (SELECT COALESCE(SUM(i.quantity),0) FROM qmas_consignment_items i WHERE i.consignment_id=c.id) qty_titip,
        (SELECT COALESCE(SUM(s.subtotal),0) FROM qmas_consignment_sales s WHERE s.consignment_id=c.id) total_jual,
        (SELECT COALESCE(SUM(st.amount),0) FROM qmas_consignment_settlements st WHERE st.consignment_id=c.id) total_setor
    FROM qmas_consignments c LEFT JOIN users u ON u.id=c.user_id
    ORDER BY c.consignment_date DESC, c.id DESC LIMIT 50') : [];

$detailId = (int) ($_GET['detail'] ?? 0);
$detail = ($tableOk && $detailId > 0)
    ? row('SELECT c.*, u.full_name user_name FROM qmas_consignments c LEFT JOIN users u ON u.id=c.user_id WHERE c.id=?', [$detailId])
    : null;
$detailItems = []; $detailSales = []; $detailSetor = []; $dt = ['jual' => 0, 'setor' => 0, 'sisa' => 0]; $dtLaba = 0;
if ($detail) {
    $dt = titipan_totals($detailId);
    $dtLaba = (float) val('SELECT COALESCE(SUM(s.subtotal - s.quantity*i.unit_cost),0) FROM qmas_consignment_sales s JOIN qmas_consignment_items i ON i.id=s.item_id WHERE s.consignment_id=?', [$detailId]);
    $detailItems = all('SELECT i.*, p.name product_name, p.size, p.unit,
            (SELECT COALESCE(SUM(s.subtotal),0) FROM qmas_consignment_sales s WHERE s.item_id=i.id) total_jual
        FROM qmas_consignment_items i JOIN qmas_products p ON p.id=i.product_id
        WHERE i.consignment_id=? ORDER BY i.id', [$detailId]);
    $detailSales = all('SELECT s.*, p.name product_name, p.size, u.full_name user_name
        FROM qmas_consignment_sales s
        JOIN qmas_consignment_items i ON i.id=s.item_id
        JOIN qmas_products p ON p.id=i.product_id
        LEFT JOIN users u ON u.id=s.user_id
        WHERE s.consignment_id=? ORDER BY s.sale_date DESC, s.id DESC', [$detailId]);
    $detailSetor = all('SELECT st.*, u.full_name user_name FROM qmas_consignment_settlements st
        LEFT JOIN users u ON u.id=st.user_id WHERE st.consignment_id=? ORDER BY st.setor_date DESC, st.id DESC', [$detailId]);
}
[$statusText, $statusColor] = titipan_status($dt);

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-head">
    <div>
        <div class="section-eyebrow">Unit Usaha · Qmas</div>
        <h1 class="section-title mb-1"><i class="bi bi-box-arrow-right" style="color:var(--qmas)"></i> Titipan ke Daqam</h1>
        <div class="page-sub">Barang Qmas yang dititipkan di Daqam Caffe — stok turun saat dititip, omzet tercatat saat penjualan dilaporkan</div>
    </div>
    <a href="<?= base_url('/modules/qmas/stok.php') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-seam"></i> Lihat Stok</a>
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-3"><div class="card kpi-card p-3"><span class="kpi-label">NILAI BARANG DITITIP</span><div class="kpi-value text-primary"><?= rupiah($kpiTitip) ?></div></div></div>
    <div class="col-md-3"><div class="card kpi-card p-3"><span class="kpi-label">TOTAL PENJUALAN</span><div class="kpi-value text-success"><?= rupiah($kpiJual) ?></div><div class="small text-success">Laba: <?= rupiah($kpiLaba) ?></div></div></div>
    <div class="col-md-3"><div class="card kpi-card p-3"><span class="kpi-label">BELUM DISETOR</span><div class="kpi-value text-warning"><?= rupiah($kpiBelum) ?></div></div></div>
    <div class="col-md-3"><div class="card kpi-card p-3"><span class="kpi-label">SISA BARANG DI DAQAM</span><div class="kpi-value"><?= angka($kpiSisa) ?> pcs</div></div></div>
</div>

<?php if ($detail): ?>
<div class="card content-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span>Detail Titipan <b><?= e($detail['consignment_no']) ?></b> <span class="badge bg-<?= $statusColor ?>"><?= e($statusText) ?></span></span>
        <a href="<?= base_url('/modules/qmas/titipan.php') ?>" class="btn btn-sm btn-outline-secondary">Tutup Detail</a>
    </div>
    <div class="card-body">
        <div class="row small mb-3">
            <div class="col-md-3"><b>Tanggal titip:</b> <?= tgl($detail['consignment_date'], true) ?></div>
            <div class="col-md-3"><b>Tempat:</b> <?= e($detail['party']) ?></div>
            <div class="col-md-3"><b>Petugas:</b> <?= e($detail['user_name'] ?: '-') ?></div>
            <div class="col-md-3"><b>Total jual:</b> <?= rupiah($dt['jual']) ?> · <b>Laba:</b> <?= rupiah($dtLaba) ?> · <b>Disetor:</b> <?= rupiah($dt['setor']) ?></div>
        </div>
        <?php if ($detail['notes']): ?><div class="small text-muted mb-3">Catatan: <?= e($detail['notes']) ?></div><?php endif; ?>

        <div class="table-responsive mb-4"><table class="table table-sm mb-0 align-middle">
            <thead class="table-light"><tr><th>Produk</th><th class="text-end">Dititip</th><th class="text-end">Terjual</th><th class="text-end">Sisa</th><th class="text-end">Harga Jual</th><th class="text-end">Total Jual</th></tr></thead>
            <tbody>
            <?php foreach ($detailItems as $it): ?>
                <tr>
                    <td><?= e($it['product_name'] . ' (' . $it['size'] . ')') ?></td>
                    <td class="text-end"><?= angka($it['quantity']) ?></td>
                    <td class="text-end"><?= angka($it['sold_quantity']) ?></td>
                    <td class="text-end fw-semibold"><?= angka($it['quantity'] - $it['sold_quantity']) ?></td>
                    <td class="text-end"><?= rupiah($it['unit_price']) ?></td>
                    <td class="text-end fw-semibold text-success"><?= rupiah($it['total_jual']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>

        <div class="row g-3">
            <div class="col-lg-6">
                <div class="card border-0 bg-light h-100">
                    <div class="card-body p-3">
                        <h6 class="fw-bold mb-3"><i class="bi bi-currency-exchange"></i> Lapor Penjualan</h6>
                        <?php if (array_sum(array_map(fn($it) => (int) $it['quantity'] - (int) $it['sold_quantity'], $detailItems)) < 1): ?>
                            <div class="alert alert-info py-2 small mb-0">Semua barang pada titipan ini sudah terjual.</div>
                        <?php else: ?>
                        <form method="post">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="action" value="jual">
                            <input type="hidden" name="consignment_id" value="<?= $detailId ?>">
                            <div class="mb-2">
                                <label class="form-label small fw-semibold">Produk</label>
                                <select name="item_id" id="jualItem" class="form-select form-select-sm" required>
                                    <?php foreach ($detailItems as $it): $sisaItem = (int) $it['quantity'] - (int) $it['sold_quantity']; ?>
                                        <option value="<?= $it['id'] ?>" data-price="<?= e($it['unit_price']) ?>" data-sisa="<?= $sisaItem ?>" <?= $sisaItem < 1 ? 'disabled' : '' ?>>
                                            <?= e($it['product_name'] . ' (' . $it['size'] . ')') ?> — sisa <?= angka($sisaItem) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6"><label class="form-label small fw-semibold">Jumlah Terjual</label><input type="number" name="quantity" id="jualQty" class="form-control form-control-sm" min="1" max="1" value="1" required></div>
                                <div class="col-6"><label class="form-label small fw-semibold">Tanggal</label><input type="date" name="sale_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
                            </div>
                            <div class="mb-3"><label class="form-label small fw-semibold">Harga Jual per Item</label><input type="number" name="unit_price" id="jualPrice" class="form-control form-control-sm" min="0" step="any" value="<?= e($detailItems[0]['unit_price'] ?? 0) ?>" required></div>
                            <button type="submit" class="btn btn-sm w-100 fw-bold" style="background:var(--qmas);color:#fff"><i class="bi bi-check2-circle"></i> Simpan Penjualan</button>
                            <div class="form-text">Stok Qmas tidak dipotong lagi — barang sudah keluar saat dititip.</div>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card border-0 bg-light h-100">
                    <div class="card-body p-3">
                        <h6 class="fw-bold mb-1"><i class="bi bi-bank"></i> Setor Hasil Penjualan</h6>
                        <div class="small text-muted mb-3">Total jual <?= rupiah($dt['jual']) ?> · sudah disetor <?= rupiah($dt['setor']) ?> · sisa <?= rupiah($dt['sisa']) ?></div>
                        <form method="post">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="action" value="setor">
                            <input type="hidden" name="consignment_id" value="<?= $detailId ?>">
                            <div class="row g-2 mb-2">
                                <div class="col-6"><label class="form-label small fw-semibold">Nominal Setor</label><input name="nominal" class="form-control form-control-sm" value="<?= e(number_format($dt['sisa'], 0, ',', '.')) ?>" placeholder="1.000.000" required></div>
                                <div class="col-6"><label class="form-label small fw-semibold">Tanggal Setor</label><input type="date" name="tanggal_setor" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-6"><label class="form-label small fw-semibold">Metode</label><select name="pay_method" id="setorMethod" class="form-select form-select-sm"><option value="tunai">Tunai</option><option value="transfer">Transfer</option></select></div>
                                <div class="col-6" id="setorBankWrap" style="display:none"><label class="form-label small fw-semibold">Bank</label><select name="bank" id="setorBank" class="form-select form-select-sm"><option value="">-- Pilih Bank --</option><option value="BSI">BSI</option><option value="MUAMALAT">Muamalat</option></select></div>
                            </div>
                            <div class="mb-3"><label class="form-label small fw-semibold">Catatan (opsional)</label><input name="notes" class="form-control form-control-sm" placeholder="Opsional"></div>
                            <button type="submit" class="btn btn-sm w-100 fw-bold" style="background:var(--qmas);color:#fff" <?= $dt['sisa'] <= 0.009 ? 'disabled' : '' ?> ><i class="bi bi-cash-coin"></i> Simpan Setoran</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 mt-1">
            <div class="col-lg-6">
                <h6 class="fw-bold mb-2">Riwayat Penjualan</h6>
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th>Tanggal</th><th>Produk</th><th class="text-end">Qty</th><th class="text-end">Total</th></tr></thead>
                    <tbody>
                    <?php if (!$detailSales): ?><tr><td colspan="4" class="empty-state">Belum ada penjualan.</td></tr><?php endif; ?>
                    <?php foreach ($detailSales as $s): ?>
                        <tr><td class="small"><?= tgl($s['sale_date'], true) ?></td><td class="small"><?= e($s['product_name']) ?></td><td class="text-end small"><?= angka($s['quantity']) ?></td><td class="text-end small fw-semibold"><?= rupiah($s['subtotal']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
            <div class="col-lg-6">
                <h6 class="fw-bold mb-2">Riwayat Setoran</h6>
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th>No. Setor</th><th>Tanggal</th><th class="text-end">Nominal</th><th>Metode</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$detailSetor): ?><tr><td colspan="5" class="empty-state">Belum ada setoran.</td></tr><?php endif; ?>
                    <?php foreach ($detailSetor as $s): ?>
                        <tr>
                            <td class="small"><?= e($s['settlement_no']) ?></td>
                            <td class="small"><?= tgl($s['setor_date'], true) ?></td>
                            <td class="text-end small fw-semibold"><?= rupiah($s['amount']) ?></td>
                            <td class="small"><?= e(payment_label($s['method'], $s['bank'])) ?></td>
                            <td><form method="post" onsubmit="return konfirmasiTeks(this, '<?= e(addslashes($s['settlement_no'])) ?>', 'Batalkan setoran');"><?php csrf_field(); ?><input type="hidden" name="action" value="batal_setor"><input type="hidden" name="settlement_no" value="<?= e($s['settlement_no']) ?>"><input type="hidden" name="confirm_no" value=""><button class="btn btn-sm btn-outline-danger py-0">Batal</button></form></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
        </div>

        <div class="mt-3">
            <form method="post" onsubmit="return konfirmasiTeks(this, '<?= e(addslashes($detail['consignment_no'])) ?>', 'Hapus titipan');">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="hapus">
                <input type="hidden" name="id" value="<?= $detailId ?>">
                <input type="hidden" name="confirm_no" value="">
                <button class="btn btn-sm btn-outline-danger" <?= ($dt['jual'] > 0 || $dt['setor'] > 0) ? 'disabled title="Titipan sudah memiliki penjualan/setoran"' : '' ?> ><i class="bi bi-trash"></i> Hapus Titipan</button>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card content-card">
            <div class="card-header">Titip Barang Baru ke Daqam</div>
            <div class="card-body">
                <form method="post" id="formTitip">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="action" value="tambah">
                    <div class="row g-2 mb-3">
                        <div class="col-6"><label class="form-label small fw-semibold">Tanggal Titip</label><input type="date" name="consignment_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required></div>
                        <div class="col-6"><label class="form-label small fw-semibold">Tujuan</label><input class="form-control form-control-sm" value="Daqam Caffe" disabled></div>
                    </div>
                    <label class="form-label small fw-semibold">Barang yang Dititipkan</label>
                    <div id="titipRows">
                        <div class="row g-2 item-row mb-2">
                            <div class="col-5"><select name="product_id[]" class="form-select form-select-sm" required><?php foreach ($products as $p): ?><option value="<?= $p['id'] ?>" data-price="<?= e($p['price']) ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
                            <div class="col-3"><input type="number" name="quantity[]" class="form-control form-control-sm qty" min="1" value="1" required></div>
                            <div class="col-4"><input type="number" name="unit_price[]" class="form-control form-control-sm price" min="0" step="any" value="<?= e($products[0]['price'] ?? 0) ?>" required></div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary mb-3" id="addTitipRow"><i class="bi bi-plus"></i> Tambah Baris</button>
                    <div class="mb-3"><label class="form-label small fw-semibold">Catatan (opsional)</label><input name="notes" class="form-control form-control-sm" placeholder="Mis. titipan bulanan"></div>
                    <button type="submit" class="btn w-100 text-white fw-bold" style="background:var(--qmas)"><i class="bi bi-box-arrow-right"></i> Simpan Titipan</button>
                    <div class="form-text">Stok Qmas otomatis berkurang setelah titipan disimpan.</div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card content-card">
            <div class="card-header d-flex justify-content-between align-items-center"><span>Riwayat Titipan</span><span class="badge bg-light text-dark"><?= count($list) ?> data terakhir</span></div>
            <div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light"><tr><th>No. Titip</th><th>Tanggal</th><th class="text-end">Qty</th><th class="text-end">Total Jual</th><th class="text-end">Disetor</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php if (!$list): ?><tr><td colspan="7" class="empty-state">Belum ada titipan. Isi form di samping untuk menitip barang.</td></tr><?php endif; ?>
                <?php foreach ($list as $c):
                    $tot = ['jual' => (float) $c['total_jual'], 'setor' => (float) $c['total_setor'], 'sisa' => max(0, (float) $c['total_jual'] - (float) $c['total_setor'])];
                    [$st, $sc] = titipan_status($tot);
                ?>
                    <tr>
                        <td class="small"><a href="<?= base_url('/modules/qmas/titipan.php?detail=' . $c['id']) ?>" class="fw-semibold text-decoration-none"><?= e($c['consignment_no']) ?></a></td>
                        <td class="small"><?= tgl($c['consignment_date'], true) ?></td>
                        <td class="text-end small"><?= angka($c['qty_titip']) ?></td>
                        <td class="text-end small fw-semibold text-success"><?= rupiah($tot['jual']) ?></td>
                        <td class="text-end small"><?= rupiah($tot['setor']) ?></td>
                        <td><span class="badge bg-<?= $sc ?>"><?= e($st) ?></span></td>
                        <td class="text-nowrap">
                            <a href="<?= base_url('/modules/qmas/titipan.php?detail=' . $c['id']) ?>" class="btn btn-sm btn-outline-primary py-0">Detail</a>
                            <form method="post" class="d-inline" onsubmit="return konfirmasiTeks(this, '<?= e(addslashes($c['consignment_no'])) ?>', 'Hapus titipan');">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="action" value="hapus">
                                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                <input type="hidden" name="confirm_no" value="">
                                <button class="btn btn-sm btn-outline-danger py-0">Hapus</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    </div>
</div>

<div class="card content-card mt-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-cloud-download"></i> Import Titipan dari Google Sheets</span>
        <span class="small text-muted">Sumber: REKAPAN TAGIHAN QMAS · DAQAM COFFE — kolom STOK MASUK</span>
    </div>
    <div class="card-body">
        <form method="post" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="preview_titipan">
            <div class="col-lg-9">
                <label class="form-label small fw-semibold">Link Google Sheets</label>
                <input name="sheet_url" class="form-control form-control-sm" value="<?= e($preview['sheet_url'] ?? $sheetUrlDefault) ?>" placeholder="https://docs.google.com/spreadsheets/d/.../edit#gid=...">
            </div>
            <div class="col-lg-3 d-grid"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i> Pratinjau</button></div>
        </form>

        <?php if (!$hasBatch): ?>
            <div class="alert alert-warning small py-2 mt-3 mb-0">Kolom <code>import_batch</code> belum ada. Jalankan <code>sql/update_qmas_titipan_import_batch.sql</code> sekali sebelum mengimpor.</div>
        <?php endif; ?>

        <?php if ($preview): ?>
        <div class="row g-2 mt-3 mb-3">
            <div class="col-md-3"><div class="card bg-light border-0 p-2"><span class="small text-muted">TITIPAN</span><div class="fw-bold fs-5"><?= count($preview['titipan']) ?></div></div></div>
            <div class="col-md-3"><div class="card bg-light border-0 p-2"><span class="small text-muted">TOTAL TAGIHAN</span><div class="fw-bold fs-6 text-success"><?= rupiah($preview['total_tag']) ?></div></div></div>
            <div class="col-md-3"><div class="card bg-light border-0 p-2"><span class="small text-muted">TOTAL SETORAN</span><div class="fw-bold fs-6"><?= rupiah($preview['total_bayar']) ?></div></div></div>
            <div class="col-md-3"><div class="card bg-light border-0 p-2"><span class="small text-muted">SISA (HITUNG BARIS)</span><div class="fw-bold fs-6 text-warning"><?= rupiah($preview['sisa']) ?></div></div></div>
        </div>

        <?php if ($preview['peringatan']): ?>
            <div class="alert alert-warning small py-2"><b>Catatan data:</b><ul class="mb-0 ps-3"><?php foreach ($preview['peringatan'] as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>

        <div class="row g-3">
            <div class="col-lg-6">
                <h6 class="fw-bold mb-2">Titipan dari STOK MASUK (<?= count($preview['titipan']) ?>)</h6>
                <div class="table-responsive" style="max-height:300px"><table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th>Tanggal</th><th>Produk</th><th class="text-end">Qty</th><th class="text-end">Harga</th><th class="text-end">Tagihan</th></tr></thead>
                    <tbody>
                    <?php foreach ($preview['titipan'] as $t): ?>
                        <?php foreach ($t['items'] as $it): ?>
                        <tr><td class="small"><?= e($t['date']) ?></td><td class="small"><?= e($it['product']['name']) ?></td><td class="text-end small"><?= angka($it['qty']) ?></td><td class="text-end small"><?= rupiah($it['price']) ?></td><td class="text-end small fw-semibold"><?= rupiah($it['qty'] * $it['price']) ?></td></tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
            <div class="col-lg-6">
                <h6 class="fw-bold mb-2">Penjualan & Setoran</h6>
                <div class="table-responsive" style="max-height:300px"><table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th>Jenis</th><th>Tanggal</th><th>Keterangan</th><th class="text-end">Jumlah</th></tr></thead>
                    <tbody>
                    <?php foreach ($preview['penjualan'] as $s): ?>
                        <tr><td class="small">Penjualan</td><td class="small"><?= e($s['date']) ?></td><td class="small"><?= e($s['product']['name']) ?> · <?= angka($s['qty']) ?></td><td class="text-end small">-</td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($preview['setoran'] as $s): ?>
                        <tr><td class="small">Setoran</td><td class="small"><?= e($s['date']) ?></td><td class="small"><?= e($s['ket'] ?: 'Pembayaran') ?></td><td class="text-end small fw-semibold"><?= rupiah($s['amount']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
            <div class="small text-muted">Import ulang link yang sama akan menimpa batch lama (tidak dobel). Metode setoran diisi <b>Tunai</b> karena sheet tidak mencantumkan bank.</div>
            <form method="post" onsubmit="return confirm('Import <?= count($preview['titipan']) ?> titipan dari sheet ini? Batch lama dengan link sama akan ditimpa.');">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="import_titipan">
                <input type="hidden" name="sheet_url" value="<?= e($preview['sheet_url']) ?>">
                <button class="btn btn-sm fw-bold" style="background:var(--qmas);color:#fff" <?= !$hasBatch ? 'disabled' : '' ?> ><i class="bi bi-check2-circle"></i> Import <?= count($preview['titipan']) ?> Titipan</button>
            </form>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
function konfirmasiTeks(form, expected, label) {
    var typed = prompt(label + ' — ketik nomor persis:\n' + expected);
    if (typed === null || typed.trim() !== expected) {
        alert('Konfirmasi tidak cocok. ' + label + ' dibatalkan.');
        return false;
    }
    form.querySelector('[name="confirm_no"]').value = typed.trim();
    return true;
}

document.addEventListener('DOMContentLoaded', function () {
    var method = document.getElementById('setorMethod');
    if (method) {
        var wrap = document.getElementById('setorBankWrap');
        var bank = document.getElementById('setorBank');
        function toggleBank() {
            var isTransfer = method.value === 'transfer';
            wrap.style.display = isTransfer ? '' : 'none';
            bank.required = isTransfer;
            if (!isTransfer) bank.value = '';
        }
        method.addEventListener('change', toggleBank);
        toggleBank();
    }

    var jualItem = document.getElementById('jualItem');
    if (jualItem) {
        var qty = document.getElementById('jualQty');
        var price = document.getElementById('jualPrice');
        function syncItem() {
            var opt = jualItem.options[jualItem.selectedIndex];
            qty.max = opt.dataset.sisa || 1;
            price.value = opt.dataset.price || 0;
        }
        jualItem.addEventListener('change', syncItem);
        syncItem();
    }

    var wrapTitip = document.getElementById('titipRows');
    if (wrapTitip) {
        document.getElementById('addTitipRow').addEventListener('click', function () {
            var row = wrapTitip.querySelector('.item-row').cloneNode(true);
            row.querySelector('.qty').value = 1;
            var select = row.querySelector('select');
            row.querySelector('.price').value = select.options[select.selectedIndex].dataset.price || 0;
            wrapTitip.appendChild(row);
        });
        wrapTitip.addEventListener('change', function (e) {
            if (e.target.tagName === 'SELECT') {
                e.target.parentElement.parentElement.querySelector('.price').value =
                    e.target.options[e.target.selectedIndex].dataset.price || 0;
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
