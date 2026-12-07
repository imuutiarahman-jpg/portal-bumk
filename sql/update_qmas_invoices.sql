-- =========================================================
-- QMAS: invoice / tagihan penjualan dari transaksi existing
-- Jalankan sekali pada database yang sudah ada.
-- Pastikan database tujuan sudah dipilih di phpMyAdmin sebelum import.
-- =========================================================

CREATE TABLE IF NOT EXISTS `qmas_invoices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `invoice_no` VARCHAR(40) NOT NULL UNIQUE,
    `invoice_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `due_date` DATE NULL,
    `customer_name` VARCHAR(120) NOT NULL,
    `customer_type` ENUM('fakultas','mahasiswa','umum') NOT NULL DEFAULT 'umum',
    `notes` VARCHAR(255) NULL,
    `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `qmas_invoice_transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `invoice_id` INT NOT NULL,
    `transaction_id` INT NULL,
    `transaction_no` VARCHAR(40) NOT NULL,
    `transaction_date` DATETIME NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `payment_status` VARCHAR(20) NOT NULL DEFAULT 'tunai',
    `bank` VARCHAR(20) NULL,
    UNIQUE KEY `uniq_invoice_transaction` (`transaction_id`),
    FOREIGN KEY (`invoice_id`) REFERENCES `qmas_invoices`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`transaction_id`) REFERENCES `qmas_transactions`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `qmas_invoice_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `invoice_id` INT NOT NULL,
    `source_no` VARCHAR(40) NULL,
    `product_name` VARCHAR(120) NOT NULL,
    `size` VARCHAR(30) NOT NULL DEFAULT '',
    `quantity` INT NOT NULL,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0,
    FOREIGN KEY (`invoice_id`) REFERENCES `qmas_invoices`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SHOW TABLES LIKE 'qmas_invoice%';
