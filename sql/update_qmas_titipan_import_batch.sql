-- =========================================================
-- Migrasi tambahan untuk database yang sudah punya tabel titipan:
-- menambah kolom import_batch (dipakai agar import ulang link Google
-- Sheets yang sama menimpa batch lama, tidak membuat dobel titipan).
-- Import bumk_umgo.sql terbaru / update_qmas_titipan.sql terbaru
-- sudah menyertakan kolom ini — tidak perlu menjalankan file ini.
-- =========================================================
ALTER TABLE `qmas_consignments`
    ADD COLUMN `import_batch` VARCHAR(80) NULL AFTER `party`,
    ADD KEY `idx_consignment_batch` (`import_batch`);
