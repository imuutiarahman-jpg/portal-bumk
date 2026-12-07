<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('qmas');

$id = (int) ($_GET['id'] ?? 0);
$inv = $id > 0 ? row('SELECT * FROM qmas_invoices WHERE id=?', [$id]) : null;
if (!$inv) {
    http_response_code(404);
    $title = 'Invoice Tidak Ditemukan';
    $activeUnit = 'qmas';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="alert alert-danger">Invoice tidak ditemukan.</div>';
    echo '<a href="' . base_url('/modules/qmas/invoice.php') . '" class="btn btn-sm btn-outline-secondary">Kembali ke Invoice</a>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

$title = 'Cetak Invoice ' . $inv['invoice_no'] . ' – Qmas';
$activeUnit = 'qmas';

$trx = all(
    'SELECT it.*, t.payment_status live_status, t.bank live_bank
       FROM qmas_invoice_transactions it
       LEFT JOIN qmas_transactions t ON t.id = it.transaction_id
      WHERE it.invoice_id = ?
      ORDER BY it.transaction_date, it.id',
    [$id]
);
$items = all('SELECT * FROM qmas_invoice_items WHERE invoice_id=? ORDER BY source_no, id', [$id]);
$piutang = 0;
foreach ($trx as $t) {
    $st = $t['live_status'] ?? $t['payment_status'];
    if ($st === 'piutang') $piutang++;
}

if (!function_exists('invoice_terbilang')) {
    function invoice_terbilang($value): string
    {
        $n = (int) round((float) $value);
        if ($n < 0) return 'Minus ' . invoice_terbilang(-$n);
        $kata = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];
        if ($n < 12)       $out = $kata[$n];
        elseif ($n < 20)   $out = $kata[$n - 10] . ' Belas';
        elseif ($n < 100)  $out = $kata[intdiv($n, 10)] . ' Puluh ' . invoice_terbilang($n % 10);
        elseif ($n < 200)  $out = 'Seratus ' . invoice_terbilang($n - 100);
        elseif ($n < 1000) $out = $kata[intdiv($n, 100)] . ' Ratus ' . invoice_terbilang($n % 100);
        elseif ($n < 2000) $out = 'Seribu ' . invoice_terbilang($n - 1000);
        elseif ($n < 1000000)     $out = invoice_terbilang(intdiv($n, 1000)) . ' Ribu ' . invoice_terbilang($n % 1000);
        elseif ($n < 1000000000)  $out = invoice_terbilang(intdiv($n, 1000000)) . ' Juta ' . invoice_terbilang($n % 1000000);
        else                      $out = invoice_terbilang(intdiv($n, 1000000000)) . ' Miliar ' . invoice_terbilang($n % 1000000000);
        return preg_replace('/\s+/', ' ', trim($out));
    }
}

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-head no-print">
    <div>
        <div class="section-eyebrow">Unit Usaha · Qmas</div>
        <h1 class="section-title mb-1"><i class="bi bi-printer" style="color:var(--qmas)"></i> Cetak Invoice</h1>
        <div class="page-sub">Invoice <b><?= e($inv['invoice_no']) ?></b> · pilih <b>Save as PDF</b> pada dialog cetak browser</div>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-sm text-white" style="background:var(--qmas)" data-print><i class="bi bi-printer"></i> Cetak / Simpan PDF</button>
        <a href="<?= base_url('/modules/qmas/invoice.php?detail=' . $inv['id']) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Kembali</a>
    </div>
</div>

<div id="invoice" class="invoice-paper">
    <div class="invoice-kop">
        <img src="<?= base_url('/logo/images.png') ?>" alt="Logo BUMK UMGO" class="invoice-logo">
        <div>
            <div class="invoice-unit">QMAS AIR MINERAL</div>
            <div class="invoice-alamat">Badan Usaha Milik Kampus · Universitas Muhammadiyah Gorontalo</div>
            <div class="invoice-alamat">Distribusi & stok air mineral — galon, gelas, dan botol</div>
        </div>
    </div>

    <div class="invoice-judul">INVOICE / TAGIHAN</div>

    <div class="invoice-info">
        <div class="invoice-info-row">
            <div><span class="invoice-label">No. Invoice</span><br><b><?= e($inv['invoice_no']) ?></b></div>
            <div><span class="invoice-label">Tanggal Invoice</span><br><?= tgl($inv['invoice_date']) ?></div>
            <div><span class="invoice-label">Jatuh Tempo</span><br><?= e($inv['due_date'] ? tgl($inv['due_date']) : '-') ?></div>
        </div>
        <div class="invoice-info-row">
            <div><span class="invoice-label">Ditagihkan Kepada</span><br><b><?= e($inv['customer_name']) ?></b></div>
            <div><span class="invoice-label">Jenis Pelanggan</span><br><?= e(ucfirst($inv['customer_type'])) ?></div>
            <div><span class="invoice-label">Status</span><br><span class="badge bg-<?= $piutang ? 'warning' : 'success' ?>"><?= $piutang ? 'Ada Piutang' : 'Lunas' ?></span></div>
        </div>
    </div>

    <table class="invoice-table">
        <thead>
            <tr><th style="width:26%">No. Transaksi</th><th>Produk</th><th style="width:10%">Qty</th><th style="width:18%" class="text-end">Harga</th><th style="width:18%" class="text-end">Subtotal</th></tr>
        </thead>
        <tbody>
        <?php $lastNo = null; foreach ($items as $it): ?>
            <?php if ($lastNo !== null && $lastNo !== $it['source_no']): ?>
                <tr class="invoice-group"><td colspan="5">Sumber transaksi <?= e($lastNo) ?></td></tr>
            <?php endif; ?>
            <tr>
                <td class="small"><?= e($it['source_no'] ?: '-') ?></td>
                <td><?= e($it['product_name']) . ($it['size'] !== '' ? ' — ' . e($it['size']) : '') ?></td>
                <td><?= angka($it['quantity']) ?></td>
                <td class="text-end"><?= rupiah($it['unit_price']) ?></td>
                <td class="text-end"><?= rupiah($it['subtotal']) ?></td>
            </tr>
        <?php $lastNo = $it['source_no']; endforeach; ?>
        <?php if (!$items): ?><tr><td colspan="5" class="text-center text-muted">Tidak ada rincian item.</td></tr><?php endif; ?>
        </tbody>
        <tfoot>
            <tr><td colspan="4" class="text-end fw-bold">TOTAL TAGIHAN</td><td class="text-end fw-bold"><?= rupiah($inv['total_amount']) ?></td></tr>
        </tfoot>
    </table>

    <div class="invoice-terbilang"><b>Terbilang:</b> <?= e(trim(invoice_terbilang($inv['total_amount']))) ?> rupiah</div>

    <?php if ($inv['notes']): ?>
        <div class="invoice-catatan"><b>Catatan:</b> <?= e($inv['notes']) ?></div>
    <?php endif; ?>

    <div class="invoice-ttd">
        <div>
            <div class="invoice-ttd-judul">Mengetahui,</div>
            <div class="invoice-ttd-nama">Pimpinan BUMK UMGO</div>
            <div class="invoice-ttd-garis"></div>
        </div>
        <div>
            <div class="invoice-ttd-judul">Gorontalo, <?= tgl($inv['invoice_date']) ?></div>
            <div class="invoice-ttd-nama">Admin Qmas Air Mineral</div>
            <div class="invoice-ttd-garis"></div>
        </div>
    </div>

    <div class="invoice-footer-note">Dokumen ini dibuat dari transaksi yang tersimpan di Portal BUMK UMGO. Pembayaran dapat dikonfirmasi ke admin Qmas.</div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
