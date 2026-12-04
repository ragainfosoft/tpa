<?php
// =====================================================
// TPA IMS — FreeAgent OAuth: Step 2 (exchange code for tokens)
// =====================================================

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/FreeAgentService.php';
startSecureSession();
requireLogin(SITE_URL . '/login.php');
requireRole(['admin']);

$code  = $_GET['code']  ?? '';
$state = $_GET['state'] ?? '';
$expectedState = $_SESSION['freeagent_oauth_state'] ?? '';
unset($_SESSION['freeagent_oauth_state']);

if (!empty($_GET['error'])) {
    setFlash('danger', 'FreeAgent connection cancelled: ' . h($_GET['error_description'] ?? $_GET['error']));
    header('Location: ' . SITE_URL . '/settings/index.php?tab=freeagent');
    exit;
}

if ($code === '' || $state === '' || !hash_equals($expectedState, $state)) {
    setFlash('danger', 'FreeAgent connection failed — the request could not be verified. Please try connecting again.');
    header('Location: ' . SITE_URL . '/settings/index.php?tab=freeagent');
    exit;
}

$redirectUri = rtrim(SITE_URL, '/') . '/integrations/freeagent-callback.php';
$ok = FreeAgentService::exchangeCode($code, $redirectUri);

if ($ok) {
    logActivity('freeagent_connected', 'FreeAgent bank feed connected');
    setFlash('success', '✅ Connected to FreeAgent. Now pick which bank account to sync below.');
} else {
    setFlash('danger', 'FreeAgent did not return a valid token. Check the Client ID/Secret and try again.');
}
header('Location: ' . SITE_URL . '/settings/index.php?tab=freeagent');
exit;
