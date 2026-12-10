<?php
require_once __DIR__ . '/../../config/app.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$no = trim((string)($_GET['no'] ?? ''));
$token = trim((string)($_GET['t'] ?? ''));

try {
    $o = row("SELECT o.status, o.queue_no, o.total_amount, o.order_date, t.code table_code
              FROM daqam_orders o JOIN daqam_tables t ON t.code=o.table_no
              WHERE o.order_no=? AND t.token=?", [$no, $token]);
    if (!$o) { echo json_encode(['ok' => false]); exit; }
    echo json_encode([
        'ok' => true,
        'status' => $o['status'],
        'queue_no' => (int)$o['queue_no'],
        'table' => $o['table_code'],
        'total' => (float)$o['total_amount'],
        'time' => tgl($o['order_date'], true),
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false]);
}
