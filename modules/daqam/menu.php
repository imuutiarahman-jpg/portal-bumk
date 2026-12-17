<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('daqam');

$title = 'Menu & Resep – Daqam';
$activeUnit = 'daqam';
$pageCss = '/assets/css/daqam-cafe.css';
$errors = [];

$editId = (int)($_GET['edit'] ?? 0);
$editMenu = $editId ? row('SELECT * FROM daqam_menu WHERE id=?', [$editId]) : null;

$recipeText = '';
$previewRows = [];
$previewMenuId = 0;

/* ---------- Helper input resep lengkap ---------- */
function daqam_recipe_kind_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = (bool) row("SHOW COLUMNS FROM daqam_ingredients LIKE 'kind'"); }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

function daqam_recipe_cols_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = (bool) row("SHOW COLUMNS FROM daqam_recipes LIKE 'min_qty'"); }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

function daqam_recipe_unit(string $unit): string
{
    $map = [
        'ml' => 'ml', 'g' => 'g', 'gram' => 'g', 'gr' => 'g', 'kg' => 'kg',
        'pcs' => 'pcs', 'pc' => 'pcs', 'butir' => 'butir', 'buah' => 'buah',
        'sdm' => 'sdm', 'sendok' => 'sdm', 'lembar' => 'lembar', 'potong' => 'potong',
        'liter' => 'Liter', 'l' => 'Liter',
    ];
    $key = strtolower(trim($unit));
    return $map[$key] ?? trim($unit);
}

function daqam_recipe_alias(string $name): string
{
    $key = strtolower(preg_replace('/\s+/u', ' ', trim($name)));
    $map = [
        'espresso'                    => 'Kopi Bubuk',
        'kopi hitam pekat'            => 'Kopi Bubuk',
        'susu cair full cream dingin' => 'Susu Cair Full Cream',
        'susu cair full cream'        => 'Susu Cair Full Cream',
        'susu cair'                   => 'Susu Cair Full Cream',
        'sirup gula aren cair'        => 'Sirup Gula Aren',
        'sirup gula aren'             => 'Sirup Gula Aren',
        'gula aren cair'              => 'Sirup Gula Aren',
        'es batu'                     => 'Es Batu',
        'es'                          => 'Es Batu',
    ];
    return $map[$key] ?? $name;
}

