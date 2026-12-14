-- Migration 010: remember where a bank transfer's left-over credit went, so
-- "Undo match" on Bank Transactions can take it back off the right student.
-- Run via phpMyAdmin on the live server. MySQL 5.7 compatible, additive only, safe to re-run.

SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_transactions' AND COLUMN_NAME = 'credit_student_id') > 0,
  'SELECT ''bank_transactions.credit_student_id already exists'' AS note',
  'ALTER TABLE bank_transactions ADD COLUMN credit_student_id INT UNSIGNED NULL'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_transactions' AND COLUMN_NAME = 'credit_amount') > 0,
  'SELECT ''bank_transactions.credit_amount already exists'' AS note',
  'ALTER TABLE bank_transactions ADD COLUMN credit_amount DECIMAL(8,2) NOT NULL DEFAULT 0'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Bank transfer number lookups (search by the bank's unique transaction id)
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_transactions' AND INDEX_NAME = 'idx_bt_transaction_id') > 0,
  'SELECT ''idx_bt_transaction_id already exists'' AS note',
  'ALTER TABLE bank_transactions ADD INDEX idx_bt_transaction_id (transaction_id)'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
