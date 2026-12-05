<?php
// =====================================================
// TPA IMS — Delete Invoice
// =====================================================
// Only ever deletes invoices with no payments recorded against them (e.g.
// the duplicate invoices the auto-invoice cron can create if it's triggered
// twice concurrently) — anything with money against it must be handled via
// a credit note / manual adjustment instead, not a hard delete.

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
startSecureSession();
requireRole(['admin']);

$db     = getDB();
$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] === '1';

function deleteInvoiceFinish(bool $isAjax, bool $ok, string $message, string $redirect): never {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode($ok ? ['ok' => true, 'message' => $message] : ['ok' => false, 'errors' => [$message]]);
        exit;
    }
    setFlash($ok ? 'success' : 'danger', $message);
    header('Location: ' . $redirect);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
verifyCsrf();

$id       = (int) ($_POST['id'] ?? 0);
$redirect = $_POST['redirect'] ?? 'index.php';
if (!preg_match('#^(index\.php|\.\./students/view\.php\?id=\d+)#', $redirect)) $redirect = 'index.php';

$inv = $db->prepare('SELECT * FROM invoices WHERE id = ?');
$inv->execute([$id]);
$inv = $inv->fetch();

if (!$inv) {
    deleteInvoiceFinish($isAjax, false, 'Invoice not found.', $redirect);
}

$paidStmt = $db->prepare('SELECT COUNT(*) FROM payments WHERE invoice_id = ?');
$paidStmt->execute([$id]);
if ((int) $paidStmt->fetchColumn() > 0 || in_array($inv['status'], ['paid', 'partial'], true)) {
    deleteInvoiceFinish($isAjax, false, 'Cannot delete an invoice that has a payment recorded against it.', $redirect);
}

$db->prepare('UPDATE bank_transactions SET suggested_invoice_id = NULL WHERE suggested_invoice_id = ?')->execute([$id]);
$db->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
logActivity('invoice_deleted', "Deleted invoice {$inv['invoice_number']} (" . formatMoney($inv['amount_due']) . ')');
deleteInvoiceFinish($isAjax, true, "Invoice {$inv['invoice_number']} deleted.", $redirect);