/** Parses "30–35 ml espresso", "Nama: 12 pcs", atau "Es batu secukupnya (sekitar 150–180 g)". */
function daqam_recipe_parse_line(string $line): ?array
{
    $raw = trim(preg_replace('/\s+/u', ' ', $line));
    if ($raw === '') return null;

    $original = $raw;
    $note = '';
    if (preg_match('/\(([^)]*)\)/u', $raw, $m)) {
        $note = trim($m[1]);
        $raw = trim(preg_replace('/\([^)]*\)/u', '', $raw));
    }
    $note = str_replace(['–', '—', '~'], '-', $note);
    $note = preg_replace('/\s*(?:s\/d|sampai)\s*/iu', '-', $note);
    $raw = str_replace(['–', '—', '~'], '-', $raw);
    $raw = preg_replace('/\s*(?:s\/d|sampai)\s*/iu', '-', $raw);

    $units = 'ml|g|gram|gr|kg|pcs|pc|butir|buah|sdm|sendok|lembar|potong|liter|L';
    $num = '\d+(?:[.,]\d+)?';
    $found = null;

    if (preg_match('/^\s*(?P<q>' . $num . ')\s*(?:-\s*(?P<max>' . $num . '))?\s*(?P<u>' . $units . ')\s+(?P<n>.+?)\s*$/iu', $raw, $m)) {
        $found = ['name' => $m['n'], 'qty' => $m['q'], 'max' => $m['max'] ?? '', 'unit' => $m['u']];
    } elseif (preg_match('/^\s*(?P<n>.+?)\s*:\s*(?P<q>' . $num . ')\s*(?:-\s*(?P<max>' . $num . '))?\s*(?P<u>' . $units . ')\s*$/iu', $raw, $m)) {
        $found = ['name' => $m['n'], 'qty' => $m['q'], 'max' => $m['max'] ?? '', 'unit' => $m['u']];
    } elseif (preg_match('/(?P<q>' . $num . ')\s*-\s*(?P<max>' . $num . ')\s*(?P<u>' . $units . ')/iu', $note, $m)) {
        // "Es batu secukupnya (sekitar 150–180 g)"
        $name = trim(preg_replace('/\s*(sekitar|secukupnya)\s*/iu', ' ', $raw));
        $found = ['name' => $name, 'qty' => $m['q'], 'max' => $m['max'], 'unit' => $m['u']];
        $note = 'secukupnya, sekitar';
    }

    if (!$found) return null;
    $qty = (float) str_replace(',', '.', $found['qty']);
    if ($qty <= 0) return null;
    $max = $found['max'] !== '' ? (float) str_replace(',', '.', $found['max']) : $qty;

    return [
        'name' => trim(preg_replace('/\s+/u', ' ', $found['name'])),
        'qty'  => $qty,
        'min'  => $qty,
        'max'  => $max,
        'unit' => daqam_recipe_unit($found['unit']),
        'note' => $note,
        'raw'  => $original,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'kategori') {
        $name = clean($_POST['name'] ?? '');
        if ($name !== '') { run('INSERT INTO daqam_categories (name) VALUES (?)', [$name]); flash_set('success','Kategori ditambahkan.'); }
        redirect('/modules/daqam/menu.php');
    }
    if ($action === 'tambah') {
        $name = clean($_POST['name'] ?? ''); $sku = strtoupper(clean($_POST['sku'] ?? ''));
        if ($name === '' || $sku === '') $errors[] = 'Nama dan SKU wajib diisi.';
        if (!$errors) {
            try {
                run('INSERT INTO daqam_menu (category_id,name,sku,price,status,icon) VALUES (?,?,?,?,?,?)',
                    [(int)$_POST['category_id'],$name,$sku,(float)($_POST['price'] ?? 0),$_POST['status'] ?? 'tersedia',clean($_POST['icon'] ?? '🍽️')]);
                flash_set('success','Menu ditambahkan.');
            } catch (Throwable $e) { $errors[] = 'SKU sudah digunakan.'; }
        }
        redirect('/modules/daqam/menu.php');
    }
    if ($action === 'status') {
        $status = $_POST['status'] === 'tersedia' ? 'tersedia' : 'habis';
        run('UPDATE daqam_menu SET status=? WHERE id=?', [$status,(int)$_POST['id']]);
        flash_set('success','Status menu diperbarui.');
        redirect('/modules/daqam/menu.php');
    }
    if ($action === 'ubah') {
        $id = (int)($_POST['id'] ?? 0);
        $name = clean($_POST['name'] ?? '');
        $sku  = strtoupper(clean($_POST['sku'] ?? ''));
        $price = (float)($_POST['price'] ?? 0);
        $cat = (int)($_POST['category_id'] ?? 0);
        $status = $_POST['status'] === 'tersedia' ? 'tersedia' : 'habis';
        $icon = mb_substr(clean($_POST['icon'] ?? '🍽️'), 0, 20);
        if ($id < 1 || $name === '' || $sku === '' || $price < 0 || $cat < 1) {
            $errors[] = 'Nama, SKU, kategori, dan harga wajib diisi dengan benar.';
        }
        if (!$errors) {
            try {
                run('UPDATE daqam_menu SET category_id=?, name=?, sku=?, price=?, status=?, icon=? WHERE id=?',
                    [$cat, $name, $sku, $price, $status, $icon, $id]);
                activity('daqam', 'Ubah menu #' . $id . ' (' . $name . ')');
                flash_set('success','Menu diperbarui.');
            } catch (Throwable $e) { $errors[] = 'SKU sudah digunakan.'; }
        }
        if (!$errors) redirect('/modules/daqam/menu.php');
    }
    if ($action === 'pratinjau_resep') {
        $previewMenuId = (int)($_POST['menu_id'] ?? 0);
        $recipeText = (string)($_POST['recipe_text'] ?? '');
        $lines = preg_split('/\R/u', $recipeText) ?: [];
        foreach ($lines as $line) {
            $p = daqam_recipe_parse_line($line);
            if (!$p) {
                if (trim($line) !== '') $errors[] = 'Baris tidak dikenali: ' . clean($line);
                continue;
            }
            $p['ingredient'] = daqam_recipe_alias($p['name']);
            // Espresso 30 ml disimpan sebagai kopi bubuk 18 g (bahan yang benar-benar dipotong).
            if ($p['ingredient'] === 'Kopi Bubuk' && strtolower($p['unit']) === 'ml') {
                $p['qty'] = 18; $p['unit'] = 'g'; // rentang asli (30–35 ml) tetap disimpan
            }
            $previewRows[] = $p;
        }
        if (!$previewRows) $errors[] = 'Tidak ada bahan yang bisa dibaca dari teks resep.';
        if (!$previewMenuId) $errors[] = 'Pilih menu terlebih dahulu.';
    }

    if ($action === 'resep_lengkap') {
        $previewMenuId = (int)($_POST['menu_id'] ?? 0);
        $rowsPost = $_POST['rows'] ?? [];
        if ($previewMenuId < 1 || !is_array($rowsPost) || !$rowsPost) {
            $errors[] = 'Menu atau daftar bahan resep kosong.';
        }
        if (!$errors) {
            try {
                $pdo = db(); $pdo->beginTransaction();
                run('DELETE FROM daqam_recipes WHERE menu_id=?', [$previewMenuId]);
                foreach ($rowsPost as $row) {
                    $name = clean($row['name'] ?? '');
                    $qty = (float)($row['qty'] ?? 0);
                    $unit = daqam_recipe_unit((string)($row['unit'] ?? 'pcs'));
                    if ($name === '' || $qty <= 0) continue;

                    $ing = row('SELECT id FROM daqam_ingredients WHERE LOWER(name)=LOWER(?) LIMIT 1', [$name]);
                    if ($ing) {
                        $gid = (int)$ing['id'];
                    } else {
                        if (daqam_recipe_kind_ready()) {
                            run('INSERT INTO daqam_ingredients (name,kind,unit,stock,min_stock,last_price) VALUES (?,?,?,0,0,0)', [$name, 'bahan', $unit]);
                        } else {
                            run('INSERT INTO daqam_ingredients (name,unit,stock,min_stock,last_price) VALUES (?,?,0,0,0)', [$name, $unit]);
                        }
                        $gid = last_id();
                    }

                    $min = ($row['min_qty'] ?? '') !== '' ? (float)$row['min_qty'] : $qty;
                    $max = ($row['max_qty'] ?? '') !== '' ? (float)$row['max_qty'] : $qty;
                    $note = mb_substr(clean($row['note'] ?? ''), 0, 255);
                    $rawText = mb_substr(clean($row['raw'] ?? ''), 0, 500);
                    if (daqam_recipe_cols_ready()) {
                        run('INSERT INTO daqam_recipes (menu_id,ingredient_id,quantity,min_qty,max_qty,note,raw_text) VALUES (?,?,?,?,?,?,?)',
                            [$previewMenuId, $gid, $qty, $min, $max, $note, $rawText]);
                    } else {
                        run('INSERT INTO daqam_recipes (menu_id,ingredient_id,quantity) VALUES (?,?,?)', [$previewMenuId, $gid, $qty]);
                    }
                }
                $pdo->commit();
                activity('daqam', 'Simpan resep lengkap untuk menu #' . $previewMenuId);
                flash_set('success', 'Resep lengkap tersimpan.');
                redirect('/modules/daqam/menu.php#resep');
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                $errors[] = 'Gagal menyimpan resep: ' . $e->getMessage();
                foreach ($rowsPost as $row) {
                    $previewRows[] = [
                        'ingredient' => clean($row['name'] ?? ''),
                        'qty' => (float)($row['qty'] ?? 0),
                        'unit' => daqam_recipe_unit((string)($row['unit'] ?? 'pcs')),
                        'min' => (float)($row['min_qty'] ?? 0),
                        'max' => (float)($row['max_qty'] ?? 0),
                        'note' => clean($row['note'] ?? ''),
                        'raw' => clean($row['raw'] ?? ''),
                    ];
                }
            }
        }
    }

    if ($action === 'resep') {
        $mid=(int)($_POST['menu_id']??0); $gid=(int)($_POST['ingredient_id']??0); $qty=(float)($_POST['quantity']??0);
        if ($mid && $gid && $qty>0) {
            run('INSERT INTO daqam_recipes (menu_id,ingredient_id,quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)',[$mid,$gid,$qty]);
            flash_set('success','Resep disimpan.');
        }
        redirect('/modules/daqam/menu.php#resep');
    }
}

