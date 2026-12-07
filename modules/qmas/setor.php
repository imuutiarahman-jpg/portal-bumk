<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('qmas');

$title = 'Setor Tunai ke Bank – Qmas';
$activeUnit = 'qmas';
$errors = [];

$setorTableOk = (bool) row("SHOW TABLES LIKE 'qmas_setor_items'");
if (!$setorTableOk) {
    $errors[] = 'Tabel qmas_setor_items belum tersedia. Jalankan sql/update_qmas_setor_sebagian.sql terlebih dahulu.';
}

$mode   = $_GET['mode'] ?? ($_POST['mode'] ?? 'semua');
if (!in_array($mode, ['semua', 'rentang'], true)) $mode = 'semua';
$dari   = $_GET['dari'] ?? ($_POST['dari'] ?? '');
$sampai = $_GET['sampai'] ?? ($_POST['sampai'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari))   $dari = '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) $sampai = '';

$conditions = ['payment_status="tunai"'];
$params = [];
if ($mode === 'rentang') {
    if ($dari !== '' && $sampai !== '') {
        $conditions[] = 'DATE(transaction_date) BETWEEN ? AND ?';
        $params[] = $dari; $params[] = $sampai;
    } elseif ($dari !== '') {
        $conditions[] = 'DATE(transaction_date) >= ?';
        $params[] = $dari;
    } elseif ($sampai !== '') {
        $conditions[] = 'DATE(transaction_date) <= ?';
        $params[] = $sampai;
    }
}
$where = implode(' AND ', $conditions);

// Total setoran per transaksi (bisa lebih dari satu batch).
$setorByTrx = []; $setorBankByTrx = []; $setorDateByTrx = [];
if ($setorTableOk) {
    foreach (all('SELECT transaction_id, SUM(amount) total, MAX(setor_date) terakhir FROM qmas_setor_items GROUP BY transaction_id') as $s) {
        $setorByTrx[(int) $s['transaction_id']] = (float) $s['total'];
        $setorDateByTrx[(int) $s['transaction_id']] = $s['terakhir'];
    }
    foreach (all('SELECT transaction_id, bank, SUM(amount) total FROM qmas_setor_items GROUP BY transaction_id, bank') as $s) {
        $setorBankByTrx[(int) $s['transaction_id']][$s['bank']] = (float) $s['total'];
    }
}

