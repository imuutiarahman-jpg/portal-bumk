<?php
/** Helper pesan-meja Daqam: antrean, status, ambil pesanan & bayar (potong stok aman). */

/** Nomor antrian harian berikutnya (unik per tanggal). */
function daqam_next_queue(PDO $pdo): array
{
    $date = date('Y-m-d');
    $next = 1;
    for ($i = 0; $i < 20; $i++) {
        $next = (int) $pdo->query(
            "SELECT COALESCE(MAX(queue_no),0)+1 FROM daqam_orders WHERE queue_date=" . $pdo->quote($date)
        )->fetchColumn();
        $cek = $pdo->prepare('SELECT COUNT(*) FROM daqam_orders WHERE queue_date=? AND queue_no=?');
        $cek->execute([$date, $next]);
        if ((int) $cek->fetchColumn() === 0) return [$date, $next];
    }
    return [$date, $next + $i + 1];
}

/** Kolom arsip nomor antrian sudah tersedia? */
function daqam_queue_done_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try { $ready = (bool) row("SHOW COLUMNS FROM daqam_orders LIKE 'queue_done_no'"); }
    catch (Throwable $e) { $ready = false; }
    return $ready;
}

/** Ubah status pesanan meja (hanya diproses / siap). */
function daqam_set_order_status(int $id, string $status): bool
{
    if ($id < 1 || !in_array($status, ['diproses', 'siap'], true)) return false;
    $cek = row("SELECT COUNT(*) n FROM daqam_orders WHERE id=? AND status IN ('menunggu','diproses','siap')", [$id]);
    if (!$cek || (int)$cek['n'] < 1) return false;
    return run('UPDATE daqam_orders SET status=? WHERE id=?', [$status, $id]);
}

/** Ringkasan meja yang sedang punya pesanan aktif (untuk daftar di kasir). */
function daqam_table_summary(): array
{
    try {
        $rows = all("SELECT o.table_no,
                            COUNT(*) n_order,
                            SUM(o.total_amount) total,
                            MIN(o.queue_no) q_min,
                            MAX(o.queue_no) q_max,
                            GROUP_CONCAT(DISTINCT o.status ORDER BY o.status) statuses
                     FROM daqam_orders o
                     WHERE o.status IN ('menunggu','diproses','siap')
                     GROUP BY o.table_no
                     ORDER BY MIN(o.queue_no), o.table_no");
    } catch (Throwable $e) { return []; }
    foreach ($rows as &$r) {
        $r['n_order'] = (int)$r['n_order'];
        $r['total'] = (float)$r['total'];
    }
    unset($r);
    return $rows;
}

/** Pesanan belum dibayar untuk satu nomor meja, lengkap dengan itemnya. */
function daqam_pending_orders(string $table): array
{
    $table = strtoupper(trim($table));
    if ($table === '') return [];
    try {
        $orders = all("SELECT o.*, t.code table_code
                       FROM daqam_orders o
                       LEFT JOIN daqam_tables t ON t.code=o.table_no
                       WHERE o.table_no=? AND o.status IN ('menunggu','diproses','siap')
                       ORDER BY o.queue_no, o.id", [$table]);
    } catch (Throwable $e) {
        try { $orders = all("SELECT * FROM daqam_orders WHERE table_no=? AND status IN ('menunggu','diproses','siap') ORDER BY queue_no, id", [$table]); }
        catch (Throwable $e2) { return []; }
    }
    foreach ($orders as &$o) {
        $o['items'] = all("SELECT i.quantity, i.unit_price, i.subtotal, i.notes, m.name menu_name
                           FROM daqam_order_items i JOIN daqam_menu m ON m.id=i.menu_id
                           WHERE i.order_id=? ORDER BY i.id", [$o['id']]);
    }
    unset($o);
    return $orders;
}

/**
 * Bayar beberapa pesanan meja sekaligus.
 * Stok dipotong hanya setelah pembayaran dikonfirmasi kasir.
 * Return: ['errors' => array, 'paid' => array]
 */
function daqam_pay_orders(array $orderIds, string $method, int $userId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn($v) => $v > 0)));
    $method = in_array($method, ['tunai', 'qris'], true) ? $method : 'tunai';
    if (!$ids) return ['errors' => ['Tidak ada pesanan yang dibayar.'], 'paid' => []];

    $place = implode(',', array_fill(0, count($ids), '?'));
    $orders = all("SELECT * FROM daqam_orders WHERE id IN ($place) AND status IN ('menunggu','diproses','siap') ORDER BY queue_no, id", $ids);
    if (!$orders) return ['errors' => ['Pesanan tidak ditemukan atau sudah dibayar.'], 'paid' => []];

    $paid = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Kumpulkan kebutuhan bahan dari semua item yang akan dibayar.
        $need = [];
        foreach ($orders as $o) {
            $items = all('SELECT menu_id, quantity FROM daqam_order_items WHERE order_id=?', [$o['id']]);
            foreach ($items as $it) {
                $recipes = all('SELECT ingredient_id, quantity FROM daqam_recipes WHERE menu_id=?', [$it['menu_id']]);
                foreach ($recipes as $rc) {
                    $gid = (int)$rc['ingredient_id'];
                    $qty = (float)$rc['quantity'] * (int)$it['quantity'];
                    if ($qty <= 0) continue;
                    $need[$gid] = ($need[$gid] ?? 0) + $qty;
                }
            }
        }

        // Kunci baris & cek stok sekali, lalu potong dengan syarat aman.
        foreach ($need as $gid => $qtyNeed) {
            $g = row('SELECT name, stock FROM daqam_ingredients WHERE id=? FOR UPDATE', [$gid]);
            if (!$g || (float)$g['stock'] < $qtyNeed) {
                throw new RuntimeException('Bahan ' . ($g['name'] ?? '#' . $gid) . ' tidak cukup. Tersedia ' . angka($g['stock'] ?? 0) . ', dibutuhkan ' . angka($qtyNeed) . '.');
            }
        }
        foreach ($need as $gid => $qtyNeed) {
            $stmt = $pdo->prepare('UPDATE daqam_ingredients SET stock = stock - ? WHERE id=? AND stock >= ?');
            $stmt->execute([$qtyNeed, $gid, $qtyNeed]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Stok berubah saat pembayaran. Silakan ulangi.');
            }
        }

        foreach ($orders as $o) {
            // Antrian dilepas: dipindah ke queue_done_no agar tidak muncul lagi
            // di daftar meja/antrian aktif, tapi nomor lama tetap bisa diarsipkan.
            if (daqam_queue_done_ready()) {
                run('UPDATE daqam_orders
                        SET status="selesai", payment_method=?, user_id=?, paid_at=NOW(),
                            queue_done_no=queue_no, queue_no=NULL, queue_date=NULL
                      WHERE id=?', [$method, $userId, $o['id']]);
            } else {
                run('UPDATE daqam_orders SET status="selesai", payment_method=?, user_id=?, paid_at=NOW() WHERE id=?',
                    [$method, $userId, $o['id']]);
            }
            $paid[] = $o;
            activity('daqam', 'Bayar pesanan meja ' . ($o['table_no'] ?: '-') . ' ' . $o['order_no'] . ' (' . rupiah($o['total_amount']) . ')');
        }

        $pdo->commit();
        return ['errors' => [], 'paid' => $paid];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['errors' => [$e->getMessage()], 'paid' => []];
    }
}
