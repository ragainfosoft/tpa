-- Migration 005: FreeAgent bank-feed sync
-- Run via phpMyAdmin on the live server (kkagucom_tpa_ims database).
--
-- MySQL 5.7 compatible. Additive only, safe to run more than once.
--
-- Purpose: parents pay tuition fees by direct bank transfer. FreeAgent
-- (https://dev.freeagent.com) already reads the real bank feed via Open
-- Banking, so instead of relying on a parent's self-reported BACS claim
-- (see migration 001), the cron job in admin/cron/sync-freeagent-transactions.php
-- pulls the actual transactions and stages them here for staff to confirm
-- a match against an invoice on the Fees → Bank Transactions screen.

-- ── 1. Staging table for transactions pulled from FreeAgent ──────────
CREATE TABLE IF NOT EXISTS `bank_transactions` (
  `id`                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `freeagent_url`        VARCHAR(255) NOT NULL COMMENT 'FreeAgent bank_transaction resource URL — unique per transaction',
  `bank_account_url`     VARCHAR(255) NOT NULL,
  `transaction_id`       VARCHAR(100) NULL COMMENT 'FreeAgent "fit_id" — bank-assigned transaction id, when present',
  `dated_on`             DATE NOT NULL,
  `amount`               DECIMAL(10,2) NOT NULL COMMENT 'Positive = money in. Money-out transactions are ignored at import time.',
  `description`          VARCHAR(500) NULL,
  `unexplained_amount`   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status`               ENUM('unmatched','matched','ignored') NOT NULL DEFAULT 'unmatched',
  `suggested_invoice_id` INT UNSIGNED NULL COMMENT 'Best-guess match for staff to confirm — not yet acted on',
  `match_confidence`     VARCHAR(20) NULL COMMENT 'reference | amount_name | amount_only',
  `matched_invoice_id`   INT UNSIGNED NULL,
  `matched_payment_id`   INT UNSIGNED NULL COMMENT 'The payments row created once staff confirm the match',
  `matched_by`           INT UNSIGNED NULL,
  `matched_at`           DATETIME NULL,
  `raw_json`             LONGTEXT NULL COMMENT 'Full FreeAgent response for this transaction, for troubleshooting',
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_freeagent_url` (`freeagent_url`),
  KEY `idx_status` (`status`),
  KEY `idx_dated_on` (`dated_on`),
  CONSTRAINT `bank_tx_suggested_invoice_fk` FOREIGN KEY (`suggested_invoice_id`) REFERENCES `invoices`(`id`) ON DELETE SET NULL,
  CONSTRAINT `bank_tx_matched_invoice_fk`   FOREIGN KEY (`matched_invoice_id`)   REFERENCES `invoices`(`id`) ON DELETE SET NULL,
  CONSTRAINT `bank_tx_matched_payment_fk`   FOREIGN KEY (`matched_payment_id`)   REFERENCES `payments`(`id`)  ON DELETE SET NULL,
  CONSTRAINT `bank_tx_matched_by_fk`        FOREIGN KEY (`matched_by`)            REFERENCES `users`(`id`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 2. Settings rows (OAuth app credentials + connection state) ──────
-- value is deliberately left blank on first install and never overwritten
-- by re-running this file — only description is refreshed.
INSERT INTO `settings` (`key`, `value`, `description`) VALUES
  ('freeagent_client_id',      '',          'FreeAgent OAuth: app Client ID from dev.freeagent.com'),
  ('freeagent_client_secret',  '',          'FreeAgent OAuth: app Client Secret from dev.freeagent.com'),
  ('freeagent_environment',    'production','FreeAgent OAuth: "production" or "sandbox"'),
  ('freeagent_access_token',   '',          'FreeAgent OAuth: current access token (auto-refreshed, do not edit by hand)'),
  ('freeagent_refresh_token',  '',          'FreeAgent OAuth: current refresh token (auto-refreshed, do not edit by hand)'),
  ('freeagent_token_expires_at','',         'FreeAgent OAuth: unix timestamp the access token expires at'),
  ('freeagent_bank_account_url','',         'FreeAgent: the bank account URL to sync transactions from'),
  ('freeagent_last_synced_at', '',          'FreeAgent: ISO timestamp of the last successful sync, used as updated_since on the next run')
ON DUPLICATE KEY UPDATE `description` = VALUES(`description`);
