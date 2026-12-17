<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/daqam_order.php';
require_login();
require_unit('daqam');

$title = 'Kasir POS – Daqam Caffe';
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';
$errors = [];
$receipt = null;
$receiptItems = [];
$mejaQuery = '';
$pendingOrders = [];
$paidMeja = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $actionPost = $_POST['action'] ?? '';

    if ($actionPost === 'cari_meja') {
        $mejaQuery = strtoupper(mb_substr(clean($_POST['meja'] ?? ''), 0, 10));
        $pendingOrders = daqam_pending_orders($mejaQuery);
        if (!$pendingOrders) $errors[] = 'Tidak ada pesanan belum dibayar untuk meja ' . ($mejaQuery ?: '-') . '.';
    }
    if ($actionPost === 'bayar_meja') {
        $res = daqam_pay_orders($_POST['order_ids'] ?? [], $_POST['method'] ?? 'tunai', (int) current_user()['id']);
        if ($res['errors']) $errors = array_merge($errors, $res['errors']);
        else {
            $paidMeja = $res['paid'];
            flash_set('success', count($paidMeja) . ' pesanan meja berhasil dibayar.');
        }
    }

    if ($actionPost === 'status_meja') {
        $mejaQuery = strtoupper(mb_substr(clean($_POST['meja'] ?? ''), 0, 10));
        $oid = (int)($_POST['order_id'] ?? 0);
        if (daqam_set_order_status($oid, (string)($_POST['new_status'] ?? ''))) {
            flash_set('success', 'Status pesanan diperbarui.');
        } else {
            $errors[] = 'Gagal memperbarui status pesanan.';
        }
        $pendingOrders = daqam_pending_orders($mejaQuery);
    }

    if (!in_array($actionPost, ['cari_meja', 'bayar_meja', 'status_meja'], true)) {
    $cart = json_decode((string)($_POST['cart_json'] ?? '[]'), true);
    if (!is_array($cart)) $cart = [];
    $type = $_POST['order_type'] ?? 'dine_in';
    if (!in_array($type, ['dine_in','take_away'], true)) $type = 'dine_in';
    $method = $_POST['payment_method'] ?? 'tunai';
    if (!in_array($method, ['tunai','qris'], true)) $method = 'tunai';
    $table = mb_substr(clean($_POST['table_no'] ?? ''), 0, 10);
    $notes = mb_substr(clean($_POST['notes'] ?? ''), 0, 255);
    if ($type === 'dine_in' && $table !== '') {
        $table = strtoupper($table);
        try {
            if (!val('SELECT COUNT(*) FROM daqam_tables WHERE code=?', [$table])) {
                $errors[] = 'Nomor meja ' . $table . ' tidak dikenal. Pilih meja yang terdaftar.';
            }
        } catch (Throwable $e) { /* tabel meja belum ada bila migrasi belum dijalankan */ }
    }

    $items = [];
    // Akumulasi kebutuhan bahan untuk seluruh order, bukan per item.
    // Bentuk: ingredient_id => ['name' => ..., 'qty' => total kebutuhan].
    $need = [];
    foreach ($cart as $c) {
        $mid = (int)($c['id'] ?? 0); $qty = (int)($c['qty'] ?? 0);
        if ($qty > 99) { $errors[] = 'Jumlah per menu maksimal 99.'; continue; }
        if ($mid < 1 || $qty < 1) continue;
        $m = row('SELECT * FROM daqam_menu WHERE id=?', [$mid]);
        if (!$m || $m['status'] !== 'tersedia') {
            $errors[] = 'Menu '.($m['name'] ?? '#'.$mid).' tidak tersedia.';
            continue;
        }
        $recipes = all('SELECT r.ingredient_id, r.quantity, g.name FROM daqam_recipes r JOIN daqam_ingredients g ON g.id=r.ingredient_id WHERE r.menu_id=?', [$mid]);
        $snapshot = [];
        foreach ($recipes as $rc) {
            $needQty = (float)$rc['quantity'] * $qty;
            if ($needQty <= 0) continue;
            $gid = (int)$rc['ingredient_id'];
            if (!isset($need[$gid])) $need[$gid] = ['name' => $rc['name'], 'qty' => 0.0];
            $need[$gid]['qty'] += $needQty;
            $snapshot[] = ['ingredient_id' => $gid, 'quantity' => (float)$rc['quantity']];
        }
        $items[] = ['menu'=>$m, 'qty'=>$qty, 'notes'=>mb_substr(clean($c['notes'] ?? ''), 0, 120), 'subtotal'=>(float)$m['price']*$qty, 'snapshot'=>$snapshot];
    }
    // Kemasan take-away: 1 box per order, ikut dipotong bersama bahan resep.
    if ($type === 'take_away') {
        try {
            $box = row("SELECT id, name FROM daqam_ingredients WHERE LOWER(name)='box take away' LIMIT 1");
            if ($box) {
                $gid = (int)$box['id'];
                if (!isset($need[$gid])) $need[$gid] = ['name' => $box['name'], 'qty' => 0.0];
                $need[$gid]['qty'] += 1;
            }
        } catch (Throwable $e) { /* tabel belum siap bila migrasi belum dijalankan */ }
    }
    if (!$items) $errors[] = 'Keranjang masih kosong.';

    if (!$errors) {
        $pdo = db(); $pdo->beginTransaction();
        $stockError = null;
        try {
            // Kunci baris bahan yang dibutuhkan agar dua kasir tidak saling
            // mengalahkan pengecekan stok saat transaksi bersamaan.
            foreach ($need as $gid => $info) {
                $g = row('SELECT name, stock FROM daqam_ingredients WHERE id=? FOR UPDATE', [$gid]);
                if (!$g || (float)$g['stock'] < $info['qty']) {
                    $stockError = 'Bahan '.($g['name'] ?? $info['name']).' tidak cukup. Tersedia '.angka($g['stock'] ?? 0).', dibutuhkan '.angka($info['qty']).'.';
                    throw new RuntimeException($stockError);
                }
            }
            $no = transaction_no('DQ', 'daqam_orders', 'order_no');
            $total = 0; foreach ($items as $it) $total += $it['subtotal'];
            run('INSERT INTO daqam_orders (order_no,order_date,order_type,table_no,notes,payment_method,total_amount,status,user_id,paid_at,created_at) VALUES (?,NOW(),?,?,?,?,?,"selesai",?,NOW(),NOW())', [$no,$type,$type==='dine_in'?$table:null,$notes,$method,$total,current_user()['id']]);
            $orderId = last_id();
            foreach ($items as $it) {
                if (daqam_snapshot_ready()) {
                    run('INSERT INTO daqam_order_items (order_id,menu_id,quantity,unit_price,notes,subtotal,recipe_snapshot) VALUES (?,?,?,?,?,?,?)',
                        [$orderId,$it['menu']['id'],$it['qty'],$it['menu']['price'],$it['notes'],$it['subtotal'],json_encode($it['snapshot'])]);
                } else {
                    run('INSERT INTO daqam_order_items (order_id,menu_id,quantity,unit_price,notes,subtotal) VALUES (?,?,?,?,?,?)',
                        [$orderId,$it['menu']['id'],$it['qty'],$it['menu']['price'],$it['notes'],$it['subtotal']]);
                }
            }
            // Potong stok sekali per bahan dengan total seluruh item dalam order.
            // Syarat stock >= kebutuhan melindungi jika baris berubah di luar kunci.
            foreach ($need as $gid => $info) {
                $stmt = $pdo->prepare('UPDATE daqam_ingredients SET stock = stock - ? WHERE id=? AND stock >= ?');
                $stmt->execute([$info['qty'], $gid, $info['qty']]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('Stok bahan berubah saat transaksi. Silakan ulangi.');
                }
            }
            // Menu otomatis "habis" bila salah satu bahan resepnya sudah 0
            // (tidak hanya barang jadi).
            try {
                foreach ($items as $it) {
                    $menuId = (int)$it['menu']['id'];
                    $min = val('SELECT MIN(i.stock) FROM daqam_recipes r JOIN daqam_ingredients i ON i.id=r.ingredient_id WHERE r.menu_id=?', [$menuId]);
                    if ($min !== null && (float)$min <= 0) {
                        run('UPDATE daqam_menu SET status="habis" WHERE id=?', [$menuId]);
                    }
                }
            } catch (Throwable $e) { /* tabel resep belum ada bila migrasi belum dijalankan */ }

            $pdo->commit();
            activity('daqam', 'Order baru '.$no.' ('.rupiah($total).')');
            $receipt = ['no'=>$no,'type'=>$type,'table'=>$table,'method'=>$method,'total'=>$total,'time'=>date('d-m-Y H:i')];
            $receiptItems = $items;
            flash_set('success', 'Order '.$no.' berhasil disimpan.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $stockError ?? 'Gagal menyimpan: '.$e->getMessage();
        }
    }
    }
}

