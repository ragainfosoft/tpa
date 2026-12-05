-- Migration 008: Students/Fees UI cleanup — drop the fee-structures catalog
-- concept, let recurring schedules carry their own amount/frequency, and add
-- a 'spam' lead status.
-- Run via phpMyAdmin on the live server (kkagucom_tpa_ims database).
--
-- MySQL 5.7 compatible: ADD COLUMN guarded via information_schema +
-- PREPARE/EXECUTE. Additive only — fee_structures itself is left in place,
-- untouched, just no longer referenced by new schedules.
-- Re-running this file is safe.

-- student_payment_schedules.amount — direct negotiated fee amount
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_payment_schedules' AND COLUMN_NAME = 'amount') > 0,
  'SELECT ''student_payment_schedules.amount already exists'' AS note',
  'ALTER TABLE student_payment_schedules ADD COLUMN amount DECIMAL(8,2) NOT NULL DEFAULT 0'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_payment_schedules.frequency — direct frequency, same enum as fee_structures.frequency
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_payment_schedules' AND COLUMN_NAME = 'frequency') > 0,
  'SELECT ''student_payment_schedules.frequency already exists'' AS note',
  'ALTER TABLE student_payment_schedules ADD COLUMN frequency ENUM(''per_session'',''weekly'',''fortnightly'',''monthly'',''half_termly'',''termly'',''annual'',''custom'') NOT NULL DEFAULT ''monthly'''));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_payment_schedules.fee_structure_id — relax to nullable; new schedules
-- stop populating this, the fee_structures catalog itself is left untouched.
ALTER TABLE student_payment_schedules MODIFY COLUMN fee_structure_id INT UNSIGNED NULL;

-- Backfill amount/frequency for existing schedules still pointing at a
-- fee_structures row, so already-running plans keep working after the cutover.
UPDATE student_payment_schedules sps
  JOIN fee_structures fs ON fs.id = sps.fee_structure_id
  SET sps.amount = fs.amount, sps.frequency = fs.frequency
  WHERE sps.amount = 0;

-- leads.status — add 'spam'. MODIFY COLUMN is idempotent, safe to re-run.
ALTER TABLE leads MODIFY COLUMN status
  ENUM('new','contacted','follow_up','assessment_booked','enrolled','lost','spam')
  NOT NULL DEFAULT 'new';
