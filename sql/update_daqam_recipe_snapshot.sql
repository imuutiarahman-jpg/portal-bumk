-- =========================================================
-- Snapshot resep pada item pesanan Daqam.
-- Resep disimpan (JSON) saat pelanggan memesan, lalu dipakai saat
-- kasir mengonfirmasi pembayaran agar perubahan resep di kemudian
-- hari tidak mengubah bahan yang dipotong. Aman dijalankan ulang.
-- =========================================================

SET @ada = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_order_items'
      AND COLUMN_NAME = 'recipe_snapshot'
);
SET @sql_tambah = IF(@ada = 0,
    'ALTER TABLE `daqam_order_items` ADD COLUMN `recipe_snapshot` TEXT NULL AFTER `notes`',
    'SELECT 1'
);
PREPARE stmt_snap FROM @sql_tambah;
EXECUTE stmt_snap;
DEALLOCATE PREPARE stmt_snap;

-- Selesai. Cek: SHOW COLUMNS FROM daqam_order_items LIKE 'recipe_snapshot';