// Transaksi tunai yang masih punya sisa (terlama dulu / FIFO).
$eligible = []; $totalSisa = 0;
foreach (all('SELECT * FROM qmas_transactions WHERE ' . $where . ' ORDER BY transaction_date ASC, id ASC', $params) as $t) {
    $sudah = $setorByTrx[(int) $t['id']] ?? 0;
    $sisa = max(0, (float) $t['total_amount'] - $sudah);
    if ($sisa <= 0.009) continue;
    $eligible[] = ['id' => (int) $t['id'], 'no' => $t['transaction_no'], 'total' => (float) $t['total_amount'], 'sudah' => $sudah, 'sisa' => $sisa];
    $totalSisa += $sisa;
}
$jumlah = count($eligible);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? 'setor';

    if ($action === 'batal') {
        $batch = clean($_POST['batch_no'] ?? '');
        $typed = strtoupper(clean($_POST['confirm_no'] ?? ''));
        $items = ($batch !== '' && $setorTableOk)
            ? all('SELECT * FROM qmas_setor_items WHERE batch_no=?', [$batch])
            : [];
        if (!$items) {
            $errors[] = 'Batch setoran tidak ditemukan.';
        } elseif ($typed !== strtoupper($batch)) {
            $errors[] = 'Nomor batch yang diketik tidak sesuai. Pembatalan dibatalkan.';
        } else {
            $ids = [];
            foreach ($items as $it) $ids[(int) $it['transaction_id']] = true;
            $pdo = db();
            $pdo->beginTransaction();
            try {
                run('DELETE FROM qmas_setor_items WHERE batch_no=?', [$batch]);
                foreach (array_keys($ids) as $tid) {
                    $trx = row('SELECT * FROM qmas_transactions WHERE id=?', [$tid]);
                    if (!$trx) continue;
                    $sudah = (float) val('SELECT COALESCE(SUM(amount),0) FROM qmas_setor_items WHERE transaction_id=?', [$tid]);
                    if ($sudah >= (float) $trx['total_amount'] - 0.009) {
                        $last = row('SELECT bank, setor_date FROM qmas_setor_items WHERE transaction_id=? ORDER BY setor_date DESC, id DESC LIMIT 1', [$tid]);
                        run('UPDATE qmas_transactions SET payment_status="transfer", bank=?, setor_date=? WHERE id=?',
                            [$last['bank'] ?? null, $last['setor_date'] ?? null, $tid]);
                    } else {
                        // Termasuk kondisi tidak ada setoran lagi → kembali ke Tunai.
                        run('UPDATE qmas_transactions SET payment_status="tunai", bank=NULL, setor_date=NULL WHERE id=?', [$tid]);
                    }
                }
                $pdo->commit();
                $totalBatch = 0;
                foreach ($items as $it) $totalBatch += (float) $it['amount'];
                activity('qmas', 'Batalkan setoran ' . $batch . ' (' . rupiah($totalBatch) . ')');
                flash_set('success', 'Setoran ' . $batch . ' (' . rupiah($totalBatch) . ') dibatalkan. Status transaksi sudah dihitung ulang.');
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal membatalkan setoran: ' . $e->getMessage();
            }
        }
    } else {
        $bank = payment_bank('transfer', $_POST['bank'] ?? null);
        $tanggalSetor = trim((string) ($_POST['tanggal_setor'] ?? ''));
        $nominalRaw = trim((string) ($_POST['nominal'] ?? ''));
        $nominal = parse_nominal($nominalRaw);
        if (!$setorTableOk) $errors[] = 'Tabel setoran belum tersedia; jalankan migrasi terlebih dahulu.';
        if ($bank === null) $errors[] = 'Bank tujuan wajib dipilih (BSI / Muamalat).';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalSetor)) $errors[] = 'Tanggal setor tidak valid.';
        if ($nominal === null) $errors[] = 'Nominal setor tidak valid. Contoh penulisan: 1000000, 1.000.000, atau 1jt.';
        if ($nominal !== null && $nominal > $totalSisa + 0.009) $errors[] = 'Nominal setor melebihi sisa tunai (' . rupiah($totalSisa) . ').';
        if ($nominal !== null && $nominal < 1000 && $totalSisa >= 1000 && empty($_POST['nominal_kecil_ok'])) {
            $errors[] = 'Nominal ' . rupiah($nominal) . ' terbilang kecil dibanding sisa tunai ' . rupiah($totalSisa)
                . '. Jika maksud Anda jutaan rupiah, tulis misalnya 1.000.000 atau 1jt. '
                . 'Centang konfirmasi bila nominal ' . rupiah($nominal) . ' memang benar.';
        }
        if ($jumlah < 1) $errors[] = 'Tidak ada sisa transaksi tunai pada jangkauan ini.';

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $batch = transaction_no('ST', 'qmas_setor_items', 'batch_no');
                $setorAt = $tanggalSetor . ' ' . date('H:i:s');
                $sisaNominal = $nominal;
                $full = 0; $partial = 0;
                foreach ($eligible as $e) {
                    if ($sisaNominal <= 0.009) break;
                    $ambil = min($e['sisa'], $sisaNominal);
                    if ($ambil <= 0.009) continue;
                    run('INSERT INTO qmas_setor_items (batch_no,transaction_id,amount,bank,setor_date,user_id,created_at) VALUES (?,?,?,?,?,?,NOW())',
                        [$batch, $e['id'], $ambil, $bank, $setorAt, current_user()['id']]);
                    if ($ambil >= $e['sisa'] - 0.009) {
                        run('UPDATE qmas_transactions SET payment_status="transfer", bank=?, setor_date=? WHERE id=?',
                            [$bank, $setorAt, $e['id']]);
                        $full++;
                    } else {
                        $partial++;
                    }
                    $sisaNominal -= $ambil;
                }
                $pdo->commit();
                activity('qmas', 'Setor ' . rupiah($nominal) . ' ke ' . $bank . ' tanggal ' . $tanggalSetor
                    . ' (' . $batch . ') · ' . $full . ' transaksi penuh, ' . $partial . ' sebagian');
                flash_set('success', 'Setoran ' . rupiah($nominal) . ' berhasil (' . $batch . '). '
                    . $full . ' transaksi lunas disetor' . ($partial ? ', ' . $partial . ' transaksi disetor sebagian' : '') . '.');
                redirect('/modules/qmas/setor.php');
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Gagal menyimpan setoran: ' . $e->getMessage();
            }
        }
    }
}

