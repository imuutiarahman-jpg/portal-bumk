<?php
/**
 * Export Transaksi & Distribusi ke XLSX dengan layout "list orderan QMAS"
 * (26 kolom, grup produk, pemisah bulan, dan subtotal per bulan).
 * Sumber: qmas_transactions + itemnya. Titipan Daqam tidak disertakan.
 */
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/xlsx_writer.php';
require_login();
require_unit('qmas');

$bulanNama = [1 => 'JANUARI', 2 => 'FEBRUARI', 3 => 'MARET', 4 => 'APRIL', 5 => 'MEI', 6 => 'JUNI',
              7 => 'JULI', 8 => 'AGUSTUS', 9 => 'SEPTEMBER', 10 => 'OKTOBER', 11 => 'NOVEMBER', 12 => 'DESEMBER'];
$bulanPendek = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
                7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
$skus = ['QMS-G19', 'QMS-G22', 'QMS-330', 'QMS-B60', 'QMS-B15'];

$products = [];
foreach (all('SELECT * FROM qmas_products') as $p) {
    $products[strtoupper($p['sku'])] = $p;
}
$itemsBy = [];
foreach (all('SELECT i.*, p.sku FROM qmas_transaction_items i JOIN qmas_products p ON p.id=i.product_id ORDER BY i.id') as $it) {
    $itemsBy[(int) $it['transaction_id']][] = $it;
}
$transactions = all('SELECT * FROM qmas_transactions ORDER BY transaction_date ASC, id ASC');

$rows = [];
$currentMonth = null;
$sum = ['qty' => array_fill(0, 5, 0), 'laba' => 0, 'cash' => 0, 'bank' => 0, 'tagihan' => 0, 'total' => 0];

$flush = function () use (&$rows, &$sum): void {
    $cells = array_fill(0, 26, '');
    $cells[1] = 'TOTAL PRODUK TERJUAL';
    foreach ($sum['qty'] as $i => $qty) $cells[5 + $i * 3] = $qty;
    $cells[20] = $sum['laba'];
    $cells[21] = $sum['cash'];
    $cells[22] = $sum['bank'];
    $cells[23] = $sum['tagihan'];
    $rows[] = ['type' => 'total', 'cells' => $cells];

    $cells2 = array_fill(0, 26, '');
    $cells2[1] = 'TOTAL PENJUALAN';
    $cells2[21] = $sum['total'];
    $rows[] = ['type' => 'total', 'cells' => $cells2];

    $sum = ['qty' => array_fill(0, 5, 0), 'laba' => 0, 'cash' => 0, 'bank' => 0, 'tagihan' => 0, 'total' => 0];
};

foreach ($transactions as $t) {
    $waktu = strtotime($t['transaction_date']);
    $month = date('Y-m', $waktu);
    if ($currentMonth !== null && $month !== $currentMonth) {
        $flush();
    }
    if ($currentMonth !== $month) {
        $rows[] = ['type' => 'month', 'label' => 'BULAN ' . $bulanNama[(int) date('m', $waktu)]];
        $currentMonth = $month;
    }

    $cells = array_fill(0, 26, '');
    $cells[1] = date('j', $waktu) . ' ' . $bulanPendek[(int) date('n', $waktu)] . ' ' . date('Y', $waktu);
    $cells[2] = $t['customer_name'];
    $cells[3] = $t['lunas_date'] ? date('d/m/Y', strtotime($t['lunas_date']))
        : ($t['payment_status'] === 'piutang' ? '' : 'Lunas');
    $cells[4] = $t['setor_date'] ? date('d/m/Y', strtotime($t['setor_date'])) : '';

    $itemBySku = [];
    foreach ($itemsBy[(int) $t['id']] ?? [] as $it) $itemBySku[strtoupper((string) $it['sku'])] = $it;

    // Laba dihitung dari semua item (termasuk produk di luar 5 kolom sheet).
    $laba = 0;
    foreach ($itemsBy[(int) $t['id']] ?? [] as $it) {
        $laba += (float) $it['subtotal'] - (float) $it['quantity'] * (float) $it['unit_cost'];
    }
    foreach ($skus as $i => $sku) {
        $base = 5 + $i * 3;
        $it = $itemBySku[$sku] ?? null;
        if ($it) {
            $cells[$base]     = (int) $it['quantity'];
            $cells[$base + 1] = (float) $it['unit_price'];
            $cells[$base + 2] = (float) $it['unit_cost'];
            $sum['qty'][$i] += (int) $it['quantity'];
        } elseif (isset($products[$sku])) {
            // Sheet menuliskan price/HPP di setiap baris meski QTT kosong.
            $cells[$base + 1] = (float) $products[$sku]['price'];
            $cells[$base + 2] = (float) $products[$sku]['cost'];
        }
    }
    $cells[20] = $laba;

    $total = (float) $t['total_amount'];
    $status = $t['payment_status'];
    if ($status === 'tunai') {
        $cells[21] = $total; $sum['cash'] += $total; $ket = 'Cash/Tunai';
    } elseif ($status === 'transfer') {
        $cells[22] = $total; $sum['bank'] += $total;
        $ket = $t['bank'] ? 'Bank ' . ucfirst(strtolower($t['bank'])) : 'Transfer';
    } elseif ($status === 'piutang') {
        $cells[23] = $total; $sum['tagihan'] += $total;
        $ket = $t['lunas_date'] ? 'Lunas' : 'Belum Bayar';
    } else { // sumbangan
        $cells[23] = $total; $sum['tagihan'] += $total; $ket = 'Sumbangan';
    }
    $cells[25] = $ket;

    $rows[] = ['type' => 'data', 'cells' => $cells];
    $sum['laba'] += $laba;
    $sum['total'] += $total;
}

if ($currentMonth !== null) {
    $flush();
}

$tahun = date('Y');
export_xlsx_orderan('list orderan QMAS', 'PERIODE ' . $tahun, $rows, 'list-orderan-qmas-' . $tahun);
