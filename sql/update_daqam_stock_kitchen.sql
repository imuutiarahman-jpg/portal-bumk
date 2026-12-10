-- =========================================================
-- Migrasi Stok Kitchen Daqam — opname Rabu 09/12/2026
-- Jalankan sekali pada database bumk_umgo.
-- Aman dijalankan ulang (idempoten): kolom/tabel dicek dulu,
-- data memakai INSERT ... ON DUPLICATE KEY UPDATE.
--
-- Konsep:
--   daqam_ingredients.kind = bahan | jadi | kemasan
--   daqam_ingredients.opname_date = tanggal hitung stok terakhir
--   daqam_stock_opnames = riwayat hitung stok per tanggal
--   Menu "jadi" memakai resep 1:1 (1 porsi = 1 pcs barang jadi)
--   Harga menu & min_stock/last_price = 0, diisi manual lewat UI.
-- =========================================================

-- 1. Kolom kind
SET @ada_kind = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_ingredients'
      AND COLUMN_NAME = 'kind'
);
SET @sql_kind = IF(@ada_kind = 0,
    'ALTER TABLE `daqam_ingredients` ADD COLUMN `kind` ENUM(''bahan'',''jadi'',''kemasan'') NOT NULL DEFAULT ''bahan'' AFTER `name`',
    'SELECT 1'
);
PREPARE stmt_kind FROM @sql_kind;
EXECUTE stmt_kind;
DEALLOCATE PREPARE stmt_kind;

-- 2. Kolom opname_date
SET @ada_tgl = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'daqam_ingredients'
      AND COLUMN_NAME = 'opname_date'
);
SET @sql_tgl = IF(@ada_tgl = 0,
    'ALTER TABLE `daqam_ingredients` ADD COLUMN `opname_date` DATE NULL AFTER `created_at`',
    'SELECT 1'
);
PREPARE stmt_tgl FROM @sql_tgl;
EXECUTE stmt_tgl;
DEALLOCATE PREPARE stmt_tgl;

-- 3. Tabel riwayat opname
CREATE TABLE IF NOT EXISTS `daqam_stock_opnames` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ingredient_id` INT NOT NULL,
    `count_date` DATE NOT NULL,
    `qty` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `user_id` INT NULL,
    `notes` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_daqam_opname` (`ingredient_id`, `count_date`),
    FOREIGN KEY (`ingredient_id`) REFERENCES `daqam_ingredients`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Update dua item yang sudah ada (Beras & Ayam)
UPDATE `daqam_ingredients`
   SET `stock` = 20, `kind` = 'bahan', `opname_date` = '2026-12-09'
 WHERE `id` = 5;

UPDATE `daqam_ingredients`
   SET `stock` = 0, `kind` = 'bahan', `opname_date` = '2026-12-09'
 WHERE `id` = 6;

-- 5. 12 item baru dari Stock Kitchen 09/12/2026
--    min_stock & last_price = 0 -> diisi manual melalui halaman Bahan Baku.
INSERT INTO `daqam_ingredients` (`id`,`name`,`kind`,`unit`,`stock`,`min_stock`,`last_price`,`opname_date`) VALUES
 (8,'Telur',            'bahan',  'butir',  30, 0, 0, '2026-12-09'),
 (9,'Minyak goreng',    'bahan',  'Liter',  24, 0, 0, '2026-12-09'),