$menu = all('SELECT m.*, c.name category_name FROM daqam_menu m JOIN daqam_categories c ON c.id=m.category_id ORDER BY c.id,m.id');
$cats = all('SELECT * FROM daqam_categories ORDER BY id');
$bahan = all('SELECT * FROM daqam_ingredients ORDER BY name');
$resep = all('SELECT r.*, m.name menu_name, g.name bahan_name, g.unit FROM daqam_recipes r JOIN daqam_menu m ON m.id=r.menu_id JOIN daqam_ingredients g ON g.id=r.ingredient_id ORDER BY m.name, g.name');

// Stok barang jadi (resep 1:1) untuk ditampilkan di daftar menu.
$jadiStock = [];
try {
    foreach (all('SELECT r.menu_id, i.stock, i.unit FROM daqam_recipes r JOIN daqam_ingredients i ON i.id=r.ingredient_id WHERE i.kind="jadi"') as $js) {
        $jadiStock[(int)$js['menu_id']] = $js;
    }
} catch (Throwable $e) { /* kolom kind belum ada bila migrasi belum dijalankan */ }

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/daqam_brand.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div><h1 class="section-title mb-1"><i class="bi bi-journal-bookmark" style="color:var(--daqam)"></i> Manajemen Menu & Resep</h1><div class="text-muted small">Harga, status ketersediaan, dan resep bahan baku</div></div>
</div>