$batches = $setorTableOk
    ? all('SELECT s.batch_no, s.bank, s.setor_date, COUNT(*) items, COUNT(DISTINCT s.transaction_id) trx,
                  SUM(s.amount) total, u.full_name user_name
             FROM qmas_setor_items s LEFT JOIN users u ON u.id = s.user_id
             GROUP BY s.batch_no, s.bank, s.setor_date, u.full_name
             ORDER BY s.setor_date DESC, s.batch_no DESC LIMIT 20')
    : [];

require_once __DIR__ . '/../../includes/header.php';
?>
<!-- qmas-setor-v3-sebagian -->
<div class="page-head">
    <div>
        <div class="section-eyebrow">Unit Usaha · Qmas</div>
        <h1 class="section-title mb-1"><i class="bi bi-bank" style="color:var(--qmas)"></i> Setor Tunai ke Bank</h1>
        <div class="page-sub">Setor penuh atau sebagian — sisa tunai tetap tampil di laporan keuangan</div>
    </div>
    <a href="<?= base_url('/modules/qmas/transaksi.php') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Kembali ke Transaksi</a>
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card content-card mb-3">
            <div class="card-header">Pilih Transaksi Tunai</div>
            <div class="card-body">
                <form method="get" class="row g-2 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold mb-1">Jangkauan</label>
                        <select name="mode" class="form-select form-select-sm">
                            <option value="semua" <?= $mode === 'semua' ? 'selected' : '' ?>>Semua transaksi tunai</option>
                            <option value="rentang" <?= $mode === 'rentang' ? 'selected' : '' ?>>Berdasarkan tanggal transaksi</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Dari</label>
                        <input type="date" name="dari" class="form-control form-control-sm" value="<?= e($dari) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Sampai</label>
                        <input type="date" name="sampai" class="form-control form-control-sm" value="<?= e($sampai) ?>">
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel"></i> Tampilkan</button>
                    </div>
                </form>
                <div class="form-text small mt-2">Pilih <b>Berdasarkan tanggal transaksi</b> lalu isi Dari/Sampai kalau hanya mau menyetor tunai pada periode tertentu.</div>
            </div>
        </div>

        <div class="card content-card">
            <div class="card-header">Setor ke Bank</div>
            <div class="card-body">
                <div class="alert alert-light py-2 small mb-3">
                    Ditemukan <b><?= angka($jumlah) ?> transaksi</b> dengan <b>sisa tunai <?= rupiah($totalSisa) ?></b><?= $mode === 'rentang' ? ' pada jangkauan yang dipilih' : '' ?>.
                </div>
                <?php if ($jumlah < 1): ?>
                    <div class="alert alert-info mb-0">Tidak ada sisa uang tunai pada jangkauan ini.</div>
                <?php else: ?>
                <form method="post">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="action" value="setor">
                    <input type="hidden" name="mode" value="<?= e($mode) ?>">
                    <input type="hidden" name="dari" value="<?= e($dari) ?>">
                    <input type="hidden" name="sampai" value="<?= e($sampai) ?>">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="nominal">Nominal yang Disetor</label>
                            <input type="text" name="nominal" id="nominal" class="form-control" inputmode="numeric"
                                   data-maks="<?= e(number_format($totalSisa, 0, '.', '')) ?>"
                                   value="<?= e(angka($totalSisa)) ?>" required
                                   placeholder="mis. 1000000, 1.000.000, atau 1jt">
                            <div class="form-text small">Nominal terbaca: <b id="nominalPreview" class="text-success"><?= rupiah($totalSisa) ?></b>. Maksimal <?= rupiah($totalSisa) ?>. Boleh ditulis <code>1000000</code>, <code>1.000.000</code>, atau <code>1jt</code>. Transaksi terlama dipotong lebih dulu.</div>
                            <div class="form-check mt-2" id="nominalKecilWrap" style="display:none">
                                <input class="form-check-input" type="checkbox" name="nominal_kecil_ok" id="nominalKecilOk" value="1">
                                <label class="form-check-label small text-danger" for="nominalKecilOk">
                                    Nominal kurang dari Rp 1.000. Centang jika angka ini memang benar.
                                </label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="bank">Bank Tujuan</label>
                            <select name="bank" id="bank" class="form-select" required>
                                <option value="">-- Pilih Bank --</option>
                                <option value="BSI">BSI (Bank Syariah Indonesia)</option>
                                <option value="MUAMALAT">Muamalat</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="tanggal_setor">Tanggal Setor</label>
                            <input type="date" name="tanggal_setor" id="tanggal_setor" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>
                    <div class="form-text small my-3">Tanggal Setor adalah tanggal uang masuk ke bank dan tampil di laporan. Nominal yang tidak cukup untuk satu transaksi membuat transaksi itu tetap Tunai sebagian.</div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn text-white fw-bold" style="background:var(--qmas)"><i class="bi bi-check2-circle"></i> Setor Sekarang</button>
                        <a href="<?= base_url('/modules/qmas/transaksi.php') ?>" class="btn btn-outline-secondary">Batal</a>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="card content-card mt-3">
            <div class="card-header">Riwayat Setoran</div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead class="table-light"><tr><th>No. Batch</th><th>Tanggal</th><th>Bank</th><th class="text-end">Nominal</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$batches): ?><tr><td colspan="5" class="empty-state">Belum ada setoran.</td></tr><?php endif; ?>
                    <?php foreach ($batches as $b): ?>
                        <tr>
                            <td class="small fw-semibold"><?= e($b['batch_no']) ?><div class="text-muted small"><?= (int) $b['trx'] ?> transaksi · <?= e($b['user_name'] ?? '-') ?></div></td>
                            <td class="small"><?= tgl($b['setor_date'], true) ?></td>
                            <td class="small"><?= e($b['bank']) ?></td>
                            <td class="text-end fw-semibold"><?= rupiah($b['total']) ?></td>
                            <td class="text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-danger py-0 btn-batal"
                                    data-batch="<?= e($b['batch_no']) ?>"
                                    data-total="<?= e(rupiah($b['total'])) ?>"
                                    aria-label="Batalkan setoran <?= e($b['batch_no']) ?>"><i class="bi bi-arrow-counterclockwise"></i> Batalkan</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card content-card">
            <div class="card-header">Penjelasan</div>
            <div class="card-body small">
                <p>Masukkan nominal uang yang benar-benar disetor ke bank. Sistem memotong transaksi <b>Tunai terlama dulu</b> sampai nominal terpenuhi.</p>
                <p>Transaksi yang terpenuh berubah menjadi <b>Transfer</b>; transaksi yang hanya sebagian <b>tetap Tunai</b> dengan sisa mengikuti laporan keuangan.</p>
                <p>Sisa tunai bisa disetor lagi kemudian. Setiap setoran diberi nomor batch dan bisa dibatalkan dari riwayat di atas.</p>
                <p class="mb-0">Transaksi Transfer &amp; Piutang tidak diubah oleh proses ini.</p>
            </div>
        </div>
    </div>
