-- =========================================================
-- Migrasi Input Resep Lengkap — Daqam Caffe
-- Menambah kolom rentang, catatan, dan teks asli pada daqam_recipes.
-- Aman dijalankan ulang (kolom dicek dulu).
-- =========================================================

SET @ada_kolom = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_recipes'
      AND COLUMN_NAME = 'min_qty'
);
SET @sql_tambah = IF(@ada_kolom = 0,
    'ALTER TABLE `daqam_recipes`
       ADD COLUMN `min_qty` DECIMAL(10,2) NULL AFTER `quantity`,
       ADD COLUMN `max_qty` DECIMAL(10,2) NULL AFTER `min_qty`,
       ADD COLUMN `note` VARCHAR(255) NULL AFTER `max_qty`,
       ADD COLUMN `raw_text` VARCHAR(500) NULL AFTER `note`',
    'SELECT 1'
);
PREPARE stmt_resep FROM @sql_tambah;
EXECUTE stmt_resep;
DEALLOCATE PREPARE stmt_resep;

-- Selesai. Cek: SHOW COLUMNS FROM daqam_recipes;