$tableSummary = daqam_table_summary();

$menu = all('SELECT m.*, c.name category_name FROM daqam_menu m JOIN daqam_categories c ON c.id=m.category_id ORDER BY c.id, m.id');
try {
    $habisMenu = [];
    foreach (all('SELECT r.menu_id, MIN(i.stock) s FROM daqam_recipes r JOIN daqam_ingredients i ON i.id=r.ingredient_id GROUP BY r.menu_id') as $x) {
        if ($x['s'] !== null && (float)$x['s'] <= 0) $habisMenu[(int)$x['menu_id']] = true;
    }
    foreach ($menu as &$m) {
        if (!empty($habisMenu[(int)$m['id']])) $m['status'] = 'habis';
    }
    unset($m);
} catch (Throwable $e) { /* tabel resep belum ada bila migrasi belum dijalankan */ }
$cats = all('SELECT * FROM daqam_categories ORDER BY id');

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div><h1 class="section-title mb-1"><i class="bi bi-cup-hot" style="color:var(--daqam)"></i> Kasir POS Interaktif</h1><div class="text-muted small">Klik menu untuk menambah pesanan · pilih meja/take-away & metode bayar</div></div>
</div>

<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', array_unique($errors))) ?></div><?php endif; ?>

<div class="card content-card mb-4"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <span><i class="bi bi-list-check"></i> Daftar Meja yang Memesan <span class="dq-badge dq-badge-brown d-none" id="mejaCount">0</span></span>
    <span class="small text-muted">Klik <b>Lihat</b> untuk membuka pesanan meja</span>
