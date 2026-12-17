<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('daqam');

$title = 'Bahan Baku – Daqam';
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';
$errors = [];

/* ---------- Kompatibilitas migrasi ---------- */
function daqam_kind_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = (bool) row("SHOW COLUMNS FROM daqam_ingredients LIKE 'kind'"); }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

function daqam_opname_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = (bool) row("SHOW TABLES LIKE 'daqam_stock_opnames'"); }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

/* ---------- Normalisasi teks opname ---------- */
function daqam_normalize_name(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', trim($name));
    $map = [
        'french frise'  => 'French fries',
        'french fries'  => 'French fries',
        'french friess' => 'French fries',
    ];
    return $map[strtolower($name)] ?? $name;
}

function daqam_normalize_unit(string $unit): string
{
    $u = strtolower(trim($unit));
    $map = [
        'pc' => 'pcs', 'pcs' => 'pcs', 'pce' => 'pcs',
        'l' => 'Liter', 'ltr' => 'Liter', 'liter' => 'Liter', 'litre' => 'Liter',
        'gr' => 'gram', 'gram' => 'gram', 'kg' => 'kg',
        'butir' => 'butir', 'buah' => 'buah', 'lembar' => 'lembar', 'potong' => 'potong',
    ];
    return $map[$u] ?? ($unit !== '' ? $unit : 'pcs');
}

function daqam_parse_qty(string $raw): ?float
{
    $s = trim($raw);
    if ($s === '' || !preg_match('/^[-+]?[\d.,]+$/', $s)) return null;
    if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) $s = str_replace('.', '', $s);
    else $s = str_replace(',', '.', $s);
    return (float) $s;
}

/** "Nama: 12 pcs" atau "Nama 12 pcs" -> [nama, qty, satuan]. */
function daqam_parse_opname_line(string $line): ?array
{
    $line = trim($line);
    if ($line === '') return null;
    if (preg_match('/^\s*(.+?)\s*:\s*([-+\d.,]+)\s*([A-Za-z]+)\s*$/u', $line, $m)
        || preg_match('/^\s*(.+?)\s+([-+\d.,]+)\s*([A-Za-z]+)\s*$/u', $line, $m)) {
        $qty = daqam_parse_qty($m[2]);
        if ($qty === null) return null;
        return [daqam_normalize_name($m[1]), $qty, daqam_normalize_unit($m[3])];
    }
    return null;
}