(10,'Tepung terigu',    'bahan',  'kg',      5, 0, 0, '2026-12-09'),
(11,'Pisang raja',      'jadi',   'buah',   12, 0, 0, '2026-12-09'),
(12,'Goroho',           'jadi',   'buah',    0, 0, 0, '2026-12-09'),
(13,'French fries',     'jadi',   'pcs',     7, 0, 0, '2026-12-09'),
(14,'Mie goreng',       'jadi',   'pcs',    40, 0, 0, '2026-12-09'),
(15,'Mie kuah',         'jadi',   'pcs',   111, 0, 0, '2026-12-09'),
(16,'Omlet',            'jadi',   'pcs',    80, 0, 0, '2026-12-09'),
(17,'Box take away',    'kemasan','pcs',    50, 0, 0, '2026-12-09'),
(18,'Plastik nasi',     'kemasan','lembar',230, 0, 0, '2026-12-09'),
(19,'Mika kecil',       'kemasan','pcs',    19, 0, 0, '2026-12-09')
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`), `kind` = VALUES(`kind`), `unit` = VALUES(`unit`),
    `stock` = VALUES(`stock`), `opname_date` = VALUES(`opname_date`);

-- 6. Enam menu baru. Harga = 0 -> diisi manual lewat form Ubah Menu.
--    ON DUPLICATE KEY UPDATE id=id agar harga/status hasil edit manual tidak tertimpa.
INSERT INTO `daqam_menu` (`id`,`category_id`,`name`,`sku`,`price`,`status`,`icon`) VALUES
 (9,4,'Pisang raja','DQ-PR09',0,'tersedia','🍌'),
(10,4,'Goroho','DQ-GH10',0,'habis','🍠'),
(11,4,'French fries','DQ-FF11',0,'tersedia','🍟'),
(12,3,'Mie goreng','DQ-MG12',0,'tersedia','🍜'),
(13,3,'Mie kuah','DQ-MK13',0,'tersedia','🍲'),
(14,4,'Omlet','DQ-OM14',0,'tersedia','🍳')
ON DUPLICATE KEY UPDATE `id` = `id`;

-- 7. Menu yang bahannya habis ikut ditutup.
UPDATE `daqam_menu` SET `status` = 'habis' WHERE `id` IN (6, 10);

-- 8. Resep 1:1 untuk barang jadi (1 porsi = 1 pcs).
INSERT INTO `daqam_recipes` (`menu_id`,`ingredient_id`,`quantity`) VALUES
 (9,11,1), (10,12,1), (11,13,1), (12,14,1), (13,15,1), (14,16,1)
ON DUPLICATE KEY UPDATE `quantity` = VALUES(`quantity`);

-- 9. Riwayat opname 14 item pada tanggal 09/12/2026 (user kasir_daqam = id 5).
INSERT INTO `daqam_stock_opnames` (`ingredient_id`,`count_date`,`qty`,`user_id`,`notes`) VALUES
 (5,'2026-12-09', 20,5,'Opname Stock Kitchen 09/12/2026'),
 (6,'2026-12-09',  0,5,'Opname Stock Kitchen 09/12/2026'),
 (8,'2026-12-09', 30,5,'Opname Stock Kitchen 09/12/2026'),
 (9,'2026-12-09', 24,5,'Opname Stock Kitchen 09/12/2026'),
(10,'2026-12-09',  5,5,'Opname Stock Kitchen 09/12/2026'),
(11,'2026-12-09', 12,5,'Opname Stock Kitchen 09/12/2026'),
(12,'2026-12-09',  0,5,'Opname Stock Kitchen 09/12/2026'),
(13,'2026-12-09',  7,5,'Opname Stock Kitchen 09/12/2026'),
(14,'2026-12-09', 40,5,'Opname Stock Kitchen 09/12/2026'),
(15,'2026-12-09',111,5,'Opname Stock Kitchen 09/12/2026'),
(16,'2026-12-09', 80,5,'Opname Stock Kitchen 09/12/2026'),
(17,'2026-12-09', 50,5,'Opname Stock Kitchen 09/12/2026'),
(18,'2026-12-09',230,5,'Opname Stock Kitchen 09/12/2026'),
(19,'2026-12-09', 19,5,'Opname Stock Kitchen 09/12/2026')
ON DUPLICATE KEY UPDATE `qty` = VALUES(`qty`), `notes` = VALUES(`notes`);

-- Selesai. Cek dengan: SELECT id,name,kind,unit,stock,min_stock,opname_date FROM daqam_ingredients ORDER BY id;
