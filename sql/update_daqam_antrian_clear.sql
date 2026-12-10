-- =========================================================
-- Antrian dilepas saat pesanan selesai dibayar.
-- queue_done_no menyimpan nomor lama untuk arsip,
-- queue_no/queue_date dikosongkan agar tidak muncul lagi di daftar antrian.
-- Aman dijalankan ulang.
-- =========================================================

SET @ada = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_orders'
      AND COLUMN_NAME = 'queue_done_no'
);
SET @sql_tambah = IF(@ada = 0,
    'ALTER TABLE `daqam_orders` ADD COLUMN `queue_done_no` INT NULL AFTER `queue_date`',
    'SELECT 1'
);
PREPARE stmt_qd FROM @sql_tambah;
EXECUTE stmt_qd;
DEALLOCATE PREPARE stmt_qd;

-- Bersihkan antrian pada pesanan lama yang sudah selesai (jika ada).
UPDATE `daqam_orders`
   SET `queue_done_no` = COALESCE(`queue_done_no`, `queue_no`),
       `queue_no` = NULL,
       `queue_date` = NULL
 WHERE `status` IN ('selesai','batal') AND `queue_no` IS NOT NULL;

-- Selesai.