/* ---------- Aksi ---------- */
$validDate = static fn(string $s): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1
    && checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'tambah') {
        $name = clean($_POST['name'] ?? '');
        if ($name === '') $errors[] = 'Nama bahan wajib diisi.';
        if (!$errors) {
            if (daqam_kind_ready()) {
                $kind = in_array($_POST['kind'] ?? 'bahan', ['bahan', 'jadi', 'kemasan'], true) ? $_POST['kind'] : 'bahan';
                run('INSERT INTO daqam_ingredients (name,kind,unit,stock,min_stock,last_price) VALUES (?,?,?,?,?,?)',
                    [$name, $kind, clean($_POST['unit'] ?? 'pcs'), (float)($_POST['stock'] ?? 0),
                     (float)($_POST['min_stock'] ?? 0), (float)($_POST['last_price'] ?? 0)]);
            } else {
                run('INSERT INTO daqam_ingredients (name,unit,stock,min_stock,last_price) VALUES (?,?,?,?,?)',
                    [$name, clean($_POST['unit'] ?? 'pcs'), (float)($_POST['stock'] ?? 0),
                     (float)($_POST['min_stock'] ?? 0), (float)($_POST['last_price'] ?? 0)]);
            }
            activity('daqam', 'Tambah stok: ' . $name);
            flash_set('success', 'Bahan baku ditambahkan.');
            redirect('/modules/daqam/bahanbaku.php');
        }
    }

    if ($action === 'belanja') {
        $id = (int)($_POST['id'] ?? 0); $qty = (float)($_POST['qty'] ?? 0); $price = (float)($_POST['price'] ?? 0);
        if ($id < 1 || $qty <= 0) $errors[] = 'Jumlah belanja harus lebih dari 0.';
        if (!$errors) {
            run('UPDATE daqam_ingredients SET stock = stock + ?, last_price = ? WHERE id=?', [$qty, $price, $id]);
            activity('daqam', 'Belanja bahan baku #' . $id . ' sebanyak ' . $qty);
            flash_set('success', 'Stok bahan baku ditambahkan.');
            redirect('/modules/daqam/bahanbaku.php');
        }
    }

    if ($action === 'koreksi') {
        $id = (int)($_POST['id'] ?? 0);
        $stock = (float)($_POST['stock'] ?? 0);
        $minStock = (float)($_POST['min_stock'] ?? 0);
        $price = (float)($_POST['last_price'] ?? 0);
        $tgl = $validDate((string)($_POST['opname_date'] ?? '')) ? $_POST['opname_date'] : date('Y-m-d');
        if ($id < 1 || $stock < 0 || $minStock < 0 || $price < 0) $errors[] = 'Data koreksi tidak valid.';
        if (!$errors) {
            try {
                $pdo = db(); $pdo->beginTransaction();
                if (daqam_kind_ready()) {
                    $kind = in_array($_POST['kind'] ?? 'bahan', ['bahan', 'jadi', 'kemasan'], true) ? $_POST['kind'] : 'bahan';
                    run('UPDATE daqam_ingredients SET stock=?, min_stock=?, last_price=?, kind=?, opname_date=? WHERE id=?',
                        [$stock, $minStock, $price, $kind, $tgl, $id]);
                } else {
                    run('UPDATE daqam_ingredients SET stock=?, min_stock=?, last_price=? WHERE id=?', [$stock, $minStock, $price, $id]);
                }
                if (daqam_opname_ready()) {
                    run('INSERT INTO daqam_stock_opnames (ingredient_id,count_date,qty,user_id,notes) VALUES (?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE qty=VALUES(qty), notes=VALUES(notes), user_id=VALUES(user_id)',
                        [$id, $tgl, $stock, current_user()['id'], 'Koreksi stok manual']);
                }
                $pdo->commit();
                activity('daqam', 'Koreksi stok #' . $id . ' menjadi ' . $stock);
                flash_set('success', 'Stok dan riwayat opname diperbarui.');
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal menyimpan koreksi: ' . $e->getMessage();
            }
            if (!$errors) redirect('/modules/daqam/bahanbaku.php');
        }
    }

    if ($action === 'opname') {
        $tgl = $validDate((string)($_POST['opname_date'] ?? '')) ? $_POST['opname_date'] : date('Y-m-d');
        $catatan = mb_substr(clean($_POST['notes'] ?? ''), 0, 255);
        $kindDefault = in_array($_POST['kind'] ?? 'bahan', ['bahan', 'jadi', 'kemasan'], true) ? $_POST['kind'] : 'bahan';
        $lines = preg_split('/\R/u', (string)($_POST['opname_text'] ?? '')) ?: [];
        $parsed = []; $skip = 0;
        foreach ($lines as $line) {
            $item = daqam_parse_opname_line($line);
            if ($item && $item[1] >= 0) $parsed[] = $item;
            elseif (trim($line) !== '') $skip++;
        }
        if (!$parsed) {
            $errors[] = 'Tidak ada baris stok yang bisa dibaca. Format: "Nama: 12 pcs".';
        } else {
            try {
                $pdo = db(); $pdo->beginTransaction();
                foreach ($parsed as [$name, $qty, $unit]) {
                    $found = row('SELECT id FROM daqam_ingredients WHERE LOWER(name)=LOWER(?) LIMIT 1', [$name]);
                    if ($found) {
                        $gid = (int)$found['id'];
                        if (daqam_kind_ready()) {
                            run('UPDATE daqam_ingredients SET stock=?, opname_date=? WHERE id=?', [$qty, $tgl, $gid]);
                        } else {
                            run('UPDATE daqam_ingredients SET stock=? WHERE id=?', [$qty, $gid]);
                        }
                    } else {
                        if (daqam_kind_ready()) {
                            run('INSERT INTO daqam_ingredients (name,kind,unit,stock,min_stock,last_price,opname_date) VALUES (?,?,?,?,0,0,?)',
                                [$name, $kindDefault, $unit, $qty, $tgl]);
                        } else {
                            run('INSERT INTO daqam_ingredients (name,unit,stock,min_stock,last_price) VALUES (?,?,?,0,0)',
                                [$name, $unit, $qty]);
                        }
                        $gid = last_id();
                    }
                    if (daqam_opname_ready()) {
                        run('INSERT INTO daqam_stock_opnames (ingredient_id,count_date,qty,user_id,notes) VALUES (?,?,?,?,?)
                             ON DUPLICATE KEY UPDATE qty=VALUES(qty), notes=VALUES(notes), user_id=VALUES(user_id)',
                            [$gid, $tgl, $qty, current_user()['id'], $catatan]);
                    }
                }
                $pdo->commit();
                activity('daqam', 'Catat opname stok ' . $tgl . ': ' . count($parsed) . ' item');
                flash_set('success', 'Opname ' . count($parsed) . ' item tersimpan untuk tanggal ' . $tgl . '.' . ($skip ? ' ' . $skip . ' baris dilewati.' : ''));
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal menyimpan opname: ' . $e->getMessage();
            }
            if (!$errors) redirect('/modules/daqam/bahanbaku.php');
        }
    }
}

