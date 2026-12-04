<?php
// =====================================================
// TPA IMS — FreeAgent Bank Transactions Review
// =====================================================

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/FreeAgentService.php';
startSecureSession();
requireLogin(SITE_URL . '/login.php');

$db = getDB();

// Guard against migrations/005_freeagent_bank_sync.sql not having been run yet
// on this database — without this, every query below throws an uncaught
// PDOException ("Table 'bank_transactions' doesn't exist"), which looks like
// a blank page whenever display_errors is off (as it should be in production).
try {
    $db->query('SELECT 1 FROM bank_transactions LIMIT 1');
} catch (Throwable $e) {
    $page_title   = 'Bank Transactions';
    $page_section = 'fees';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger"><strong>Setup needed:</strong> the <code>bank_transactions</code> table doesn\'t exist yet. '
       . 'Run <code>migrations/005_freeagent_bank_sync.sql</code> against this database (via phpMyAdmin), then reload this page.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $txId   = (int) ($_POST['tx_id'] ?? 0);

    $tx = $db->prepare('SELECT * FROM bank_transactions WHERE id = ? AND status = "unmatched"');
    $tx->execute([$txId]); $tx = $tx->fetch();

    if ($tx) {
        if ($action === 'confirm_match') {
            $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
            $inv = $db->prepare('SELECT * FROM invoices WHERE id = ?');
            $inv->execute([$invoiceId]); $inv = $inv->fetch();

            if ($inv) {
                $db->prepare('INSERT INTO payments (invoice_id, student_id, amount, payment_date, method, reference, gateway_status, notes, recorded_by, reconciled)
                              VALUES (?,?,?,?,"bacs",?,"succeeded",?,?,1)')
                   ->execute([
                       $inv['id'], $inv['student_id'], $tx['amount'], $tx['dated_on'],
                       null, 'Matched to FreeAgent bank feed: ' . $tx['description'],
                       currentUserId(),
                   ]);
                $paymentId = (int) $db->lastInsertId();

                $paidStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = ? AND reconciled = 1');
                $paidStmt->execute([$inv['id']]);
                $totalPaid = (float) $paidStmt->fetchColumn();
                $newStatus = $totalPaid >= (float) $inv['amount_due'] ? 'paid' : 'partial';
                $db->prepare('UPDATE invoices SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$newStatus, $inv['id']]);

                $db->prepare('UPDATE bank_transactions SET status = "matched", matched_invoice_id = ?, matched_payment_id = ?, matched_by = ?, matched_at = NOW() WHERE id = ?')
                   ->execute([$inv['id'], $paymentId, currentUserId(), $txId]);

                logActivity('bank_tx_matched', "Matched bank transaction #{$txId} (£{$tx['amount']}) to invoice {$inv['invoice_number']}");

                if (!empty($_POST['remember_payer'])) {
                    $pattern = trim((string) ($_POST['payer_pattern'] ?? ''));
                    if ($pattern !== '') {
                        $db->prepare('INSERT INTO bank_payer_mappings (payer_pattern, student_id, created_by, last_used_at)
                                      VALUES (?,?,?,NOW())
                                      ON DUPLICATE KEY UPDATE student_id = VALUES(student_id), hit_count = hit_count + 1, last_used_at = NOW()')
                           ->execute([$pattern, $inv['student_id'], currentUserId()]);
                        logActivity('bank_payer_remembered', "Remembered payer pattern \"{$pattern}\" → student #{$inv['student_id']}");
                    }
                }

                setFlash('success', 'Matched and invoice updated to ' . ucfirst($newStatus) . '.');
            } else {
                setFlash('danger', 'Select an invoice to match against.');
            }
        } elseif ($action === 'ignore') {
            $db->prepare('UPDATE bank_transactions SET status = "ignored", matched_by = ?, matched_at = NOW() WHERE id = ?')
               ->execute([currentUserId(), $txId]);
            logActivity('bank_tx_ignored', "Ignored bank transaction #{$txId} (£{$tx['amount']}: {$tx['description']})");
            setFlash('success', 'Transaction ignored.');
        } elseif ($action === 'acknowledge') {
            $db->prepare('UPDATE bank_transactions SET status = "ignored", matched_by = ?, matched_at = NOW() WHERE id = ?')
               ->execute([currentUserId(), $txId]);
            logActivity('bank_tx_acknowledged', "Acknowledged outgoing transaction #{$txId} (£{$tx['amount']}: {$tx['description']})");
            setFlash('success', 'Acknowledged as expense/refund.');
        }
    }
    header('Location: bank-transactions.php'); exit;
}

$filter = $_GET['status'] ?? 'unmatched';
$allowedFilters = ['unmatched','matched','ignored'];
if (!in_array($filter, $allowedFilters, true)) $filter = 'unmatched';

$rows = $db->prepare("
    SELECT bt.*, si.invoice_number AS suggested_invoice_number, si.amount_due AS suggested_amount_due,
           CONCAT(ss.first_name,' ',ss.last_name) AS suggested_student_name,
           mi.invoice_number AS matched_invoice_number
    FROM bank_transactions bt
    LEFT JOIN invoices si ON si.id = bt.suggested_invoice_id
    LEFT JOIN students ss ON ss.id = si.student_id
    LEFT JOIN invoices mi ON mi.id = bt.matched_invoice_id
    WHERE bt.status = ?
    ORDER BY bt.dated_on DESC
    LIMIT 200
");
$rows->execute([$filter]);
$rows = $rows->fetchAll();

$counts = $db->query("SELECT status, COUNT(*) c FROM bank_transactions GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);

// For the manual picker in each row
$openInvoices = $db->query("
    SELECT i.id, i.invoice_number, i.amount_due, CONCAT(s.first_name,' ',s.last_name) AS student_name
    FROM invoices i JOIN students s ON s.id = i.student_id
    WHERE i.status IN ('unpaid','overdue','partial')
    ORDER BY i.due_date ASC
")->fetchAll();

$connected = FreeAgentService::isConnected() && getSetting('freeagent_bank_account_url') !== '';
$lastSynced = getSetting('freeagent_last_synced_at');
$bankBalance = getSetting('freeagent_bank_balance');
$balanceUpdatedAt = getSetting('freeagent_balance_updated_at');

$page_title   = 'Bank Transactions';
$page_section = 'fees';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <h1><i class="bi bi-bank me-2" style="color:var(--gold);"></i>Bank Transactions</h1>
  <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Fees</a>
</div>

<?php if (!$connected): ?>
  <div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle me-2"></i>FreeAgent isn't connected yet, or no bank account has been selected.
    <a href="../settings/index.php?tab=freeagent">Set it up under Settings → FreeAgent</a>.
  </div>
<?php else: ?>
  <div class="alert alert-secondary small d-flex justify-content-between align-items-center flex-wrap gap-2">
    <span>
      <i class="bi bi-arrow-repeat me-2"></i>Last synced: <?= $lastSynced ? formatDateTime($lastSynced) : 'never yet' ?>
      <?php if ($bankBalance !== ''): ?>
        <span class="ms-3"><i class="bi bi-cash-stack me-1"></i>Bank balance: <strong><?= formatMoney($bankBalance) ?></strong>
          <span class="text-muted">(as of <?= $balanceUpdatedAt ? formatDateTime($balanceUpdatedAt) : '—' ?>)</span>
        </span>
      <?php endif; ?>
    </span>
    <span class="d-flex gap-2 align-items-center">
      <a href="../cron/sync-freeagent-transactions.php" target="_blank" class="btn btn-sm btn-outline-dark" onclick="return confirm('Run a sync now? This fetches new transactions since the last run.')">Sync Now</a>
      <a href="../cron/sync-freeagent-transactions.php?deep=1" target="_blank" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Run a deep 180-day consistency check? Slower — re-checks everything, not just new transactions.')">Deep Check</a>
    </span>
  </div>
<?php endif; ?>

<ul class="nav nav-tabs mb-3">
  <?php foreach (['unmatched'=>'Needs Review','matched'=>'Matched','ignored'=>'Ignored'] as $k=>$label): ?>
    <li class="nav-item">
      <a class="nav-link <?= $filter===$k?'active':'' ?>" href="?status=<?= $k ?>">
        <?= $label ?> <span class="badge bg-secondary ms-1"><?= (int)($counts[$k] ?? 0) ?></span>
      </a>
    </li>
  <?php endforeach; ?>
</ul>

<div class="tpa-table table-responsive">
  <table class="table table-hover mb-0" style="font-size:.86rem;">
    <thead>
      <tr>
        <th>Date</th>
        <th>Amount</th>
        <th>Bank Description</th>
        <th>Suggested Match</th>
        <?php if ($filter === 'unmatched'): ?><th class="pe-3">Action</th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $r): ?>
        <?php $isExpense = (float) $r['amount'] < 0; ?>
        <tr>
          <td class="text-nowrap"><?= formatDate($r['dated_on']) ?></td>
          <td class="fw-700 <?= $isExpense ? 'text-danger' : 'text-success' ?>"><?= formatMoney($r['amount']) ?></td>
          <td class="text-muted"><?= h($r['description'] ?? '') ?></td>
          <td>
            <?php if ($isExpense && $filter === 'unmatched'): ?>
              <span class="badge bg-warning text-dark">Money out — review as expense/refund</span>
            <?php elseif ($filter === 'matched' && $r['matched_invoice_number']): ?>
              <span class="badge bg-success"><?= h($r['matched_invoice_number']) ?></span>
            <?php elseif ($r['suggested_invoice_id']): ?>
              <span class="badge bg-info text-dark"><?= h($r['suggested_invoice_number']) ?></span>
              <span class="text-muted small d-block"><?= h($r['suggested_student_name']) ?> — <?= formatMoney($r['suggested_amount_due']) ?> (<?= h($r['match_confidence'] ?? '') ?>)</span>
            <?php else: ?>
              <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <?php if ($filter === 'unmatched'): ?>
          <td class="pe-3">
            <?php if ($isExpense): ?>
              <form method="POST" class="d-flex gap-1 align-items-center">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="tx_id" value="<?= (int)$r['id'] ?>">
                <button type="submit" name="action" value="acknowledge" class="btn btn-sm btn-outline-dark py-0" style="font-size:.75rem;" onclick="return confirm('Acknowledge this as an expense/refund? It will move to Ignored.')">Acknowledge</button>
              </form>
            <?php else: ?>
              <form method="POST" class="d-flex gap-1 align-items-center flex-wrap">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="tx_id" value="<?= (int)$r['id'] ?>">
                <select name="invoice_id" class="form-select form-select-sm" style="width:auto;max-width:220px;">
                  <option value="">Select invoice…</option>
                  <?php foreach ($openInvoices as $inv): ?>
                    <option value="<?= $inv['id'] ?>" <?= $inv['id']==$r['suggested_invoice_id']?'selected':'' ?>>
                      <?= h($inv['invoice_number']) ?> — <?= h($inv['student_name']) ?> — <?= formatMoney($inv['amount_due']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <?php if (!$r['suggested_invoice_id'] || !in_array($r['match_confidence'], ['reference','student_ref'], true)): ?>
                  <span class="small text-muted d-flex align-items-center gap-1" title="Save this payer's description so future transfers match automatically without a reference">
                    <input type="checkbox" name="remember_payer" value="1" id="remember-<?= (int)$r['id'] ?>" class="form-check-input mt-0">
                    <label for="remember-<?= (int)$r['id'] ?>" class="form-check-label mb-0">Remember payer</label>
                    <input type="text" name="payer_pattern" class="form-control form-control-sm" style="width:140px;" placeholder="e.g. part of name" value="<?= h($r['description'] ?? '') ?>">
                  </span>
                <?php endif; ?>
                <button type="submit" name="action" value="confirm_match" class="btn btn-sm btn-success py-0" style="font-size:.75rem;">Match</button>
                <button type="submit" name="action" value="ignore" class="btn btn-sm btn-outline-secondary py-0" style="font-size:.75rem;" onclick="return confirm('Ignore this transaction? It won\'t be suggested again.')">Ignore</button>
              </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (empty($rows)): ?>
        <tr><td colspan="5" class="text-center text-muted py-4">Nothing here.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
