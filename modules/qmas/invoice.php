<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('qmas');

$title = 'Invoice – Qmas';
$activeUnit = 'qmas';
$errors = [];

$customer   = clean($_GET['customer'] ?? ($_POST['customer_name'] ?? ''));
$dari       = $_GET['dari'] ?? '';
$sampai     = $_GET['sampai'] ?? '';
$q          = trim(clean($_GET['q'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari))   $dari = '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) $sampai = '';
$detailId   = (int) ($_GET['detail'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'hapus') {
        $id = (int) ($_POST['id'] ?? 0);
        $typed = strtoupper(clean($_POST['confirm_no'] ?? ''));
        $inv = $id > 0 ? row('SELECT * FROM qmas_invoices WHERE id=?', [$id]) : null;
        if (!$inv) {
            flash_set('danger', 'Invoice tidak ditemukan.');
        } elseif ($typed !== strtoupper((string) $inv['invoice_no'])) {
            flash_set('danger', 'Nomor invoice yang diketik tidak sesuai. Hapus dibatalkan.');
        } else {
            run('DELETE FROM qmas_invoices WHERE id=?', [$id]);
            activity('qmas', 'Hapus invoice ' . $inv['invoice_no'] . ' (' . rupiah($inv['total_amount']) . ')');
            flash_set('success', 'Invoice ' . $inv['invoice_no'] . ' dihapus. Transaksi sumber bisa diinvoice kembali.');
        }
        redirect('/modules/qmas/invoice.php');
    }

    if ($action === 'simpan') {
        $customer = clean($_POST['customer_name'] ?? '');
        $type = $_POST['customer_type'] ?? 'umum';
        if (!in_array($type, ['fakultas', 'mahasiswa', 'umum'], true)) $type = 'umum';

        $ids = $_POST['transaction_ids'] ?? [];
        if (!is_array($ids)) $ids = [$ids];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        $dateRaw = trim((string) ($_POST['invoice_date'] ?? ''));
        $dueRaw  = trim((string) ($_POST['due_date'] ?? ''));
        $notes   = clean($_POST['notes'] ?? '');
        $validDate = static function (string $s): bool {
            return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)
                && checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4));
        };

        if ($customer === '') $errors[] = 'Pelanggan wajib dipilih.';
        if (!$ids) $errors[] = 'Pilih minimal satu transaksi untuk dibuatkan invoice.';
        if (count($ids) > 100) $errors[] = 'Maksimal 100 transaksi per invoice.';
        if (!$validDate($dateRaw)) $errors[] = 'Tanggal invoice tidak valid.';
        if ($dueRaw !== '' && !$validDate($dueRaw)) $errors[] = 'Tanggal jatuh tempo tidak valid.';

        $trxRows = [];
        $itemRows = [];
        if (!$errors) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $trxRows = all(
                'SELECT t.* FROM qmas_transactions t
                 WHERE t.id IN (' . $ph . ') AND t.customer_name = ?
                   AND NOT EXISTS (SELECT 1 FROM qmas_invoice_transactions it WHERE it.transaction_id = t.id)',
                array_merge($ids, [$customer])
            );
            if (count($trxRows) !== count($ids)) {
                $errors[] = 'Sebagian transaksi tidak ditemukan, sudah diinvoice, atau bukan milik pelanggan ini. Muat ulang halaman.';
            } else {
                $itemRows = all(
                    'SELECT i.*, p.name product_name, p.size
                       FROM qmas_transaction_items i
                       JOIN qmas_products p ON p.id = i.product_id
                      WHERE i.transaction_id IN (' . $ph . ')
                      ORDER BY i.transaction_id, i.id',
                    $ids
                );
            }
        }

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $no = transaction_no('INV', 'qmas_invoices', 'invoice_no');
                $total = 0;
                foreach ($trxRows as $t) $total += (float) $t['total_amount'];

                run('INSERT INTO qmas_invoices
                    (invoice_no,invoice_date,due_date,customer_name,customer_type,notes,total_amount,user_id,created_at)
                    VALUES (?,?,?,?,?,?,?,?,NOW())', [
                    $no,
                    $dateRaw . ' ' . date('H:i:s'),
                    $dueRaw !== '' ? $dueRaw : null,
                    $customer,
                    $type,
                    $notes,
                    $total,
                    current_user()['id'],
                ]);
                $invoiceId = last_id();

                $noByTrx = [];
                foreach ($trxRows as $t) {
                    $noByTrx[(int) $t['id']] = $t['transaction_no'];
                    run('INSERT INTO qmas_invoice_transactions
                        (invoice_id,transaction_id,transaction_no,transaction_date,amount,payment_status,bank)
                        VALUES (?,?,?,?,?,?,?)', [
                        $invoiceId,
                        (int) $t['id'],
                        $t['transaction_no'],
                        $t['transaction_date'],
                        (float) $t['total_amount'],
                        $t['payment_status'],
                        $t['bank'],
                    ]);
                }
                foreach ($itemRows as $it) {
                    run('INSERT INTO qmas_invoice_items
                        (invoice_id,source_no,product_name,size,quantity,unit_price,subtotal)
                        VALUES (?,?,?,?,?,?,?)', [
                        $invoiceId,
                        $noByTrx[(int) $it['transaction_id']] ?? null,
                        $it['product_name'],
                        $it['size'],
                        (int) $it['quantity'],
                        (float) $it['unit_price'],
                        (float) $it['subtotal'],
                    ]);
                }

                $pdo->commit();
                activity('qmas', 'Buat invoice ' . $no . ' untuk ' . $customer
                    . ' (' . count($trxRows) . ' transaksi, ' . rupiah($total) . ')');
                flash_set('success', 'Invoice ' . $no . ' berhasil dibuat dari ' . count($trxRows) . ' transaksi.');
                redirect('/modules/qmas/invoice.php?detail=' . $invoiceId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal menyimpan invoice: ' . $e->getMessage();
            }
        }
    }
}

