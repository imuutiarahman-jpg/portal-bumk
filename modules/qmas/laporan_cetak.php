<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('qmas');

$title = 'Cetak Laporan Keuangan – Qmas';
$activeUnit = 'qmas';

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');

$rows = all('SELECT * FROM qmas_transactions WHERE DATE(transaction_date) BETWEEN ? AND ? ORDER BY transaction_date DESC', [$from, $to]);

// Setoran bisa sebagian: transaksi Tunai dipecah jadi bagian Transfer + sisa Tunai.
$setorByTrx = []; $setorBankByTrx = []; $setorDateByTrx = [];
try {
    foreach (all('SELECT transaction_id, SUM(amount) total, MAX(setor_date) terakhir FROM qmas_setor_items GROUP BY transaction_id') as $s) {
        $setorByTrx[(int) $s['transaction_id']] = (float) $s['total'];
        $setorDateByTrx[(int) $s['transaction_id']] = $s['terakhir'];
    }
    foreach (all('SELECT transaction_id, bank, SUM(amount) total FROM qmas_setor_items GROUP BY transaction_id, bank') as $s) {
        $setorBankByTrx[(int) $s['transaction_id']][$s['bank']] = (float) $s['total'];
    }
} catch (Throwable $e) {
    // Tabel setoran belum tersedia (migrasi belum dijalankan).
}

$sumTotal = 0; $sumLunas = 0; $sumPiutang = 0; $sumTunai = 0; $sumTransfer = 0;
$trxCount = 0;
$perBank = ['BSI' => 0, 'MUAMALAT' => 0];
$setorInfo = [];
foreach ($rows as $r) {
    // Sumbangan tampil di tabel, tetapi bukan penjualan: tidak masuk omzet/laba.
    if ($r['payment_status'] === 'sumbangan') continue;
    $trxCount++;
    $amount = (float) $r['total_amount'];
    $status = qmas_laporan_status($r['payment_status'], $r['transaction_date']);
    $setor = min((float) ($setorByTrx[$r['id']] ?? 0), $amount);
    $sisa = $amount - $setor;
    $setorInfo[$r['id']] = ['setor' => $setor, 'sisa' => $sisa, 'tanggal' => $setorDateByTrx[$r['id']] ?? null];

    $sumTotal += $amount;
    if ($status === 'piutang') {
        $sumPiutang += $amount;
    } elseif ($status === 'transfer') {
        $sumLunas += $amount;
        $sumTransfer += $amount;
        $dariSetoran = 0;
        foreach ($perBank as $bank => $unused) {
            $dariSetoran += (float) ($setorBankByTrx[$r['id']][$bank] ?? 0);
        }
        if ($dariSetoran >= $amount - 0.009) {
            foreach ($perBank as $bank => $unused) {
                $perBank[$bank] += (float) ($setorBankByTrx[$r['id']][$bank] ?? 0);
            }
        } elseif (isset($perBank[$r['bank']])) {
            $perBank[$r['bank']] += $amount; // data lama tanpa rincian setoran
        }
    } else {
        $sumLunas += $amount;
        $sumTunai += $sisa;
        $sumTransfer += $setor;
        foreach ($perBank as $bank => $unused) {
            $perBank[$bank] += (float) ($setorBankByTrx[$r['id']][$bank] ?? 0);
        }
    }
}

