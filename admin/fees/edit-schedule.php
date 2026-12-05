<?php
// =====================================================
// TPA IMS — Handle Recurring Schedule Changes
// =====================================================

$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] === '1';

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
startSecureSession();
requireRole(['admin']);

$db = getDB();

function scheduleActionFinish(bool $isAjax, bool $ok, string $redirect): never {
    if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok' => $ok]); exit; }
    header('Location: ' . $redirect); exit;
}

// --- Action: Delete ---
if (isset($_GET['action']) && $_GET['action'] === 'delete') {
    verifyCsrf();
    $id = (int)$_GET['id'];
    $studentId = (int)$_GET['student_id'];
    $db->prepare('UPDATE student_payment_schedules SET is_active=0 WHERE id=? AND student_id=?')->execute([$id, $studentId]);
    setFlash('success', 'Recurring plan stopped.');
    scheduleActionFinish($isAjax, true, "../students/view.php?id=$studentId&tab=fees");
}

// --- Action: Create ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $studentId = (int)($_POST['student_id'] ?? 0);
    $amount    = (float)($_POST['amount'] ?? 0);
    $frequency = $_POST['frequency'] ?? 'monthly';
    $nextDate  = $_POST['next_invoice_date'] ?? '';
    $method    = $_POST['payment_method'] ?? 'bacs';
    $auto      = isset($_POST['auto_generate']) ? 1 : 0;

    $validFrequencies = ['per_session','weekly','fortnightly','monthly','half_termly','termly','annual','custom'];
    if (!in_array($frequency, $validFrequencies, true)) $frequency = 'monthly';

    if ($studentId && $amount > 0 && $nextDate) {
        // Enforce one active plan per student — a new plan replaces any existing one.
        $db->prepare('UPDATE student_payment_schedules SET is_active=0 WHERE student_id=? AND is_active=1')->execute([$studentId]);
        $db->prepare('INSERT INTO student_payment_schedules (student_id, amount, frequency, start_date, next_invoice_date, payment_method, auto_generate) VALUES (?, ?, ?, CURDATE(), ?, ?, ?)')
           ->execute([$studentId, $amount, $frequency, $nextDate, $method, $auto]);
        setFlash('success', 'Recurring payment plan enabled.');
        scheduleActionFinish($isAjax, true, "../students/view.php?id=$studentId&tab=fees");
    }

    setFlash('danger', 'Please fill all required fields.');
    scheduleActionFinish($isAjax, false, "../students/view.php?id=$studentId&tab=fees");
}

header('Location: ../index.php'); exit;
