<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('daqam');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'rotate_token') {
        $code = strtoupper(trim((string) $_POST['code']));
        try {
            if ($code !== '') {
                $stmt = db()->prepare('UPDATE daqam_tables SET token=? WHERE code=?');
                $stmt->execute([bin2hex(random_bytes(24)), $code]);
                if ($stmt->rowCount() === 1) {
                    activity('daqam', 'Perbarui token QR meja ' . $code);
                    flash_set('success', 'Token meja ' . $code . ' diperbarui. Cetak ulang QR meja tersebut.');
                } else {
                    flash_set('error', 'Meja tidak ditemukan.');
                }
            }
        } catch (Throwable $e) {
            flash_set('error', 'Gagal memperbarui token: ' . $e->getMessage());
        }
        redirect('/modules/daqam/meja.php');
    }
}

$title = 'QR Meja – Daqam Caffe';
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';

try { $meja = all('SELECT code, token FROM daqam_tables ORDER BY code'); }
catch (Throwable $e) { $meja = []; }

// Deteksi skema: dukung X-Forwarded-Proto saat situs di balik proxy/CDN.
$scheme = 'http';
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    $scheme = 'https';
} elseif (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $forwarded = strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
    $scheme = $forwarded === 'https' ? 'https' : 'http';
}
// Validasi Host: HTTP_HOST bisa dipalsukan oleh klien. Hanya host yang
// diizinkan (localhost + APP_ALLOWED_HOSTS) yang dipakai membangun QR.
$hostRaw = (string) ($_SERVER['HTTP_HOST'] ?? '');
$hostName = preg_match('/^(.+):(\d+)$/', $hostRaw, $hm) ? $hm[1] : $hostRaw;
$allowed = array_map('strtolower', array_merge(['localhost', '127.0.0.1', '::1'], APP_ALLOWED_HOSTS));
$hostTrusted = preg_match('/^[A-Za-z0-9.\-]+$/', $hostName) === 1
    && in_array(strtolower($hostName), $allowed, true);
if ($hostTrusted) {
    $host = $hostRaw;
    $hostOnly = strtolower($hostName);
} else {
    // Host ditolak → pakai host eksplisit bila dikonfigurasi, jika tidak localhost.
    $forced = APP_PUBLIC_HOST;
    $host = ($forced !== '' && preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $forced)) ? $forced : 'localhost';
    $hostOnly = strtolower(preg_replace('/:\d+$/', '', $host));
}
$isLocal = in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true);
$baseUrl = $scheme . '://' . $host . base_url('/modules/daqam/pesan.php');
$qrNote = $isLocal
    ? 'Mode <b>lokal</b>: buka QR dari HP dalam satu jaringan. Ganti <code>localhost</code> dengan alamat IP komputer yang menjalankan XAMPP (daftarkan lewat <code>APP_ALLOWED_HOSTS</code>).'
    : 'Mode <b>online</b>: pastikan domain dan sertifikat HTTPS bisa dibuka dari HP. Gunakan tombol <b>Uji Buka</b> untuk memeriksa sebelum dicetak.';
if (!$hostTrusted) $qrNote .= ' <span class="text-danger">Host permintaan ditolak; QR memakai <b>' . e($host) . '</b>.</span>';
$testUrl = $baseUrl;
if (!empty($meja)) {
    $testUrl .= '?meja=' . rawurlencode($meja[0]['code']) . '&t=' . rawurlencode($meja[0]['token']);
}
?>
<style>
    .qr-card { text-align:center; border:2px dashed #C9A87A; border-radius:16px; padding:1.25rem; background:#FFFCF7; }
    .qr-card .qr-code { display:flex; justify-content:center; min-height:150px; margin-bottom:.75rem; }
    .qr-card .meja-no { font-family:Georgia,serif; font-size:1.6rem; font-weight:700; color:#4A2C19; }
    .qr-card .meja-note { font-size:.72rem; color:#8A7B6D; }
    @media print {
        /* style.css menyembunyikan semua elemen saat print; tampilkan lagi area QR */
        .qr-area, .qr-area * { visibility: visible !important; }
        .qr-area { position: static !important; width: 100% !important; }
        .portal-header, .app-sidebar, .dq-brandbar, .no-print, .portal-footer, .skip-link { display:none !important; }
        .app-main { width:100% !important; padding:0 !important; }
        .qr-card { break-inside:avoid; page-break-inside:avoid; }
    }
</style>

<div class="d-flex justify-content-between align-items-center mb-4 no-print">
    <div>
        <h1 class="section-title mb-1"><i class="bi bi-qr-code" style="color:var(--daqam)"></i> QR Meja</h1>
        <div class="text-muted small">Cetak & tempel di meja. Pelanggan scan → pilih menu → kasir tinggal cari nomor meja.</div>
    </div>
    <button class="btn btn-sm text-white fw-bold" style="background:var(--daqam)" onclick="window.print()"><i class="bi bi-printer"></i> Cetak QR</button>
</div>

<div class="alert alert-info small no-print d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <div>Alamat QR: <b><?= e($baseUrl) ?></b><br><?= $qrNote ?></div>
    <?php if (!empty($meja)): ?>
        <a class="btn btn-sm btn-outline-primary" href="<?= e($testUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Uji Buka</a>
    <?php endif; ?>
</div>

<?php if (!$meja): ?>
    <div class="card content-card"><div class="empty-state">Tabel meja belum ada. Jalankan migration <code>sql/update_daqam_meja_qr.sql</code> terlebih dahulu.</div></div>
<?php else: ?>
<div class="row g-3 qr-area">
    <?php foreach ($meja as $m):
        $url = $baseUrl . '?meja=' . rawurlencode($m['code']) . '&t=' . rawurlencode($m['token']);
    ?>
    <div class="col-6 col-md-4 col-lg-3">
        <div class="qr-card">
            <div class="qr-code" data-qr="<?= e($url) ?>"></div>
            <div class="meja-no">MEJA <?= e($m['code']) ?></div>
            <div class="meja-note">Scan untuk lihat menu & pesan</div>
            <form method="post" class="mt-2 no-print" onsubmit="return confirm('Perbarui token QR meja <?= e($m['code']) ?>? QR lama akan tidak berlaku.');">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="rotate_token">
                <input type="hidden" name="code" value="<?= e($m['code']) ?>">
                <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2"><i class="bi bi-arrow-clockwise"></i> Token baru</button>
            </form>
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
