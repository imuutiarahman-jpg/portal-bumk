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
    }
}

/* ---------- Data tampilan ---------- */
$products = $tableOk ? all('SELECT * FROM qmas_products WHERE is_active=1 ORDER BY name') : [];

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
