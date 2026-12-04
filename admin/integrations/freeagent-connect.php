<?php
// =====================================================
// TPA IMS — FreeAgent OAuth: Step 1 (redirect to approve_app)
// =====================================================

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/FreeAgentService.php';
startSecureSession();
requireLogin(SITE_URL . '/login.php');
requireRole(['admin']);

if (!FreeAgentService::isConfigured()) {
    setFlash('danger', 'Add the FreeAgent Client ID and Client Secret first, then save, then connect.');
    header('Location: ' . SITE_URL . '/settings/index.php?tab=freeagent');
    exit;
}

$state = bin2hex(random_bytes(16));
$_SESSION['freeagent_oauth_state'] = $state;

$redirectUri = rtrim(SITE_URL, '/') . '/integrations/freeagent-callback.php';
header('Location: ' . FreeAgentService::getAuthorizeUrl($redirectUri, $state));
exit;
