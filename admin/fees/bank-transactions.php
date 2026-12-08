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
    if (isset($_GET['ajax'])) { header('Content-Type: application/json'); echo json_encode(['draw'=>1,'recordsTotal'=>0,'recordsFiltered'=>0,'data'=>[]]); exit; }
    $page_title   = 'Bank Transactions';
    $page_section = 'fees';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger"><strong>Setup needed:</strong> the <code>bank_transactions</code> table doesn\'t exist yet. '
       . 'Run <code>migrations/005_freeagent_bank_sync.sql</code> against this database (via phpMyAdmin), then reload this page.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// ── Date range filter — shared by the summary cards, every tab, and the AJAX table ──
function bankTxDateRange(): array {
    $range = $_GET['range'] ?? 'month';
    $today = date('Y-m-d');
    switch ($range) {
        case 'today':     return [$today, $today];
        case 'yesterday': $y = date('Y-m-d', strtotime('-1 day')); return [$y, $y];
        case '7days':     return [date('Y-m-d', strtotime('-6 days')), $today];
        case 'custom':
            $from = $_GET['from'] ?? $today;
            $to   = $_GET['to'] ?? $today;
            return [$from, $to];
        case 'month':
        default:          return [date('Y-m-01'), $today];
    }
}
[$dateFrom, $dateTo] = bankTxDateRange();
$range = $_GET['range'] ?? 'month';