$costs = row("SELECT COALESCE(SUM(i.quantity*i.unit_cost),0) hpp, COALESCE(SUM(i.subtotal - i.quantity*i.unit_cost),0) laba
              FROM qmas_transaction_items i JOIN qmas_transactions t ON t.id=i.transaction_id
              WHERE DATE(t.transaction_date) BETWEEN ? AND ? AND t.payment_status <> 'sumbangan'", [$from, $to]);
$costMap = [];
foreach (all('SELECT transaction_id, SUM(quantity*unit_cost) hpp FROM qmas_transaction_items GROUP BY transaction_id') as $c) {
    $costMap[$c['transaction_id']] = (float) $c['hpp'];
}
$kinds = all("SELECT p.kind, SUM(i.quantity) qty FROM qmas_transaction_items i JOIN qmas_products p ON p.id=i.product_id JOIN qmas_transactions t ON t.id=i.transaction_id WHERE DATE(t.transaction_date) BETWEEN ? AND ? AND t.payment_status <> 'sumbangan' GROUP BY p.kind", [$from, $to]);

// Riwayat setoran ke bank difilter TANGGAL SETOR, bukan tanggal transaksi.
$setorBatches = [];
$totalSetorBatch = 0;
try {
    $setorBatches = all('SELECT s.batch_no, s.bank, s.setor_date,
                                COUNT(*) items, COUNT(DISTINCT s.transaction_id) trx,
                                SUM(s.amount) total, u.full_name user_name
                         FROM qmas_setor_items s
                         LEFT JOIN users u ON u.id = s.user_id
                         WHERE DATE(s.setor_date) BETWEEN ? AND ?
                         GROUP BY s.batch_no, s.bank, s.setor_date, u.full_name
                         ORDER BY s.setor_date DESC, s.batch_no DESC', [$from, $to]);
    foreach ($setorBatches as $b) $totalSetorBatch += (float) $b['total'];
} catch (Throwable $e) {
    // Tabel setoran belum tersedia (migrasi belum dijalankan).
}

require_once __DIR__ . '/../../includes/header.php';
?>
<style>
#cetak.cetak-paper {
    background: #fff; color: #0F172A; padding: 16px 20px; max-width: 1100px;
    margin: 0 auto; font-size: 11.5px; line-height: 1.4;
}
#cetak .cetak-kop { display: flex; align-items: center; gap: 12px; padding-bottom: 10px; border-bottom: 2px solid #0284C7; }
#cetak .cetak-logo { width: 54px; height: 54px; object-fit: contain; flex: 0 0 54px; }
#cetak .cetak-unit { font-size: 16px; font-weight: 800; letter-spacing: .04em; color: #0369A1; }
#cetak .cetak-alamat { font-size: 10.5px; color: #475569; line-height: 1.25; }
#cetak .cetak-judul { text-align: center; font-size: 17px; font-weight: 800; letter-spacing: .1em; margin: 12px 0 3px; }
#cetak .cetak-periode { text-align: center; font-size: 10.5px; color: #475569; margin-bottom: 10px; }
#cetak .cetak-section { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: #0369A1; margin: 12px 0 5px; }
#cetak .cetak-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
#cetak .cetak-table th, #cetak .cetak-table td { padding: 4px 5px; border: 1px solid #CBD5E1; vertical-align: middle; font-size: 10px; overflow-wrap: anywhere; }
#cetak .cetak-table thead th { background: #F1F5F9; font-size: 9.5px; text-transform: uppercase; letter-spacing: .02em; }
#cetak .cetak-table .text-end { text-align: right !important; }
#cetak .cetak-table .cetak-total td { background: #F8FAFC; font-weight: 800; }
#cetak .cetak-summary { width: 100%; border-collapse: collapse; table-layout: fixed; }
#cetak .cetak-summary th, #cetak .cetak-summary td { padding: 5px 8px; border: 1px solid #CBD5E1; font-size: 11px; }
#cetak .cetak-summary th { background: #F1F5F9; text-transform: uppercase; color: #475569; text-align: left; width: 25%; font-size: 10px; }
#cetak .cetak-summary td { font-weight: 700; text-align: right; }
#cetak .cetak-note { margin-top: 5px; font-size: 10px; color: #475569; }
#cetak .cetak-footer { margin-top: 14px; padding-top: 6px; border-top: 1px solid #E2E8F0; font-size: 10px; color: #94A3B8; text-align: center; }
@media print {
    @page { size: A4 landscape; margin: 8mm; }
    body * { visibility: hidden !important; }
    #cetak, #cetak * { visibility: visible !important; }
    #cetak { position: absolute; left: 0; top: 0; margin: 0; padding: 0; width: 100%; max-width: none; }
    #cetak .cetak-table th, #cetak .cetak-table td { padding: 3px 4px; font-size: 9px; }
    #cetak .cetak-table thead { display: table-header-group; }
    #cetak .cetak-table tr { page-break-inside: avoid; }
    .no-print, .portal-header, .app-sidebar, .portal-footer, .skip-link { display: none !important; }
}
</style>

<div class="page-head no-print">
    <div>
        <div class="section-eyebrow">Unit Usaha · Qmas</div>
        <h1 class="section-title mb-1"><i class="bi bi-printer" style="color:var(--qmas)"></i> Cetak Laporan Keuangan</h1>
        <div class="page-sub">Periode <b><?= e(tgl($from)) ?></b> s/d <b><?= e(tgl($to)) ?></b> · pilih <b>Save as PDF</b> pada dialog cetak browser</div>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-sm text-white" style="background:var(--qmas)" data-print><i class="bi bi-printer"></i> Cetak / Simpan PDF</button>
        <a href="<?= base_url('/modules/qmas/laporan.php?from=' . $from . '&to=' . $to) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Kembali</a>
    </div>
</div>

<div id="cetak" class="cetak-paper">
    <div class="cetak-kop">
        <img src="<?= base_url('/logo/logobumk.jpeg') ?>" alt="Logo BUMK UMGO" class="cetak-logo">
        <div>
            <div class="cetak-unit">QMAS AIR MINERAL</div>
            <div class="cetak-alamat">Badan Usaha Milik Kampus · Universitas Muhammadiyah Gorontalo</div>
            <div class="cetak-alamat">Distribusi & stok air mineral — galon, gelas, dan botol</div>
        </div>
    </div>

    <div class="cetak-judul">LAPORAN KEUANGAN QMAS</div>
    <div class="cetak-periode">Periode <?= e(tgl($from)) ?> s/d <?= e(tgl($to)) ?> · Dicetak <?= e(tgl(date('Y-m-d H:i:s'), true)) ?> oleh <?= e(current_user()['full_name'] ?? '-') ?></div>

    <div class="cetak-section">Ringkasan</div>
    <table class="cetak-summary">
        <tr>
            <th>Total Omzet</th><td><?= rupiah($sumTotal) ?></td>
            <th>Jumlah Transaksi</th><td><?= angka($trxCount) ?></td>
        </tr>
        <tr>
            <th>Tunai</th><td><?= rupiah($sumTunai) ?></td>
            <th>Transfer</th><td><?= rupiah($sumTransfer) ?></td>
        </tr>
        <tr>
            <th>Piutang</th><td><?= rupiah($sumPiutang) ?></td>
            <th>Laba (Omzet − HPP)</th><td><?= rupiah($costs['laba']) ?></td>
        </tr>
        <tr>
            <th>Transfer · BSI</th><td><?= rupiah($perBank['BSI']) ?></td>
            <th>Transfer · Muamalat</th><td><?= rupiah($perBank['MUAMALAT']) ?></td>
        </tr>
        <tr>
            <th>Total Setor ke Bank</th><td><?= rupiah($totalSetorBatch) ?></td>
            <th>Jumlah Batch Setoran</th><td><?= angka(count($setorBatches)) ?></td>
        </tr>
    </table>
    <div class="cetak-note">
        Tunai dihitung mulai <?= e(date('d M Y', strtotime(LAPORAN_TUNAI_SEJAK))) ?>. Transfer termasuk tunai sebelum tanggal tersebut.
        Sumbangan tidak termasuk omzet/laba.
    </div>

    <div class="cetak-section">Riwayat Setoran ke Bank</div>
    <?php if (!$setorBatches): ?>
        <div class="cetak-note" style="margin:0">Belum ada setoran pada rentang ini.</div>
    <?php else: ?>
        <div class="cetak-note" style="margin:0 0 5px">Difilter berdasarkan tanggal setor ke bank (bisa berbeda dari tanggal transaksi).</div>
        <table class="cetak-table">
            <colgroup><col style="width:15%"><col style="width:18%"><col style="width:12%"><col style="width:12%"><col style="width:18%"><col style="width:25%"></colgroup>
            <thead><tr>
                <th>Tanggal Setor</th><th>No. Batch</th><th>Bank</th>
                <th class="text-end">Jumlah Trx</th><th class="text-end">Nominal Setor</th><th>Dicatat Oleh</th>
            </tr></thead>
            <tbody>
            <?php foreach ($setorBatches as $b): ?>
                <tr>
                    <td><?= e(tgl($b['setor_date'], true)) ?></td>
                    <td><?= e($b['batch_no']) ?></td>
                    <td><?= e($b['bank']) ?></td>
                    <td class="text-end"><?= angka($b['trx']) ?></td>
                    <td class="text-end"><?= rupiah($b['total']) ?></td>
                    <td><?= e($b['user_name'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="cetak-total">
                <td colspan="4" class="text-end">TOTAL SETOR</td>
                <td class="text-end"><?= rupiah($totalSetorBatch) ?></td><td></td>
            </tr>
            </tbody>
        </table>
    <?php endif; ?>

    <div class="cetak-section">Ringkasan per Jenis Kemasan</div>
    <table class="cetak-table" style="max-width:420px">
        <thead><tr><th>Jenis Kemasan</th><th class="text-end">Jumlah Unit</th></tr></thead>
        <tbody>
        <?php if (!$kinds): ?><tr><td colspan="2" class="text-center text-muted">Tidak ada data pada rentang ini.</td></tr><?php endif; ?>
        <?php foreach ($kinds as $k): ?><tr><td><?= e(strtoupper($k['kind'])) ?></td><td class="text-end"><?= angka($k['qty']) ?> unit</td></tr><?php endforeach; ?>
        </tbody>
    </table>

    <div class="cetak-section">Detail Transaksi</div>
    <table class="cetak-table">
        <colgroup>
            <col style="width:13%"><col style="width:9%"><col style="width:13%"><col style="width:7%">
            <col style="width:9%"><col style="width:8%"><col style="width:8%"><col style="width:8%">
            <col style="width:8%"><col style="width:9%"><col style="width:8%"><col style="width:8%">
        </colgroup>
        <thead><tr>
            <th>No. Transaksi</th><th>Tanggal</th><th>Pelanggan</th><th>Jenis</th><th>Status</th>
            <th>Tgl Lunas</th><th>Tgl Setor</th><th class="text-end">Setor</th>
            <th class="text-end">Sisa Tunai</th><th class="text-end">Total</th>
            <th class="text-end">HPP</th><th class="text-end">Laba</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="12" class="text-center text-muted">Tidak ada transaksi pada rentang ini.</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): $hpp = $costMap[$r['id']] ?? 0; $st = qmas_laporan_status($r['payment_status'], $r['transaction_date']); $info = $setorInfo[$r['id']] ?? ['setor' => 0, 'sisa' => 0, 'tanggal' => null]; ?>
            <tr>
                <td><?= e($r['transaction_no']) ?></td><td><?= e(tgl($r['transaction_date'], true)) ?></td>
                <td><?= e($r['customer_name']) ?></td><td><?= e(ucfirst($r['customer_type'])) ?></td>
                <td><?= e($st === 'tunai' && $info['setor'] > 0 ? 'Tunai (Sebagian)' : payment_label($st, $r['bank'])) ?></td>
                <td><?= $r['lunas_date'] ? e(tgl($r['lunas_date'])) : '-' ?></td>
                <td><?= ($info['tanggal'] ?: $r['setor_date']) ? e(tgl($info['tanggal'] ?: $r['setor_date'])) : '-' ?></td>
                <td class="text-end"><?= $info['setor'] > 0 ? rupiah($info['setor']) : '-' ?></td>
                <td class="text-end"><?= $st === 'tunai' && $info['sisa'] > 0 ? rupiah($info['sisa']) : '-' ?></td>
                <td class="text-end"><?= rupiah($r['total_amount']) ?></td>
                <td class="text-end"><?= rupiah($hpp) ?></td>
                <td class="text-end"><?= rupiah((float) $r['total_amount'] - $hpp) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($rows): ?><tr class="cetak-total">
            <td colspan="9" class="text-end">TOTAL</td>
            <td class="text-end"><?= rupiah($sumTotal) ?></td>
            <td class="text-end"><?= rupiah($costs['hpp']) ?></td>
            <td class="text-end"><?= rupiah($costs['laba']) ?></td>
        </tr><?php endif; ?>
        </tbody>
    </table>

    <div class="cetak-footer">Laporan Keuangan Qmas · <?= e(APP_NAME) ?></div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
