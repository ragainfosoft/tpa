-- Migration 006: FreeAgent bank balance tracking
-- Run via phpMyAdmin on the live server (kkagucom_tpa_ims database).
--
-- Additive only, safe to run more than once. Adds the two settings rows
-- admin/cron/sync-freeagent-transactions.php writes to on every run
-- (incremental or --deep) so the current balance can be shown in the
-- admin UI instead of only being fetched transiently.

INSERT INTO `settings` (`key`, `value`, `description`) VALUES
  ('freeagent_bank_balance',       '', 'FreeAgent: current balance of the synced bank account, refreshed on every sync run'),
  ('freeagent_balance_updated_at', '', 'FreeAgent: ISO timestamp the balance above was last refreshed')
ON DUPLICATE KEY UPDATE `description` = VALUES(`description`);