// ── AJAX: transactions table (DataTables server-side) ──
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    $filter = $_GET['status'] ?? 'unmatched';
    $allowedFilters = ['unmatched', 'matched', 'ignored', 'money_out'];
    if (!in_array($filter, $allowedFilters, true)) $filter = 'unmatched';

    $where  = 'bt.dated_on BETWEEN ? AND ?';
    $params = [$dateFrom, $dateTo];
    if ($filter === 'money_out') {
        $where .= ' AND bt.amount < 0';
    } else {
        $where .= ' AND bt.amount > 0 AND bt.status = ?';
        $params[] = $filter;
    }

    require_once __DIR__ . '/../includes/datatable-helper.php';
    handleDataTableRequest(
        $db,
        "SELECT bt.*, si.invoice_number AS suggested_invoice_number, si.amount_due AS suggested_amount_due,
                ss.id AS suggested_student_id, ss.student_ref AS suggested_student_ref,
                CONCAT(ss.first_name,' ',ss.last_name) AS suggested_student_name,
                mi.invoice_number AS matched_invoice_number
         FROM bank_transactions bt
         LEFT JOIN invoices si ON si.id = bt.suggested_invoice_id
         LEFT JOIN students ss ON ss.id = si.student_id
         LEFT JOIN invoices mi ON mi.id = bt.matched_invoice_id
         WHERE $where",
        $params,
        ['bt.id', 'bt.dated_on', 'bt.amount', 'bt.description'],
        function (array $r) use ($filter, $db): array {
            $isExpense = (float) $r['amount'] < 0;
            $amountCell = '<span class="fw-700 ' . ($isExpense ? 'text-danger' : 'text-success') . '">' . formatMoney($r['amount']) . '</span>';

            if ($filter === 'money_out') {
                $matchCell = '<span class="text-muted small">Money out — no action needed</span>';
            } elseif ($filter === 'matched' && $r['matched_invoice_number']) {
                $matchCell = '<span class="badge bg-success">' . h($r['matched_invoice_number']) . '</span>';
            } elseif ($r['suggested_invoice_id']) {
                $matchCell = '<span class="badge bg-info text-dark">' . h($r['suggested_invoice_number']) . '</span>'
                    . '<span class="text-muted small d-block">' . h($r['suggested_student_name']) . ' — ' . formatMoney($r['suggested_amount_due']) . ' (' . h($r['match_confidence'] ?? '') . ')</span>';
            } else {
                $matchCell = '<span class="text-muted">—</span>';
            }

            $row = [
                (string) $r['id'],
                '<span class="text-nowrap">' . formatDate($r['dated_on']) . '</span>',
                $amountCell,
                '<span class="text-muted">' . h($r['description'] ?? '') . '</span>',
                $matchCell,
            ];

            if ($filter === 'unmatched') {
                static $allStudents = null;
                static $studentsByRefNum = null;
                if ($allStudents === null) {
                    $allStudents = $db->query("
                        SELECT id, student_ref, CONCAT(first_name,' ',last_name) AS name
                        FROM students WHERE status = 'active' ORDER BY student_ref ASC
                    ")->fetchAll();
                    $studentsByRefNum = [];
                    foreach ($allStudents as $s) {
                        $refNum = (int) preg_replace('/\D/', '', $s['student_ref']);
                        $studentsByRefNum[$refNum] = $s['id'];
                    }
                }
                static $openInvoices = null;
                if ($openInvoices === null) {
                    $openInvoices = $db->query("
                        SELECT i.id, i.invoice_number, i.amount_due, i.student_id
                        FROM invoices i
                        WHERE i.status IN ('unpaid','overdue','partial')
                        ORDER BY i.due_date ASC
                    ")->fetchAll();
                }

                $guessedStudentId = $r['suggested_student_id'] ?: null;
                if (!$guessedStudentId) {
                    // The sync job only sets suggested_student_id when it found an open
                    // invoice to attach to. Here we also need a guess when there's no
                    // open invoice at all, so extract the TPA ref straight from the
                    // description and look it up by student_ref number directly.
                    if (preg_match('/(?:^|[^a-zA-Z0-9]|id)TPA[\s-]*(\d+)/i', (string) ($r['description'] ?? ''), $m)) {
                        $refNum = (int) $m[1];
                        if (isset($studentsByRefNum[$refNum])) $guessedStudentId = $studentsByRefNum[$refNum];
                    }
                }

                $studentOptions = '<option value="">Select student…</option>';
                foreach ($allStudents as $s) {
                    $sel = $guessedStudentId && (int) $s['id'] === (int) $guessedStudentId ? 'selected' : '';
                    $studentOptions .= '<option value="' . $s['id'] . '" ' . $sel . '>' . h($s['student_ref']) . ' — ' . h($s['name']) . '</option>';
                }

                $invoiceOptions = '<option value="">Select invoice…</option>';
                foreach ($openInvoices as $inv) {
                    $belongsToGuessed = $guessedStudentId && (int) $inv['student_id'] === (int) $guessedStudentId;
                    $sel       = $inv['id'] == $r['suggested_invoice_id'] ? 'selected' : '';
                    $isVisible = $belongsToGuessed;
                    $hiddenAttrs = $isVisible ? '' : 'hidden style="display:none"';
                    $invoiceOptions .= '<option value="' . $inv['id'] . '" data-student="' . $inv['student_id'] . '" ' . $sel . ' ' . $hiddenAttrs . '>'
                        . h($inv['invoice_number']) . ' — ' . formatMoney($inv['amount_due']) . '</option>';
                }

                // "Remember payer" defaults to just the payer's name — the first
                // segment of the bank description, before the first "//" — so a
                // future transfer matches on name alone even if the description's
                // other segments (child name, month, etc.) vary between payments.
                $payerName = trim(explode('//', (string) ($r['description'] ?? ''))[0]);

                $rememberBlock = '';
                if (!$r['suggested_invoice_id'] || !in_array($r['match_confidence'], ['reference', 'student_ref'], true)) {
                    $rememberBlock = '<span class="small text-muted d-flex align-items-center gap-1 w-100 mt-1" title="Save this payer\'s name so future transfers match automatically without a reference">'
                        . '<input type="checkbox" name="remember_payer" value="1" id="remember-' . (int) $r['id'] . '" class="form-check-input mt-0">'
                        . '<label for="remember-' . (int) $r['id'] . '" class="form-check-label mb-0">Remember payer</label>'
                        . '<input type="text" name="payer_pattern" class="form-control form-control-sm" style="width:160px;" placeholder="payer name" value="' . h($payerName) . '"></span>';
                }
                $row[] = '<form method="POST" class="d-flex gap-1 align-items-center flex-wrap" data-no-ajax="1">'
                    . '<input type="hidden" name="csrf_token" value="' . h(csrfToken()) . '">'
                    . '<input type="hidden" name="tx_id" value="' . (int) $r['id'] . '">'
                    . '<select name="student_id" class="form-select form-select-sm js-bank-student-select" style="width:auto;max-width:200px;">' . $studentOptions . '</select>'
                    . '<select name="invoice_id" class="form-select form-select-sm js-bank-invoice-select" style="width:auto;max-width:200px;">' . $invoiceOptions . '</select>'
                    . $rememberBlock
                    . '<button type="submit" name="action" value="confirm_match" class="btn btn-sm btn-success py-0" style="font-size:.75rem;">Mark Paid</button>'
                    . '<button type="submit" name="action" value="ignore" class="btn btn-sm btn-outline-secondary py-0" style="font-size:.75rem;" data-confirm="Ignore this transaction? It won\'t be suggested again.">Ignore</button>'
                    . '</form>';
            }

            return $row;
        },
        'bt.dated_on DESC'
    );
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
        }
    }
    header('Location: bank-transactions.php?' . http_build_query($_GET)); exit;
}

