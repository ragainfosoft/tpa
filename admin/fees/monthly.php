<?php
// =====================================================
// TPA IMS — Monthly Fees (expected vs received reconciliation)
//
// Staff enter what each student is expected to pay for a month, money
// received (bank matches / cash) is recorded against it, and each
// student/month is Paid, Unpaid (due by the 10th), Late (11th–15th) or
// Overdue (after the 15th). Nothing here is ever sent to parents.
// =====================================================

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
startSecureSession();
requireRole(['admin', 'staff', 'branch_manager']);
$db = getDB();

// Selected month (?m=YYYY-MM). Default: this month — fees are paid in advance.
$monthStart = feeMonthStart(preg_match('/^\d{4}-\d{2}$/', $_REQUEST['m'] ?? '') ? $_REQUEST['m'] : date('Y-m'));
$prevMonth  = date('Y-m-01', strtotime("$monthStart -1 month"));
$nextMonth  = date('Y-m-01', strtotime("$monthStart +1 month"));
$monthLabel = feeMonthLabel($monthStart);
$dueDate    = feeMonthDueDate($monthStart);
$overdueDate = feeMonthOverdueDate($monthStart);

// One row per student for the month: active students, plus anyone who has a record that month.
function monthlyBaseSql(): string {
    global $monthStart;
    $m = "'" . feeMonthStart($monthStart) . "'";
    return "SELECT * FROM (
        SELECT s.id AS student_id, s.student_ref, CONCAT(s.first_name,' ',s.last_name) AS student_name, s.centre,
               s.status AS student_status, s.credit_balance,
               i.id AS invoice_id, i.amount_due, i.written_off, i.writeoff_note, i.due_date,
               COALESCE(pp.paid, 0) AS paid, pp.first_paid, pp.last_paid,
               CASE WHEN i.id IS NULL THEN NULL ELSE " . FEE_BALANCE_SQL . " END AS balance,
               " . feeStatusSql($m) . " AS fee_status,
               (SELECT pi.amount_due FROM invoices pi WHERE pi.student_id = s.id AND pi.billing_month = ?
                  AND pi.status NOT IN ('cancelled','refunded') ORDER BY pi.id DESC LIMIT 1) AS prev_amount
        FROM students s
        LEFT JOIN invoices i ON i.student_id = s.id AND i.billing_month = ? AND i.status NOT IN ('cancelled','refunded')
        " . FEE_PAID_JOIN . "
        WHERE s.status = 'active' OR i.id IS NOT NULL
    ) x";
}

function monthlyFilter(string $monthStart, string $prevMonth): array {
    $where  = ['1=1'];
    $params = [$prevMonth, $monthStart];
    $status = $_GET['status'] ?? '';
    if ($status === 'paid') {
        $where[] = "x.fee_status IN ('paid','paid_late','written_off')";
    } elseif ($status === 'outstanding') {
        $where[] = "x.fee_status IN ('unpaid','late','overdue')";
    } elseif ($status === 'late') {
        $where[] = "x.fee_status IN ('paid_late','late')";
    } elseif ($status !== '' && isset(feeStatuses()[$status])) {
        $where[] = 'x.fee_status = ?'; $params[] = $status;
    }
    $q = trim($_GET['q'] ?? '');
    if ($q !== '') {
        $where[] = '(x.student_name LIKE ? OR x.student_ref LIKE ?)';
        array_push($params, "%$q%", "%$q%");
    }
    $centre = $_GET['centre'] ?? '';
    if ($centre !== '') { $where[] = 'x.centre = ?'; $params[] = $centre; }
    return [monthlyBaseSql() . ' WHERE ' . implode(' AND ', $where), $params];
}