// ---------- Data tampilan ----------
$customers = all('SELECT customer_name FROM qmas_transactions GROUP BY customer_name ORDER BY customer_name');

$available = [];
if ($customer !== '') {
    $available = all(
        'SELECT t.* FROM qmas_transactions t
          WHERE t.customer_name = ?
            AND NOT EXISTS (SELECT 1 FROM qmas_invoice_transactions it WHERE it.transaction_id = t.id)
          ORDER BY t.transaction_date DESC LIMIT 100',
        [$customer]
    );
}
$selectedIds = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'simpan') {
    $posted = $_POST['transaction_ids'] ?? [];
    if (!is_array($posted)) $posted = [$posted];
    $selectedIds = array_map('intval', $posted);
}

$conds = []; $params = [];
if ($q !== '')      { $conds[] = 'i.customer_name LIKE ?'; $params[] = '%' . $q . '%'; }
if ($dari !== '' && $sampai !== '') {
    $conds[] = 'DATE(i.invoice_date) BETWEEN ? AND ?'; $params[] = $dari; $params[] = $sampai;
} elseif ($dari !== '')   { $conds[] = 'DATE(i.invoice_date) >= ?'; $params[] = $dari; }
elseif ($sampai !== '')   { $conds[] = 'DATE(i.invoice_date) <= ?'; $params[] = $sampai; }
$where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
$list = all(
    'SELECT i.*, COUNT(it.id) jml_trx,
            SUM(CASE WHEN COALESCE(t.payment_status, it.payment_status) = "piutang" THEN 1 ELSE 0 END) jml_piutang
       FROM qmas_invoices i
       LEFT JOIN qmas_invoice_transactions it ON it.invoice_id = i.id
       LEFT JOIN qmas_transactions t ON t.id = it.transaction_id
       ' . $where . '
      GROUP BY i.id
      ORDER BY i.invoice_date DESC
      LIMIT 50',
    $params
);

