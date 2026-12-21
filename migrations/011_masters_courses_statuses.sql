-- Migration 011: central masters — courses (programmes), lead statuses, lead
-- sources — and a course on each student.
-- Run via phpMyAdmin on the live server. MySQL 5.7 compatible, safe to re-run.
-- Only adds tables/columns; the one MODIFY widens leads.status from a fixed
-- ENUM to VARCHAR so new statuses can be added from the master (existing
-- values are kept exactly as they are).

-- ── Courses master (already exists on databases that ran schema v5) ──
CREATE TABLE IF NOT EXISTS `programmes` (
  `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name`        VARCHAR(150) NOT NULL,
  `short_code`  VARCHAR(30)  NOT NULL DEFAULT '',
  `year_range`  VARCHAR(50)  NULL,
  `sort_order`  INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `programmes` (`name`,`short_code`,`year_range`,`sort_order`)
SELECT * FROM (
  SELECT '11 Plus Preparation' AS n, '11plus' AS c, 'Year 3–6' AS y, 1 AS s UNION ALL
  SELECT 'SATs (Year 2)', 'sats_y2', 'Year 2', 2 UNION ALL
  SELECT 'SATs (Year 6)', 'sats_y6', 'Year 6', 3 UNION ALL
  SELECT 'Key Stage 1 (Year 1–2)', 'ks1', 'Year 1–2', 4 UNION ALL
  SELECT 'Key Stage 2 (Year 3–6)', 'ks2', 'Year 3–6', 5 UNION ALL
  SELECT 'Key Stage 3 (Year 7–9)', 'ks3', 'Year 7–9', 6 UNION ALL
  SELECT 'GCSE (Year 10–11)', 'gcse', 'Year 10–11', 7 UNION ALL
  SELECT 'A-Level (Year 12–13)', 'alevel', 'Year 12–13', 8 UNION ALL
  SELECT 'Adult Learning', 'adult', 'Adult', 9 UNION ALL
  SELECT 'Summer Camp', 'summer_camp', 'Ages 5–14', 10 UNION ALL
  SELECT 'Easter Camp', 'easter_camp', 'Ages 5–14', 11 UNION ALL
  SELECT 'Not Sure', 'not_sure', NULL, 99
) seed WHERE NOT EXISTS (SELECT 1 FROM `programmes`);

-- ── Lead sources master ──
CREATE TABLE IF NOT EXISTS `lead_sources` (
  `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `name`       VARCHAR(100) NOT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `lead_sources` (`name`,`sort_order`)
SELECT * FROM (
  SELECT 'Google Search' AS n, 1 AS s UNION ALL SELECT 'Word of Mouth', 2 UNION ALL SELECT 'Social Media', 3 UNION ALL
  SELECT 'Facebook Ad', 4 UNION ALL SELECT 'Instagram Ad', 5 UNION ALL SELECT 'Flyer / Leaflet', 6 UNION ALL
  SELECT 'Website', 7 UNION ALL SELECT 'Referral', 8 UNION ALL SELECT 'Other', 9
) seed WHERE NOT EXISTS (SELECT 1 FROM `lead_sources`);

-- ── Lead statuses master ──
CREATE TABLE IF NOT EXISTS `lead_statuses` (
  `id`            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `status_key`    VARCHAR(40)  NOT NULL,
  `label`         VARCHAR(80)  NOT NULL,
  `color`         VARCHAR(20)  NOT NULL DEFAULT '#6c757d',
  `sort_order`    INT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `show_on_board` TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'Column on the Leads pipeline board',
  `is_closed`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Finished: no follow-ups, not counted as open',
  `is_system`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Used by the system — cannot be removed',
  UNIQUE KEY `uniq_status_key` (`status_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `lead_statuses` (`status_key`,`label`,`color`,`sort_order`,`show_on_board`,`is_closed`,`is_system`) VALUES
  ('new',               'New',               '#17a2b8', 1, 1, 0, 1),
  ('contacted',         'Contacted',         '#0d6efd', 2, 1, 0, 0),
  ('follow_up',         'Follow-Up',         '#ffc107', 3, 1, 0, 0),
  ('assessment_booked', 'Assessment Booked', '#7c3aed', 4, 1, 0, 1),
  ('enrolled',          'Enrolled',          '#198754', 5, 1, 1, 1),
  ('lost',              'Lost',              '#6c757d', 6, 1, 1, 1),
  ('spam',              'Spam',              '#343a40', 7, 0, 1, 1);

-- Match the new tables' text collation to the leads table, so statuses and
-- sources can be compared with leads.status / leads.source.
SET @coll := (SELECT COLLATION_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'name');
SET @cs := SUBSTRING_INDEX(@coll, '_', 1);
SET @sql := IF(@coll IS NULL, 'SELECT 1', CONCAT('ALTER TABLE lead_statuses CONVERT TO CHARACTER SET ', @cs, ' COLLATE ', @coll));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@coll IS NULL, 'SELECT 1', CONCAT('ALTER TABLE lead_sources CONVERT TO CHARACTER SET ', @cs, ' COLLATE ', @coll));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@coll IS NULL, 'SELECT 1', CONCAT('ALTER TABLE programmes CONVERT TO CHARACTER SET ', @cs, ' COLLATE ', @coll));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- leads.status: ENUM → VARCHAR(40) so statuses added in the master can be saved
SET @sql := (SELECT IF(
  (SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'status') = 'enum',
  'ALTER TABLE leads MODIFY COLUMN status VARCHAR(40) NOT NULL DEFAULT ''new''',
  'SELECT ''leads.status already VARCHAR'' AS note'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- leads.source: allow any source from the master
SET @sql := (SELECT IF(
  (SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'source') = 'enum',
  'ALTER TABLE leads MODIFY COLUMN source VARCHAR(100) NOT NULL DEFAULT ''Other''',
  'SELECT ''leads.source already VARCHAR'' AS note'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- leads.centre: any branch name (schema v5 did this on live already)
SET @sql := (SELECT IF(
  (SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'centre') = 'enum',
  'ALTER TABLE leads MODIFY COLUMN centre VARCHAR(100) NOT NULL DEFAULT ''No preference''',
  'SELECT ''leads.centre already VARCHAR'' AS note'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- leads.programme_id — course chosen from the master
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'programme_id') > 0,
  'SELECT ''leads.programme_id already exists'' AS note',
  'ALTER TABLE leads ADD COLUMN programme_id INT UNSIGNED NULL AFTER course_interest'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- students.programme_id — the student's course
SET @sql := (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'programme_id') > 0,
  'SELECT ''students.programme_id already exists'' AS note',
  'ALTER TABLE students ADD COLUMN programme_id INT UNSIGNED NULL AFTER year_group, ADD INDEX idx_students_programme (programme_id)'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Settings: overdue day for monthly fees, bot protection
INSERT IGNORE INTO `settings` (`key`, `value`, `description`) VALUES
  ('form_bot_secret', '', 'Signing key for website form anti-spam tokens (auto-filled)'),
  ('fb_last_sync_result', '', 'Last Facebook/Instagram lead sync result');
