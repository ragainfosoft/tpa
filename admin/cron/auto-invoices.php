<?php
// =====================================================
// TPA IMS — Cron Job: Automated Invoice Generation
// Schedule: Run nightly at midnight
//   crontab: 0 0 * * * /usr/bin/php /path/to/tpaAG/admin/cron/auto-invoices.php
//
// No shebang line here — this is also triggered over HTTP via the Fees
// dashboard's "Run Auto-Gen" button, and a leading "#!/usr/bin/env php"
// line only gets swallowed by the CLI SAPI; served over HTTP it prints as
// literal text before anything else runs (same reasoning as
// sync-freeagent-transactions.php).
// =====================================================

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/WhatsAppService.php';
require_once dirname(__DIR__) . '/includes/EmailService.php';

// If run from web, require an admin session. Real cron (CLI) skips auth.
$isCli = isCronRun();
if (!$isCli) {
    startSecureSession();
    requireRole(['admin']);
    // Release the session lock so other admin pages stay usable while this runs
    session_write_close();
}

$db      = getDB();
$today   = date('Y-m-d');
$created = 0;
$failed  = 0;

if (!$isCli) ob_start();

echo "[" . date('Y-m-d H:i:s') . "] Auto-invoice cron started\n";

// Fetch active payment schedules where next_invoice_date = today or earlier
$schedules = $db->prepare("SELECT sps.*,
    CONCAT(s.first_name,' ',s.last_name) as student_name, s.id as student_id,
    s.student_ref, s.credit_balance,
    p.parent_name, p.email, p.phone, p.whatsapp, p.id as parent_id
    FROM student_payment_schedules sps
    JOIN students s ON sps.student_id = s.id
    LEFT JOIN student_parents p ON p.student_id = s.id AND p.is_primary = 1
    WHERE sps.is_active = 1 AND sps.auto_generate = 1
      AND sps.next_invoice_date <= ? AND s.status = 'active'
      AND (sps.end_date IS NULL OR sps.end_date >= ?)");
$schedules->execute([$today, $today]);
$schedules = $schedules->fetchAll();

// Fees are now entered manually each month (Fees → Monthly Fees). Recurring
// generation only runs if explicitly re-enabled in settings.
if (!autoInvoicingEnabled()) {
    echo "  Recurring auto-invoicing is disabled (monthly fees are entered manually) — no invoices created.\n";
    $schedules = [];
}

$wa = new WhatsAppService();

foreach ($schedules as $sch) {
    // Atomically claim this billing period: only the run that actually advances
    // next_invoice_date gets to create the invoice, so overlapping runs (cron +
    // "Run Auto-Gen", or a double click) can never produce duplicates.
    $nextDate = calculateNextDate($sch['next_invoice_date'], $sch['frequency']);
    $claim = $db->prepare('UPDATE student_payment_schedules SET next_invoice_date = ? WHERE id = ? AND next_invoice_date = ?');
    $claim->execute([$nextDate, $sch['id'], $sch['next_invoice_date']]);
    if ($claim->rowCount() !== 1) continue;

    // Period already billed by an earlier run that died before advancing the date
    $already = $db->prepare('SELECT invoice_number FROM invoices WHERE schedule_id = ? AND due_date = ? LIMIT 1');
    $already->execute([$sch['id'], $sch['next_invoice_date']]);
    if ($existing = $already->fetchColumn()) {
        echo "  Skipped {$sch['student_name']} — $existing already covers {$sch['next_invoice_date']}\n";
        continue;
    }

    $invoiceNum = generateInvoiceNumber();
    $dueDate    = $sch['next_invoice_date'];
    $amount     = (float) $sch['amount'];

    // Period label
    $_freq = $sch['frequency'];
    if ($_freq === 'monthly')          $periodLabel = date('F Y', strtotime($dueDate));
    elseif ($_freq === 'termly')       $periodLabel = getTermLabel($dueDate);
    elseif ($_freq === 'half_termly')  $periodLabel = 'Half Term ' . date('M Y', strtotime($dueDate));
    elseif ($_freq === 'annual')       $periodLabel = 'Annual 20' . date('Y', strtotime($dueDate));
    else                               $periodLabel = date('F Y', strtotime($dueDate));

    // Draw down any advance credit from a prior overpaid bank transfer before billing the parent
    $creditAvailable = (float) $sch['credit_balance'];
    $creditApplied    = min($creditAvailable, $amount);
    $amountDue        = round($amount - $creditApplied, 2);
    $invStatus        = $amountDue <= 0 ? 'paid' : 'unpaid';

    // Create invoice (+ credit draw-down) together; on any failure undo the claim
    // so the period is retried next run instead of being silently skipped forever.
    try {
        $db->beginTransaction();
        if ($creditApplied > 0) {
            $db->prepare('UPDATE students SET credit_balance = credit_balance - ? WHERE id = ?')
               ->execute([$creditApplied, $sch['student_id']]);
        }
        $db->prepare("INSERT INTO invoices (invoice_number, student_id, schedule_id, amount, discount, amount_due, period_label, due_date, status, notes, created_by)
                      VALUES (?,?,?,?,0,?,?,?,?,?,NULL)")
           ->execute([$invoiceNum, $sch['student_id'], $sch['id'], $amount, $amountDue, $periodLabel, $dueDate, $invStatus,
                      $creditApplied > 0 ? formatMoney($creditApplied) . ' advance credit applied automatically' : null]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare('UPDATE student_payment_schedules SET next_invoice_date = ? WHERE id = ? AND next_invoice_date = ?')
           ->execute([$sch['next_invoice_date'], $sch['id'], $nextDate]);
        echo "  ERROR for {$sch['student_name']}: " . $e->getMessage() . " — will retry next run\n";
        $failed++;
        continue;
    }

    echo "  Created invoice $invoiceNum for {$sch['student_name']} (£$amount"
       . ($creditApplied > 0 ? ", £{$creditApplied} credit applied, £{$amountDue} due" : " due")
       . " $dueDate)\n";
    $created++;

    // Notify parent via WhatsApp + email — skip entirely if credit covered the invoice in full
    if ($amountDue > 0) {
        if ($sch['whatsapp'] ?: $sch['phone']) {
            $creditLine = $creditApplied > 0 ? "\n✅ " . formatMoney($creditApplied) . " advance credit applied automatically" : '';
            $wa->sendText($sch['whatsapp'] ?: $sch['phone'],
                "Dear {$sch['parent_name']},\n\nYour invoice for {$sch['student_name']} is now available.\n\n📋 Invoice: $invoiceNum\n💰 Amount due: £$amountDue$creditLine\n📅 Due: $dueDate\n\nPlease pay via bank transfer:\n" . getSetting('bank_name') . "\nAcc: " . getSetting('bank_account') . "\nSort: " . getSetting('bank_sort_code') . "\nRef: {$sch['student_ref']}\n\n⚠️ Please use exactly this reference so your payment is matched automatically.\n\nThank you - Talent Pool Academy",
                $sch['parent_id']);
        }
        if ($sch['email']) {
            EmailService::sendInvoiceCreated($sch['email'], $sch['parent_name'], $sch['student_name'], formatMoney($amountDue), $dueDate, $invoiceNum, $periodLabel, '', $sch['parent_id']);
        }
    }
}

// Mark unpaid invoices past due date as overdue
$marked = $db->prepare("UPDATE invoices SET status = 'overdue' WHERE status = 'unpaid' AND due_date < ?")->execute([$today]);
echo "  Marked " . $db->query('SELECT ROW_COUNT()')->fetchColumn() . " invoices as overdue\n";

echo "[" . date('Y-m-d H:i:s') . "] Done. Created $created invoices.\n";
cronHeartbeat('auto_invoices', "Created $created" . ($failed ? ", $failed failed" : ''));

if (!$isCli) {
    $log = ob_get_clean();
    $page_title = 'Auto-Invoice Generation';
    require_once dirname(__DIR__) . '/includes/header.php';
    ?>
    <div class="page-header">
      <h1><i class="bi bi-gear-wide-connected me-2" style="color:var(--gold);"></i>Auto-Invoice Generation</h1>
    </div>
    <div class="stat-card">
      <div class="alert alert-success">Created <strong><?= $created ?></strong> invoice<?= $created === 1 ? '' : 's' ?>.</div>
      <div class="bg-light p-3 rounded font-monospace small" style="max-height:300px;overflow-y:auto;white-space:pre-wrap;"><?= h($log) ?></div>
      <div class="mt-4"><a href="../fees/index.php" class="btn btn-dark">Back to Fees</a></div>
    </div>
    <?php
    require_once dirname(__DIR__) . '/includes/footer.php';
    exit;
}

// ── Helpers ──────────────────────────────────────────

function calculateNextDate($fromDate, $frequency) {
    if ($frequency === 'per_session' || $frequency === 'weekly') return date('Y-m-d', strtotime($fromDate . ' +7 days'));
    if ($frequency === 'fortnightly') return date('Y-m-d', strtotime($fromDate . ' +14 days'));
    if ($frequency === 'monthly')     return date('Y-m-d', strtotime($fromDate . ' +1 month'));
    if ($frequency === 'half_termly') return date('Y-m-d', strtotime($fromDate . ' +7 weeks'));
    if ($frequency === 'termly')      return date('Y-m-d', strtotime($fromDate . ' +4 months'));
    if ($frequency === 'annual')      return date('Y-m-d', strtotime($fromDate . ' +1 year'));
    return date('Y-m-d', strtotime($fromDate . ' +1 month'));
}

function getTermLabel(string $date): string {
    $m = (int) date('n', strtotime($date));
    $y = date('Y', strtotime($date));
    if ($m >= 9)  return "Autumn Term $y";
    if ($m >= 4)  return "Summer Term $y";
    return "Spring Term $y";
}
