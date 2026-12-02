-- =========================================================
-- QMAS: status pembayaran "Sumbangan" (barang keluar non-penjualan)
-- =========================================================
USE `bumk_umgo`;

ALTER TABLE `qmas_transactions`
    MODIFY `payment_status` ENUM('tunai','transfer','piutang','sumbangan') NOT NULL DEFAULT 'tunai';

SHOW COLUMNS FROM `qmas_transactions` LIKE 'payment_status';
