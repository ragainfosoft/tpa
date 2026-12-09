<?php
// =====================================================
// TPA IMS — Fees Overview
// =====================================================

// Shared by the AJAX table, the CSV export and the page itself, so every view
// of "which invoices" agrees on the same filters.
function feesPeriodRange(string $period): ?array {
    switch ($period) {
        case 'last_month': return [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))];
        case 'this_year':  return [date('Y-01-01'), date('Y-12-31')];
        case 'all':        return null;
        case 'custom':
            $from = $_GET['from'] ?? '';
            $to   = $_GET['to'] ?? '';
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) return [date('Y-m-01'), date('Y-m-t')];
            return [$from, $to];
        case 'this_month':
        default:           return [date('Y-m-01'), date('Y-m-t')];
    }
}

const FEES_INVOICE_SQL = "
    SELECT i.id, i.invoice_number, i.period_label, i.amount_due, i.due_date, i.status,
           s.id AS student_id, s.student_ref, CONCAT(s.first_name,' ',s.last_name) AS student_name,
           COALESCE(pp.paid, 0) AS paid,
           CASE WHEN i.status IN ('cancelled','refunded') THEN 0
                ELSE GREATEST(i.amount_due - COALESCE(pp.paid, 0) - i.written_off, 0) END AS balance
    FROM invoices i
    JOIN students s ON s.id = i.student_id
    LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM payments WHERE reconciled = 1 GROUP BY invoice_id) pp
           ON pp.invoice_id = i.id";

function feesInvoiceFilter(): array {
    $where  = ['1=1'];
    $params = [];

    $range = feesPeriodRange($_GET['period'] ?? 'this_month');
    if ($range) { $where[] = 'i.due_date BETWEEN ? AND ?'; array_push($params, $range[0], $range[1]); }

    $status = $_GET['status'] ?? '';
    // Outstanding/Overdue go by the real remaining balance, not just the stored status label
    $owing = "i.status IN ('unpaid','overdue','partial') AND i.amount_due - COALESCE(pp.paid, 0) - i.written_off > 0";
    if ($status === 'outstanding') {
        $where[] = $owing;
    } elseif ($status === 'overdue') {
        $where[] = "$owing AND i.due_date < CURDATE()";
    } elseif (in_array($status, ['unpaid','partial','paid','cancelled'], true)) {
        $where[] = 'i.status = ?'; $params[] = $status;
    }

    $q = trim($_GET['q'] ?? '');
    if ($q !== '') {
        $where[] = "(CONCAT(s.first_name,' ',s.last_name) LIKE ? OR i.invoice_number LIKE ? OR s.student_ref LIKE ?)";
        $p = "%$q%"; array_push($params, $p, $p, $p);
    }

    return [implode(' AND ', $where), $params];
}

