-- Migration 009: Monthly fee reconciliation (replaces recurring invoices).
-- Run via phpMyAdmin on the live server (kkagucom_tpa_ims database).
--
-- Each student's expected fee for a month is stored as a row in `invoices`
-- (shown in the UI as a "monthly fee", never sent to parents). This adds the
-- month it belongs to, write-off support for accepted short payments, and a
-- link from payments to the bank transfer they came from (so one transfer can
-- be split across siblings / months).
--
-- MySQL 5.7 compatible, additive only, safe to re-run.

-- invoices.billing_month — first day of the month this fee is for
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'billing_month') > 0,
  'SELECT ''invoices.billing_month already exists'' AS note',
  'ALTER TABLE invoices ADD COLUMN billing_month DATE NULL COMMENT ''First day of the month this fee is for'''));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND INDEX_NAME = 'idx_billing_month_student') > 0,
  'SELECT ''idx_billing_month_student already exists'' AS note',
  'ALTER TABLE invoices ADD INDEX idx_billing_month_student (billing_month, student_id)'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- invoices.written_off — short-payment difference staff accepted and closed
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'written_off') > 0,
  'SELECT ''invoices.written_off already exists'' AS note',
  'ALTER TABLE invoices ADD COLUMN written_off DECIMAL(8,2) NOT NULL DEFAULT 0'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'writeoff_note') > 0,
  'SELECT ''invoices.writeoff_note already exists'' AS note',
  'ALTER TABLE invoices ADD COLUMN writeoff_note VARCHAR(255) NULL'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payments.bank_transaction_id — which bank transfer this payment came from
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'bank_transaction_id') > 0,
  'SELECT ''payments.bank_transaction_id already exists'' AS note',
  'ALTER TABLE payments ADD COLUMN bank_transaction_id INT UNSIGNED NULL, ADD INDEX idx_bank_transaction (bank_transaction_id)'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill: existing records belong to the month named in their label
-- ("December 2026"), else the month of their due date
UPDATE invoices SET billing_month = STR_TO_DATE(CONCAT('1 ', TRIM(period_label)), '%d %M %Y')
  WHERE billing_month IS NULL AND period_label REGEXP '^[A-Za-z]+ [0-9]{4}$';
UPDATE invoices SET billing_month = DATE_FORMAT(due_date, '%Y-%m-01') WHERE billing_month IS NULL;

-- Backfill: link payments already created from a bank match
UPDATE payments p JOIN bank_transactions bt ON bt.matched_payment_id = p.id
  SET p.bank_transaction_id = bt.id WHERE p.bank_transaction_id IS NULL;

-- Settings
INSERT IGNORE INTO settings (`key`, value, description) VALUES
  ('fee_due_day', '10', 'Monthly fee counts as on time if fully paid by this day of the following month'),
  ('auto_invoicing_enabled', '0', '1 = recurring auto-invoices cron creates invoices; 0 = monthly fees entered manually');

-- payments.method — add ATM / bank deposit, cheque and other (existing values kept; idempotent)
ALTER TABLE payments MODIFY COLUMN method ENUM('cash','bacs','card','gocardless','stripe','atm','cheque','other') NOT NULL;
