#!/usr/bin/env php
<?php
// =====================================================
// TPA IMS — Cron: Facebook Lead Ads safety net
//
// The webhook is the primary path. This job exists because webhooks can
// be missed (server down, token expired, Meta disabled the subscription)
// and because it backfills leads submitted before the webhook was set up.
// It re-reads recent leads from every form on the Page; anything already
// filed is skipped via the fb_lead_log unique key.
//
// Schedule every 15 minutes:
//   */15 * * * * /usr/bin/php /home4/kkagucom/public_html/talentpoolacademy/admin/cron/fb-lead-sync.php
// =====================================================

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/FacebookLeadService.php';

$now = date('Y-m-d H:i:s');
echo "[{$now}] Facebook lead sync started\n";

$fb  = new FacebookLeadService();
$res = $fb->syncRecent(50);
echo $res['message'] . "\n";
cronHeartbeat('fb_lead_sync', $res['message']);
exit($res['ok'] || $res['created'] ? 0 : 1);