$detail = null; $detailTrx = []; $detailItems = [];
if ($detailId > 0) {
    $detail = row('SELECT * FROM qmas_invoices WHERE id=?', [$detailId]);
    if ($detail) {
        $detailTrx = all(
            'SELECT it.*, t.payment_status live_status, t.bank live_bank
               FROM qmas_invoice_transactions it
               LEFT JOIN qmas_transactions t ON t.id = it.transaction_id
              WHERE it.invoice_id = ?
              ORDER BY it.transaction_date, it.id',
            [$detailId]
        );
        $detailItems = all('SELECT * FROM qmas_invoice_items WHERE invoice_id=? ORDER BY source_no, id', [$detailId]);
    }
}

require_once __DIR__ . '/../../includes/header.php';
?>

<div class="page-head">
    <div>
        <div class="section-eyebrow">Unit Usaha · Qmas</div>
        <h1 class="section-title mb-1"><i class="bi bi-file-earmark-text" style="color:var(--qmas)"></i> Invoice</h1>
        <div class="page-sub">Buat tagihan penjualan dari transaksi yang sudah ada — stok & omzet tidak berubah</div>
    </div>
    <a href="<?= base_url('/modules/qmas/transaksi.php') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Transaksi & Distribusi</a>
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($detail): ?>
<div class="card content-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span>Detail Invoice <b><?= e($detail['invoice_no']) ?></b></span>
        <div class="d-flex gap-2">
            <a href="<?= base_url('/modules/qmas/invoice_cetak.php?id=' . $detail['id']) ?>" class="btn btn-sm text-white" style="background:var(--qmas)"><i class="bi bi-printer"></i> Cetak / PDF</a>
            <a href="<?= base_url('/modules/qmas/invoice.php') ?>" class="btn btn-sm btn-outline-secondary">Tutup</a>
        </div>
    </div>
    <div class="card-body">
        <div class="row small mb-3">
            <div class="col-md-3"><b>Pelanggan:</b> <?= e($detail['customer_name']) ?></div>
            <div class="col-md-3"><b>Jenis:</b> <?= e(ucfirst($detail['customer_type'])) ?></div>
            <div class="col-md-3"><b>Tanggal Invoice:</b> <?= tgl($detail['invoice_date']) ?></div>
            <div class="col-md-3"><b>Jatuh Tempo:</b> <?= e($detail['due_date'] ? tgl($detail['due_date']) : '-') ?></div>
        </div>
        <?php if ($detail['notes']): ?><div class="alert alert-light py-2 small mb-3">Catatan: <?= e($detail['notes']) ?></div><?php endif; ?>

        <h6 class="fw-bold small text-uppercase text-muted">Transaksi Sumber</h6>
        <div class="table-responsive mb-3">
            <table class="table table-sm mb-0">
                <thead class="table-light"><tr><th>No. Transaksi</th><th>Tanggal</th><th>Status Bayar</th><th class="text-end">Jumlah</th></tr></thead>
                <tbody>
                <?php foreach ($detailTrx as $it):
                    $st = $it['live_status'] ?? $it['payment_status'];
                    $bank = $it['live_bank'] ?? $it['bank'];
                ?>
                    <tr>
                        <td class="small"><?= e($it['transaction_no']) ?></td>
                        <td class="small"><?= tgl($it['transaction_date'], true) ?></td>
                        <td><span class="badge bg-<?= payment_badge($st) ?>"><?= e(payment_label($st, $bank)) ?></span><?= $it['live_status'] === null ? ' <small class="text-muted">(transaksi dihapus)</small>' : '' ?></td>
                        <td class="text-end fw-semibold"><?= rupiah($it['amount']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <h6 class="fw-bold small text-uppercase text-muted">Rincian Item</h6>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead class="table-light"><tr><th>No. Transaksi</th><th>Produk</th><th>Ukuran</th><th class="text-end">Qty</th><th class="text-end">Harga</th><th class="text-end">Subtotal</th></tr></thead>
                <tbody><?php foreach ($detailItems as $it): ?>
                    <tr>
                        <td class="small"><?= e($it['source_no'] ?: '-') ?></td>
                        <td class="small"><?= e($it['product_name']) ?></td>
                        <td class="small"><?= e($it['size']) ?></td>
                        <td class="text-end"><?= angka($it['quantity']) ?></td>
                        <td class="text-end"><?= rupiah($it['unit_price']) ?></td>
                        <td class="text-end fw-semibold"><?= rupiah($it['subtotal']) ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
                <tfoot><tr class="fw-bold"><td colspan="5" class="text-end">TOTAL TAGIHAN</td><td class="text-end text-primary"><?= rupiah($detail['total_amount']) ?></td></tr></tfoot>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card content-card mb-3">
            <div class="card-header">Pilih Pelanggan</div>
            <div class="card-body">
                <form method="get" class="row g-2 align-items-end">
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="customer">Pelanggan / Unit Tujuan</label>
                        <input type="text" id="customerSearch" class="form-control form-control-sm mb-2" placeholder="Ketik nama pelanggan..." autocomplete="off" aria-label="Cari pelanggan">
                        <div id="customerHint" class="form-text small mb-1"></div>
                        <select name="customer" id="customer" class="form-select form-select-sm" required>
                            <option value="">-- Pilih Pelanggan --</option>
                            <?php foreach ($customers as $c): ?>
                                <option value="<?= e($c['customer_name']) ?>" <?= $customer === $c['customer_name'] ? 'selected' : '' ?>><?= e($c['customer_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12"><button class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel"></i> Tampilkan Transaksi</button></div>
                </form>
                <div class="form-text small mt-2">Invoice menggabungkan beberapa transaksi milik pelanggan yang sama.</div>
            </div>
        </div>

        <?php if ($customer !== ''): ?>
        <div class="card content-card">
            <div class="card-header">Invoice Baru</div>
            <div class="card-body">
                <?php if (!$available): ?>
                    <div class="alert alert-info mb-0 small">Tidak ada transaksi milik <b><?= e($customer) ?></b> yang belum diinvoice.</div>
                <?php else: ?>
                <form method="post" id="formInvoice">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="action" value="simpan">
                    <input type="hidden" name="customer_name" value="<?= e($customer) ?>">
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Tanggal Invoice</label>
                            <input type="date" name="invoice_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Jatuh Tempo <small class="text-muted">(opsional)</small></label>
                            <input type="date" name="due_date" class="form-control form-control-sm">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Jenis Pelanggan</label>
                        <select name="customer_type" class="form-select form-select-sm">
                            <option value="umum">Umum</option>
                            <option value="fakultas">Fakultas/Unit</option>
                            <option value="mahasiswa">Mahasiswa</option>
                        </select>
                    </div>
                    <label class="form-label small fw-semibold">Transaksi yang Ditatagihkan</label>
                    <div class="border rounded p-2 mb-2" style="max-height:260px;overflow:auto">
                        <?php foreach ($available as $t): ?>
                            <div class="form-check small mb-1">
                                <input class="form-check-input trx-check" type="checkbox" name="transaction_ids[]" id="trx<?= (int) $t['id'] ?>" value="<?= (int) $t['id'] ?>" data-amount="<?= (float) $t['total_amount'] ?>" <?= in_array((int) $t['id'], $selectedIds, true) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="trx<?= (int) $t['id'] ?>">
                                    <?= e($t['transaction_no']) ?> · <?= tgl($t['transaction_date']) ?> · <b><?= rupiah($t['total_amount']) ?></b>
                                    <span class="badge bg-<?= payment_badge($t['payment_status']) ?>"><?= e(payment_label($t['payment_status'], $t['bank'])) ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="d-flex justify-content-between small mb-2">
                        <span class="text-muted"><span id="pilihCount">0</span> transaksi dipilih</span>
                        <span class="fw-bold">Total: <span id="pilihTotal">Rp 0</span></span>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Catatan <small class="text-muted">(opsional)</small></label>
                        <input name="notes" class="form-control form-control-sm" maxlength="255" placeholder="mis. Tagihan bulan November">
                    </div>
                    <button type="submit" class="btn w-100 text-white fw-bold" style="background:var(--qmas)"><i class="bi bi-check2-circle"></i> Buat Invoice</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php else: ?>
        <div class="card content-card"><div class="card-body text-muted small">Pilih pelanggan dulu untuk melihat transaksi yang bisa diinvoice.</div></div>
        <?php endif; ?>
    </div>

    <div class="col-lg-7">
        <div class="card content-card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>Daftar Invoice</span>
                <form method="get" class="d-flex gap-1 flex-wrap">
                    <?php if ($customer !== ''): ?><input type="hidden" name="customer" value="<?= e($customer) ?>"><?php endif; ?>
                    <input type="text" name="q" class="form-control form-control-sm" style="width:190px" placeholder="Cari pelanggan..." value="<?= e($q) ?>">
                    <button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i></button>
                    <?php if ($q !== '' || $dari !== '' || $sampai !== ''): ?><a href="<?= base_url('/modules/qmas/invoice.php') ?>" class="btn btn-sm btn-outline-secondary">Reset</a><?php endif; ?>
                </form>
            </div>
            <div class="card-body py-2 border-bottom">
                <form method="get" class="row g-2 align-items-end">
                    <?php if ($customer !== ''): ?><input type="hidden" name="customer" value="<?= e($customer) ?>"><?php endif; ?>
                    <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
                    <div class="col-auto"><label class="form-label small fw-semibold mb-1">Dari</label><input type="date" name="dari" class="form-control form-control-sm" value="<?= e($dari) ?>"></div>
                    <div class="col-auto"><label class="form-label small fw-semibold mb-1">Sampai</label><input type="date" name="sampai" class="form-control form-control-sm" value="<?= e($sampai) ?>"></div>
                    <div class="col-auto"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-funnel"></i> Filter</button></div>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 align-middle">
                    <thead class="table-light"><tr><th>No. Invoice</th><th>Tanggal</th><th>Pelanggan</th><th class="text-end">Total</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$list): ?><tr><td colspan="6" class="empty-state">Belum ada invoice.</td></tr><?php endif; ?>
                    <?php foreach ($list as $inv): ?>
                        <?php $lunas = ((int) $inv['jml_piutang']) === 0; ?>
                        <tr>
                            <td class="small fw-semibold"><?= e($inv['invoice_no']) ?></td>
                            <td class="small"><?= tgl($inv['invoice_date']) ?></td>
                            <td class="small"><?= e($inv['customer_name']) ?><div class="text-muted"><?= (int) $inv['jml_trx'] ?> transaksi</div></td>
                            <td class="text-end fw-semibold"><?= rupiah($inv['total_amount']) ?></td>
                            <td><span class="badge bg-<?= $lunas ? 'success' : 'warning' ?>"><?= $lunas ? 'Lunas' : 'Ada Piutang' ?></span></td>
                            <td class="text-nowrap">
                                <a href="<?= base_url('/modules/qmas/invoice.php?detail=' . $inv['id']) ?>" class="btn btn-sm btn-outline-primary py-0">Detail</a>
                                <a href="<?= base_url('/modules/qmas/invoice_cetak.php?id=' . $inv['id']) ?>" class="btn btn-sm btn-outline-info py-0">Cetak</a>
                                <button type="button" class="btn btn-sm btn-outline-danger py-0 btn-hapus"
                                    data-id="<?= $inv['id'] ?>" data-no="<?= e($inv['invoice_no']) ?>"
                                    data-customer="<?= e($inv['customer_name']) ?>" data-total="<?= e(rupiah($inv['total_amount'])) ?>"
                                    aria-label="Hapus invoice <?= e($inv['invoice_no']) ?>"><i class="bi bi-trash"></i> Hapus</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal hapus invoice -->
<div class="modal fade" id="hapusModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="hapus">
                <input type="hidden" name="id" id="hapusId">
                <div class="modal-header">
                    <h5 class="modal-title text-danger"><i class="bi bi-trash"></i> Hapus Invoice</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger py-2 small">Invoice akan dihapus permanen. Transaksi sumber bisa dibuatkan invoice lagi.</div>
                    <table class="table table-sm mb-3">
                        <tbody>
                            <tr><th class="w-25">No. Invoice</th><td id="hapusNo" class="fw-semibold"></td></tr>
                            <tr><th>Pelanggan</th><td id="hapusCustomer"></td></tr>
                            <tr><th>Total</th><td id="hapusTotal" class="fw-semibold"></td></tr>
                        </tbody>
                    </table>
                    <label class="form-label" for="confirmNo">Ketik nomor invoice <b id="hapusNoText" class="text-danger"></b> untuk konfirmasi</label>
                    <input type="text" id="confirmNo" name="confirm_no" class="form-control" autocomplete="off" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-sm btn-danger fw-bold" id="hapusSubmit" disabled><i class="bi bi-trash"></i> Hapus Permanen</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var checks = Array.prototype.slice.call(document.querySelectorAll('.trx-check'));
    function hitung() {
        var n = 0, total = 0;
        checks.forEach(function (c) {
            if (c.checked) { n++; total += parseFloat(c.dataset.amount || '0'); }
        });
        var countEl = document.getElementById('pilihCount');
        var totalEl = document.getElementById('pilihTotal');
        if (countEl) countEl.textContent = n;
        if (totalEl) totalEl.textContent = 'Rp ' + total.toLocaleString('id-ID');
    }
    checks.forEach(function (c) { c.addEventListener('change', hitung); });
    hitung();

    // Pencarian pelanggan: menyaring option dropdown tanpa mengubah alur form.
    var cariPelanggan = document.getElementById('customerSearch');
    var pilihPelanggan = document.getElementById('customer');
    var petunjukPelanggan = document.getElementById('customerHint');
    if (cariPelanggan && pilihPelanggan) {
        var opsiPelanggan = Array.prototype.slice.call(pilihPelanggan.options).slice(1);

        function saringPelanggan() {
            var kata = cariPelanggan.value.trim().toLowerCase();
            var cocok = [];
            opsiPelanggan.forEach(function (opt) {
                var sesuai = opt.textContent.toLowerCase().indexOf(kata) !== -1;
                opt.hidden = !sesuai;
                if (sesuai) cocok.push(opt);
            });
            if (petunjukPelanggan) {
                petunjukPelanggan.textContent = kata === ''
                    ? ''
                    : cocok.length + ' pelanggan cocok';
            }
            var terpilih = pilihPelanggan.selectedOptions[0];
            if (terpilih && terpilih.hidden) pilihPelanggan.value = '';
            return cocok;
        }

        cariPelanggan.addEventListener('input', saringPelanggan);
        cariPelanggan.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            var cocok = saringPelanggan();
            if (cocok.length === 1) {
                pilihPelanggan.value = cocok[0].value;
                if (pilihPelanggan.form.requestSubmit) pilihPelanggan.form.requestSubmit();
                else pilihPelanggan.form.submit();
            }
        });
    }

    if (typeof bootstrap !== 'undefined') {
        var hapusModal = new bootstrap.Modal(document.getElementById('hapusModal'));
        var confirmNo = document.getElementById('confirmNo');
        var hapusSubmit = document.getElementById('hapusSubmit');
        var hapusNoText = document.getElementById('hapusNoText');
        document.querySelectorAll('.btn-hapus').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.getElementById('hapusId').value = btn.dataset.id;
                document.getElementById('hapusNo').textContent = btn.dataset.no;
                document.getElementById('hapusCustomer').textContent = btn.dataset.customer;
                document.getElementById('hapusTotal').textContent = btn.dataset.total;
                hapusNoText.textContent = btn.dataset.no;
                confirmNo.value = '';
                hapusSubmit.disabled = true;
                hapusModal.show();
            });
        });
        confirmNo.addEventListener('input', function () {
            hapusSubmit.disabled = this.value.trim().toUpperCase() !== hapusNoText.textContent.trim().toUpperCase();
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
