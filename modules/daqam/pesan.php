<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/daqam_skin.php';
require_once __DIR__ . '/../../includes/daqam_order.php';

$title = 'Pesan di Meja – Daqam Caffe';
$isPublic = true;
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';

$code = strtoupper(trim((string)($_REQUEST['meja'] ?? '')));
$token = trim((string)($_REQUEST['t'] ?? ''));
$table = null;
try {
    $table = row('SELECT code, token FROM daqam_tables WHERE code=? AND token=?', [$code, $token]);
} catch (Throwable $e) { $table = null; }

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $cart = json_decode((string)($_POST['cart_json'] ?? '[]'), true);
    if (!is_array($cart)) $cart = [];
    $items = [];
    foreach ($cart as $c) {
        $mid = (int)($c['id'] ?? 0);
        $qty = (int)($c['qty'] ?? 0);
        if ($mid < 1 || $qty < 1 || $qty > 99) continue;
        $m = row('SELECT * FROM daqam_menu WHERE id=?', [$mid]);
        if (!$m || $m['status'] !== 'tersedia') { $errors[] = 'Menu tidak tersedia.'; continue; }
        // Simpan resep saat pesan dibuat (snapshot) untuk dipakai saat pembayaran.
        $snapshot = [];
        try {
            foreach (all('SELECT ingredient_id, quantity FROM daqam_recipes WHERE menu_id=?', [$mid]) as $rc) {
                $snapshot[] = ['ingredient_id' => (int)$rc['ingredient_id'], 'quantity' => (float)$rc['quantity']];
            }
        } catch (Throwable $e) { $snapshot = []; }
        $items[] = [
            'id' => $mid,
            'name' => $m['name'],
            'price' => (float)$m['price'],
            'qty' => $qty,
            'notes' => mb_substr(clean($c['notes'] ?? ''), 0, 120),
            'subtotal' => (float)$m['price'] * $qty,
            'snapshot' => $snapshot,
        ];
    }
    if (!$items) $errors[] = 'Keranjang masih kosong.';

    if (!$errors && $table) {
        $pdo = null; $queueDate = '';
        try {
            $pdo = db(); $pdo->beginTransaction();
            // Kunci antrean dulu: nomor order juga ikut terserialisasi.
            [$queueDate, $queueNo] = daqam_next_queue($pdo);
            $no = transaction_no('DQ', 'daqam_orders', 'order_no');
            $total = 0; foreach ($items as $it) $total += $it['subtotal'];
            run('INSERT INTO daqam_orders (order_no,order_date,order_type,table_no,notes,payment_method,total_amount,status,queue_no,queue_date,user_id,created_at)
                 VALUES (?,NOW(),"dine_in",?,?,"tunai",?,"menunggu",?,?,NULL,NOW())',
                [$no, $table['code'], mb_substr(clean($_POST['notes'] ?? ''), 0, 255), $total, $queueNo, $queueDate]);
            $orderId = last_id();
            foreach ($items as $it) {
                $snap = json_encode($it['snapshot']);
                if (daqam_snapshot_ready()) {
                    run('INSERT INTO daqam_order_items (order_id,menu_id,quantity,unit_price,notes,subtotal,recipe_snapshot) VALUES (?,?,?,?,?,?,?)',
                        [$orderId, $it['id'], $it['qty'], $it['price'], $it['notes'], $it['subtotal'], $snap]);
                } else {
                    run('INSERT INTO daqam_order_items (order_id,menu_id,quantity,unit_price,notes,subtotal) VALUES (?,?,?,?,?,?)',
                        [$orderId, $it['id'], $it['qty'], $it['price'], $it['notes'], $it['subtotal']]);
                }
            }
            $pdo->commit();
            daqam_queue_unlock($pdo, $queueDate);
            activity('daqam', 'Pesanan meja ' . $table['code'] . ' ' . $no . ' (antrian ' . $queueNo . ')');
            redirect('/modules/daqam/status.php?no=' . rawurlencode($no) . '&t=' . rawurlencode($table['token']));
        } catch (Throwable $e) {
            if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
            if ($pdo && $queueDate !== '') daqam_queue_unlock($pdo, $queueDate);
            $errors[] = 'Gagal mengirim pesanan: ' . $e->getMessage();
        }
    }
}

$menu = [];
try {
    $menu = all('SELECT m.*, c.name category_name FROM daqam_menu m JOIN daqam_categories c ON c.id=m.category_id WHERE m.status="tersedia" ORDER BY c.id, m.id');
} catch (Throwable $e) { $menu = []; }
$cats = [];
try { $cats = all('SELECT * FROM daqam_categories ORDER BY id'); } catch (Throwable $e) {}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';
?>

