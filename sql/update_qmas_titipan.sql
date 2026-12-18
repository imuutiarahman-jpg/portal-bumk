-- =========================================================
-- Migrasi: Fitur Titipan Qmas (barang Qmas dititipkan di Daqam Caffe)
-- Alur: titip (stok Qmas turun) -> lapor penjualan (omzet di menu Titipan)
--       -> setor hasil penjualan (tunai/transfer) sampai lunas.
-- Aman dijalankan berulang (CREATE TABLE IF NOT EXISTS).
-- =========================================================

-- Header titipan / batch
CREATE TABLE IF NOT EXISTS `qmas_consignments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `consignment_no` VARCHAR(40) NOT NULL UNIQUE,
    `consignment_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `party` VARCHAR(120) NOT NULL DEFAULT 'Daqam Caffe',
    `import_batch` VARCHAR(80) NULL,
    `notes` VARCHAR(255) NULL,
    `user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_consignment_date` (`consignment_date`),
    KEY `idx_consignment_batch` (`import_batch`),
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Barang yang dititipkan (harga & HPP di-snapshot saat titip)
CREATE TABLE IF NOT EXISTS `qmas_consignment_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `consignment_id` INT NOT NULL,
    `product_id` INT NOT NULL,
    `quantity` INT NOT NULL,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `sold_quantity` INT NOT NULL DEFAULT 0,
    KEY `idx_consignment_item` (`consignment_id`),
    FOREIGN KEY (`consignment_id`) REFERENCES `qmas_consignments`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`product_id`) REFERENCES `qmas_products`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lapor penjualan bertahap/parsial oleh Daqam (omzet & laba dihitung dari sini)
CREATE TABLE IF NOT EXISTS `qmas_consignment_sales` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `consignment_id` INT NOT NULL,
    `item_id` INT NOT NULL,
    `sale_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `quantity` INT NOT NULL,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_sale_consignment` (`consignment_id`),
    KEY `idx_sale_item` (`item_id`),
    FOREIGN KEY (`consignment_id`) REFERENCES `qmas_consignments`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`item_id`) REFERENCES `qmas_consignment_items`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Setoran hasil penjualan (bisa sebagian / beberapa kali)
CREATE TABLE IF NOT EXISTS `qmas_consignment_settlements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `settlement_no` VARCHAR(40) NOT NULL UNIQUE,
    `consignment_id` INT NOT NULL,
    `setor_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `method` ENUM('tunai','transfer') NOT NULL DEFAULT 'tunai',
    `bank` ENUM('BSI','MUAMALAT') NULL DEFAULT NULL,
    `notes` VARCHAR(255) NULL,
    `user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_settlement_consignment` (`consignment_id`),
    FOREIGN KEY (`consignment_id`) REFERENCES `qmas_consignments`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
