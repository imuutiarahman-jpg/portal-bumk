-- =========================================================
-- QMAS: setor tunai sebagian (nominal bisa dipecah per transaksi)
-- Jalankan sekali pada database yang sudah ada.
-- Pastikan database tujuan sudah dipilih di phpMyAdmin sebelum import.
-- =========================================================

CREATE TABLE IF NOT EXISTS `qmas_setor_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `batch_no` VARCHAR(40) NOT NULL,
    `transaction_id` INT NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `bank` ENUM('BSI','MUAMALAT') NOT NULL,
    `setor_date` DATETIME NOT NULL,
    `user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_setor_batch` (`batch_no`),
    KEY `idx_setor_transaction` (`transaction_id`),
    KEY `idx_setor_date` (`setor_date`),
    FOREIGN KEY (`transaction_id`) REFERENCES `qmas_transactions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SHOW TABLES LIKE 'qmas_setor_items';