function monthlyJson(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ── POST actions (JSON) ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf(false)) monthlyJson(['ok' => false, 'error' => 'Session expired — please refresh the page.'], 400);
    $action    = $_POST['action'] ?? '';
    $studentId = (int) ($_POST['student_id'] ?? 0);
    $invoiceId = (int) ($_POST['invoice_id'] ?? 0);

    try {
        if ($action === 'set_expected') {
            $raw = trim((string) ($_POST['amount'] ?? ''));
            if ($raw !== '' && (!is_numeric($raw) || (float) $raw < 0)) monthlyJson(['ok' => false, 'error' => 'Enter a valid amount.'], 422);
            // Blank = remove the month's fee. 0 = "no fee this month" (e.g. absent all month):
            // the record is kept so the student is not shown as unpaid / late / overdue.
            $amount = $raw === '' ? 0.0 : round((float) $raw, 2);

            $stu = $db->prepare('SELECT id, student_ref FROM students WHERE id = ?');
            $stu->execute([$studentId]);
            if (!$stu->fetch()) monthlyJson(['ok' => false, 'error' => 'Student not found.'], 404);

            $ex = $db->prepare("SELECT i.id, i.invoice_number, (SELECT COUNT(*) FROM payments p WHERE p.invoice_id = i.id) AS n_pay
                                FROM invoices i WHERE i.student_id = ? AND i.billing_month = ? AND i.status NOT IN ('cancelled','refunded')
                                ORDER BY i.id DESC LIMIT 1");
            $ex->execute([$studentId, $monthStart]);
            $existing = $ex->fetch();

            if ($raw === '') {
                if ($existing) {
                    if ((int) $existing['n_pay'] > 0) monthlyJson(['ok' => false, 'error' => 'Payments are already recorded for this month — the amount can\'t be cleared.'], 422);
                    $db->prepare('UPDATE bank_transactions SET suggested_invoice_id = NULL WHERE suggested_invoice_id = ?')->execute([$existing['id']]);
                    $db->prepare('DELETE FROM invoices WHERE id = ?')->execute([$existing['id']]);
                    logActivity('fee_month_cleared', "Cleared {$monthLabel} expected fee for student #{$studentId}");
                }
                monthlyJson(['ok' => true]);
            }

            if ($existing) {
                $db->prepare('UPDATE invoices SET amount = ?, discount = 0, amount_due = ?, due_date = ?, updated_at = NOW() WHERE id = ?')
                   ->execute([$amount, $amount, $dueDate, $existing['id']]);
                $id = (int) $existing['id'];
            } else {
                $db->prepare("INSERT INTO invoices (invoice_number, student_id, amount, discount, amount_due, period_label, billing_month, due_date, status, created_by)
                              VALUES (?,?,?,0,?,?,?,?,'unpaid',?)")
                   ->execute([generateInvoiceNumber(), $studentId, $amount, $amount, $monthLabel, $monthStart, $dueDate, currentUserId() ?: null]);
                $id = (int) $db->lastInsertId();
            }
            recalcInvoiceStatus($db, $id);
            logActivity('fee_month_set', $amount > 0
                ? "Set {$monthLabel} expected fee for student #{$studentId} to £" . number_format($amount, 2)
                : "Marked {$monthLabel} as no fee for student #{$studentId}");
            monthlyJson(['ok' => true, 'invoice_id' => $id]);
        }

        if ($action === 'copy_last') {
            $rows = $db->prepare("SELECT s.id, (SELECT pi.amount_due FROM invoices pi WHERE pi.student_id = s.id AND pi.billing_month = ?
                                       AND pi.status NOT IN ('cancelled','refunded') ORDER BY pi.id DESC LIMIT 1) AS prev_amount
                                  FROM students s
                                  WHERE s.status = 'active'
                                    AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.student_id = s.id AND i.billing_month = ? AND i.status NOT IN ('cancelled','refunded'))");
            $rows->execute([$prevMonth, $monthStart]);
            $ins = $db->prepare("INSERT INTO invoices (invoice_number, student_id, amount, discount, amount_due, period_label, billing_month, due_date, status, created_by)
                                 VALUES (?,?,?,0,?,?,?,?,'unpaid',?)");
            $n = 0;
            $db->beginTransaction();
            foreach ($rows->fetchAll() as $r) {
                if ((float) $r['prev_amount'] <= 0) continue;
                $ins->execute([generateInvoiceNumber(), $r['id'], $r['prev_amount'], $r['prev_amount'], $monthLabel, $monthStart, $dueDate, currentUserId() ?: null]);
                recalcInvoiceStatus($db, (int) $db->lastInsertId());
                $n++;
            }
            $db->commit();
            logActivity('fee_month_copied', "Copied {$n} expected fees from " . feeMonthLabel($prevMonth) . " into {$monthLabel}");
            monthlyJson(['ok' => true, 'message' => "Filled {$n} student" . ($n === 1 ? '' : 's') . " with last month's amount."]);
        }

        if ($action === 'record_any') {
            $fm     = feeMonthStart((string) ($_POST['fee_month'] ?? ''));
            $amount = round((float) ($_POST['amount'] ?? 0), 2);
            $date   = $_POST['payment_date'] ?? date('Y-m-d');
            $method = $_POST['method'] ?? 'cash';
            $note   = trim((string) ($_POST['note'] ?? ''));
            if (!$studentId) monthlyJson(['ok' => false, 'error' => 'Choose a student.'], 422);
            if ($amount <= 0) monthlyJson(['ok' => false, 'error' => 'Enter the amount received.'], 422);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) monthlyJson(['ok' => false, 'error' => 'Enter a valid date.'], 422);
            if (!isset(feePaymentMethods()[$method])) $method = 'cash';

            $db->beginTransaction();
            $ex = $db->prepare("SELECT id FROM invoices WHERE student_id = ? AND billing_month = ? AND status NOT IN ('cancelled','refunded') ORDER BY id DESC LIMIT 1");
            $ex->execute([$studentId, $fm]);
            $invId = (int) $ex->fetchColumn();
            if (!$invId) {
                // No expected fee entered for that month yet — create it now
                $expected = round((float) ($_POST['expected'] ?? 0), 2);
                if ($expected <= 0) $expected = $amount;
                $db->prepare("INSERT INTO invoices (invoice_number, student_id, amount, discount, amount_due, period_label, billing_month, due_date, status, created_by)
                              VALUES (?,?,?,0,?,?,?,?,'unpaid',?)")
                   ->execute([generateInvoiceNumber(), $studentId, $expected, $expected, feeMonthLabel($fm), $fm, feeMonthDueDate($fm), currentUserId() ?: null]);
                $invId = (int) $db->lastInsertId();
            }
            $ref = mb_substr(trim((string) ($_POST['reference'] ?? '')), 0, 100);
            applyFeeAllocations($db, [[$invId, $amount]], $date, $method, null,
                                $note !== '' ? $note : (feePaymentMethods()[$method] . ' payment'), currentUserId() ?: null, 0, null, $ref !== '' ? $ref : null);
            $db->commit();
            logActivity('payment_recorded', "Recorded £" . number_format($amount, 2) . ' (' . feePaymentMethods()[$method] . ') for ' . feeMonthLabel($fm) . " fee, student #{$studentId}");
            monthlyJson(['ok' => true, 'message' => 'Payment of £' . number_format($amount, 2) . ' recorded for ' . feeMonthLabel($fm) . '.']);
        }

        if ($action === 'move_payment' || $action === 'delete_payment') {
            $pid = (int) ($_POST['payment_id'] ?? 0);
            $pq = $db->prepare('SELECT p.*, i.billing_month FROM payments p LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ?');
            $pq->execute([$pid]);
            $pay = $pq->fetch();
            if (!$pay) monthlyJson(['ok' => false, 'error' => 'Payment not found.'], 404);
            $db->beginTransaction();
            if ($action === 'move_payment') {
                $to = (string) ($_POST['to_month'] ?? '');
                if (!preg_match('/^\d{4}-\d{2}$/', $to)) { $db->rollBack(); monthlyJson(['ok' => false, 'error' => 'Choose a month.'], 422); }
                $exp = trim((string) ($_POST['expected'] ?? ''));
                $msg = moveFeePayment($db, $pid, $to, $exp !== '' ? (float) $exp : null);
            } else {
                if ($pay['bank_transaction_id']) { $db->rollBack(); monthlyJson(['ok' => false, 'error' => 'This came from a bank transfer — use "Undo match" on Bank Transactions, or move it to another month.'], 422); }
                $db->prepare('DELETE FROM payments WHERE id = ?')->execute([$pid]);
                if ($pay['invoice_id']) recalcInvoiceStatus($db, (int) $pay['invoice_id']);
                $msg = 'Deleted £' . number_format((float) $pay['amount'], 2) . ' ' . (feePaymentMethods()[$pay['method']] ?? $pay['method']) . ' payment of ' . formatDate($pay['payment_date']);
            }
            $db->commit();
            logActivity($action === 'move_payment' ? 'payment_moved' : 'payment_deleted', "Payment #{$pid} (student #{$pay['student_id']}): {$msg}");
            monthlyJson(['ok' => true, 'message' => $msg . '.']);
        }

        // Remaining actions act on one existing fee record
        $inv = $db->prepare("SELECT i.*, COALESCE(pp.paid,0) AS paid, " . FEE_BALANCE_SQL . " AS balance
                             FROM invoices i " . FEE_PAID_JOIN . " WHERE i.id = ?");
        $inv->execute([$invoiceId]);
        $inv = $inv->fetch();
        if (!$inv) monthlyJson(['ok' => false, 'error' => 'Fee record not found.'], 404);

        if ($action === 'record_payment') {
            $amount = round((float) ($_POST['amount'] ?? 0), 2);
            $date   = $_POST['payment_date'] ?? date('Y-m-d');
            $method = $_POST['method'] ?? 'cash';
            if ($amount <= 0) monthlyJson(['ok' => false, 'error' => 'Enter the amount received.'], 422);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) monthlyJson(['ok' => false, 'error' => 'Enter a valid date.'], 422);
            if (!isset(feePaymentMethods()[$method])) $method = 'cash';
            $note = trim((string) ($_POST['note'] ?? ''));
            $db->beginTransaction();
            $ref = mb_substr(trim((string) ($_POST['reference'] ?? '')), 0, 100);
            applyFeeAllocations($db, [[(int) $inv['id'], $amount]], $date, $method, null,
                                $note !== '' ? $note : 'Recorded on Monthly Fees', currentUserId() ?: null, 0, null, $ref !== '' ? $ref : null);
            $db->commit();
            logActivity('payment_recorded', "Recorded £" . number_format($amount, 2) . " ({$method}) against {$inv['period_label']} fee for student #{$inv['student_id']}");
            monthlyJson(['ok' => true]);
        }

        if ($action === 'writeoff') {
            $note = trim((string) ($_POST['note'] ?? ''));
            if ($note === '') monthlyJson(['ok' => false, 'error' => 'Add a note explaining the difference.'], 422);
            $bal = (float) $inv['balance'];
            if ($bal <= 0.005) monthlyJson(['ok' => false, 'error' => 'Nothing left to write off.'], 422);
            $db->prepare('UPDATE invoices SET written_off = written_off + ?, writeoff_note = ? WHERE id = ?')
               ->execute([round($bal, 2), mb_substr($note, 0, 255), $inv['id']]);
            recalcInvoiceStatus($db, (int) $inv['id']);
            logActivity('fee_written_off', "Wrote off £" . number_format($bal, 2) . " on {$inv['period_label']} fee for student #{$inv['student_id']}: {$note}");
            monthlyJson(['ok' => true]);
        }

        if ($action === 'undo_writeoff') {
            $db->prepare('UPDATE invoices SET written_off = 0, writeoff_note = NULL WHERE id = ?')->execute([$inv['id']]);
            recalcInvoiceStatus($db, (int) $inv['id']);
            logActivity('fee_writeoff_undone', "Undid write-off on {$inv['period_label']} fee for student #{$inv['student_id']}");
            monthlyJson(['ok' => true]);
        }

        monthlyJson(['ok' => false, 'error' => 'Unknown action.'], 400);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('monthly.php: ' . $e->getMessage());
        monthlyJson(['ok' => false, 'error' => 'Could not save: ' . $e->getMessage()], 500);
    }
}

// ── Month summary (also served as HTML partial for live refresh) ────────────
function monthlySummary(PDO $db, string $monthStart, string $prevMonth): array {
    $st = $db->prepare('SELECT fee_status, COUNT(*) AS n, COUNT(invoice_id) AS with_fee, COALESCE(SUM(amount_due),0) AS expected,
                               COALESCE(SUM(paid),0) AS received, COALESCE(SUM(GREATEST(balance,0)),0) AS outstanding,
                               COALESCE(SUM(written_off),0) AS written_off, SUM(paid > 0) AS part
                        FROM (' . monthlyBaseSql() . ') y GROUP BY fee_status');
    $st->execute([$prevMonth, $monthStart]);
    $blank = ['n' => 0, 'with_fee' => 0, 'expected' => 0.0, 'received' => 0.0, 'outstanding' => 0.0, 'written_off' => 0.0, 'part' => 0];
    $sum = ['counts' => array_fill_keys(array_keys(feeStatuses()), 0), 'groups' => array_fill_keys(['paid', 'unpaid', 'late', 'overdue', 'no_fee'], $blank),
            'expected' => 0, 'received' => 0, 'outstanding' => 0, 'students' => 0, 'with_fee' => 0];
    foreach ($st->fetchAll() as $r) {
        $sum['counts'][$r['fee_status']] = (int) $r['n'];
        $sum['students'] += (int) $r['n'];
        $sum['with_fee'] += (int) $r['with_fee'];
        $sum['expected'] += (float) $r['expected'];
        $sum['received'] += (float) $r['received'];
        $sum['outstanding'] += (float) $r['outstanding'];
        // Card groups overlap: Paid / Unpaid split everyone; Late = missed the due day
        // (paid late, or still unpaid until the overdue day); Overdue = still unpaid after it.
        $in = ['paid' => ['paid', 'paid_late', 'written_off'], 'unpaid' => ['unpaid', 'late', 'overdue'],
               'late' => ['paid_late', 'late'], 'overdue' => ['overdue'], 'no_fee' => ['no_fee']];
        foreach ($in as $g => $statuses) {
            if (!in_array($r['fee_status'], $statuses, true)) continue;
            foreach (['n', 'with_fee', 'part'] as $k) $sum['groups'][$g][$k] += (int) $r[$k];
            foreach (['expected', 'received', 'outstanding', 'written_off'] as $k) $sum['groups'][$g][$k] += (float) $r[$k];
        }
    }
    $sum['rate'] = $sum['expected'] > 0 ? min(100, round($sum['received'] / $sum['expected'] * 100)) : 0;

    // Per centre: active students and this month's money
    $cs = $db->prepare("SELECT COALESCE(NULLIF(centre,''), 'No centre') AS centre,
                               SUM(student_status = 'active') AS active,
                               COUNT(invoice_id) AS with_fee,
                               COALESCE(SUM(amount_due),0) AS expected, COALESCE(SUM(paid),0) AS received,
                               COALESCE(SUM(GREATEST(balance,0)),0) AS owed,
                               SUM(fee_status IN ('paid','paid_late','written_off')) AS paid_n,
                               SUM(fee_status IN ('unpaid','late','overdue')) AS owing_n
                        FROM (" . monthlyBaseSql() . ") y GROUP BY COALESCE(NULLIF(centre,''), 'No centre') ORDER BY active DESC");
    $cs->execute([$prevMonth, $monthStart]);
    $sum['centres'] = $cs->fetchAll();
    $sum['active'] = (int) $db->query("SELECT COUNT(*) FROM students WHERE status = 'active'")->fetchColumn();
    return $sum;
}

function renderMonthlySummary(array $sum, string $monthLabel, string $dueDate, string $fStatus): string {
    $g = $sum['groups'];
    $c = $sum['counts'];
    $overdueDate = feeMonthOverdueDate($dueDate);
    $today = date('Y-m-d');
    $mon = date('M', strtotime(feeMonthStart($dueDate)));
    $noFee   = (int) $g['no_fee']['n'];
    $payable = max(0, $sum['students'] - $noFee);                 // students expected to pay this month
    $notSet  = $sum['students'] - $sum['with_fee'];               // no amount entered yet (counted as unpaid)
    $pct = fn(int $n) => $payable > 0 ? round($n / $payable * 100) : 0;
    $phase = $today <= $dueDate ? 'unpaid' : ($today <= $overdueDate ? 'late' : 'overdue');
    $centreIcons = ['Online' => 'bi-laptop'];

    // Four status cards — every card has the same 3 lines: amount · breakdown · rule
    $cards = [
        'paid' => ['Paid', 'paid', 'bi-check-circle-fill', '#198754',
            formatMoney($g['paid']['received']), 'received',
            $c['paid'] . ' on time · ' . $c['paid_late'] . ' paid late' . ($c['written_off'] ? ' · ' . $c['written_off'] . ' written off' : ''),
            'Paid in full for ' . $mon],
        'unpaid' => ['Not paid', 'outstanding', 'bi-hourglass-split', '#6c757d',
            formatMoney($g['unpaid']['outstanding']), 'owed',
            $g['unpaid']['part'] . ' part paid · ' . $notSet . ' no amount entered',
            ($phase === 'unpaid' ? 'Due by ' : 'Was due by ') . formatDate($dueDate)],
        'late' => ['Late', 'late', 'bi-exclamation-circle-fill', '#e0a800',
            formatMoney($g['late']['outstanding']), 'owed',
            $c['late'] . ' still unpaid · ' . $c['paid_late'] . ' paid late',
            'Missed ' . formatDate($dueDate, 'd M') . ' · overdue after ' . formatDate($overdueDate, 'd M')],
        'overdue' => ['Overdue', 'overdue', 'bi-exclamation-triangle-fill', '#dc3545',
            formatMoney($g['overdue']['outstanding']), 'owed',
            $g['overdue']['part'] . ' part paid · ' . ($g['overdue']['n'] - $g['overdue']['part']) . ' paid nothing',
            'Still unpaid after ' . formatDate($overdueDate, 'd M')],
    ];
    ob_start(); ?>
    <style>
      .mf-metric .lbl{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:#6c757d;font-weight:600;}
      .mf-metric .val{font-size:1.35rem;font-weight:800;line-height:1.2;font-variant-numeric:tabular-nums;}
      .mf-centres td,.mf-centres th{padding:.35rem .5rem;font-variant-numeric:tabular-nums;vertical-align:middle;}
      .mf-centres tbody tr{cursor:pointer;}
      .mf-centres tbody tr:hover{background:#f8f9fa;}
      .mf-status .count{font-size:1.9rem;font-weight:800;line-height:1;font-variant-numeric:tabular-nums;}
      .mf-status .money{font-size:1.05rem;font-weight:700;font-variant-numeric:tabular-nums;}
      .mf-status .line{font-size:.8rem;}
    </style>
    <div class="row g-3 mb-3">
      <!-- Month overview -->
      <div class="col-lg-5">
        <div class="stat-card h-100 d-flex flex-column">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <div class="fw-700 text-nowrap"><i class="bi bi-calendar3 me-1"></i><?= h($monthLabel) ?></div>
            <span class="badge bg-light text-dark border">Due <?= formatDate($dueDate, 'd M') ?> · overdue after <?= formatDate($overdueDate, 'd M') ?></span>
          </div>
          <div class="row text-center g-0 mb-2">
            <div class="col-4 mf-metric border-end"><div class="lbl">Expected</div><div class="val" style="color:var(--navy);"><?= formatMoney($sum['expected']) ?></div></div>
            <div class="col-4 mf-metric border-end"><div class="lbl">Received</div><div class="val text-success"><?= formatMoney($sum['received']) ?></div></div>
            <div class="col-4 mf-metric"><div class="lbl">Outstanding</div><div class="val <?= $sum['outstanding'] > 0 ? 'text-danger' : 'text-muted' ?>"><?= formatMoney($sum['outstanding']) ?></div></div>
          </div>
          <div class="d-flex justify-content-between small mb-1"><span class="text-muted">Collected</span><strong><?= $sum['rate'] ?>%</strong></div>
          <div class="progress mb-3" style="height:8px;"><div class="progress-bar bg-success" style="width:<?= $sum['rate'] ?>%;"></div></div>
          <div class="row text-center g-0 mt-auto pt-2 border-top">
            <a href="#" class="col-3 mf-metric text-decoration-none js-status-pill" data-status="" data-color="dark"><div class="lbl">Active</div><div class="val text-dark" style="font-size:1.1rem;"><?= (int) $sum['active'] ?></div></a>
            <div class="col-3 mf-metric"><div class="lbl">Fee entered</div><div class="val text-dark" style="font-size:1.1rem;"><?= $sum['with_fee'] - $noFee ?></div></div>
            <a href="#" class="col-3 mf-metric text-decoration-none js-status-pill" data-status="no_fee" data-color="secondary" title="Expected set to £0 — e.g. absent all month. Not counted as due."><div class="lbl">No fee (£0)</div><div class="val text-secondary" style="font-size:1.1rem;"><?= $noFee ?></div></a>
            <div class="col-3 mf-metric" title="No amount entered yet — counted as not paid"><div class="lbl">Not entered</div><div class="val <?= $notSet ? 'text-warning-emphasis' : 'text-dark' ?>" style="font-size:1.1rem;"><?= $notSet ?></div></div>
          </div>
        </div>
      </div>
      <!-- By centre -->
      <div class="col-lg-7">
        <div class="stat-card h-100">
          <div class="fw-700 mb-2"><i class="bi bi-geo-alt-fill me-1"></i>By centre <span class="small text-muted fw-normal">— click a centre to filter the list</span></div>
          <div class="table-responsive">
            <table class="table table-sm mb-0 mf-centres">
              <thead><tr class="small text-muted text-nowrap">
                <th>Centre</th><th class="text-end">Students</th><th class="text-end">Paid</th><th class="text-end">Not paid</th>
                <th class="text-end">Received</th><th class="text-end">Expected</th><th style="width:22%;">Collected</th>
              </tr></thead>
              <tbody>
              <?php foreach ($sum['centres'] as $ce):
                  $cp = (float) $ce['expected'] > 0 ? min(100, round($ce['received'] / $ce['expected'] * 100)) : 0; ?>
                <tr class="js-centre-card" data-centre="<?= h($ce['centre'] === 'No centre' ? '' : $ce['centre']) ?>">
                  <td class="fw-600 text-nowrap"><i class="bi <?= $centreIcons[$ce['centre']] ?? 'bi-geo-alt' ?> me-1 text-muted"></i><?= h($ce['centre']) ?></td>
                  <td class="text-end"><?= (int) $ce['active'] ?></td>
                  <td class="text-end text-success fw-600"><?= (int) $ce['paid_n'] ?></td>
                  <td class="text-end <?= (int) $ce['owing_n'] ? 'text-danger fw-600' : 'text-muted' ?>"><?= (int) $ce['owing_n'] ?></td>
                  <td class="text-end"><?= formatMoney($ce['received']) ?></td>
                  <td class="text-end text-muted"><?= formatMoney($ce['expected']) ?></td>
                  <td><div class="d-flex align-items-center gap-2"><div class="progress flex-grow-1" style="height:6px;"><div class="progress-bar bg-success" style="width:<?= $cp ?>%;"></div></div><span class="small text-muted" style="min-width:2.5em;text-align:right;"><?= $cp ?>%</span></div></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
    <div class="row g-3 mb-3">
      <?php foreach ($cards as $k => [$label, $filter, $icon, $hex, $money, $moneyLbl, $breakdown, $rule]):
          $n = $g[$k]['n']; $active = $fStatus === $filter; ?>
      <div class="col-6 col-xl-3">
        <a href="#" class="text-decoration-none text-dark js-status-pill js-status-card" data-status="<?= $filter ?>" data-hex="<?= $hex ?>">
        <div class="stat-card mf-status h-100" style="border-top:4px solid <?= $hex ?>;<?= $active ? "outline:2px solid $hex;" : '' ?>">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-700"><i class="bi <?= $icon ?> me-1" style="color:<?= $hex ?>;"></i><?= $label ?></span>
            <span class="badge rounded-pill" style="background:<?= $hex ?>1f;color:<?= $hex ?>;"><?= $pct($n) ?>%</span>
          </div>
          <div class="d-flex align-items-baseline justify-content-between mb-2">
            <div><span class="count" style="color:<?= $hex ?>;"><?= $n ?></span> <span class="small text-muted">student<?= $n === 1 ? '' : 's' ?></span></div>
            <div class="text-end"><div class="money"><?= $money ?></div><div class="small text-muted" style="margin-top:-2px;"><?= $moneyLbl ?></div></div>
          </div>
          <div class="line text-dark"><?= h($breakdown) ?></div>
          <div class="line text-muted"><i class="bi bi-info-circle me-1"></i><?= h($rule) ?></div>
        </div></a>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3" id="statusPills">
      <?php
        $pills = ['' => ['All active students', $sum['students'], 'dark'],
                  'paid' => ['Paid', $g['paid']['n'], 'success'],
                  'outstanding' => ['Not paid', $g['unpaid']['n'], 'secondary'],
                  'late' => ['Late', $g['late']['n'], 'warning'],
                  'overdue' => ['Overdue', $g['overdue']['n'], 'danger'],
                  'no_fee' => ['No fee (£0)', $noFee, 'secondary']];
        foreach ($pills as $k => [$label, $count, $color]): ?>
        <button type="button" class="btn btn-sm <?= $fStatus === $k ? "btn-$color" : "btn-outline-$color" ?> js-status-pill" data-status="<?= $k ?>" data-color="<?= $color ?>">
          <?= h($label) ?> <span class="badge bg-white text-dark ms-1"><?= (int) $count ?></span>
        </button>
      <?php endforeach; ?>
      <span class="small text-muted ms-auto">Tip: enter <strong>0</strong> as Expected for a student with no lessons this month — they won't show as due.</span>
    </div>
    <?php return ob_get_clean();
}

// Current expected / paid for one student + month (Record Payment modal)
if (($_GET['lookup'] ?? '') === '1') {
    $fm = feeMonthStart((string) ($_GET['fee_month'] ?? ''));
    $q = $db->prepare("SELECT i.amount_due, COALESCE(pp.paid,0) AS paid, " . FEE_BALANCE_SQL . " AS balance, " . feeStatusSql() . " AS fee_status
                       FROM invoices i " . FEE_PAID_JOIN . "
                       WHERE i.student_id = ? AND i.billing_month = ? AND i.status NOT IN ('cancelled','refunded') ORDER BY i.id DESC LIMIT 1");
    $q->execute([(int) ($_GET['student_id'] ?? 0), $fm]);
    $r = $q->fetch();
    $p = $db->prepare("SELECT pi.amount_due FROM invoices pi WHERE pi.student_id = ? AND pi.billing_month < ? AND pi.status NOT IN ('cancelled','refunded') ORDER BY pi.billing_month DESC, pi.id DESC LIMIT 1");
    $p->execute([(int) ($_GET['student_id'] ?? 0), $fm]);
    monthlyJson($r ? ['exists' => true, 'expected' => (float) $r['amount_due'], 'paid' => (float) $r['paid'], 'balance' => (float) $r['balance'],
                      'status' => feeStatuses()[$r['fee_status']][0] ?? $r['fee_status']]
                   : ['exists' => false, 'last' => (float) ($p->fetchColumn() ?: 0)]);
}

// Payments counted against one fee month (Payments popup)
if (isset($_GET['payments'])) {
    $q = $db->prepare("SELECT p.id, p.amount, p.payment_date, p.method, p.reference, p.notes, p.bank_transaction_id,
                              bt.transaction_id, bt.freeagent_url, bt.description AS bank_desc
                       FROM payments p LEFT JOIN bank_transactions bt ON bt.id = p.bank_transaction_id
                       WHERE p.invoice_id = ? ORDER BY p.payment_date, p.id");
    $q->execute([(int) $_GET['payments']]);
    $out = [];
    foreach ($q->fetchAll() as $p) {
        $out[] = ['id' => (int) $p['id'], 'amount' => (float) $p['amount'], 'date' => formatDate($p['payment_date']),
                  'method' => feePaymentMethods()[$p['method']] ?? ucfirst($p['method']),
                  'ref' => $p['bank_transaction_id'] ? (bankTxRef($p) ?: $p['reference']) : $p['reference'],
                  'bank' => (bool) $p['bank_transaction_id'], 'note' => $p['bank_desc'] ?: $p['notes']];
    }
    monthlyJson(['payments' => $out]);
}

if (($_GET['summary'] ?? '') === '1') {
    echo renderMonthlySummary(monthlySummary($db, $monthStart, $prevMonth), $monthLabel, $dueDate, $_GET['status'] ?? '');
    exit;
}

// ── Grid data / CSV ─────────────────────────────────────────────────────────
function moneyDiffCell(?float $balance, bool $hasFee): string {
    if (!$hasFee) return '<span class="text-muted">—</span>';
    if (abs($balance) < 0.005) return '<span class="text-success fw-600"><i class="bi bi-check2"></i> £0.00</span>';
    if ($balance > 0) return '<span class="fw-700 text-danger">' . formatMoney($balance) . ' pending</span>';
    return '<span class="fw-600 text-primary">' . formatMoney(-$balance) . ' over</span>';
}

if (($_GET['ajax'] ?? '') === '1' || ($_GET['export'] ?? '') === 'csv') {
    [$sql, $params] = monthlyFilter($monthStart, $prevMonth);

    if (($_GET['export'] ?? '') === 'csv') {
        $stmt = $db->prepare("$sql ORDER BY x.student_ref ASC");
        $stmt->execute($params);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="monthly-fees-' . substr($monthStart, 0, 7) . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Month', 'Student ID', 'Student', 'Centre', 'Expected', 'Received', 'Written off', 'Balance', 'Last payment', 'Status', 'Write-off note']);
        $labels = feeStatuses();
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [$monthLabel, $r['student_ref'], $r['student_name'], $r['centre'],
                $r['invoice_id'] ? number_format((float) $r['amount_due'], 2, '.', '') : '',
                number_format((float) $r['paid'], 2, '.', ''), number_format((float) $r['written_off'], 2, '.', ''),
                $r['invoice_id'] ? number_format((float) $r['balance'], 2, '.', '') : '',
                $r['last_paid'] ?? '', $labels[$r['fee_status']][0] ?? $r['fee_status'], $r['writeoff_note'] ?? '']);
        }
        exit;
    }

    $siblings = studentSiblings($db);
    $names = [];
    if ($siblings) {
        foreach ($db->query("SELECT id, student_ref, first_name FROM students") as $s) $names[(int) $s['id']] = $s['first_name'] . ' (' . $s['student_ref'] . ')';
    }
    require_once __DIR__ . '/../includes/datatable-helper.php';
    handleDataTableRequest(
        $db, $sql, $params,
        ['x.student_ref', 'x.student_name', 'x.amount_due', 'x.paid', 'x.balance', 'x.last_paid', 'x.fee_status'],
        function (array $r) use ($siblings, $names, $dueDate): array {
            $sid    = (int) $r['student_id'];
            $hasFee = $r['invoice_id'] !== null;
            $bal    = $hasFee ? (float) $r['balance'] : null;

            $sib = '';
            if (!empty($siblings[$sid])) {
                $list = implode(', ', array_map(fn($x) => $names[$x] ?? "#$x", $siblings[$sid]));
                $sib = ' <i class="bi bi-people-fill text-info" title="Siblings: ' . h($list) . '"></i>';
            }
            $nameCell = '<a href="../students/view.php?id=' . $sid . '" class="text-decoration-none fw-600 text-nowrap">' . h($r['student_name']) . '</a>' . $sib
                      . ($r['student_status'] !== 'active' ? ' <span class="badge bg-light text-muted border">' . h($r['student_status']) . '</span>' : '');

            $prev = (float) $r['prev_amount'];
            $expected = '<div class="input-group input-group-sm" style="width:120px;"><span class="input-group-text px-2">£</span>'
                      . '<input type="number" step="0.01" min="0" class="form-control js-expected" data-student="' . $sid . '"'
                      . ' value="' . ($hasFee ? h(number_format((float) $r['amount_due'], 2, '.', '')) : '') . '"'
                      . ' data-orig="' . ($hasFee ? h(number_format((float) $r['amount_due'], 2, '.', '')) : '') . '"'
                      . ($prev > 0 ? ' placeholder="' . h(number_format($prev, 2, '.', '')) . '" title="Last month: £' . h(number_format($prev, 2)) . '"' : ' placeholder="—"')
                      . '></div>';

            $paid = (float) $r['paid'];
            $receivedCell = $paid > 0 ? '<span class="text-success fw-600">' . formatMoney($paid) . '</span>' : '<span class="text-muted">—</span>';
            if ((float) $r['written_off'] > 0) {
                $receivedCell .= '<div class="small text-muted text-nowrap" title="' . h($r['writeoff_note'] ?? '') . '">+ ' . formatMoney($r['written_off']) . ' written off</div>';
            }

            $paidOn = '<span class="text-muted">—</span>';
            if ($r['last_paid']) {
                $late = $r['last_paid'] > $dueDate;
                $paidOn = '<span class="text-nowrap ' . ($late ? 'text-warning-emphasis fw-600' : '') . '">' . formatDate($r['last_paid']) . '</span>';
                if ($r['first_paid'] !== $r['last_paid']) $paidOn = '<span class="small text-muted text-nowrap">' . formatDate($r['first_paid'], 'd M') . ' – </span>' . $paidOn;
            }

            $status = feeStatusBadge($r['fee_status']);
            if (!$hasFee) {
                $status .= '<div class="small text-muted">no fee entered</div>';
            } elseif ($paid > 0 && $bal > 0.005) {
                $status .= '<div class="small text-warning-emphasis">part paid</div>';
            }

            $actions = '';
            if ($hasFee) {
                $data = ' data-invoice="' . (int) $r['invoice_id'] . '" data-name="' . h($r['student_name'] . ' (' . $r['student_ref'] . ')') . '"'
                      . ' data-expected="' . h($r['amount_due']) . '" data-paid="' . h($paid) . '" data-balance="' . h(max(0, $bal)) . '"';
                if ($paid > 0) {
                    $actions .= '<button type="button" class="btn btn-sm btn-outline-dark py-0 px-2 js-payments"' . $data . ' title="See / correct payments (move to another month, delete)"><i class="bi bi-list-check"></i></button>';
                }
                if ($bal > 0.005) {
                    $actions .= '<button type="button" class="btn btn-sm btn-success py-0 px-2 js-pay"' . $data . ' title="Record cash / manual payment"><i class="bi bi-cash"></i></button>';
                    if ($paid > 0) $actions .= '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 js-writeoff"' . $data . ' title="Accept the difference and close this month">Write off</button>';
                }
                if ((float) $r['written_off'] > 0) {
                    $actions .= '<button type="button" class="btn btn-sm btn-link py-0 px-1 small js-undo-writeoff"' . $data . '>Undo write-off</button>';
                }
            }

            return [
                '<span class="badge bg-light text-dark border">' . h($r['student_ref']) . '</span>',
                $nameCell,
                $expected,
                $receivedCell,
                moneyDiffCell($bal, $hasFee),
                $paidOn,
                $status,
                '<div class="d-flex gap-1 justify-content-end">' . $actions . '</div>',
            ];
        },
        'x.student_ref ASC'
    );
}

// ── Payment history matrix (all active students × last 6 months) ──────────
// Months with no fee entered still count as unpaid/late/overdue, but only from
// when fee tracking started and the student joined.
$histMonths = [];
for ($k = 5; $k >= 0; $k--) $histMonths[] = date('Y-m-01', strtotime("$monthStart -$k month"));
// Monthly fee tracking began Nov 2026 — earlier months with nothing entered are left blank.
$trackFrom = feeMonthStart((string) getSetting('fee_tracking_start', '2026-11-01'));
$hist = $db->prepare("SELECT s.id AS student_id, s.student_ref, CONCAT(s.first_name,' ',s.last_name) AS student_name, s.join_date,
                             i.billing_month, i.amount_due, COALESCE(pp.paid,0) AS paid, pp.last_paid, " . feeStatusSql() . " AS fee_status
                      FROM students s
                      LEFT JOIN invoices i ON i.student_id = s.id AND i.billing_month BETWEEN ? AND ? AND i.status NOT IN ('cancelled','refunded')
                      " . FEE_PAID_JOIN . "
                      WHERE s.status = 'active' OR i.id IS NOT NULL
                      ORDER BY s.student_ref, i.billing_month");
$hist->execute([$histMonths[0], $monthStart]);
// Status of a month with no fee entered, by today's date
$noFeeStatus = function (string $month): string {
    $today = date('Y-m-d');
    return $today <= feeMonthDueDate($month) ? 'unpaid' : ($today <= feeMonthOverdueDate($month) ? 'late' : 'overdue');
};
$matrix = [];
foreach ($hist->fetchAll() as $h) {
    $sid = (int) $h['student_id'];
    if (!isset($matrix[$sid])) {
        $from = max($trackFrom, $h['join_date'] ? date('Y-m-01', strtotime($h['join_date'])) : $trackFrom);
        $matrix[$sid] = ['ref' => $h['student_ref'], 'name' => $h['student_name'], 'from' => $from, 'cells' => [], 'late' => 0, 'owing' => 0];
    }
    if ($h['billing_month']) $matrix[$sid]['cells'][$h['billing_month']] = $h;
}
foreach ($matrix as &$m) {
    foreach ($histMonths as $hm) {
        if (!isset($m['cells'][$hm])) {
            if ($hm < $m['from']) continue;
            $m['cells'][$hm] = ['fee_status' => $noFeeStatus($hm), 'amount_due' => null, 'paid' => 0, 'last_paid' => null];
        }
        $st = $m['cells'][$hm]['fee_status'];
        if (in_array($st, ['paid_late', 'late', 'overdue'], true)) $m['late']++;
        if (in_array($st, ['unpaid', 'late', 'overdue'], true)) $m['owing']++;
    }
}
unset($m);
uasort($matrix, fn($a, $b) => [$b['late'], $b['owing'], $a['ref']] <=> [$a['late'], $a['owing'], $b['ref']]);
$usuallyLate = count(array_filter($matrix, fn($m) => $m['late'] >= 2));

$sum = monthlySummary($db, $monthStart, $prevMonth);
try {
    $unmatchedBankTx = (int) $db->query("SELECT COUNT(*) FROM bank_transactions WHERE status='unmatched' AND amount > 0")->fetchColumn();
} catch (Throwable $e) { $unmatchedBankTx = 0; }
$centres = $db->query("SELECT DISTINCT centre FROM students WHERE centre IS NOT NULL AND centre <> '' ORDER BY centre")->fetchAll(PDO::FETCH_COLUMN);
$fStatus = $_GET['status'] ?? '';

$page_title   = 'Monthly Fees';
$page_section = 'fees';
require_once __DIR__ . '/../includes/header.php';
$ym = fn($d) => substr($d, 0, 7);
?>

<div class="page-header">
  <h1><i class="bi bi-calendar2-check me-2" style="color:var(--gold);"></i>Monthly Fees</h1>
  <div class="d-flex gap-2 flex-wrap align-items-center">
    <button type="button" class="btn btn-sm btn-dark js-record-any"><i class="bi bi-cash-coin me-1"></i>Record Payment</button>
    <a href="bank-transactions.php" class="btn btn-sm btn-success">
      <i class="bi bi-bank me-1"></i>Match Bank Payments
      <?php if ($unmatchedBankTx > 0): ?><span class="badge bg-warning text-dark ms-1"><?= $unmatchedBankTx ?></span><?php endif; ?>
    </a>
    <a href="index.php?period=all" class="btn btn-sm btn-outline-secondary"><i class="bi bi-list-ul me-1"></i>All records</a>
  </div>
</div>

<!-- Month picker -->
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="btn-group">
    <a href="?m=<?= $ym($prevMonth) ?>" class="btn btn-sm btn-outline-dark" title="Previous month"><i class="bi bi-chevron-left"></i></a>
    <input type="month" id="monthPicker" class="form-control form-control-sm fw-700 text-center rounded-0" style="width:170px;" value="<?= $ym($monthStart) ?>">
    <a href="?m=<?= $ym($nextMonth) ?>" class="btn btn-sm btn-outline-dark" title="Next month"><i class="bi bi-chevron-right"></i></a>
  </div>
  <span class="small text-muted"><i class="bi bi-info-circle me-1"></i>Due by <strong><?= formatDate($dueDate) ?></strong> · not paid after that = <span class="text-warning-emphasis fw-600">Late</span> · after <strong><?= formatDate($overdueDate) ?></strong> = <span class="text-danger fw-600">Overdue</span></span>
</div>

<div id="feeSummary"><?= renderMonthlySummary($sum, $monthLabel, $dueDate, $fStatus) ?></div>

<div class="stat-card mb-3">
  <div class="row g-2 align-items-center">
    <div class="col-sm-6 col-lg-4">
      <div class="input-group input-group-sm">
        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
        <input type="search" data-dt-filter="q" class="form-control" placeholder="Search student name or TPA ID…">
      </div>
    </div>
    <?php if (true): ?>
    <div class="col-sm-3 col-lg-2 <?= count($centres) > 1 ? '' : 'd-none' ?>">
      <select data-dt-filter="centre" id="centreFilter" class="form-select form-select-sm">
        <option value="">All centres</option>
        <?php foreach ($centres as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <div class="col-sm-auto ms-sm-auto d-flex gap-2">
      <button type="button" id="copyLast" class="btn btn-sm btn-outline-primary" title="Fill empty amounts with each student's <?= h(feeMonthLabel($prevMonth)) ?> fee">
        <i class="bi bi-copy me-1"></i>Copy <?= h(date('M', strtotime($prevMonth))) ?> amounts
      </button>
      <a href="#" id="exportCsv" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>CSV</a>
    </div>
  </div>
  <input type="hidden" id="statusFilter" data-dt-filter="status" value="<?= h($fStatus) ?>">
  <input type="hidden" data-dt-filter="m" value="<?= $ym($monthStart) ?>">
  <div class="small text-muted mt-2"><i class="bi bi-pencil me-1"></i>Type each student's expected fee in the <strong>Expected</strong> box — it saves automatically. Clear a box to remove that month's fee (only if nothing has been paid).</div>
</div>

<div class="tpa-table table-responsive mb-4">
  <table class="table table-hover mb-0 dt-table-ajax align-middle" id="monthlyTable" data-ajax-url="?ajax=1" data-order-col="0" data-order-dir="asc" style="font-size:.88rem;">
    <thead><tr><th>Student ID</th><th>Student</th><th>Expected</th><th>Received</th><th>Difference</th><th>Paid on</th><th>Status</th><th class="no-sort"></th></tr></thead>
    <tbody></tbody>
  </table>
</div>

<!-- Payment history -->
<div class="stat-card mb-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <div class="fw-700" style="font-size:.95rem;"><i class="bi bi-grid-3x3-gap me-1"></i>Payment history — last 6 months</div>
    <div class="d-flex gap-2 align-items-center">
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" id="onlyLate">
        <label class="form-check-label small" for="onlyLate">Usually late (2+) <span class="badge bg-warning text-dark"><?= $usuallyLate ?></span></label>
      </div>
      <div class="form-check form-switch mb-0">
        <input class="form-check-input" type="checkbox" id="onlyOwing">
        <label class="form-check-label small" for="onlyOwing">Owing only</label>
      </div>
      <input type="search" id="histSearch" class="form-control form-control-sm" style="width:180px;" placeholder="Filter…">
    </div>
  </div>
  <div class="d-flex flex-wrap gap-2 small mb-2">
    <?php foreach (['paid', 'paid_late', 'written_off', 'unpaid', 'late', 'overdue', 'no_fee'] as $k): ?><?= feeStatusBadge($k) ?><?php endforeach; ?>
    <span class="text-muted ms-1">Amount shown = expected fee; <em>not entered</em> = no amount set (counts as not paid); <em>no fee</em> = £0 entered (no lessons, not due).</span>
  </div>
  <?php if (!$matrix): ?>
    <div class="text-muted small text-center py-3">No active students.</div>
  <?php else: ?>
  <div class="table-responsive" style="max-height:480px;">
    <table class="table table-sm table-bordered mb-0 align-middle" id="histTable" style="font-size:.8rem;">
      <thead class="table-light" style="position:sticky;top:0;">
        <tr><th>Student</th><?php foreach ($histMonths as $hm): ?><th class="text-center"><a href="?m=<?= $ym($hm) ?>" class="text-decoration-none text-dark"><?= date('M y', strtotime($hm)) ?></a></th><?php endforeach; ?><th class="text-center" title="Months paid late, late or overdue">Late</th><th class="text-center" title="Months still not fully paid">Unpaid</th></tr>
      </thead>
      <tbody>
      <?php
        $cellBg = ['paid' => '#d1e7dd', 'paid_late' => '#e8f3d6', 'written_off' => '#e2e3e5', 'unpaid' => '#f1f3f5', 'late' => '#fff3cd', 'overdue' => '#f8d7da', 'no_fee' => '#f8f9fa'];
        $labels = feeStatuses();
        foreach ($matrix as $sid => $m): ?>
        <tr data-late="<?= $m['late'] ?>" data-owing="<?= $m['owing'] ?>" data-text="<?= h(strtolower($m['ref'] . ' ' . $m['name'])) ?>">
          <td class="text-nowrap"><span class="badge bg-light text-dark border"><?= h($m['ref']) ?></span> <a href="../students/view.php?id=<?= $sid ?>" class="text-decoration-none"><?= h($m['name']) ?></a></td>
          <?php foreach ($histMonths as $hm): $cell = $m['cells'][$hm] ?? null; ?>
            <?php if (!$cell): ?>
              <td class="text-center text-muted">·</td>
            <?php else: ?>
              <td class="text-center" style="background:<?= $cellBg[$cell['fee_status']] ?? '#fff' ?>;"
                  title="<?= h(($labels[$cell['fee_status']][0] ?? '') . ($cell['amount_due'] === null ? ' — no amount entered' : ($cell['fee_status'] === 'no_fee' ? ' — £0 this month' : ' — £' . number_format((float) $cell['paid'], 2) . ' of £' . number_format((float) $cell['amount_due'], 2))) . ($cell['last_paid'] ? ', paid ' . formatDate($cell['last_paid']) : '')) ?>">
                <?= $cell['amount_due'] === null ? '<span class="small text-muted fst-italic">not entered</span>' : ($cell['fee_status'] === 'no_fee' ? '<span class="small text-secondary"><i class="bi bi-slash-circle me-1"></i>no fee</span>' : formatMoney($cell['amount_due'])) ?>
                <?php if ($cell['amount_due'] !== null && (float) $cell['paid'] > 0 && !in_array($cell['fee_status'], ['paid', 'paid_late', 'written_off'], true)): ?><div class="text-muted" style="font-size:.7rem;">paid <?= formatMoney($cell['paid']) ?></div><?php endif; ?>
              </td>
            <?php endif; ?>
          <?php endforeach; ?>
          <td class="text-center fw-700 <?= $m['late'] >= 2 ? 'text-danger' : ($m['late'] ? 'text-warning-emphasis' : 'text-success') ?>"><?= $m['late'] ?></td>
          <td class="text-center fw-700 <?= $m['owing'] ? 'text-danger' : 'text-success' ?>"><?= $m['owing'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<!-- Record payment modal -->
<div class="modal fade" id="payModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="payForm" data-no-ajax="1">
      <div class="modal-header"><h5 class="modal-title">Record payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="small text-muted mb-3" id="payInfo"></div>
        <input type="hidden" name="invoice_id">
        <div class="row g-2">
          <div class="col-6"><label class="form-label small fw-600">Amount received (£)</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div>
          <div class="col-6"><label class="form-label small fw-600">Date received</label><input type="date" name="payment_date" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
          <div class="col-6"><label class="form-label small fw-600">Method</label>
            <select name="method" class="form-select"><?php foreach (feePaymentMethods() as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'cash' ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
          <div class="col-6"><label class="form-label small fw-600">Transfer / receipt no.</label><input type="text" name="reference" class="form-control" maxlength="100" placeholder="optional"></div>
          <div class="col-12"><label class="form-label small fw-600">Note</label><input type="text" name="note" class="form-control" maxlength="200" placeholder="optional"></div>
        </div>
        <div class="form-text">Bank transfers are best matched from <a href="bank-transactions.php">Bank Transactions</a> so they're linked to the statement line.</div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success">Save payment</button></div>
    </form>
  </div>
</div>

<!-- Record any payment: choose student + fee month -->
<?php
  $activeStudents = $db->query("SELECT id, student_ref, CONCAT(first_name,' ',last_name) AS name FROM students WHERE status = 'active' ORDER BY student_ref")->fetchAll();
  $monthOpts = [];
  for ($k = -12; $k <= 3; $k++) $monthOpts[] = date('Y-m', strtotime(date('Y-m-01') . " $k month"));
  if (!in_array($ym($monthStart), $monthOpts, true)) $monthOpts[] = $ym($monthStart);
  rsort($monthOpts);
?>
<div class="modal fade" id="anyPayModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="anyPayForm" data-no-ajax="1">
      <div class="modal-header"><h5 class="modal-title"><i class="bi bi-cash-coin me-2"></i>Record payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-2">
          <div class="col-12"><label class="form-label small fw-600">Student</label>
            <input type="text" class="form-control form-control-sm mb-1 js-student-filter" placeholder="Type to filter by name or TPA ID…">
            <select name="student_id" class="form-select" size="5" required>
              <?php foreach ($activeStudents as $s): ?><option value="<?= (int) $s['id'] ?>"><?= h($s['student_ref'] . ' — ' . $s['name']) ?></option><?php endforeach; ?>
            </select></div>
          <div class="col-6"><label class="form-label small fw-600">Fee month</label>
            <select name="fee_month" class="form-select">
              <?php foreach ($monthOpts as $mo): ?><option value="<?= $mo ?>" <?= $mo === $ym($monthStart) ? 'selected' : '' ?>><?= date('M Y', strtotime("$mo-01")) ?></option><?php endforeach; ?>
            </select></div>
          <div class="col-6"><label class="form-label small fw-600">Paid by</label>
            <select name="method" class="form-select"><?php foreach (feePaymentMethods() as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'cash' ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
          <div class="col-12"><div class="small rounded p-2 js-any-info" style="background:#f6f8fb;">Choose a student to see what's owed.</div></div>
          <div class="col-6 js-any-expected d-none"><label class="form-label small fw-600">Expected fee for this month (£)</label>
            <input type="number" step="0.01" min="0" name="expected" class="form-control"><div class="form-text">No fee entered for this month yet.</div></div>
          <div class="col-6"><label class="form-label small fw-600">Amount received (£)</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div>
          <div class="col-6"><label class="form-label small fw-600">Date received</label><input type="date" name="payment_date" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
          <div class="col-6"><label class="form-label small fw-600">Transfer / receipt no.</label><input type="text" name="reference" class="form-control" maxlength="100" placeholder="optional"></div>
          <div class="col-6"><label class="form-label small fw-600">Note</label><input type="text" name="note" class="form-control" maxlength="200" placeholder="optional — e.g. deposited at Barclays Romford"></div>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success">Save payment</button></div>
    </form>
  </div>
</div>

<!-- Payments for one month: move / delete -->
<div class="modal fade" id="paymentsModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header"><h5 class="modal-title"><i class="bi bi-list-check me-2"></i>Payments — <span class="js-pm-title"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="small text-muted mb-2">Counted for the wrong month? Choose the right month and press <strong>Move</strong>. Cash / ATM entries made by mistake can be deleted; bank transfers can be undone on <a href="bank-transactions.php?status=matched">Bank Transactions → Matched</a>.</div>
        <div class="js-pm-body"></div>
      </div>
    </div>
  </div>
</div>

<!-- Write off modal -->
<div class="modal fade" id="writeoffModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="writeoffForm" data-no-ajax="1">
      <div class="modal-header"><h5 class="modal-title">Write off difference</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div id="writeoffInfo" class="mb-3"></div>
        <input type="hidden" name="invoice_id">
        <label class="form-label small fw-600">Reason <span class="text-danger">*</span></label>
        <input type="text" name="note" class="form-control" maxlength="250" required placeholder="e.g. Missed 1 session — agreed with parent">
        <div class="form-text">The month will be marked complete. You can undo this later.</div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-dark">Write off &amp; close</button></div>
    </form>
  </div>
</div>

<?php
$csrf = h(csrfToken());
$monthParam = $ym($monthStart);
$prevLabel = h(feeMonthLabel($prevMonth));
$extra_js = <<<JS
<script>
(function () {
  const CSRF = '{$csrf}', MONTH = '{$monthParam}';
  const table = () => $('#monthlyTable').DataTable();
  const money = v => '£' + Number(v).toFixed(2);

  const post = (data) => {
    const fd = new FormData();
    fd.append('csrf_token', CSRF); fd.append('m', MONTH);
    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    return fetch('monthly.php?m=' + MONTH, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(r => r.json().catch(() => ({ ok: false, error: 'Unexpected server response' })));
  };
  const toast = (msg, ok = true) => {
    if (window.showToast) return window.showToast(msg, ok ? 'success' : 'danger');
    if (!ok) alert(msg);
  };
  const refresh = () => {
    table().ajax.reload(null, false);
    const params = new URLSearchParams({ summary: 1, m: MONTH, status: document.getElementById('statusFilter').value });
    fetch('monthly.php?' + params).then(r => r.text()).then(html => { document.getElementById('feeSummary').innerHTML = html; });
  };

  // Status pills / cards (delegated: the summary block is re-rendered after edits)
  document.addEventListener('click', e => {
    const pill = e.target.closest('.js-status-pill');
    if (!pill) return;
    e.preventDefault();
    const st = pill.dataset.status;
    const input = document.getElementById('statusFilter');
    input.value = st;
    document.querySelectorAll('#statusPills .js-status-pill').forEach(b => {
      const c = b.dataset.color;
      b.classList.toggle('btn-' + c, b.dataset.status === st);
      b.classList.toggle('btn-outline-' + c, b.dataset.status !== st);
    });
    document.querySelectorAll('.js-status-card').forEach(a => {
      a.querySelector('.stat-card').style.outline = a.dataset.status === st ? '2px solid ' + a.dataset.hex : '';
    });
    if (pill.classList.contains('js-status-card')) document.getElementById('monthlyTable').scrollIntoView({ behavior: 'smooth', block: 'start' });
    input.dispatchEvent(new Event('change'));
  });

  // Centre cards filter the list
  document.addEventListener('click', e => {
    const card = e.target.closest('.js-centre-card');
    if (!card) return;
    e.preventDefault();
    const sel = document.getElementById('centreFilter');
    sel.value = card.dataset.centre;
    sel.dispatchEvent(new Event('change'));
    document.querySelectorAll('.js-centre-card').forEach(c => c.classList.toggle('table-warning', c === card && !!card.dataset.centre));
    document.getElementById('monthlyTable').scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  // Month picker
  document.getElementById('monthPicker').addEventListener('change', e => { if (e.target.value) location.search = '?m=' + e.target.value; });

  // Inline expected amount — save on change / Enter
  document.addEventListener('keydown', e => {
    if (e.key === 'Enter' && e.target.classList.contains('js-expected')) { e.preventDefault(); e.target.blur(); }
  });
  document.addEventListener('change', e => {
    const inp = e.target;
    if (!inp.classList.contains('js-expected')) return;
    if (inp.value === inp.dataset.orig) return;
    inp.disabled = true;
    post({ action: 'set_expected', student_id: inp.dataset.student, amount: inp.value }).then(res => {
      inp.disabled = false;
      if (!res.ok) { toast(res.error || 'Could not save', false); inp.value = inp.dataset.orig; return; }
      inp.dataset.orig = inp.value;
      inp.classList.add('is-valid');
      setTimeout(refresh, 250);
    });
  });

  document.getElementById('copyLast').addEventListener('click', () => {
    if (!confirm("Fill every empty amount with that student's {$prevLabel} fee? Amounts already entered are not changed.")) return;
    post({ action: 'copy_last' }).then(res => { toast(res.ok ? res.message : (res.error || 'Failed'), res.ok); refresh(); });
  });

  // Record payment
  const payModal = document.getElementById('payModal'), payForm = document.getElementById('payForm');
  const woModal = document.getElementById('writeoffModal'), woForm = document.getElementById('writeoffForm');
  document.addEventListener('click', e => {
    const b = e.target.closest('.js-pay, .js-writeoff, .js-undo-writeoff');
    if (!b) return;
    const d = b.dataset;
    if (b.classList.contains('js-pay')) {
      payForm.invoice_id.value = d.invoice;
      payForm.amount.value = Number(d.balance).toFixed(2);
      payForm.note.value = '';
      document.getElementById('payInfo').innerHTML = '<strong>' + d.name + '</strong><br>Expected ' + money(d.expected) + ' · received ' + money(d.paid) + ' · <span class="text-danger fw-600">' + money(d.balance) + ' pending</span>';
      bootstrap.Modal.getOrCreateInstance(payModal).show();
    } else if (b.classList.contains('js-writeoff')) {
      woForm.invoice_id.value = d.invoice;
      woForm.note.value = '';
      document.getElementById('writeoffInfo').innerHTML = '<strong>' + d.name + '</strong><table class="table table-sm mt-2 mb-0"><tr><td>Expected</td><td class="text-end">' + money(d.expected) + '</td></tr><tr><td>Received</td><td class="text-end">' + money(d.paid) + '</td></tr><tr class="fw-700"><td>Difference to write off</td><td class="text-end text-danger">' + money(d.balance) + '</td></tr></table>';
      bootstrap.Modal.getOrCreateInstance(woModal).show();
    } else if (confirm('Undo the write-off for ' + d.name + '? The difference will show as pending again.')) {
      post({ action: 'undo_writeoff', invoice_id: d.invoice }).then(res => { if (!res.ok) toast(res.error, false); refresh(); });
    }
  });
  const submitModal = (form, modal, action) => form.addEventListener('submit', e => {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(form)); data.action = action;
    const btn = form.querySelector('[type=submit]'); btn.disabled = true;
    post(data).then(res => {
      btn.disabled = false;
      if (!res.ok) { toast(res.error || 'Could not save', false); return; }
      bootstrap.Modal.getInstance(modal).hide();
      toast('Saved');
      refresh();
    });
  });
  submitModal(payForm, payModal, 'record_payment');
  submitModal(woForm, woModal, 'writeoff');

  // Payments popup: move to another month / delete
  const pmModal = document.getElementById('paymentsModal'), pmBody = pmModal.querySelector('.js-pm-body');
  const monthOptions = (selected) => {
    let html = '';
    const d = new Date(); d.setDate(1); d.setMonth(d.getMonth() + 3);
    for (let i = 0; i < 18; i++) {
      const v = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
      html += '<option value="' + v + '"' + (v === selected ? ' selected' : '') + '>' + d.toLocaleString('en-GB', { month: 'short', year: 'numeric' }) + '</option>';
      d.setMonth(d.getMonth() - 1);
    }
    return html;
  };
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const loadPayments = (inv) => {
    pmBody.innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm"></div></div>';
    fetch('monthly.php?' + new URLSearchParams({ payments: inv, m: MONTH })).then(r => r.json()).then(d => {
      if (!d.payments.length) { pmBody.innerHTML = '<div class="text-muted small">No payments for this month.</div>'; return; }
      pmBody.innerHTML = '<table class="table table-sm align-middle mb-0" style="font-size:.86rem;"><thead class="table-light"><tr><th>Date</th><th class="text-end">Amount</th><th>How</th><th>Transfer / ref no.</th><th>Move to</th><th></th></tr></thead><tbody>'
        + d.payments.map(p => '<tr data-pid="' + p.id + '"><td class="text-nowrap">' + esc(p.date) + '</td><td class="text-end fw-600">' + money(p.amount) + '</td>'
          + '<td>' + esc(p.method) + (p.note ? '<div class="small text-muted text-truncate" style="max-width:180px;" title="' + esc(p.note) + '">' + esc(p.note) + '</div>' : '') + '</td>'
          + '<td class="font-monospace small">' + (esc(p.ref) || '<span class="text-muted">—</span>') + '</td>'
          + '<td><div class="d-flex gap-1"><select class="form-select form-select-sm js-pm-month" style="width:110px;">' + monthOptions(MONTH) + '</select>'
          + '<button type="button" class="btn btn-sm btn-primary js-pm-move">Move</button></div></td>'
          + '<td class="text-end">' + (p.bank ? '<span class="badge bg-light text-muted border" title="From a bank transfer">bank</span>'
              : '<button type="button" class="btn btn-sm btn-outline-danger js-pm-delete" title="Delete this payment"><i class="bi bi-trash"></i></button>') + '</td></tr>').join('')
        + '</tbody></table>';
    });
  };
  document.addEventListener('click', e => {
    const b = e.target.closest('.js-payments');
    if (!b) return;
    pmModal.dataset.invoice = b.dataset.invoice;
    pmModal.querySelector('.js-pm-title').textContent = b.dataset.name;
    loadPayments(b.dataset.invoice);
    bootstrap.Modal.getOrCreateInstance(pmModal).show();
  });
  pmBody.addEventListener('click', e => {
    const tr = e.target.closest('tr[data-pid]');
    if (!tr) return;
    if (e.target.closest('.js-pm-move')) {
      const to = tr.querySelector('.js-pm-month').value;
      if (to === MONTH) { toast('Choose a different month to move it to.', false); return; }
      const label = tr.querySelector('.js-pm-month').selectedOptions[0].text;
      if (!confirm('Move this payment to ' + label + '? If no fee is entered for ' + label + ' yet, it is created with the same expected amount as this month.')) return;
      post({ action: 'move_payment', payment_id: tr.dataset.pid, to_month: to }).then(res => {
        toast(res.ok ? res.message : (res.error || 'Could not move'), res.ok);
        if (res.ok) { loadPayments(pmModal.dataset.invoice); refresh(); }
      });
    } else if (e.target.closest('.js-pm-delete')) {
      if (!confirm('Delete this payment? Use this only for an entry made by mistake.')) return;
      post({ action: 'delete_payment', payment_id: tr.dataset.pid }).then(res => {
        toast(res.ok ? res.message : (res.error || 'Could not delete'), res.ok);
        if (res.ok) { loadPayments(pmModal.dataset.invoice); refresh(); }
      });
    }
  });

  // Record any payment (choose student + month)
  const anyModal = document.getElementById('anyPayModal'), anyForm = document.getElementById('anyPayForm');
  const anyInfo = anyForm.querySelector('.js-any-info'), anyExp = anyForm.querySelector('.js-any-expected');
  document.querySelector('.js-record-any').addEventListener('click', () => {
    anyForm.reset(); anyForm.amount.dataset.auto = ''; anyInfo.textContent = "Choose a student to see what's owed."; anyExp.classList.add('d-none');
    bootstrap.Modal.getOrCreateInstance(anyModal).show();
  });
  anyForm.querySelector('.js-student-filter').addEventListener('input', e => {
    const q = e.target.value.toLowerCase();
    [...anyForm.student_id.options].forEach(o => { o.hidden = q && !o.text.toLowerCase().includes(q); });
  });
  const lookup = () => {
    const sid = anyForm.student_id.value, fm = anyForm.fee_month.value;
    if (!sid) return;
    fetch('monthly.php?' + new URLSearchParams({ lookup: 1, student_id: sid, fee_month: fm })).then(r => r.json()).then(d => {
      const label = anyForm.fee_month.options[anyForm.fee_month.selectedIndex].text;
      if (d.exists) {
        anyExp.classList.add('d-none');
        anyInfo.innerHTML = '<strong>' + label + ':</strong> expected ' + money(d.expected) + ' · received ' + money(d.paid) + ' · <span class="' + (d.balance > 0 ? 'text-danger fw-600' : 'text-success') + '">' + (d.balance > 0 ? money(d.balance) + ' pending' : d.status) + '</span>';
        if (!anyForm.amount.value || anyForm.amount.dataset.auto === '1') { anyForm.amount.value = d.balance > 0 ? Number(d.balance).toFixed(2) : ''; anyForm.amount.dataset.auto = '1'; }
      } else {
        anyExp.classList.remove('d-none');
        if (anyForm.amount.dataset.auto === '1') { anyForm.amount.value = ''; }
        anyForm.expected.value = d.last ? Number(d.last).toFixed(2) : '';
        anyInfo.innerHTML = '<strong>' + label + ':</strong> no fee entered yet' + (d.last ? ' (previous month ' + money(d.last) + ')' : '') + '. Enter the expected fee below.';
      }
    });
  };
  anyForm.amount.addEventListener('input', () => { anyForm.amount.dataset.auto = ''; });
  anyForm.student_id.addEventListener('change', lookup);
  anyForm.fee_month.addEventListener('change', lookup);
  anyForm.addEventListener('submit', e => {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(anyForm)); data.action = 'record_any';
    const btn = anyForm.querySelector('[type=submit]'); btn.disabled = true;
    post(data).then(res => {
      btn.disabled = false;
      if (!res.ok) { toast(res.error || 'Could not save', false); return; }
      bootstrap.Modal.getInstance(anyModal).hide();
      toast(res.message);
      refresh();
    });
  });

  document.getElementById('exportCsv').addEventListener('click', e => {
    e.preventDefault();
    const params = new URLSearchParams({ export: 'csv' });
    document.querySelectorAll('[data-dt-filter]').forEach(f => { if (f.value) params.set(f.dataset.dtFilter, f.value); });
    window.location = 'monthly.php?' + params;
  });

  // History matrix filters
  const onlyLate = document.getElementById('onlyLate'), onlyOwing = document.getElementById('onlyOwing'), histSearch = document.getElementById('histSearch');
  const filterHist = () => {
    const q = (histSearch.value || '').toLowerCase();
    document.querySelectorAll('#histTable tbody tr').forEach(tr => {
      tr.style.display = (!onlyLate.checked || +tr.dataset.late >= 2) && (!onlyOwing.checked || +tr.dataset.owing > 0)
        && (!q || tr.dataset.text.includes(q)) ? '' : 'none';
    });
  };
  onlyLate.addEventListener('change', filterHist);
  onlyOwing.addEventListener('change', filterHist);
  histSearch.addEventListener('input', filterHist);
})();
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