</div>

<!-- Modal batal setoran -->
<div class="modal fade" id="batalModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="batal">
                <input type="hidden" name="batch_no" id="batalBatch">
                <div class="modal-header">
                    <h5 class="modal-title text-danger"><i class="bi bi-arrow-counterclockwise"></i> Batalkan Setoran</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning py-2 small">Setoran <b id="batalNo"></b> sebesar <b id="batalTotal"></b> akan dihapus. Status transaksi yang terdampak dihitung ulang otomatis.</div>
                    <label class="form-label" for="confirmNo">Ketik nomor batch <b id="batalNoText" class="text-danger"></b> untuk konfirmasi</label>
                    <input type="text" id="confirmNo" name="confirm_no" class="form-control" autocomplete="off" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-sm btn-danger fw-bold" id="batalSubmit" disabled><i class="bi bi-arrow-counterclockwise"></i> Batalkan Setoran</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var inputNominal = document.getElementById('nominal');
    if (inputNominal) {
        var nominalPreview = document.getElementById('nominalPreview');
        var nominalKecilWrap = document.getElementById('nominalKecilWrap');
        var nominalKecilOk = document.getElementById('nominalKecilOk');
        var maksNominal = parseFloat(inputNominal.dataset.maks || '0');

        function parseNominal(raw) {
            var s = String(raw).toLowerCase().trim().replace(/rp\.?/g, '').replace(/[\s\u00A0]/g, '');
            if (!s) return NaN;
            var mult = 1;
            var m = s.match(/^(.+?)(jt|juta)$/);
            if (m) {
                s = m[1].replace(',', '.');
                mult = 1000000;
            } else {
                s = s.replace(/\./g, '');
                s = /^\d+,\d{1,2}$/.test(s) ? s.replace(',', '.') : s.replace(/,/g, '');
            }
            if (!/^\d+(\.\d+)?$/.test(s)) return NaN;
            return parseFloat(s) * mult;
        }
        function formatRupiah(n) {
            return 'Rp ' + new Intl.NumberFormat('id-ID').format(n);
        }

        inputNominal.addEventListener('input', function () {
            var nom = parseNominal(this.value);
            var valid = isFinite(nom) && nom > 0;
            if (!valid) this.setCustomValidity('Nominal tidak valid. Contoh: 1000000, 1.000.000, atau 1jt.');
            else if (maksNominal > 0 && nom > maksNominal + 0.009) this.setCustomValidity('Nominal melebihi sisa tunai.');
            else this.setCustomValidity('');

            if (nominalPreview) nominalPreview.textContent = valid ? formatRupiah(nom) : 'Rp 0';
            var perluKonfirmasi = valid && nom < 1000 && maksNominal >= 1000;
            if (nominalKecilWrap) nominalKecilWrap.style.display = perluKonfirmasi ? '' : 'none';
            if (!perluKonfirmasi && nominalKecilOk) nominalKecilOk.checked = false;
        });
    }

    if (typeof bootstrap !== 'undefined') {
        var batalModal = new bootstrap.Modal(document.getElementById('batalModal'));
        var confirmNo = document.getElementById('confirmNo');
        var batalSubmit = document.getElementById('batalSubmit');
        var batalNoText = document.getElementById('batalNoText');
        document.querySelectorAll('.btn-batal').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.getElementById('batalBatch').value = btn.dataset.batch;
                document.getElementById('batalNo').textContent = btn.dataset.batch;
                document.getElementById('batalTotal').textContent = btn.dataset.total;
                batalNoText.textContent = btn.dataset.batch;
                confirmNo.value = '';
                batalSubmit.disabled = true;
                batalModal.show();
            });
        });
        confirmNo.addEventListener('input', function () {
            batalSubmit.disabled = this.value.trim().toUpperCase() !== batalNoText.textContent.trim().toUpperCase();
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