</div><div class="card-body p-0">
    <div class="table-responsive"><table class="table table-sm mb-0 align-middle">
        <thead class="table-light"><tr><th>Meja</th><th>Antrian</th><th class="text-end">Pesanan</th><th>Status</th><th class="text-end">Total</th><th></th></tr></thead>
        <tbody id="mejaRows">
            <?php if (!$tableSummary): ?><tr><td colspan="6" class="empty-state">Belum ada meja yang memesan.</td></tr><?php endif; ?>
            <?php foreach ($tableSummary as $s): ?>
            <tr>
                <td class="small fw-bold">Meja <?= e($s['table_no'] ?: '-') ?></td>
                <td class="small"><?= str_pad((string)(int)$s['q_min'], 2, '0', STR_PAD_LEFT) ?><?= (int)$s['q_max'] > (int)$s['q_min'] ? '–' . str_pad((string)(int)$s['q_max'], 2, '0', STR_PAD_LEFT) : '' ?></td>
                <td class="text-end small"><?= (int)$s['n_order'] ?></td>
                <td class="small text-muted"><?= e(str_replace(',', ', ', (string)$s['statuses'])) ?></td>
                <td class="text-end small fw-bold"><?= rupiah($s['total']) ?></td>
                <td><button type="button" class="btn btn-sm btn-outline-primary btn-lihat-meja" data-meja="<?= e($s['table_no']) ?>">Lihat</button></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
</div></div>

<form id="statusForm" method="post" class="d-none"><?php csrf_field(); ?><input type="hidden" name="action" value="status_meja"><input type="hidden" name="meja" id="statusMeja" value=""><input type="hidden" name="order_id" id="statusOrder" value=""><input type="hidden" name="new_status" id="statusNew" value=""></form>

<div id="notifToast" class="position-fixed top-0 end-0 p-3" style="z-index:1080;max-width:340px"></div>

