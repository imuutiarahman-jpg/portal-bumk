-- =========================================================
-- Migrasi Pesan Meja via QR — Daqam Caffe
--   - tabel daqam_tables (nomor meja + token QR)
--   - status pesanan 'menunggu' (belum dibayar) pada daqam_orders
--   - kolom paid_at untuk audit pembayaran
-- Aman dijalankan ulang (ddl dicek dulu, data ON DUPLICATE KEY).
-- =========================================================

CREATE TABLE IF NOT EXISTS `daqam_tables` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(10) NOT NULL UNIQUE,
    `token` VARCHAR(40) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Status: tambahkan 'menunggu' tanpa menghapus nilai lama.
SET @sql_status = 'ALTER TABLE `daqam_orders` MODIFY COLUMN `status` ENUM(''menunggu'',''selesai'',''batal'') NOT NULL DEFAULT ''selesai''';
PREPARE stmt_status FROM @sql_status;
EXECUTE stmt_status;
DEALLOCATE PREPARE stmt_status;

-- Kolom waktu pembayaran
SET @ada_paid = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_orders'
      AND COLUMN_NAME = 'paid_at'
);
SET @sql_paid = IF(@ada_paid = 0,
    'ALTER TABLE `daqam_orders` ADD COLUMN `paid_at` DATETIME NULL AFTER `created_at`',
    'SELECT 1'
);
PREPARE stmt_paid FROM @sql_paid;
EXECUTE stmt_paid;
DEALLOCATE PREPARE stmt_paid;

-- 10 meja contoh. Token dipakai di QR agar tamu tidak bisa menebak meja lain.
INSERT INTO `daqam_tables` (`code`,`token`) VALUES
 ('T01','dqm7K3pX9a'), ('T02','dqm2R8vL4s'), ('T03','dqm9T5nQ1w'),
 ('T04','dqm4B6hJ8c'), ('T05','dqm1M7dF3z'), ('T06','dqm6N2kP5y'),
 ('T07','dqm8C4sV7e'), ('T08','dqm3H9wA2r'), ('T09','dqm5L1jU6t'),
 ('T10','dqm0Q7xG4b')
ON DUPLICATE KEY UPDATE `code` = `code`;

-- Selesai. Cek: SELECT code, token FROM daqam_tables ORDER BY code;