/* ---------- Data tampilan ---------- */
$bahan = all('SELECT * FROM daqam_ingredients ORDER BY id');
$nilai = 0; $hitung = ['bahan' => 0, 'jadi' => 0, 'kemasan' => 0];
foreach ($bahan as $b) {
    $nilai += (float)$b['stock'] * (float)$b['last_price'];
    $k = $b['kind'] ?? 'bahan';
    if (isset($hitung[$k])) $hitung[$k]++;
}

$koreksiId = (int)($_GET['koreksi'] ?? 0);
$koreksi = $koreksiId ? row('SELECT * FROM daqam_ingredients WHERE id=?', [$koreksiId]) : null;

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="section-title mb-1"><i class="bi bi-basket" style="color:var(--daqam)"></i> Manajemen Stok Kitchen</h1>
        <div class="text-muted small">Estimasi nilai stok: <b><?= rupiah($nilai) ?></b> · bahan baku, barang jadi, dan kemasan</div>
    </div>
    <div class="d-flex gap-2">
        <span class="dq-badge dq-badge-brown"><?= $hitung['bahan'] ?> bahan</span>
        <span class="dq-badge dq-badge-sage"><?= $hitung['jadi'] ?> jadi</span>
        <span class="dq-badge dq-badge-cream"><?= $hitung['kemasan'] ?> kemasan</span>
    </div>
</div>

<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>

