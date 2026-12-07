<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('qmas');

$title = 'Cetak Rekap Bulanan – Qmas';
$activeUnit = 'qmas';

$from = $_GET['from'] ?? '2025-01-01';
$to   = $_GET['to'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '2025-01-01';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');

$rekapSql = "SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') AS periode,
                    COUNT(*) AS trx,
                    COALESCE(SUM(t.total_amount),0) AS omzet,
                    COALESCE(SUM(CASE WHEN t.payment_status='tunai' AND DATE(t.transaction_date)>='".LAPORAN_TUNAI_SEJAK."' THEN t.total_amount - COALESCE(s.setor,0) ELSE 0 END),0) AS tunai,
                    COALESCE(SUM(CASE WHEN t.payment_status='transfer' OR (t.payment_status='tunai' AND DATE(t.transaction_date)<'".LAPORAN_TUNAI_SEJAK."') THEN t.total_amount ELSE 0 END),0) AS transfer,
                    COALESCE(SUM(CASE WHEN s.setor > 0 THEN s.bsi WHEN t.bank='BSI' AND t.payment_status='transfer' THEN t.total_amount ELSE 0 END),0) AS bsi,
                    COALESCE(SUM(CASE WHEN s.setor > 0 THEN s.muamalat WHEN t.bank='MUAMALAT' AND t.payment_status='transfer' THEN t.total_amount ELSE 0 END),0) AS muamalat,
                    COALESCE(SUM(CASE WHEN t.payment_status='piutang' THEN t.total_amount ELSE 0 END),0) AS piutang
             FROM qmas_transactions t
             LEFT JOIN (
                 SELECT transaction_id, SUM(amount) setor,
                        SUM(CASE WHEN bank='BSI' THEN amount ELSE 0 END) bsi,
                        SUM(CASE WHEN bank='MUAMALAT' THEN amount ELSE 0 END) muamalat
                 FROM qmas_setor_items GROUP BY transaction_id
             ) s ON s.transaction_id = t.id
             WHERE DATE(t.transaction_date) BETWEEN ? AND ? AND t.payment_status <> 'sumbangan'
             GROUP BY DATE_FORMAT(t.transaction_date,'%Y-%m')
             ORDER BY periode";
try {
    $rows = all($rekapSql, [$from, $to]);
} catch (Throwable $e) {
    // Fallback untuk database yang belum menjalankan migrasi setor sebagian.
    $rows = all("SELECT DATE_FORMAT(transaction_date,'%Y-%m') AS periode,
                        COUNT(*) AS trx,
                        COALESCE(SUM(total_amount),0) AS omzet,
                        COALESCE(SUM(CASE WHEN payment_status='tunai' AND DATE(transaction_date)>='".LAPORAN_TUNAI_SEJAK."' THEN total_amount ELSE 0 END),0) AS tunai,
                        COALESCE(SUM(CASE WHEN payment_status='transfer' OR (payment_status='tunai' AND DATE(transaction_date)<'".LAPORAN_TUNAI_SEJAK."') THEN total_amount ELSE 0 END),0) AS transfer,
                        COALESCE(SUM(CASE WHEN bank='BSI' THEN total_amount ELSE 0 END),0) AS bsi,
                        COALESCE(SUM(CASE WHEN bank='MUAMALAT' THEN total_amount ELSE 0 END),0) AS muamalat,
                        COALESCE(SUM(CASE WHEN payment_status='piutang' THEN total_amount ELSE 0 END),0) AS piutang
                 FROM qmas_transactions
                 WHERE DATE(transaction_date) BETWEEN ? AND ? AND payment_status <> 'sumbangan'
                 GROUP BY DATE_FORMAT(transaction_date,'%Y-%m')
                 ORDER BY periode", [$from, $to]);
}

$labaRows = all("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') AS periode,
                        COALESCE(SUM(i.subtotal - i.quantity * i.unit_cost),0) AS laba
                 FROM qmas_transaction_items i
                 JOIN qmas_transactions t ON t.id=i.transaction_id
                 WHERE DATE(t.transaction_date) BETWEEN ? AND ? AND t.payment_status <> 'sumbangan'
                 GROUP BY DATE_FORMAT(t.transaction_date,'%Y-%m')", [$from, $to]);
$labaMap = [];
foreach ($labaRows as $l) $labaMap[$l['periode']] = (float) $l['laba'];

$tot = ['trx' => 0, 'omzet' => 0, 'tunai' => 0, 'transfer' => 0, 'bsi' => 0, 'muamalat' => 0, 'piutang' => 0, 'laba' => 0];
foreach ($rows as $r) {
    foreach (['trx', 'omzet', 'tunai', 'transfer', 'bsi', 'muamalat', 'piutang'] as $k) $tot[$k] += (float) $r[$k];
    $tot['laba'] += $labaMap[$r['periode']] ?? 0;
}

require_once __DIR__ . '/../../includes/header.php';
?>
<style>
#cetak.cetak-paper {
    background: #fff; color: #0F172A; padding: 24px 30px; max-width: 900px;
    margin: 0 auto; font-size: 12px; line-height: 1.45;
}
#cetak .cetak-kop { display: flex; align-items: center; gap: 14px; padding-bottom: 12px; border-bottom: 3px solid #0284C7; }
#cetak .cetak-logo { width: 60px; height: 60px; object-fit: contain; flex: 0 0 60px; }
#cetak .cetak-unit { font-size: 17px; font-weight: 800; letter-spacing: .04em; color: #0369A1; }
#cetak .cetak-alamat { font-size: 11px; color: #475569; }
#cetak .cetak-judul { text-align: center; font-size: 18px; font-weight: 800; letter-spacing: .1em; margin: 18px 0 6px; }
#cetak .cetak-periode { text-align: center; font-size: 12px; color: #475569; margin-bottom: 16px; }
#cetak .cetak-section { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; color: #0369A1; margin: 16px 0 8px; }
#cetak .cetak-table { width: 100%; border-collapse: collapse; }
#cetak .cetak-table th, #cetak .cetak-table td { padding: 7px 8px; border: 1px solid #CBD5E1; vertical-align: top; }
#cetak .cetak-table thead th { background: #F1F5F9; font-size: 10.5px; text-transform: uppercase; letter-spacing: .03em; }
#cetak .cetak-table tfoot td { background: #F8FAFC; font-weight: 800; }
#cetak .cetak-table .text-end { text-align: right !important; }
#cetak .cetak-table .sub { font-size: 10px; color: #64748B; }
#cetak .cetak-summary th, #cetak .cetak-summary td { padding: 7px 9px; border: 1px solid #CBD5E1; }
#cetak .cetak-summary th { background: #F1F5F9; font-size: 11px; text-transform: uppercase; color: #475569; text-align: left; width: 25%; }
#cetak .cetak-summary td { font-weight: 700; }
#cetak .cetak-note { margin-top: 8px; font-size: 11px; color: #475569; }
#cetak .cetak-footer { margin-top: 22px; padding-top: 8px; border-top: 1px solid #E2E8F0; font-size: 10.5px; color: #94A3B8; text-align: center; }
@media print {
    @page { size: A4 portrait; margin: 12mm; }
    body * { visibility: hidden !important; }
    #cetak, #cetak * { visibility: visible !important; }
    #cetak { position: absolute; left: 0; top: 0; margin: 0; padding: 0; width: 100%; max-width: none; }
    #cetak .cetak-table th, #cetak .cetak-table td { padding: 5px 6px; font-size: 10.5px; }
    #cetak .cetak-table thead { display: table-header-group; }
    #cetak .cetak-table tr { page-break-inside: avoid; }
    .no-print, .portal-header, .app-sidebar, .portal-footer, .skip-link { display: none !important; }
}
</style>

<div class="page-head no-print">
    <div>
        <div class="section-eyebrow">Unit Usaha · Qmas</div>
        <h1 class="section-title mb-1"><i class="bi bi-printer" style="color:var(--qmas)"></i> Cetak Rekap Bulanan</h1>
        <div class="page-sub">Periode <b><?= e(tgl($from)) ?></b> s/d <b><?= e(tgl($to)) ?></b> · pilih <b>Save as PDF</b> pada dialog cetak browser</div>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-sm text-white" style="background:var(--qmas)" data-print><i class="bi bi-printer"></i> Cetak / Simpan PDF</button>
        <a href="<?= base_url('/modules/qmas/rekap.php?from=' . $from . '&to=' . $to) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Kembali</a>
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

    <div class="cetak-judul">REKAP TRANSAKSI BULANAN QMAS</div>
    <div class="cetak-periode">Periode <?= e(tgl($from)) ?> s/d <?= e(tgl($to)) ?> · Dicetak <?= e(tgl(date('Y-m-d H:i:s'), true)) ?> oleh <?= e(current_user()['full_name'] ?? '-') ?></div>

    <div class="cetak-section">Ringkasan</div>
    <table class="cetak-summary">
        <tr>
            <th>Total Omzet</th><td><?= rupiah($tot['omzet']) ?></td>
            <th>Jumlah Transaksi</th><td><?= angka($tot['trx']) ?></td>
        </tr>
        <tr>
            <th>Rata-rata / Bulan</th><td><?= rupiah(count($rows) ? $tot['omzet'] / count($rows) : 0) ?></td>
            <th>Laba (Omzet − HPP)</th><td><?= rupiah($tot['laba']) ?></td>
        </tr>
    </table>
    <div class="cetak-note">Sumbangan tidak termasuk omzet/laba. Tunai dihitung mulai <?= e(date('d M Y', strtotime(LAPORAN_TUNAI_SEJAK))) ?>.</div>

    <div class="cetak-section">Rekap per Bulan</div>
    <table class="cetak-table">
        <thead><tr>
            <th>Periode</th><th class="text-end">Trx</th><th class="text-end">Omzet</th>
            <th class="text-end">Tunai</th><th class="text-end">Transfer</th>
            <th class="text-end">Piutang</th><th class="text-end">Laba</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted">Tidak ada transaksi pada rentang ini.</td></tr><?php endif; ?>
        <?php foreach ($rows as $r): $laba = $labaMap[$r['periode']] ?? 0; ?>
            <tr>
                <td class="fw-semibold"><?= e(date('F Y', strtotime($r['periode'] . '-01'))) ?></td>
                <td class="text-end"><?= angka($r['trx']) ?></td>
                <td class="text-end"><?= rupiah($r['omzet']) ?></td>
                <td class="text-end"><?= rupiah($r['tunai']) ?></td>
                <td class="text-end"><?= rupiah($r['transfer']) ?><div class="sub">BSI <?= rupiah($r['bsi']) ?> · Muamalat <?= rupiah($r['muamalat']) ?></div></td>
                <td class="text-end"><?= rupiah($r['piutang']) ?></td>
                <td class="text-end"><?= rupiah($laba) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <td>TOTAL</td>
            <td class="text-end"><?= angka($tot['trx']) ?></td>
            <td class="text-end"><?= rupiah($tot['omzet']) ?></td>
            <td class="text-end"><?= rupiah($tot['tunai']) ?></td>
            <td class="text-end"><?= rupiah($tot['transfer']) ?></td>
            <td class="text-end"><?= rupiah($tot['piutang']) ?></td>
            <td class="text-end"><?= rupiah($tot['laba']) ?></td>
        </tr></tfoot>
    </table>

    <div class="cetak-footer">Rekap Bulanan Qmas · <?= e(APP_NAME) ?> · halaman 1</div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
