<?php
require_once __DIR__ . '/../../config/app.php';
require_login();
require_unit('daqam');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $orders = all("SELECT o.id, o.order_no, o.table_no, o.queue_no, o.status, o.total_amount, o.order_date
                   FROM daqam_orders o
                   WHERE o.status IN ('menunggu','diproses','siap')
                   ORDER BY o.queue_no, o.id LIMIT 50");
    foreach ($orders as &$o) {
        $o['queue_no'] = (int)$o['queue_no'];
        $o['total_amount'] = (float)$o['total_amount'];
        $o['time'] = tgl($o['order_date'], true);
        unset($o['order_date']);
    }
    unset($o);
    echo json_encode(['ok' => true, 'orders' => $orders]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'orders' => []]);
}