<div class="row g-3">
    <div class="col-lg-8"><div class="card content-card">
        <div class="card-header">Stok Kitchen <span class="text-muted small">— ✏️ koreksi stok/min/harga · ➕ belanja tambah stok</span></div>
        <div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-light"><tr>
                <th>Item</th><th class="text-end">Qty</th><th>Satuan</th><th>kind</th>
            </tr></thead>
            <tbody><?php foreach ($bahan as $b): ?><tr>
                <td class="small fw-semibold">
                    <?= e($b['name']) ?>
                    <a class="btn btn-sm py-0 px-1 dq-action-edit" href="<?= base_url('/modules/daqam/bahanbaku.php?koreksi=' . $b['id']) ?>" title="Koreksi stok"><i class="bi bi-pencil-square"></i></a>
                    <a class="btn btn-sm py-0 px-1 dq-action-buy" href="<?= base_url('/modules/daqam/bahanbaku.php?koreksi=' . $b['id'] . '#belanja') ?>" title="Belanja / tambah stok"><i class="bi bi-plus-circle"></i></a>
                </td>
                <td class="text-end small"><?= angka($b['stock']) ?></td>
                <td class="small"><?= e($b['unit']) ?></td>
                <td class="small text-muted"><?= e($b['kind'] ?? 'bahan') ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    </div></div>

    <div class="col-lg-4">
        <?php if ($koreksi): ?>
        <div class="card content-card mb-3 border-primary"><div class="card-header">Koreksi Stok — <?= e($koreksi['name']) ?></div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="koreksi"><input type="hidden" name="id" value="<?= $koreksi['id'] ?>">
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Stok Aktual</label><input type="number" step="0.01" name="stock" class="form-control form-control-sm" value="<?= $koreksi['stock'] ?>" required></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Min. Stok</label><input type="number" step="0.01" name="min_stock" class="form-control form-control-sm" value="<?= $koreksi['min_stock'] ?>"></div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Harga Terakhir</label><input type="number" name="last_price" class="form-control form-control-sm" value="<?= $koreksi['last_price'] ?>"></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Tgl Opname</label><input type="date" name="opname_date" class="form-control form-control-sm" value="<?= e($koreksi['opname_date'] ?: date('Y-m-d')) ?>"></div>
                </div>
                <?php if (daqam_kind_ready()): ?>
                <div class="mb-3"><label class="form-label small fw-semibold">Jenis</label><select name="kind" class="form-select form-select-sm">
                    <?php foreach (['bahan' => 'Bahan baku', 'jadi' => 'Barang jadi', 'kemasan' => 'Kemasan'] as $k => $label): ?>
                        <option value="<?= $k ?>" <?= ($koreksi['kind'] ?? 'bahan') === $k ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?></select></div>
                <?php endif; ?>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)">Simpan Koreksi</button>
                <a href="<?= base_url('/modules/daqam/bahanbaku.php') ?>" class="btn btn-sm btn-outline-secondary w-100 mt-2">Batal</a>
            </form>

            <hr>
            <div id="belanja">
                <div class="small fw-bold mb-2"><i class="bi bi-cart-plus"></i> Belanja / Tambah Stok</div>
                <form method="post" class="row g-2"><?php csrf_field(); ?><input type="hidden" name="action" value="belanja"><input type="hidden" name="id" value="<?= $koreksi['id'] ?>">
                    <div class="col-6"><input type="number" step="0.01" name="qty" placeholder="Jumlah" class="form-control form-control-sm" required></div>
                    <div class="col-6"><input type="number" name="price" placeholder="Harga" class="form-control form-control-sm" value="<?= $koreksi['last_price'] ?>"></div>
                    <div class="col-12"><button class="btn btn-sm btn-outline-warning w-100">Tambah Stok</button></div>
                </form>
            </div>
        </div></div>
        <?php endif; ?>

        <div class="card content-card mb-3"><div class="card-header">Tambah Item Baru</div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="tambah">
                <div class="mb-2"><label class="form-label small fw-semibold">Nama Item</label><input name="name" class="form-control form-control-sm" required></div>
                <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small fw-semibold">Satuan</label><input name="unit" class="form-control form-control-sm" placeholder="pcs / kg / butir"></div><div class="col-6"><label class="form-label small fw-semibold">Stok Awal</label><input type="number" step="0.01" name="stock" class="form-control form-control-sm" value="0"></div></div>
                <?php if (daqam_kind_ready()): ?>
                <div class="mb-2"><label class="form-label small fw-semibold">Jenis</label><select name="kind" class="form-select form-select-sm"><option value="bahan">Bahan baku</option><option value="jadi">Barang jadi</option><option value="kemasan">Kemasan</option></select></div>
                <?php endif; ?>
                <div class="row g-2 mb-3"><div class="col-6"><label class="form-label small fw-semibold">Min. Stok</label><input type="number" step="0.01" name="min_stock" class="form-control form-control-sm" value="0"></div><div class="col-6"><label class="form-label small fw-semibold">Harga</label><input type="number" name="last_price" class="form-control form-control-sm" value="0"></div></div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)">Simpan Item</button>
            </form>
        </div></div>

        <div class="card content-card"><div class="card-header">Catat Opname dari Teks</div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="opname">
                <div class="mb-2"><label class="form-label small fw-semibold">Tanggal Opname</label><input type="date" name="opname_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Jenis Default (item baru)</label><select name="kind" class="form-select form-select-sm"><option value="bahan">Bahan baku</option><option value="jadi">Barang jadi</option><option value="kemasan">Kemasan</option></select></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Tempel Daftar Stok</label><textarea name="opname_text" class="form-control form-control-sm" rows="7" placeholder="Goroho: 0 buah&#10;Telur: 30 butir&#10;Mie kuah:111 pcs"></textarea></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Catatan</label><input name="notes" class="form-control form-control-sm" placeholder="mis. Stock Kitchen"></div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)">Simpan Opname</button>
            </form>
        </div></div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
