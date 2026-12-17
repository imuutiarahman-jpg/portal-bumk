<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/daqam_skin.php';

$title = 'Lacak Pesanan – Daqam Caffe';
$isPublic = true;
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';

$no = trim((string)($_GET['no'] ?? ''));
$token = trim((string)($_GET['t'] ?? ''));
$order = null;
$items = [];
try {
    $order = row("SELECT o.*, t.code table_code
                  FROM daqam_orders o JOIN daqam_tables t ON t.code=o.table_no
                  WHERE o.order_no=? AND t.token=?", [$no, $token]);
    if ($order) {
        $items = all("SELECT i.quantity, i.unit_price, i.subtotal, i.notes, m.name menu_name
                      FROM daqam_order_items i JOIN daqam_menu m ON m.id=i.menu_id
                      WHERE i.order_id=? ORDER BY i.id", [$order['id']]);
    }
} catch (Throwable $e) { $order = null; }

$steps = [
    'menunggu' => 'Menunggu',
    'diproses' => 'Diproses',
    'siap'     => 'Siap',
    'selesai'  => 'Selesai',
];
$current = $order ? array_search($order['status'], array_keys($steps), true) : 0;
if ($current === false) $current = -1; // "batal" tidak menandai langkah mana pun

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';
?>

<div id="statusToast" class="position-fixed top-0 end-0 p-3" style="z-index:1080;max-width:320px"></div>

<div class="container-fluid px-4 py-4">
<?php if (!$order): ?>
    <div class="card content-card"><div class="card-body text-center py-5">
        <i class="bi bi-exclamation-triangle fs-1 text-danger"></i>
        <h2 class="mt-3">Pesanan tidak ditemukan</h2>
        <p class="text-muted mb-0">Periksa kembali nomor pesanan dan QR meja Anda.</p>
    </div></div>
<?php else: ?>
    <div class="row g-3 justify-content-center">
        <div class="col-lg-8">
            <div class="card content-card mb-3">
                <div class="card-body text-center py-4">
                    <?php $isDone = in_array($order['status'], ['selesai', 'batal'], true); ?>
                    <div class="dq-kicker" id="queueKicker"><?= $isDone ? 'Status Pesanan' : 'Nomor Antrian Anda' ?></div>
                    <div class="dq-queue-no" id="queueNo"><?= $isDone ? '<i class="bi bi-check2-circle"></i>' : str_pad((string)(int)$order['queue_no'], 2, '0', STR_PAD_LEFT) ?></div>
                    <div class="small text-muted">Meja <?= e($order['table_code']) ?> · <?= e($order['order_no']) ?> · <?= e(tgl($order['order_date'], true)) ?></div>

                    <div class="dq-stepper mt-4" id="stepper">
                        <?php foreach ($steps as $key => $label): $idx = array_search($key, array_keys($steps), true); ?>
                            <div class="dq-step <?= $idx <= $current ? 'done' : '' ?>" data-step="<?= $key ?>">
                                <div class="dq-step-dot"><?= $idx < $current ? '<i class="bi bi-check-lg"></i>' : ($idx + 1) ?></div>
                                <div class="dq-step-label"><?= e($label) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="mt-4" id="statusText">
                        <?php if ($order['status'] === 'batal'): ?>
                            <span class="dq-badge dq-badge-terracotta">Pesanan dibatalkan</span>
                        <?php elseif ($order['status'] === 'selesai'): ?>
                            <span class="dq-badge dq-badge-sage">Selesai — terima kasih!</span>
                        <?php else: ?>
                            <span class="dq-badge dq-badge-caramel" id="statusBadge"><?= e($steps[$order['status']] ?? $order['status']) ?></span>
                        <?php endif; ?>
                        <div class="small text-muted mt-2"><i class="bi bi-arrow-repeat" id="refreshIcon"></i> Status diperbarui otomatis · <span id="lastUpdate">menunggu…</span></div>
                    </div>
                </div>
            </div>

            <div class="card content-card">
                <div class="card-header">Detail Pesanan</div>
                <div class="card-body">
                    <?php foreach ($items as $it): ?>
                        <div class="d-flex justify-content-between small border-bottom py-2">
                            <span><?= e($it['menu_name']) ?> × <?= (int)$it['qty'] ?><?= $it['notes'] ? ' <em>(' . e($it['notes']) . ')</em>' : '' ?></span>
                            <span><?= rupiah($it['subtotal']) ?></span>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!empty($order['notes'])): ?>
                        <div class="alert alert-info small mt-3 mb-0"><i class="bi bi-sticky"></i> <b>Catatan Anda:</b> <?= e($order['notes']) ?></div>
                    <?php endif; ?>
                    <div class="d-flex justify-content-between fw-bold fs-5 mt-3"><span>TOTAL</span><span class="dq-amount-strong"><?= rupiah($order['total_amount']) ?></span></div>
                    <div class="small text-muted mt-3">Pembayaran dilakukan di kasir. Tunjukkan nomor antrian ini saat membayar.</div>
                    <a href="<?= base_url('/modules/daqam/pesan.php?meja=' . rawurlencode($order['table_code']) . '&t=' . rawurlencode($token)) ?>" class="btn btn-sm btn-outline-secondary mt-3"><i class="bi bi-plus-circle"></i> Pesan lagi</a>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<script>
(function () {
    var orderNo = <?= json_encode($no) ?>,
        token = <?= json_encode($token) ?>,
        lastStatus = <?= json_encode($order ? $order['status'] : '') ?>;
    var steps = ['menunggu','diproses','siap','selesai'];
    var labelMap = {menunggu:'Menunggu',diproses:'Diproses',siap:'Siap',selesai:'Selesai',batal:'Dibatalkan'};

    function beep() {
        try {
            var C = window.AudioContext || window.webkitAudioContext;
            if (!C) return;
            var ctx = new C(), o = ctx.createOscillator(), g = ctx.createGain();
            o.connect(g); g.connect(ctx.destination);
            o.type = 'sine'; o.frequency.value = 740;
            g.gain.setValueAtTime(0.001, ctx.currentTime);
            g.gain.exponentialRampToValueAtTime(0.12, ctx.currentTime + 0.02);
            g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.2);
            o.start(); o.stop(ctx.currentTime + 0.22);
            o.onended = function () { ctx.close(); };
        } catch (e) {}
    }

    function toast(text) {
        var box = document.getElementById('statusToast');
        if (!box) return;
        var el = document.createElement('div');
        el.className = 'alert alert-info shadow-sm mb-0';
        el.innerHTML = '<div class="d-flex justify-content-between gap-2"><div><b>Status pesanan</b><div class="small">' + text + '</div></div><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
        box.appendChild(el);
        setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 8000);
    }

    function setUpdating(on) {
        var icon = document.getElementById('refreshIcon');
        if (icon) icon.classList.toggle('dq-spin', !!on);
        var lu = document.getElementById('lastUpdate');
        if (lu && on) lu.textContent = 'memeriksa…';
    }

    function refresh() {
        setUpdating(true);
        fetch('<?= base_url('/modules/daqam/ajax_status.php') ?>?no=' + encodeURIComponent(orderNo) + '&t=' + encodeURIComponent(token), {cache: 'no-store'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                setUpdating(false);
                var lu = document.getElementById('lastUpdate');
                if (!d.ok) { if (lu) lu.textContent = 'gagal memuat, mencoba lagi'; return; }
                if (lu) lu.textContent = 'pukul ' + new Date().toLocaleTimeString('id-ID', {hour:'2-digit', minute:'2-digit', second:'2-digit'});

                if (d.status === 'selesai' || d.status === 'batal') {
                    document.getElementById('queueNo').innerHTML = '<i class="bi bi-check2-circle"></i>';
                    document.getElementById('queueKicker').textContent = 'Status Pesanan';
                } else {
                    document.getElementById('queueNo').textContent = String(d.queue_no || 0).padStart(2, '0');
                }
                var idx = d.status === 'batal' ? -1 : steps.indexOf(d.status);
                document.querySelectorAll('#stepper .dq-step').forEach(function (el, i) {
                    el.classList.toggle('done', idx >= 0 && i <= idx);
                    var dot = el.querySelector('.dq-step-dot');
                    if (dot) dot.innerHTML = (idx >= 0 && i < idx) ? '<i class="bi bi-check-lg"></i>' : String(i + 1);
                });
                var badge = document.getElementById('statusBadge');
                if (badge && d.status !== 'selesai' && d.status !== 'batal') {
                    badge.textContent = labelMap[d.status] || d.status;
                }
                if (d.status !== lastStatus) {
                    if (lastStatus) { toast(labelMap[d.status] || d.status); beep(); }
                    lastStatus = d.status;
                }
                if ((d.status === 'selesai' || d.status === 'batal') && !document.getElementById('statusText').dataset.final) {
                    document.getElementById('statusText').dataset.final = '1';
                    setTimeout(function () { location.reload(); }, 2500);
                }
            })
            .catch(function () {
                setUpdating(false);
                var lu = document.getElementById('lastUpdate');
                if (lu) lu.textContent = 'gagal terhubung';
            });
    }
    refresh();
    setInterval(function () { if (document.visibilityState === 'visible') refresh(); }, 10000);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') refresh();
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