<div class="card content-card mb-4"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <span><i class="bi bi-qr-code"></i> Pesanan dari Meja (QR) <span id="notifBell" class="dq-badge dq-badge-terracotta d-none">0</span></span>
    <span class="d-flex align-items-center gap-3">
        <label class="small mb-0"><input type="checkbox" id="notifSound" checked> Suara</label>
        <a href="<?= base_url('/modules/daqam/meja.php') ?>" class="small">Kelola QR Meja →</a>
    </span>
</div><div class="card-body">
    <form method="post" class="row g-2 align-items-end"><?php csrf_field(); ?><input type="hidden" name="action" value="cari_meja">
        <div class="col-md-4"><label class="form-label small fw-semibold">Cari Nomor Meja</label><input name="meja" class="form-control form-control-sm" placeholder="mis. T03" value="<?= e($mejaQuery) ?>" required></div>
        <div class="col-md-auto"><button class="btn btn-sm text-white fw-bold" style="background:var(--daqam)"><i class="bi bi-search"></i> Cari Pesanan</button></div>
    </form>

    <?php if ($paidMeja): ?>
        <div class="alert alert-success small mt-3 mb-0">Pesanan meja berhasil dibayar: <?= e(implode(', ', array_column($paidMeja, 'order_no'))) ?></div>
    <?php endif; ?>

    <?php if ($pendingOrders): ?>
    <form method="post" class="mt-3"><?php csrf_field(); ?><input type="hidden" name="action" value="bayar_meja">
        <?php foreach ($pendingOrders as $o): ?>
        <div class="border rounded p-3 mb-2">
            <div class="d-flex justify-content-between align-items-center mb-2 gap-2">
                <span class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="dq-queue-badge">Antrian <?= str_pad((string)(int)$o['queue_no'], 2, '0', STR_PAD_LEFT) ?></span>
                    <b class="small"><?= e($o['order_no']) ?></b>
                    <span class="dq-badge <?= $o['status']==='menunggu'?'dq-badge-caramel':($o['status']==='siap'?'dq-badge-sage':'dq-badge-brown') ?>"><?= e(['menunggu'=>'Menunggu','diproses'=>'Diproses','siap'=>'Siap'][$o['status']] ?? $o['status']) ?></span>
                </span>
                <span class="small text-muted"><?= e(tgl($o['order_date'], true)) ?></span>
            </div>
            <?php if (!empty($o['notes'])): ?>
                <div class="small text-muted mb-2"><i class="bi bi-sticky"></i> <?= e($o['notes']) ?></div>
            <?php endif; ?>
            <?php foreach ($o['items'] as $it): ?>
                <div class="d-flex justify-content-between small">
                    <span><?= e($it['menu_name']) ?> × <?= (int)$it['qty'] ?><?= $it['notes'] ? ' (' . e($it['notes']) . ')' : '' ?></span>
                    <span><?= rupiah($it['subtotal']) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="d-flex justify-content-between fw-bold mt-2 pt-2 border-top"><span>TOTAL</span><span class="dq-amount-strong"><?= rupiah($o['total_amount']) ?></span></div>
            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                <label class="small mb-0"><input type="checkbox" name="order_ids[]" value="<?= (int)$o['id'] ?>" checked> Bayar pesanan ini</label>
                <?php if ($o['status'] === 'menunggu'): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary btn-status ms-auto" data-id="<?= (int)$o['id'] ?>" data-status="diproses" data-meja="<?= e($mejaQuery) ?>"><i class="bi bi-play-circle"></i> Proses</button>
                <?php elseif ($o['status'] === 'diproses'): ?>
                    <button type="button" class="btn btn-sm btn-outline-success btn-status ms-auto" data-id="<?= (int)$o['id'] ?>" data-status="siap" data-meja="<?= e($mejaQuery) ?>"><i class="bi bi-check-circle"></i> Tandai Siap</button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <div class="row g-2 align-items-end">
            <div class="col-md-3"><label class="form-label small fw-semibold">Metode Pembayaran</label><select name="method" class="form-select form-select-sm"><option value="tunai">Tunai</option><option value="qris">QRIS</option></select></div>
            <div class="col-md-auto"><button class="btn btn-sm text-white fw-bold" style="background:var(--daqam)"><i class="bi bi-cash-coin"></i> Bayar Pesanan</button></div>
        </div>
    </form>
    <?php endif; ?>
