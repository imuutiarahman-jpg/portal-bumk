<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('daqam');

$title = 'QR Meja – Daqam Caffe';
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';

try { $meja = all('SELECT code, token FROM daqam_tables ORDER BY code'); }
catch (Throwable $e) { $meja = []; }

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseUrl = $scheme . '://' . $host . base_url('/modules/daqam/pesan.php');
?>
<style>
    .qr-card { text-align:center; border:2px dashed #C9A87A; border-radius:16px; padding:1.25rem; background:#FFFCF7; }
    .qr-card .qr-code { display:flex; justify-content:center; min-height:150px; margin-bottom:.75rem; }
    .qr-card .meja-no { font-family:Georgia,serif; font-size:1.6rem; font-weight:700; color:#4A2C19; }
    .qr-card .meja-note { font-size:.72rem; color:#8A7B6D; }
    @media print {
        .portal-header, .app-sidebar, .dq-brandbar, .no-print { display:none !important; }
        .app-main { width:100% !important; padding:0 !important; }
        .qr-card { break-inside:avoid; }
    }
</style>

<div class="d-flex justify-content-between align-items-center mb-4 no-print">
    <div>
        <h1 class="section-title mb-1"><i class="bi bi-qr-code" style="color:var(--daqam)"></i> QR Meja</h1>
        <div class="text-muted small">Cetak & tempel di meja. Pelanggan scan → pilih menu → kasir tinggal cari nomor meja.</div>
    </div>
    <button class="btn btn-sm text-white fw-bold" style="background:var(--daqam)" onclick="window.print()"><i class="bi bi-printer"></i> Cetak QR</button>
</div>

<div class="alert alert-info small no-print">
    Alamat QR: <b><?= e($baseUrl) ?></b> — jika dibuka dari HP, ganti <code>localhost</code> dengan alamat IP komputer yang menjalankan XAMPP.
</div>

<?php if (!$meja): ?>
    <div class="card content-card"><div class="empty-state">Tabel meja belum ada. Jalankan migration <code>sql/update_daqam_meja_qr.sql</code> terlebih dahulu.</div></div>
<?php else: ?>
<div class="row g-3">
    <?php foreach ($meja as $m):
        $url = $baseUrl . '?meja=' . rawurlencode($m['code']) . '&t=' . rawurlencode($m['token']);
    ?>
    <div class="col-6 col-md-4 col-lg-3">
        <div class="qr-card">
            <div class="qr-code" data-qr="<?= e($url) ?>"></div>
            <div class="meja-no">MEJA <?= e($m['code']) ?></div>
            <div class="meja-note">Scan untuk lihat menu & pesan</div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<script src="<?= base_url('/assets/vendor/qrcode/qrcode.min.js') ?>"></script>
<script>
document.querySelectorAll('[data-qr]').forEach(function (el) {
    if (typeof QRCode === 'undefined') { el.textContent = 'QR library tidak tersedia'; return; }
    new QRCode(el, {
        text: el.dataset.qr,
        width: 150, height: 150,
        colorDark: '#2A1B14', colorLight: '#FFFCF7',
        correctLevel: QRCode.CorrectLevel.M
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