// ── AJAX table / CSV export — handled before header.php prints any HTML ──
if (($_GET['ajax'] ?? '') === '1' || ($_GET['export'] ?? '') === 'csv') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    startSecureSession();
    requireLogin();
    $db = getDB();
    [$where, $params] = feesInvoiceFilter();
    $sql = FEES_INVOICE_SQL . " WHERE $where";

    if (($_GET['export'] ?? '') === 'csv') {
        $stmt = $db->prepare("$sql ORDER BY i.due_date DESC, i.id DESC");
        $stmt->execute($params);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="invoices-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Invoice #', 'Student ID', 'Student', 'Period', 'Amount', 'Paid', 'Balance', 'Due Date', 'Status']);
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [$r['invoice_number'], $r['student_ref'], $r['student_name'], $r['period_label'],
                number_format((float) $r['amount_due'], 2, '.', ''), number_format((float) $r['paid'], 2, '.', ''),
                number_format((float) $r['balance'], 2, '.', ''), $r['due_date'], ucfirst($r['status'])]);
        }
        exit;
    }

    $today = date('Y-m-d');
    require_once __DIR__ . '/../includes/datatable-helper.php';
    handleDataTableRequest(
        $db, $sql, $params,
        ['i.invoice_number', 's.student_ref', 'student_name', 'i.period_label', 'i.amount_due', 'paid', 'balance', 'i.due_date', 'i.status'],
        function (array $inv) use ($today): array {
            $balance = (float) $inv['balance'];
            $paid    = (float) $inv['paid'];
            $id      = (int) $inv['id'];

            $dueCell = '<span class="text-nowrap">' . formatDate($inv['due_date']) . '</span>';
            if ($balance > 0 && $inv['due_date'] < $today) {
                $days = (int) ((strtotime($today) - strtotime($inv['due_date'])) / 86400);
                $dueCell = '<span class="text-danger fw-700">' . $dueCell . '</span><div class="small text-danger text-nowrap">' . $days . ' day' . ($days === 1 ? '' : 's') . ' overdue</div>';
            }

            $actions = '';
            if ($balance > 0) {
                $actions .= '<a href="record-payment.php?invoice_id=' . $id . '" class="btn btn-sm btn-success py-0 px-2" style="font-size:.75rem;" title="Record a full or part payment">Pay</a>'
                          . '<a href="reminders.php?invoice_id=' . $id . '" class="btn btn-sm btn-outline-warning py-0 px-2" style="font-size:.75rem;" title="Send reminder"><i class="bi bi-bell"></i></a>';
            }
            $actions .= '<a href="download-invoice.php?id=' . $id . '" target="_blank" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:.75rem;" title="Download PDF"><i class="bi bi-file-earmark-pdf"></i></a>';
            if ($paid <= 0 && !in_array($inv['status'], ['paid', 'partial'], true)) {
                $actions .= '<form method="POST" action="delete-invoice.php" class="d-inline" data-no-ajax="1">'
                          . '<input type="hidden" name="csrf_token" value="' . h(csrfToken()) . '">'
                          . '<input type="hidden" name="id" value="' . $id . '">'
                          . '<button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2" style="font-size:.75rem;" title="Delete invoice" data-confirm="Delete invoice ' . h($inv['invoice_number']) . '? This cannot be undone."><i class="bi bi-trash"></i></button>'
                          . '</form>';
            }

            return [
                '<span class="fw-700 small">' . h($inv['invoice_number']) . '</span>',
                '<span class="badge bg-light text-dark border">' . h($inv['student_ref']) . '</span>',
                '<a href="../students/view.php?id=' . (int) $inv['student_id'] . '" class="text-decoration-none fw-600 text-nowrap">' . h($inv['student_name']) . '</a>',
                '<span class="small text-nowrap">' . h($inv['period_label'] ?: '—') . '</span>',
                formatMoney($inv['amount_due']),
                $paid > 0 ? '<span class="text-success">' . formatMoney($paid) . '</span>' : '<span class="text-muted">—</span>',
                $balance > 0 ? '<span class="fw-700 text-danger">' . formatMoney($balance) . '</span>' : '<span class="text-success fw-600"><i class="bi bi-check2"></i> ' . formatMoney(0) . '</span>',
                $dueCell,
                invoiceStatusBadge($inv['status']),
                '<div class="d-flex gap-1 justify-content-end">' . $actions . '</div>',
            ];
        },
        'i.due_date DESC, i.id DESC'
    );
}

$page_title   = 'All Fee Records';
$page_section = 'fees';
require_once __DIR__ . '/../includes/header.php';

$db = getDB();

