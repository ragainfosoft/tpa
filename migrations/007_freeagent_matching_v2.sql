-- Migration 007: FreeAgent matching engine v2
-- Run via phpMyAdmin on the live server (kkagucom_tpa_ims database).
--
-- MySQL 5.7 compatible. Additive only, safe to run more than once.
--
-- Upgrades bank-transfer reconciliation from fuzzy name-matching to the
-- student's existing permanent `student_ref` (e.g. TPA-2026-0001) as the
-- bank payment reference parents are told to use — far more reliable than
-- matching on name, which collides and typos easily.
--
-- Adds two things the fuzzy-name-only model couldn't do:
--   1. students.credit_balance — when a reference+amount match is
--      certain but the transferred amount exceeds the matched invoice's
--      remaining balance, the excess is banked here as an advance
--      instead of being left unmatched or guessed onto another invoice.
--      admin/cron/auto-invoices.php draws this down automatically when
--      it next generates an invoice for that student.
--   2. bank_payer_mappings — when staff manually confirm a match for a
--      transaction that carried no student_ref (e.g. a parent's name
--      only), they can save the description pattern so the same payer
--      auto-matches next time without needing a ref at all.

-- students.credit_balance — advance payment balance (overpayments)
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'credit_balance') > 0,
  'SELECT ''students.credit_balance already exists'' AS note',
  'ALTER TABLE students ADD COLUMN credit_balance DECIMAL(8,2) NOT NULL DEFAULT 0.00 COMMENT ''Advance payment balance from overpaid bank transfers, drawn down on the next auto-generated invoice'''));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Learned payer -> student mappings, confirmed by staff
CREATE TABLE IF NOT EXISTS `bank_payer_mappings` (
  `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `payer_pattern` VARCHAR(191) NOT NULL COMMENT 'Substring of the bank description staff confirmed identifies this student',
  `student_id`    INT UNSIGNED NOT NULL,
  `created_by`    INT UNSIGNED NULL,
  `hit_count`     INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at`  DATETIME NULL,
  UNIQUE KEY `uniq_payer_pattern` (`payer_pattern`),
  KEY `idx_student` (`student_id`),
  CONSTRAINT `bank_payer_student_fk` FOREIGN KEY (`student_id`) REFERENCES `students`(`id`) ON DELETE CASCADE,
  CONSTRAINT `bank_payer_created_by_fk` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