</div></div>

<?php if ($receipt): ?>
<div class="card content-card mb-3 no-print"><div class="card-header d-flex justify-content-between"><span>Order Berhasil – <?= e($receipt['no']) ?></span><button class="btn btn-sm btn-primary" data-print><i class="bi bi-printer"></i> Cetak Struk</button></div></div>
<div id="struk" class="mb-4">
    <div class="text-center"><div class="fw-bold">DAQAM CAFFE</div><div class="small">BUMK UMGO · <?= e($receipt['time']) ?></div><div class="small"><?= e($receipt['no']) ?></div></div><hr>
    <div class="small"><?= $receipt['type']==='dine_in' ? 'Dine In – Meja '.e($receipt['table']) : 'Take Away' ?> &nbsp;|&nbsp; <?= e(strtoupper($receipt['method'])) ?></div><hr>
    <?php foreach ($receiptItems as $it): ?><div class="d-flex justify-content-between small"><span><?= e($it['menu']['name']).' × '.$it['qty'].($it['notes']?' ('.e($it['notes']).')':'') ?></span><span><?= rupiah($it['subtotal']) ?></span></div><?php endforeach; ?><hr>
    <div class="d-flex justify-content-between fw-bold"><span>TOTAL</span><span><?= rupiah($receipt['total']) ?></span></div>
    <div class="text-center small mt-3">Terima kasih telah memesan</div>
</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card content-card"><div class="card-body">
            <?php foreach ($cats as $cat):
                $items = array_filter($menu, fn($m) => $m['category_id']==$cat['id']);
                if (!$items) continue; ?>
                <div class="small fw-bold text-muted mb-2 mt-3"><?= e(strtoupper($cat['name'])) ?></div>
                <div class="row g-2"><?php foreach ($items as $m): ?>
                    <div class="col-6 col-md-4">
                        <div class="pos-product h-100 add-menu <?= $m['status']==='habis'?'opacity-50':'' ?>" data-id="<?= $m['id'] ?>" data-name="<?= e($m['name']) ?>" data-price="<?= (float)$m['price'] ?>" data-status="<?= $m['status'] ?>">
                            <img src="<?= daqam_menu_photo((int)$m['id']) ?>" alt="<?= e($m['name']) ?>" class="dq-pos-photo" loading="lazy">
                            <div class="pos-name"><?= e($m['name']) ?></div>
                            <div class="pos-price"><?= rupiah($m['price']) ?></div>
                            <div class="small text-muted"><?= $m['status']==='tersedia'?'Tersedia':'Habis' ?></div>
                        </div>
                    </div>
                <?php endforeach; ?></div>
            <?php endforeach; ?>
        </div></div>
    </div>
    <div class="col-lg-5">
        <div class="card content-card position-sticky" style="top:95px">
            <div class="card-header d-flex justify-content-between"><span>Pesanan</span><span class="dq-badge dq-badge-caramel" id="cartCount">0 item</span></div>
            <div class="card-body">
                <form method="post" id="posForm"><?php csrf_field(); ?><input type="hidden" name="cart_json" id="cartJson" value="[]">
                    <div id="cartItems" class="mb-3" style="min-height:140px"><div class="empty-state">Belum ada pesanan</div></div>
                    <div class="d-flex justify-content-between fw-bold fs-5 mb-3"><span>Total</span><span id="cartTotal" class="dq-amount-strong"><?= rupiah(0) ?></span></div>
                    <div class="row g-2 mb-2">
                        <div class="col-6"><label class="form-label small fw-semibold">Tipe Pesanan</label><select name="order_type" id="orderType" class="form-select form-select-sm"><option value="dine_in">Dine In</option><option value="take_away">Take Away</option></select></div>
                        <div class="col-6"><label class="form-label small fw-semibold">No. Meja</label><input name="table_no" id="tableNo" class="form-control form-control-sm" placeholder="T03"></div>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-semibold">Catatan Pesanan</label><input name="notes" class="form-control form-control-sm" placeholder="mis. less sugar, extra ice"></div>
                    <div class="mb-3"><label class="form-label small fw-semibold">Metode Pembayaran</label><select name="payment_method" class="form-select form-select-sm"><option value="tunai">Tunai</option><option value="qris">QRIS</option></select></div>
                    <button type="submit" class="btn w-100 fw-bold text-white" style="background:var(--daqam)" id="btnBayar" disabled><i class="bi bi-check2-circle"></i> Simpan Order</button>
                    <button type="button" class="btn btn-sm btn-outline-danger w-100 mt-2" id="clearCart">Kosongkan</button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var cart = [];
    function money(v) { return 'Rp ' + Number(v).toLocaleString('id-ID'); }
    function render() {
        var box = document.getElementById('cartItems'), total = 0, count = 0;
        if (!cart.length) box.innerHTML = '<div class="empty-state">Belum ada pesanan</div>';
        else box.innerHTML = cart.map(function (it, i) { total += it.price*it.qty; count += it.qty;
            return '<div class="cart-row d-flex justify-content-between align-items-center"><div class="small"><b>'+it.name+'</b>'+(it.notes?'<br><em>'+it.notes+'</em>':'')+'<br>'+money(it.price)+' × '+it.qty+'</div><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" data-act="minus" data-i="'+i+'">−</button><button type="button" class="btn btn-outline-secondary" data-act="plus" data-i="'+i+'">+</button><button type="button" class="btn btn-outline-danger" data-act="del" data-i="'+i+'">×</button></div></div>';
        }).join('');
        document.getElementById('cartTotal').textContent = money(total);
        document.getElementById('cartCount').textContent = count+' item';
        document.getElementById('cartJson').value = JSON.stringify(cart);
        document.getElementById('btnBayar').disabled = cart.length === 0;
        box.querySelectorAll('button[data-act]').forEach(function (b) { b.addEventListener('click', function () {
            var i = +b.dataset.i;
            if (b.dataset.act==='plus') cart[i].qty++;
            else if (b.dataset.act==='minus') { cart[i].qty--; if (cart[i].qty<1) cart.splice(i,1); }
            else cart.splice(i,1);
            render();
        }); });
    }
    document.querySelectorAll('.add-menu').forEach(function (el) { el.addEventListener('click', function () {
        if (el.dataset.status !== 'tersedia') { alert('Menu sedang habis.'); return; }
        var note = prompt('Catatan untuk '+el.dataset.name+' (opsional):', '') || '';
        var id = +el.dataset.id;
        var found = cart.find(function(x){ return x.id===id && x.notes===note; });
        if (found) found.qty++; else cart.push({id:id,name:el.dataset.name,price:+el.dataset.price,notes:note,qty:1});
        render();
    }); });
    document.getElementById('orderType').addEventListener('change', function () { document.getElementById('tableNo').disabled = this.value === 'take_away'; });
    document.getElementById('clearCart').addEventListener('click', function () { cart = []; render(); });
    render();
})();
</script>

