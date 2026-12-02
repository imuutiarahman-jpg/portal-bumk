-- =========================================================
-- QMAS: tukar barang non-galon (stok keluar/masuk, bukan penjualan)
-- =========================================================
USE `bumk_umgo`;

CREATE TABLE IF NOT EXISTS `qmas_stock_exchanges` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `exchange_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `product_out_id` INT NOT NULL,
    `qty_out` INT NOT NULL,
    `product_in_id` INT NULL,
    `qty_in` INT NOT NULL DEFAULT 0,
    `party` VARCHAR(120) NULL,
    `notes` VARCHAR(255) NULL,
    `user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`product_out_id`) REFERENCES `qmas_products`(`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`product_in_id`) REFERENCES `qmas_products`(`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SHOW TABLES LIKE 'qmas_stock_exchanges';