// ── Verify / Reject parent BACS claim ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action    = $_POST['action'] ?? '';
    $paymentId = (int)($_POST['payment_id'] ?? 0);

    if ($action === 'verify_bacs' && $paymentId) {
        $pay = $db->prepare('SELECT p.*, i.amount_due, i.status as inv_status FROM payments p JOIN invoices i ON i.id=p.invoice_id WHERE p.id=? AND p.reconciled=0 AND p.method="bacs"');
        $pay->execute([$paymentId]); $pay = $pay->fetch();
        if ($pay) {
            $db->prepare('UPDATE payments SET reconciled=1, notes=CONCAT(COALESCE(notes,"")," [Verified by admin]") WHERE id=?')->execute([$paymentId]);
            // Work out new invoice status
            $totalPaid = (float)$db->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=? AND reconciled=1')->execute([$pay['invoice_id']]) ? $db->lastInsertId() : 0;
            $paidStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=? AND reconciled=1');
            $paidStmt->execute([$pay['invoice_id']]); $totalPaid = (float)$paidStmt->fetchColumn();
            $newStatus = $totalPaid >= (float)$pay['amount_due'] ? 'paid' : ($totalPaid > 0 ? 'partial' : $pay['inv_status']);
            $db->prepare('UPDATE invoices SET status=? WHERE id=?')->execute([$newStatus, $pay['invoice_id']]);
            logActivity('bacs_verified', "Admin verified BACS payment #{$paymentId} for invoice #{$pay['invoice_id']}");
            setFlash('success', 'Bank transfer verified and invoice updated.');
        }
        header('Location: index.php'); exit;
    }

    if ($action === 'reject_bacs' && $paymentId) {
        $db->prepare('DELETE FROM payments WHERE id=? AND reconciled=0 AND method="bacs"')->execute([$paymentId]);
        logActivity('bacs_rejected', "Admin rejected BACS claim #{$paymentId}");
        setFlash('warning', 'Bank transfer claim rejected and removed.');
        header('Location: index.php'); exit;
    }
}
// Pending BACS verifications
$pendingBacs = $db->query("
    SELECT p.*, i.invoice_number, i.amount_due, i.status as inv_status,
           CONCAT(s.first_name,' ',s.last_name) as student_name, s.id as student_id
    FROM payments p
    JOIN invoices i ON i.id = p.invoice_id
    JOIN students s ON s.id = p.student_id
    WHERE p.method='bacs' AND p.reconciled=0
    ORDER BY p.created_at ASC
")->fetchAll();

// Unmatched FreeAgent bank feed transactions (table only exists once migrations/005 is applied)
try {
    $unmatchedBankTx = (int) $db->query("SELECT COUNT(*) FROM bank_transactions WHERE status='unmatched' AND amount > 0")->fetchColumn();
} catch (Throwable $e) {
    $unmatchedBankTx = 0;
}

$period = $_GET['period'] ?? 'this_month';
if (!in_array($period, ['this_month', 'last_month', 'this_year', 'all', 'custom'], true)) $period = 'this_month';
$range  = feesPeriodRange($period);
$fStatus = $_GET['status'] ?? '';
$search  = trim($_GET['q'] ?? '');
$today   = date('Y-m-d');

$periodLabels = ['this_month' => 'This month', 'last_month' => 'Last month', 'this_year' => 'This year', 'all' => 'All time', 'custom' => 'Custom range'];
$periodText = $range ? formatDate($range[0]) . ' – ' . formatDate($range[1]) : 'All time';

// Invoices due in the selected period: what was billed, how much of it is paid, per-status counts
$rangeWhere  = $range ? 'WHERE i.due_date BETWEEN ? AND ?' : '';
$rangeParams = $range ?: [];
$periodStmt = $db->prepare("
    SELECT
      COUNT(CASE WHEN status NOT IN ('cancelled','refunded') THEN 1 END)                 AS invoiced_count,
      COALESCE(SUM(CASE WHEN status NOT IN ('cancelled','refunded') THEN amount_due END),0) AS invoiced_sum,
      COALESCE(SUM(CASE WHEN status NOT IN ('cancelled','refunded') THEN LEAST(paid, amount_due) END),0) AS settled_sum,
      COALESCE(SUM(balance),0) AS balance_sum,
      COUNT(*) AS all_count,
      COUNT(CASE WHEN status IN ('unpaid','overdue','partial') AND balance > 0 THEN 1 END) AS outstanding_count,
      COUNT(CASE WHEN status = 'unpaid'  THEN 1 END) AS unpaid_count,
      COUNT(CASE WHEN status = 'partial' THEN 1 END) AS partial_count,
      COUNT(CASE WHEN status IN ('unpaid','overdue','partial') AND balance > 0 AND due_date < CURDATE() THEN 1 END) AS overdue_count,
      COUNT(CASE WHEN status = 'paid'    THEN 1 END) AS paid_count
    FROM (" . FEES_INVOICE_SQL . " $rangeWhere) i");
$periodStmt->execute($rangeParams);
$ps = array_map('floatval', $periodStmt->fetch() ?: []);
$collectionRate = $ps['invoiced_sum'] > 0 ? round($ps['settled_sum'] / $ps['invoiced_sum'] * 100) : 0;

// Money actually received in the period (by payment date — includes payments against older invoices)
$collectedStmt = $db->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(amount),0) AS total FROM payments WHERE reconciled = 1' . ($range ? ' AND payment_date BETWEEN ? AND ?' : ''));
$collectedStmt->execute($rangeParams);
$collected = $collectedStmt->fetch();

// Everything still owed right now, regardless of period
$owed = $db->query("
    SELECT COUNT(*) AS n, COALESCE(SUM(balance),0) AS total,
           COUNT(CASE WHEN due_date < CURDATE() THEN 1 END) AS overdue_n,
           COALESCE(SUM(CASE WHEN due_date < CURDATE() THEN balance END),0) AS overdue_total,
           COUNT(DISTINCT student_id) AS students
    FROM (" . FEES_INVOICE_SQL . " WHERE i.status IN ('unpaid','overdue','partial')) i
    WHERE balance > 0")->fetch();

// Who owes the most right now — the chase list
$topDebtors = $db->query("
    SELECT student_id, student_ref, student_name, COUNT(*) AS n, SUM(balance) AS total, MIN(due_date) AS oldest_due
    FROM (" . FEES_INVOICE_SQL . " WHERE i.status IN ('unpaid','overdue','partial')) i
    WHERE balance > 0
    GROUP BY student_id, student_ref, student_name
    ORDER BY total DESC
    LIMIT 8")->fetchAll();

// Collection by centre for the period
$centreStmt = $db->prepare("
    SELECT s.centre, SUM(i.amount_due) AS total_due, SUM(LEAST(i.paid, i.amount_due)) AS received
    FROM (" . FEES_INVOICE_SQL . " $rangeWhere) i
    JOIN students s ON s.id = i.student_id
    WHERE i.status NOT IN ('cancelled','refunded')
    GROUP BY s.centre
    ORDER BY total_due DESC");
$centreStmt->execute($rangeParams);
$centreStats = $centreStmt->fetchAll();
?>

<div class="page-header">
  <h1><i class="bi bi-receipt me-2" style="color:var(--gold);"></i>All Fee Records</h1>
  <div class="d-flex gap-2 flex-wrap align-items-center">
    <a href="monthly.php" class="btn btn-sm btn-dark"><i class="bi bi-calendar2-check me-1"></i>Monthly Fees</a>
    <?php if (autoInvoicingEnabled()): ?>
    <?= cronStatusBadge('auto_invoices') ?>
    <a href="create-invoice.php" class="btn btn-sm btn-outline-dark"><i class="bi bi-plus-lg me-1"></i>Create Invoice</a>
    <?php endif; ?>
    <a href="record-payment.php" class="btn btn-sm btn-success"><i class="bi bi-cash-stack me-1"></i>Record Payment</a>
    <a href="bank-transactions.php" class="btn btn-sm btn-outline-success position-relative">
      <i class="bi bi-bank me-1"></i>Bank Transactions
      <?php if ($unmatchedBankTx > 0): ?><span class="badge bg-warning text-dark ms-1"><?= $unmatchedBankTx ?></span><?php endif; ?>
    </a>
    <?php if (autoInvoicingEnabled()): ?>
    <a href="../cron/auto-invoices.php" class="btn btn-sm btn-outline-info" data-confirm="Run automated invoice generation for all active plans?"><i class="bi bi-gear-wide-connected me-1"></i>Run Auto-Gen</a>
    <?php endif; ?>
  </div>
</div>

<!-- ── Pending Bank Transfer Verifications ──────────────────────────────── -->
<?php if (!empty($pendingBacs)): ?>
<div class="card border-warning mb-4" style="border-radius:14px;overflow:hidden;">
  <div class="card-header d-flex align-items-center gap-2" style="background:#fffbeb;border-bottom:1px solid #fde68a;padding:14px 20px;">
    <i class="bi bi-hourglass-split text-warning fs-5"></i>
    <strong class="text-warning-emphasis" style="font-size:.92rem;">Bank Transfer Verifications Pending</strong>
    <span class="badge bg-warning text-dark ms-1"><?= count($pendingBacs) ?></span>
    <span class="ms-auto text-muted small">Parents have claimed these bank transfers — verify once you see the funds in your account.</span>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0" style="font-size:.86rem;">
        <thead style="background:#fef9eb;">
          <tr>
            <th class="ps-3">Student</th>
            <th>Invoice</th>
            <th>Amount</th>
            <th>Claimed Payment Date</th>
            <th>Bank Ref</th>
            <th>Notes</th>
            <th>Claimed At</th>
            <th class="pe-3">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pendingBacs as $p): ?>
          <tr>
            <td class="ps-3 fw-600"><a href="../students/view.php?id=<?= $p['student_id'] ?>" class="text-decoration-none"><?= h($p['student_name']) ?></a></td>
            <td class="fw-700"><?= h($p['invoice_number']) ?></td>
            <td class="fw-700 text-success"><?= formatMoney($p['amount']) ?></td>
            <td><?= formatDate($p['payment_date']) ?></td>
            <td><?= $p['reference'] ? '<code>'.h($p['reference']).'</code>' : '<span class="text-muted">—</span>' ?></td>
            <td class="text-muted"><?= h($p['notes'] ?? '—') ?></td>
            <td class="text-muted small"><?= formatDate($p['created_at'], true) ?></td>
            <td class="pe-3">
              <form method="POST" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="action" value="verify_bacs">
                <input type="hidden" name="payment_id" value="<?= $p['id'] ?>">
                <button class="btn btn-sm btn-success py-0 fw-700" style="font-size:.75rem;" data-confirm="Verify this BACS payment and mark invoice as paid?"><i class="bi bi-check-lg me-1"></i>Verify</button>
              </form>
              <form method="POST" class="d-inline ms-1">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="action" value="reject_bacs">
                <input type="hidden" name="payment_id" value="<?= $p['id'] ?>">
                <button class="btn btn-sm btn-outline-danger py-0" style="font-size:.75rem;" data-confirm="Reject this claim? The payment record will be deleted."><i class="bi bi-x-lg me-1"></i>Reject</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Period selector -->
<div class="d-flex flex-wrap align-items-end gap-2 mb-3">
  <div>
    <label class="form-label small fw-600 mb-1">Period</label>
    <select id="periodSelect" class="form-select form-select-sm" style="min-width:160px;">
      <?php foreach ($periodLabels as $k => $l): ?>
        <option value="<?= $k ?>" <?= $period === $k ? 'selected' : '' ?>><?= $l ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div id="customRange" class="d-flex gap-2 align-items-end <?= $period === 'custom' ? '' : 'd-none' ?>">
    <div><label class="form-label small fw-600 mb-1">From</label><input type="date" id="periodFrom" class="form-control form-control-sm" value="<?= h($range[0] ?? '') ?>"></div>
    <div><label class="form-label small fw-600 mb-1">To</label><input type="date" id="periodTo" class="form-control form-control-sm" value="<?= h($range[1] ?? '') ?>"></div>
    <button type="button" id="periodApply" class="btn btn-sm btn-dark">Apply</button>
  </div>
  <div class="small text-muted ms-1 mb-1"><i class="bi bi-calendar3 me-1"></i><?= h($periodText) ?></div>
</div>

<!-- KPI cards -->
<div class="row g-3 mb-4">
  <div class="col-6 col-xl-3">
    <div class="stat-card h-100">
      <div class="stat-label">Invoiced <span class="text-muted fw-400">· <?= h($periodLabels[$period]) ?></span></div>
      <div class="stat-value" style="font-size:1.5rem;"><?= formatMoney($ps['invoiced_sum']) ?></div>
      <div class="small text-muted mb-2"><?= (int) $ps['invoiced_count'] ?> invoice<?= $ps['invoiced_count'] == 1 ? '' : 's' ?> due</div>
      <div class="progress" style="height:6px;" title="<?= $collectionRate ?>% of this period's invoices paid">
        <div class="progress-bar bg-success" style="width:<?= $collectionRate ?>%;"></div>
      </div>
      <div class="small mt-1"><span class="fw-700 text-success"><?= $collectionRate ?>%</span> <span class="text-muted">paid · <?= formatMoney($ps['balance_sum']) ?> left</span></div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card h-100">
      <div class="stat-label">Received <span class="text-muted fw-400">· <?= h($periodLabels[$period]) ?></span></div>
      <div class="stat-value text-success" style="font-size:1.5rem;"><?= formatMoney($collected['total']) ?></div>
      <div class="small text-muted"><?= (int) $collected['n'] ?> payment<?= $collected['n'] == 1 ? '' : 's' ?> received</div>
      <div class="small text-muted mt-2">By payment date, incl. part payments</div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <a href="#" class="text-decoration-none js-quick-filter" data-period="all" data-status="outstanding">
      <div class="stat-card h-100">
        <div class="stat-label">Total Outstanding <span class="text-muted fw-400">· all time</span></div>
        <div class="stat-value" style="font-size:1.5rem;color:#e65100;"><?= formatMoney($owed['total']) ?></div>
        <div class="small text-muted"><?= (int) $owed['n'] ?> invoice<?= $owed['n'] == 1 ? '' : 's' ?> · <?= (int) $owed['students'] ?> student<?= $owed['students'] == 1 ? '' : 's' ?></div>
        <div class="small mt-2" style="color:#e65100;">View all unpaid <i class="bi bi-arrow-right"></i></div>
      </div>
    </a>
  </div>
  <div class="col-6 col-xl-3">
    <a href="#" class="text-decoration-none js-quick-filter" data-period="all" data-status="overdue">
      <div class="stat-card h-100">
        <div class="stat-label">Overdue <span class="text-muted fw-400">· past due date</span></div>
        <div class="stat-value text-danger" style="font-size:1.5rem;"><?= formatMoney($owed['overdue_total']) ?></div>
        <div class="small text-danger"><?= (int) $owed['overdue_n'] ?> invoice<?= $owed['overdue_n'] == 1 ? '' : 's' ?></div>
        <div class="small text-danger mt-2">Chase now <i class="bi bi-arrow-right"></i></div>
      </div>
    </a>
  </div>
</div>

<div class="row g-3 mb-4">
  <!-- Who owes the most -->
  <div class="col-lg-<?= !empty($centreStats) ? '7' : '12' ?>">
    <div class="stat-card h-100">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <div class="fw-700" style="font-size:.92rem;"><i class="bi bi-person-exclamation me-1"></i>Biggest Balances Owed</div>
        <?php if ($unmatchedBankTx > 0): ?>
          <a href="bank-transactions.php" class="small text-decoration-none"><i class="bi bi-bank2 me-1"></i><?= $unmatchedBankTx ?> bank payment<?= $unmatchedBankTx == 1 ? '' : 's' ?> to match</a>
        <?php endif; ?>
      </div>
      <?php if (empty($topDebtors)): ?>
        <div class="text-muted small py-3 text-center"><i class="bi bi-emoji-smile me-1"></i>Nothing outstanding — everyone's paid up.</div>
      <?php else: ?>
        <table class="table table-sm mb-0" style="font-size:.85rem;">
          <thead><tr><th>Student ID</th><th>Student</th><th class="text-center">Invoices</th><th>Oldest Due</th><th class="text-end">Balance</th></tr></thead>
          <tbody>
            <?php foreach ($topDebtors as $d): ?>
              <tr>
                <td><span class="badge bg-light text-dark border"><?= h($d['student_ref']) ?></span></td>
                <td><a href="#" class="text-decoration-none fw-600 js-quick-filter" data-period="all" data-status="outstanding" data-q="<?= h($d['student_ref']) ?>"><?= h($d['student_name']) ?></a></td>
                <td class="text-center"><?= (int) $d['n'] ?></td>
                <td class="<?= $d['oldest_due'] < $today ? 'text-danger fw-600' : '' ?>"><?= formatDate($d['oldest_due']) ?></td>
                <td class="text-end fw-700 text-danger"><?= formatMoney($d['total']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!empty($centreStats)): ?>
  <!-- Collection by centre -->
  <div class="col-lg-5">
    <div class="stat-card h-100">
      <div class="fw-700 mb-3" style="font-size:.92rem;"><i class="bi bi-geo-alt me-1"></i>Collection by Centre <span class="text-muted small fw-400">(<?= h(strtolower($periodLabels[$period])) ?>)</span></div>
      <?php foreach ($centreStats as $c): ?>
        <?php $due = (float) $c['total_due']; $received = (float) $c['received']; $pct = $due > 0 ? round($received / $due * 100) : 0; ?>
        <div class="mb-3">
          <div class="d-flex justify-content-between small mb-1">
            <span class="fw-600"><?= h($c['centre'] ?: 'Unassigned') ?></span>
            <span class="text-muted"><?= $pct ?>% — <?= formatMoney($received) ?> of <?= formatMoney($due) ?></span>
          </div>
          <div class="progress" style="height:8px;border-radius:4px;"><div class="progress-bar bg-success" style="width:<?= $pct ?>%;"></div></div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- Status quick filters -->
<div class="d-flex flex-wrap gap-2 mb-2" id="statusPills">
  <?php
    $pills = [
      ''            => ['All',         (int) $ps['all_count'],         'secondary'],
      'outstanding' => ['Outstanding', (int) $ps['outstanding_count'], 'warning'],
      'unpaid'      => ['Unpaid',      (int) $ps['unpaid_count'],      'warning'],
      'partial'     => ['Part paid',   (int) $ps['partial_count'],     'info'],
      'overdue'     => ['Overdue',     (int) $ps['overdue_count'],     'danger'],
      'paid'        => ['Paid',        (int) $ps['paid_count'],        'success'],
    ];
  ?>
  <?php foreach ($pills as $k => [$label, $count, $color]): ?>
    <button type="button" class="btn btn-sm <?= $fStatus === $k ? "btn-$color" : "btn-outline-$color" ?> js-status-pill" data-status="<?= $k ?>" data-color="<?= $color ?>">
      <?= $label ?> <span class="badge bg-white text-dark ms-1"><?= $count ?></span>
    </button>
  <?php endforeach; ?>
</div>

<!-- Search + export (table reloads live as you type) -->
<div class="stat-card mb-3">
  <div class="row g-2 align-items-center">
    <div class="col-sm-6 col-lg-5">
      <div class="input-group input-group-sm">
        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
        <input type="search" id="feesSearch" data-dt-filter="q" class="form-control" placeholder="Search student name, TPA ID or invoice number…" value="<?= h($search) ?>">
      </div>
    </div>
    <div class="col-sm-auto ms-sm-auto">
      <a href="#" id="exportCsv" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>Export CSV</a>
    </div>
  </div>
  <input type="hidden" id="statusFilter" data-dt-filter="status" value="<?= h($fStatus) ?>">
  <input type="hidden" data-dt-filter="period" value="<?= h($period) ?>">
  <input type="hidden" data-dt-filter="from" value="<?= h($range[0] ?? '') ?>">
  <input type="hidden" data-dt-filter="to" value="<?= h($range[1] ?? '') ?>">
</div>

<div class="tpa-table table-responsive mb-3">
  <table class="table table-hover mb-0 dt-table-ajax align-middle" data-ajax-url="?ajax=1" data-order-col="7" data-order-dir="desc" style="font-size:.88rem;">
    <thead><tr><th>Invoice #</th><th>Student ID</th><th>Student</th><th>Period</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Due</th><th>Status</th><th class="no-sort"></th></tr></thead>
    <tbody></tbody>
  </table>
</div>

<?php
$extra_js = <<<'JS'
<script>
(function () {
  const reloadWith = changes => {
    const params = new URLSearchParams(window.location.search);
    Object.entries(changes).forEach(([k, v]) => v === null || v === '' ? params.delete(k) : params.set(k, v));
    window.location.search = params.toString();
  };

  const periodSel = document.getElementById('periodSelect');
  periodSel.addEventListener('change', () => {
    if (periodSel.value === 'custom') { document.getElementById('customRange').classList.remove('d-none'); return; }
    reloadWith({ period: periodSel.value, from: null, to: null });
  });
  document.getElementById('periodApply').addEventListener('click', () => {
    reloadWith({ period: 'custom', from: document.getElementById('periodFrom').value, to: document.getElementById('periodTo').value });
  });

  // Status pills only filter the table (live), no page reload
  const statusInput = document.getElementById('statusFilter');
  document.querySelectorAll('.js-status-pill').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('.js-status-pill').forEach(b => {
        b.classList.remove('btn-' + b.dataset.color);
        b.classList.add('btn-outline-' + b.dataset.color);
      });
      btn.classList.remove('btn-outline-' + btn.dataset.color);
      btn.classList.add('btn-' + btn.dataset.color);
      statusInput.value = btn.dataset.status;
      statusInput.dispatchEvent(new Event('change'));
    });
  });

  // Cards / debtor rows that jump to a filtered view (may change period → reload)
  document.querySelectorAll('.js-quick-filter').forEach(a => {
    a.addEventListener('click', e => {
      e.preventDefault();
      reloadWith({ period: a.dataset.period, status: a.dataset.status, q: a.dataset.q || null, from: null, to: null });
    });
  });

  document.getElementById('exportCsv').addEventListener('click', e => {
    e.preventDefault();
    const params = new URLSearchParams();
    document.querySelectorAll('[data-dt-filter]').forEach(f => { if (f.value) params.set(f.dataset.dtFilter, f.value); });
    params.set('export', 'csv');
    window.location.href = 'index.php?' + params.toString();
  });
})();
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
?>