<script>
(function () {
    document.querySelectorAll('.btn-status').forEach(function (b) {
        b.addEventListener('click', function () {
            document.getElementById('statusOrder').value = b.dataset.id;
            document.getElementById('statusNew').value = b.dataset.status;
            document.getElementById('statusMeja').value = b.dataset.meja || '';
            document.getElementById('statusForm').submit();
        });
    });

    var lastId = parseInt(localStorage.getItem('daqam_notif_last') || '0', 10);
    var endpoint = <?= json_encode(base_url('/modules/daqam/ajax_notifikasi.php')) ?>;

    function escapeHtml(s) { var d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }

    document.getElementById('mejaRows').addEventListener('click', function (e) {
        var b = e.target.closest('.btn-lihat-meja');
        if (!b) return;
        var input = document.querySelector('input[name="meja"]');
        if (input) { input.value = b.dataset.meja; input.closest('form').submit(); }
    });

    function renderMeja(orders) {
        var groups = {};
        orders.forEach(function (o) {
            var k = o.table_no || '-';
            if (!groups[k]) groups[k] = { code: k, n: 0, total: 0, qmin: 9999, qmax: 0, statuses: {} };
            var g = groups[k];
            g.n++;
            g.total += Number(o.total_amount || 0);
            g.qmin = Math.min(g.qmin, Number(o.queue_no || 0));
            g.qmax = Math.max(g.qmax, Number(o.queue_no || 0));
            g.statuses[o.status] = true;
        });
        var list = Object.keys(groups).map(function (k) { return groups[k]; });
        list.sort(function (a, b) { return a.qmin - b.qmin || a.code.localeCompare(b.code); });

        var badge = document.getElementById('mejaCount');
        if (list.length) { badge.textContent = list.length; badge.classList.remove('d-none'); }
        else badge.classList.add('d-none');

        var body = document.getElementById('mejaRows');
        if (!list.length) {
            body.innerHTML = '<tr><td colspan="6" class="empty-state">Belum ada meja yang memesan.</td></tr>';
            return;
        }
        var labelMap = { menunggu: 'Menunggu', diproses: 'Diproses', siap: 'Siap' };
        body.innerHTML = list.map(function (g) {
            var q = String(g.qmin).padStart(2, '0') + (g.qmax > g.qmin ? '–' + String(g.qmax).padStart(2, '0') : '');
            var st = Object.keys(g.statuses).map(function (s) { return labelMap[s] || s; }).join(', ');
            return '<tr><td class="small fw-bold">Meja ' + escapeHtml(g.code) + '</td>'
                + '<td class="small">' + q + '</td>'
                + '<td class="text-end small">' + g.n + '</td>'
                + '<td class="small text-muted">' + escapeHtml(st) + '</td>'
                + '<td class="text-end small fw-bold">Rp ' + g.total.toLocaleString('id-ID') + '</td>'
                + '<td><button type="button" class="btn btn-sm btn-outline-primary btn-lihat-meja" data-meja="' + escapeHtml(g.code) + '">Lihat</button></td></tr>';
        }).join('');
    }

    function beep() {
        if (!document.getElementById('notifSound').checked) return;
        try {
            var C = window.AudioContext || window.webkitAudioContext;
            if (!C) return;
            var ctx = new C(), o = ctx.createOscillator(), g = ctx.createGain();
            o.connect(g); g.connect(ctx.destination);
            o.type = 'sine'; o.frequency.value = 880;
            g.gain.setValueAtTime(0.001, ctx.currentTime);
            g.gain.exponentialRampToValueAtTime(0.18, ctx.currentTime + 0.02);
            g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.22);
            o.start(); o.stop(ctx.currentTime + 0.25);
            o.onended = function () { ctx.close(); };
        } catch (e) {}
    }

    function toast(order) {
        var box = document.getElementById('notifToast');
        var el = document.createElement('div');
        el.className = 'alert alert-info shadow-sm mb-2';
        var num = String(order.queue_no || 0).padStart(2, '0');
        el.innerHTML = '<div class="d-flex justify-content-between gap-2"><div><b>Pesanan baru</b>'
            + '<div class="small">Antrian ' + num + ' · Meja ' + escapeHtml(order.table_no)
            + ' · Rp ' + Number(order.total_amount).toLocaleString('id-ID') + '</div></div>'
            + '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>'
            + '<button type="button" class="btn btn-sm btn-outline-primary mt-2 btn-lihat" data-meja="' + escapeHtml(order.table_no) + '">Lihat pesanan</button>';
        box.appendChild(el);
        el.querySelector('.btn-lihat').addEventListener('click', function () {
            var input = document.querySelector('input[name="meja"]');
            if (input) { input.value = this.dataset.meja; input.closest('form').submit(); }
        });
        setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 15000);
    }

    function poll() {
        fetch(endpoint, { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.ok || !d.orders) return;
                renderMeja(d.orders);
                var bell = document.getElementById('notifBell');
                if (d.orders.length) { bell.textContent = d.orders.length; bell.classList.remove('d-none'); }
                else bell.classList.add('d-none');
                var newest = 0;
                d.orders.forEach(function (o) { if (o.id > newest) newest = o.id; });
                if (newest > lastId) {
                    if (lastId > 0) {
                        d.orders.filter(function (o) { return o.id > lastId; }).slice(-3).forEach(toast);
                        beep();
                    }
                    lastId = newest;
                    localStorage.setItem('daqam_notif_last', String(lastId));
                }
            })
            .catch(function () {});
    }
    poll();
    setInterval(function () { if (document.visibilityState === 'visible') poll(); }, 10000);
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