<div class="container-fluid px-4 py-4">
    <div class="dq-hero mb-4">
        <div class="dq-hero-media" aria-hidden="true"><img src="<?= daqam_photo('hero.jpg') ?>" alt=""></div>
        <div class="dq-hero-inner">
            <span class="dq-kicker"><i class="bi bi-cup-hot-fill"></i> Daqam Caffe · pesan dari meja</span>
            <div class="dq-display">Halo, Meja <?= e($table['code'] ?? '-') ?></div>
            <p>Pilih menu favorit Anda. Pesanan akan langsung dikirim ke kasir — silakan bayar di kasir setelah pesanan siap.</p>
        </div>
    </div>

    <?php if (!$table): ?>
        <div class="card content-card"><div class="card-body text-center py-5">
            <i class="bi bi-exclamation-triangle fs-1 text-danger"></i>
            <h2 class="mt-3">QR tidak valid</h2>
            <p class="text-muted">Nomor meja atau kode QR tidak ditemukan. Silakan scan QR yang terpasang di meja Anda.</p>
        </div></div>
    <?php else: ?>
        <?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>
        <div class="row g-3">
            <div class="col-lg-8">
                <?php foreach ($cats as $cat):
                    $items = array_values(array_filter($menu, static fn($m) => (int)$m['category_id'] === (int)$cat['id']));
                    if (!$items) continue; ?>
                    <div class="card content-card mb-3"><div class="card-body">
                        <div class="small fw-bold text-muted mb-2 mt-1"><?= e(strtoupper($cat['name'])) ?></div>
                        <div class="row g-2">
                            <?php foreach ($items as $m): ?>
                            <div class="col-6 col-md-4">
                                <div class="pos-product h-100 add-menu" data-id="<?= $m['id'] ?>" data-name="<?= e($m['name']) ?>" data-price="<?= (float)$m['price'] ?>">
                                    <img src="<?= daqam_menu_photo((int)$m['id']) ?>" alt="<?= e($m['name']) ?>" class="dq-pos-photo" loading="lazy">
                                    <div class="pos-name mt-2"><?= e($m['name']) ?></div>
                                    <div class="pos-price"><?= rupiah($m['price']) ?></div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div></div>
                <?php endforeach; ?>
            </div>
            <div class="col-lg-4">
                <div class="card content-card position-sticky" style="top:95px"><div class="card-body">
                    <form method="post"><?php csrf_field(); ?>
                        <input type="hidden" name="meja" value="<?= e($table['code']) ?>">
                        <input type="hidden" name="t" value="<?= e($table['token']) ?>">
                        <input type="hidden" name="cart_json" id="cartJson" value="[]">
                        <div class="d-flex justify-content-between mb-3"><h2 class="h6 mb-0">Pesanan Anda</h2><span class="dq-badge dq-badge-cream" id="cartCount">0 item</span></div>
                        <div id="cartItems" class="mb-3" style="min-height:120px"><div class="empty-state">Belum ada pesanan</div></div>
                        <div class="d-flex justify-content-between fw-bold fs-5 mb-3"><span>Total</span><span id="cartTotal" class="dq-amount-strong"><?= rupiah(0) ?></span></div>
                        <div class="mb-3"><label class="form-label small fw-semibold">Catatan (opsional)</label><input name="notes" class="form-control form-control-sm" placeholder="mis. less sugar"></div>
                        <button type="submit" class="btn w-100 text-white fw-bold" style="background:var(--daqam)" id="btnKirim" disabled><i class="bi bi-send"></i> Kirim Pesanan</button>
                    </form>
                </div></div>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var cart = [];
    function money(v) { return 'Rp ' + Number(v).toLocaleString('id-ID'); }
    function render() {
        var box = document.getElementById('cartItems');
        if (!box) return;
        var total = 0, count = 0;
        if (!cart.length) box.innerHTML = '<div class="empty-state">Belum ada pesanan</div>';
        else box.innerHTML = cart.map(function (it, i) { total += it.price * it.qty; count += it.qty;
            return '<div class="cart-row d-flex justify-content-between align-items-center"><div class="small"><b>'+it.name+'</b>'+(it.notes?'<br><em>'+it.notes+'</em>':'')+'<br>'+money(it.price)+' × '+it.qty+'</div><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" data-act="minus" data-i="'+i+'">−</button><button type="button" class="btn btn-outline-secondary" data-act="plus" data-i="'+i+'">+</button><button type="button" class="btn btn-outline-danger" data-act="del" data-i="'+i+'">×</button></div></div>';
        }).join('');
        document.getElementById('cartTotal').textContent = money(total);
        document.getElementById('cartCount').textContent = count + ' item';
        document.getElementById('cartJson').value = JSON.stringify(cart);
        document.getElementById('btnKirim').disabled = cart.length === 0;
        box.querySelectorAll('button[data-act]').forEach(function (b) { b.addEventListener('click', function () {
            var i = +b.dataset.i;
            if (b.dataset.act === 'plus') cart[i].qty++;
            else if (b.dataset.act === 'minus') { cart[i].qty--; if (cart[i].qty < 1) cart.splice(i,1); }
            else cart.splice(i,1);
            render();
        }); });
    }
    document.querySelectorAll('.add-menu').forEach(function (el) { el.addEventListener('click', function () {
        var id = +el.dataset.id;
        var note = prompt('Catatan untuk ' + el.dataset.name + ' (opsional):', '') || '';
        note = note.substring(0, 120);
        var found = cart.find(function (x) { return x.id === id && x.notes === note; });
        if (found) found.qty++; else cart.push({id:id, name:el.dataset.name, price:+el.dataset.price, qty:1, notes:note});
        render();
    }); });
    render();
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