$filter = $_GET['status'] ?? 'unmatched';
$allowedFilters = ['unmatched', 'matched', 'ignored', 'money_out'];
if (!in_array($filter, $allowedFilters, true)) $filter = 'unmatched';

// Summary cards — scoped to the date range, independent of the active tab
$summary = $db->prepare("
    SELECT
      SUM(CASE WHEN amount > 0 THEN 1 ELSE 0 END) AS credit_count,
      SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS credit_sum,
      SUM(CASE WHEN amount < 0 THEN 1 ELSE 0 END) AS expense_count,
      SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END) AS expense_sum,
      SUM(CASE WHEN status = 'matched' AND amount > 0 THEN 1 ELSE 0 END) AS matched_count,
      SUM(CASE WHEN status = 'matched' AND amount > 0 THEN amount ELSE 0 END) AS matched_sum,
      SUM(CASE WHEN status = 'unmatched' AND amount > 0 THEN 1 ELSE 0 END) AS unmatched_count,
      SUM(CASE WHEN status = 'unmatched' AND amount > 0 THEN amount ELSE 0 END) AS unmatched_sum
    FROM bank_transactions WHERE dated_on BETWEEN ? AND ?
");
$summary->execute([$dateFrom, $dateTo]);
$summary = $summary->fetch() ?: [];
foreach (['credit_count','credit_sum','expense_count','expense_sum','matched_count','matched_sum','unmatched_count','unmatched_sum'] as $k) {
    $summary[$k] = (float) ($summary[$k] ?? 0);
}

// Tab counts (also scoped to the date range, for the nav badges)
$ignoredStmt = $db->prepare("SELECT COUNT(*) FROM bank_transactions WHERE amount > 0 AND status = 'ignored' AND dated_on BETWEEN ? AND ?");
$ignoredStmt->execute([$dateFrom, $dateTo]);
$tabCounts = [
    'unmatched' => (int) $summary['unmatched_count'],
    'matched'   => (int) $summary['matched_count'],
    'ignored'   => (int) $ignoredStmt->fetchColumn(),
    'money_out' => (int) $summary['expense_count'],
];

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
      <?= cronStatusBadge('freeagent_sync', 2) ?>
      <a href="../cron/sync-freeagent-transactions.php" target="_blank" class="btn btn-sm btn-outline-dark" data-confirm="Run a sync now? This fetches new transactions since the last run.">Sync Now</a>
      <a href="../cron/sync-freeagent-transactions.php?deep=1" target="_blank" class="btn btn-sm btn-outline-secondary" data-confirm="Run a deep 180-day consistency check? Slower — re-checks everything, not just new transactions.">Deep Check</a>
    </span>
  </div>
<?php endif; ?>

<!-- Summary cards -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3">
    <div class="kpi-card">
      <div class="kpi-label">Total Credit</div>
      <div class="kpi-value" style="color:#198754;font-size:1.4rem;" data-countup-money="<?= $summary['credit_sum'] ?>"><?= formatMoney($summary['credit_sum']) ?></div>
      <div class="small text-muted mt-1"><?= (int) $summary['credit_count'] ?> transaction<?= $summary['credit_count'] == 1 ? '' : 's' ?></div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi-card">
      <div class="kpi-label">Total Expense</div>
      <div class="kpi-value" style="color:#dc3545;font-size:1.4rem;" data-countup-money="<?= $summary['expense_sum'] ?>"><?= formatMoney($summary['expense_sum']) ?></div>
      <div class="small text-muted mt-1"><?= (int) $summary['expense_count'] ?> transaction<?= $summary['expense_count'] == 1 ? '' : 's' ?></div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi-card">
      <div class="kpi-label">Total Matched</div>
      <div class="kpi-value" style="color:var(--navy);font-size:1.4rem;" data-countup-money="<?= $summary['matched_sum'] ?>"><?= formatMoney($summary['matched_sum']) ?></div>
      <div class="small text-muted mt-1"><?= (int) $summary['matched_count'] ?> transaction<?= $summary['matched_count'] == 1 ? '' : 's' ?></div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi-card">
      <div class="kpi-label">Total Unmatched</div>
      <div class="kpi-value" style="color:var(--gold);font-size:1.4rem;" data-countup-money="<?= $summary['unmatched_sum'] ?>"><?= formatMoney($summary['unmatched_sum']) ?></div>
      <div class="small text-muted mt-1"><?= (int) $summary['unmatched_count'] ?> transaction<?= $summary['unmatched_count'] == 1 ? '' : 's' ?></div>
    </div>
  </div>
