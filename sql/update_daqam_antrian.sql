-- =========================================================
-- Migrasi Nomor Antrian & Status Pesanan — Daqam Caffe
--   status: menunggu -> diproses -> siap -> selesai
--   queue_no + queue_date (nomor antrian harian, unik per hari)
-- Aman dijalankan ulang (ddl dicek dulu).
-- =========================================================

-- 1. Perluas ENUM status (nilai lama tetap dipertahankan)
SET @sql_status = 'ALTER TABLE `daqam_orders` MODIFY COLUMN `status` ENUM(''menunggu'',''diproses'',''siap'',''selesai'',''batal'') NOT NULL DEFAULT ''selesai''';
PREPARE stmt_status FROM @sql_status;
EXECUTE stmt_status;
DEALLOCATE PREPARE stmt_status;

-- 2. Kolom nomor antrian harian
SET @ada_q = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_orders'
      AND COLUMN_NAME = 'queue_no'
);
SET @sql_q = IF(@ada_q = 0,
    'ALTER TABLE `daqam_orders`
       ADD COLUMN `queue_no` INT NULL AFTER `status`,
       ADD COLUMN `queue_date` DATE NULL AFTER `queue_no`,
       ADD UNIQUE KEY `uniq_daqam_queue` (`queue_date`, `queue_no`)',
    'SELECT 1'
);
PREPARE stmt_q FROM @sql_q;
EXECUTE stmt_q;
DEALLOCATE PREPARE stmt_q;

-- Selesai. Cek: SHOW COLUMNS FROM daqam_orders LIKE 'queue%';