<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>

<ul class="nav nav-tabs mb-3"><li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#menu">Daftar Menu</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#resep">Resep</button></li></ul>
<div class="tab-content">
<div class="tab-pane fade show active" id="menu">
<div class="row g-3">
    <div class="col-lg-8"><div class="card content-card">
        <div class="card-header">Daftar Menu</div>
        <div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle">
            <thead class="table-light"><tr><th>Menu</th><th>Kategori</th><th>SKU</th><th class="text-end">Harga</th><th class="text-end">Stok Jadi</th><th>Status</th><th>Ubah</th></tr></thead>
            <tbody><?php foreach ($menu as $m): ?>
                <?php $mid = (int)$m['id']; ?>
                <tr>
                <td class="small fw-semibold"><img src="<?= daqam_menu_photo((int)$m['id']) ?>" alt="" class="dq-menu-thumb"><?= e($m['name']) ?></td><td class="small"><?= e($m['category_name']) ?></td><td class="small"><?= e($m['sku']) ?></td>
                <td class="text-end small"><?= rupiah($m['price']) ?></td>
                <td class="text-end small"><?= isset($jadiStock[$mid]) ? angka($jadiStock[$mid]['stock']) . ' ' . e($jadiStock[$mid]['unit']) : '<span class="text-muted">-</span>' ?></td>
                <td><span class="dq-badge <?= $m['status']==='tersedia'?'dq-badge-sage':'dq-badge-terracotta' ?>"><?= e(ucfirst($m['status'])) ?></span></td>
                <td><div class="d-flex gap-1 align-items-center">
                    <a class="btn btn-sm btn-outline-secondary" href="<?= base_url('/modules/daqam/menu.php?edit=' . $mid) ?>" title="Ubah data & harga"><i class="bi bi-pencil-square"></i></a>
                    <form method="post" class="d-flex gap-1"><?php csrf_field(); ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= $mid ?>"><select name="status" class="form-select form-select-sm" style="width:95px"><option value="tersedia" <?= $m['status']==='tersedia'?'selected':'' ?>>Tersedia</option><option value="habis" <?= $m['status']==='habis'?'selected':'' ?>>Habis</option></select><button class="btn btn-sm btn-outline-primary">Set</button></form>
                </div></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    </div></div>
    <div class="col-lg-4">
        <?php if ($editMenu): ?>
        <div class="card content-card mb-3 border-primary"><div class="card-header">Ubah Menu — <?= e($editMenu['name']) ?></div><div class="card-body">
            <form method="post" action="<?= base_url('/modules/daqam/menu.php?edit=' . $editMenu['id']) ?>"><?php csrf_field(); ?><input type="hidden" name="action" value="ubah"><input type="hidden" name="id" value="<?= $editMenu['id'] ?>">
                <div class="mb-2"><label class="form-label small fw-semibold">Nama Menu</label><input name="name" class="form-control form-control-sm" value="<?= e($editMenu['name']) ?>" required></div>
                <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small fw-semibold">SKU</label><input name="sku" class="form-control form-control-sm" value="<?= e($editMenu['sku']) ?>" required></div><div class="col-6"><label class="form-label small fw-semibold">Ikon</label><input name="icon" class="form-control form-control-sm" value="<?= e($editMenu['icon']) ?>"></div></div>
                <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small fw-semibold">Kategori</label><select name="category_id" class="form-select form-select-sm"><?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>" <?= (int)$editMenu['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div><div class="col-6"><label class="form-label small fw-semibold">Harga</label><input type="number" name="price" class="form-control form-control-sm" value="<?= $editMenu['price'] ?>" required></div></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Status</label><select name="status" class="form-select form-select-sm"><option value="tersedia" <?= $editMenu['status']==='tersedia'?'selected':'' ?>>Tersedia</option><option value="habis" <?= $editMenu['status']==='habis'?'selected':'' ?>>Habis</option></select></div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)">Simpan Perubahan</button>
                <a href="<?= base_url('/modules/daqam/menu.php') ?>" class="btn btn-sm btn-outline-secondary w-100 mt-2">Batal</a>
            </form>
        </div></div>
        <?php endif; ?>

        <div class="card content-card mb-3"><div class="card-header">Tambah Menu</div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="tambah">
                <div class="mb-2"><label class="form-label small fw-semibold">Nama Menu</label><input name="name" class="form-control form-control-sm" required></div>
                <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small fw-semibold">SKU</label><input name="sku" class="form-control form-control-sm" required></div><div class="col-6"><label class="form-label small fw-semibold">Ikon</label><input name="icon" class="form-control form-control-sm" value="🍽️"></div></div>
                <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small fw-semibold">Kategori</label><select name="category_id" class="form-select form-select-sm"><?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div><div class="col-6"><label class="form-label small fw-semibold">Harga</label><input type="number" name="price" class="form-control form-control-sm" value="0"></div></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Status</label><select name="status" class="form-select form-select-sm"><option value="tersedia">Tersedia</option><option value="habis">Habis</option></select></div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)">Simpan Menu</button>
            </form>
        </div></div>
        <div class="card content-card"><div class="card-header">Tambah Kategori</div><div class="card-body"><form method="post" class="d-flex gap-2"><?php csrf_field(); ?><input type="hidden" name="action" value="kategori"><input name="name" class="form-control form-control-sm" placeholder="Nama kategori" required><button class="btn btn-sm btn-outline-warning">Tambah</button></form></div></div>
    </div>
</div>
</div>

<div class="tab-pane fade" id="resep">
<div class="row g-3">
    <div class="col-lg-5">
        <div class="card content-card"><div class="card-header">Tambah / Ubah Satu Bahan</div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="resep">
                <div class="mb-2"><label class="form-label small fw-semibold">Menu</label><select name="menu_id" class="form-select form-select-sm"><?php foreach ($menu as $m): ?><option value="<?= $m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach; ?></select></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Bahan Baku</label><select name="ingredient_id" class="form-select form-select-sm"><?php foreach ($bahan as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['name'].' ('.$b['unit'].')') ?></option><?php endforeach; ?></select></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Jumlah per Porsi</label><input type="number" step="0.01" name="quantity" class="form-control form-control-sm" value="1" required></div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)">Simpan Resep</button>
            </form>
        </div></div>

        <div class="card content-card mt-3"><div class="card-header">Tempel Resep Lengkap</div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="pratinjau_resep">
                <div class="mb-2"><label class="form-label small fw-semibold">Menu</label><select name="menu_id" class="form-select form-select-sm"><?php foreach ($menu as $m): ?><option value="<?= $m['id'] ?>" <?= $previewMenuId === (int)$m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?></select></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Teks Resep (satu bahan per baris)</label>
                    <textarea name="recipe_text" class="form-control form-control-sm" rows="7" placeholder="30–35 ml espresso&#10;120 ml susu cair full cream dingin&#10;25–30 ml sirup gula aren cair&#10;Es batu secukupnya (sekitar 150–180 g)"><?= e($recipeText) ?></textarea>
                </div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)"><i class="bi bi-eye"></i> Pratinjau Resep</button>
            </form>
        </div></div>
    </div>

    <div class="col-lg-7">
        <?php if ($previewRows): ?>
        <div class="card content-card mb-3 border-primary"><div class="card-header">Pratinjau Resep — periksa lalu simpan</div><div class="card-body">
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="resep_lengkap"><input type="hidden" name="menu_id" value="<?= $previewMenuId ?>">
                <div class="table-responsive"><table class="table table-sm mb-3">
                    <thead class="table-light"><tr><th>Bahan</th><th>Qty</th><th>Satuan</th><th>Rentang</th><th>Catatan</th></tr></thead>
                    <tbody><?php foreach ($previewRows as $i => $p): ?>
                        <tr>
                            <td>
                                <input name="rows[<?= $i ?>][name]" class="form-control form-control-sm" value="<?= e($p['ingredient']) ?>">
                                <input type="hidden" name="rows[<?= $i ?>][min_qty]" value="<?= $p['min'] ?>">
                                <input type="hidden" name="rows[<?= $i ?>][max_qty]" value="<?= $p['max'] ?>">
                                <input type="hidden" name="rows[<?= $i ?>][note]" value="<?= e($p['note']) ?>">
                                <input type="hidden" name="rows[<?= $i ?>][raw]" value="<?= e($p['raw']) ?>">
                            </td>
                            <td><input type="number" step="0.01" name="rows[<?= $i ?>][qty]" class="form-control form-control-sm" value="<?= $p['qty'] ?>" style="width:80px"></td>
                            <td><input name="rows[<?= $i ?>][unit]" class="form-control form-control-sm" value="<?= e($p['unit']) ?>" style="width:75px"></td>
                            <td class="small text-muted"><?= angka($p['min']) ?>–<?= angka($p['max']) ?></td>
                            <td class="small text-muted"><?= e($p['note'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
                <button class="btn btn-sm w-100 text-white fw-bold" style="background:var(--daqam)"><i class="bi bi-check2-circle"></i> Simpan Resep Lengkap</button>
            </form>
        </div></div>
        <?php endif; ?>

        <div class="card content-card"><div class="card-header">Daftar Resep</div><div class="table-responsive"><table class="table table-sm mb-0">
            <thead class="table-light"><tr><th>Menu</th><th>Bahan</th><th class="text-end">Jumlah / Porsi</th><th>Rentang</th><th>Catatan</th></tr></thead>
            <tbody>
                <?php if (!$resep): ?><tr><td colspan="5" class="empty-state">Belum ada resep.</td></tr><?php endif; ?>
                <?php foreach ($resep as $r): ?>
                    <tr>
                        <td class="small"><?= e($r['menu_name']) ?></td>
                        <td class="small"><?= e($r['bahan_name']) ?></td>
                        <td class="text-end small"><?= angka($r['quantity']) . ' ' . e($r['unit']) ?></td>
                        <td class="small text-muted"><?php if (!empty($r['min_qty'])): ?><?= angka($r['min_qty']) ?>–<?= angka($r['max_qty']) ?><?php else: ?>-<?php endif; ?></td>
                        <td class="small text-muted"><?= e($r['note'] ?? '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div></div>
    </div>
</div>
</div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