</div>

<!-- Date range filter -->
<div class="stat-card mb-3">
  <div class="row g-2 align-items-end">
    <div class="col-sm-3">
      <label class="form-label small fw-600 mb-1">Date Range</label>
      <select id="rangeSelect" class="form-select form-select-sm" onchange="document.getElementById('customRangeRow').classList.toggle('d-none', this.value!=='custom'); if(this.value!=='custom') applyBankTxFilters();">
        <?php foreach (['today'=>'Today','yesterday'=>'Yesterday','7days'=>'Last 7 days','month'=>'This month','custom'=>'Custom range'] as $k=>$l): ?>
          <option value="<?= $k ?>" <?= $range===$k?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div id="customRangeRow" class="col-sm-5 d-flex gap-2 <?= $range==='custom'?'':'d-none' ?>">
      <div class="flex-grow-1">
        <label class="form-label small fw-600 mb-1">From</label>
        <input type="date" id="rangeFrom" class="form-control form-control-sm" value="<?= h($dateFrom) ?>">
      </div>
      <div class="flex-grow-1">
        <label class="form-label small fw-600 mb-1">To</label>
        <input type="date" id="rangeTo" class="form-control form-control-sm" value="<?= h($dateTo) ?>">
      </div>
      <div class="align-self-end">
        <button type="button" class="btn btn-sm btn-dark" onclick="applyBankTxFilters();">Apply</button>
      </div>
    </div>
  </div>
</div>

<ul class="nav nav-tabs mb-3">
  <?php foreach (['unmatched'=>'Needs Review','matched'=>'Matched','ignored'=>'Ignored','money_out'=>'Money Out'] as $k=>$label): ?>
    <li class="nav-item">
      <a class="nav-link js-bank-tab <?= $filter===$k?'active':'' ?>" data-status="<?= $k ?>" href="#">
        <?= $label ?> <span class="badge bg-secondary ms-1"><?= (int)($tabCounts[$k] ?? 0) ?></span>
      </a>
    </li>
  <?php endforeach; ?>
</ul>

<div class="tpa-table table-responsive">
  <table class="table table-hover mb-0 dt-table-ajax" style="font-size:.86rem;"
         data-ajax-url="?ajax=1&status=<?= $filter ?>&range=<?= h($range) ?>&from=<?= h($dateFrom) ?>&to=<?= h($dateTo) ?>" data-id-col="0">
    <thead>
      <tr>
        <th class="d-none">ID</th>
        <th>Date</th>
        <th>Amount</th>
        <th>Bank Description</th>
        <th>Suggested Match</th>
        <?php if ($filter === 'unmatched'): ?><th class="pe-3">Action</th><?php endif; ?>
      </tr>
    </thead>
    <tbody></tbody>
  </table>
</div>

<?php
$extra_js = <<<'JS'
<script>
document.querySelectorAll('.js-bank-tab').forEach(tab => {
  tab.addEventListener('click', function (e) {
    e.preventDefault();
    const params = new URLSearchParams(window.location.search);
    params.set('status', this.dataset.status);
    window.location.search = params.toString();
  });
});

function applyBankTxFilters() {
  const params = new URLSearchParams(window.location.search);
  const range = document.getElementById('rangeSelect').value;
  params.set('range', range);
  if (range === 'custom') {
    params.set('from', document.getElementById('rangeFrom').value);
    params.set('to', document.getElementById('rangeTo').value);
  } else {
    params.delete('from');
    params.delete('to');
  }
  window.location.search = params.toString();
}

// Student → Invoice cascade on the "Needs Review" tab. Every invoice option
// across every row already carries data-student; picking a student just
// shows that student's invoices and hides the rest (both the `hidden`
// attribute and an inline display:none, for broad browser support).
document.addEventListener('change', e => {
  const sel = e.target.closest('.js-bank-student-select');
  if (!sel) return;
  const form = sel.closest('form');
  const invSel = form.querySelector('.js-bank-invoice-select');
  if (!invSel) return;
  const studentId = sel.value;
  [...invSel.options].forEach(opt => {
    if (!opt.value) return; // keep the placeholder option as-is
    const show = studentId !== '' && opt.dataset.student === studentId;
    opt.hidden = !show;
    opt.style.display = show ? '' : 'none';
  });
  invSel.value = '';
});
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
?>
