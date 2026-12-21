<?php
// =====================================================
// TPA IMS — Monthly fee reconciliation helpers
//
// Each student's expected fee for a month is a row in `invoices`
// (billing_month = first day of that month). It is never sent to parents —
// staff enter the expected amount, money received is recorded as `payments`
// rows against it, and the status below is derived from expected vs received.
// =====================================================

// Fees are paid in advance: a month's fee is due by the 10th of that same
// month (fee_due_day). Not fully paid after that = Late; after the 15th
// (fee_overdue_day) = Overdue.
function feeDueDay(): int {
    return max(1, min(28, (int) getSetting('fee_due_day', '10')));
}
function feeOverdueDay(): int {
    return max(feeDueDay(), min(28, (int) getSetting('fee_overdue_day', '15')));
}

// Normalise 'YYYY-MM', 'YYYY-MM-DD' or any date string to 'YYYY-MM-01'.
function feeMonthStart(string $month): string {
    if (preg_match('/^\d{4}-\d{2}$/', $month)) $month .= '-01';
    $ts = strtotime($month);
    return $ts ? date('Y-m-01', $ts) : date('Y-m-01');
}

// December 2026 → 2026-12-10 (fee_due_day = 10)
function feeMonthDueDate(string $month): string {
    return substr(feeMonthStart($month), 0, 8) . str_pad((string) feeDueDay(), 2, '0', STR_PAD_LEFT);
}
// December 2026 → 2026-12-15 (fee_overdue_day = 15)
function feeMonthOverdueDate(string $month): string {
    return substr(feeMonthStart($month), 0, 8) . str_pad((string) feeOverdueDay(), 2, '0', STR_PAD_LEFT);
}

function feeMonthLabel(string $month): string {
    return date('F Y', strtotime(feeMonthStart($month)));
}

function autoInvoicingEnabled(): bool {
    return getSetting('auto_invoicing_enabled', '0') === '1';
}

// Join adding pp.paid / pp.first_paid / pp.last_paid for invoice alias `i`.
const FEE_PAID_JOIN = "LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid, MIN(payment_date) AS first_paid, MAX(payment_date) AS last_paid
                                  FROM payments WHERE reconciled = 1 GROUP BY invoice_id) pp ON pp.invoice_id = i.id";

// Remaining balance for invoice alias `i` joined with FEE_PAID_JOIN.
const FEE_BALANCE_SQL = "(CASE WHEN i.status IN ('cancelled','refunded') THEN 0
                          ELSE i.amount_due - COALESCE(pp.paid, 0) - i.written_off END)";

/**
 * SQL CASE giving the status of one student's month. Alias `i` may be NULL
 * (no fee entered yet — that counts as unpaid). $monthExpr is an SQL
 * expression for the first day of the month (a quoted date, i.billing_month,
 * or a joined month column).
 *   paid / paid_late / written_off  — fully settled
 *   unpaid   — not fully paid, on or before the 10th (or future month)
 *   late     — not fully paid, 11th–15th
 *   overdue  — not fully paid after the 15th
 */
function feeStatusSql(string $monthExpr = 'i.billing_month'): string {
    $m   = "COALESCE($monthExpr, DATE_FORMAT(i.due_date, '%Y-%m-01'))";
    $due = "DATE_ADD($m, INTERVAL " . (feeDueDay() - 1) . " DAY)";
    $od  = "DATE_ADD($m, INTERVAL " . (feeOverdueDay() - 1) . " DAY)";
    return "(CASE
        WHEN i.id IS NOT NULL AND i.status IN ('cancelled','refunded') THEN 'cancelled'
        WHEN i.id IS NOT NULL AND i.amount_due <= 0.005 AND COALESCE(pp.paid, 0) <= 0.005 THEN 'no_fee'
        WHEN i.id IS NOT NULL AND i.amount_due - COALESCE(pp.paid, 0) - i.written_off <= 0.005 THEN
            (CASE WHEN i.written_off > 0 THEN 'written_off'
                  WHEN COALESCE(pp.last_paid, $due) <= $due THEN 'paid'
                  ELSE 'paid_late' END)
        WHEN CURDATE() <= $due THEN 'unpaid'
        WHEN CURDATE() <= $od THEN 'late'
        ELSE 'overdue' END)";
}

// Labels/colours for each status, in display order.
function feeStatuses(): array {
    return [
        'paid'        => ['Paid',        'success',   'bi-check-circle-fill'],
        'paid_late'   => ['Paid late',   'success',   'bi-clock-history'],
        'written_off' => ['Written off', 'secondary', 'bi-check2-square'],
        'unpaid'      => ['Unpaid',      'info',      'bi-hourglass-split'],
        'late'        => ['Late',        'warning',   'bi-exclamation-circle-fill'],
        'overdue'     => ['Overdue',     'danger',    'bi-exclamation-triangle-fill'],
        'no_fee'      => ['No fee',      'secondary', 'bi-slash-circle'],
        'cancelled'   => ['Cancelled',   'secondary', 'bi-x-circle'],
    ];
}

function feeStatusBadge(string $status): string {
    $s = feeStatuses()[$status] ?? [ucfirst($status), 'secondary', 'bi-circle'];
    $cls = $s[1] === 'warning' ? 'bg-warning text-dark' : "bg-{$s[1]}-subtle text-{$s[1]}-emphasis border border-{$s[1]}-subtle";
    return '<span class="badge ' . $cls . '"><i class="bi ' . $s[2] . ' me-1"></i>' . h($s[0]) . '</span>';
}

// Re-derive invoices.status (paid/partial/unpaid/overdue) from payments + write-off.
function recalcInvoiceStatus(PDO $db, int $invoiceId): ?string {
    $q = $db->prepare('SELECT i.amount_due, i.written_off, i.due_date, i.status, i.billing_month,
                              (SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = i.id AND reconciled = 1) AS paid
                       FROM invoices i WHERE i.id = ?');
    $q->execute([$invoiceId]);
    $r = $q->fetch();
    if (!$r || in_array($r['status'], ['cancelled', 'refunded', 'draft'], true)) return $r['status'] ?? null;
    $balance = (float) $r['amount_due'] - (float) $r['paid'] - (float) $r['written_off'];
    if ($balance <= 0.005)               $status = 'paid';
    elseif ((float) $r['paid'] > 0.005)  $status = 'partial';
    elseif (date('Y-m-d') > ($r['billing_month'] ? feeMonthOverdueDate($r['billing_month']) : $r['due_date'])) $status = 'overdue';
    else                                  $status = 'unpaid';
    if ($status !== $r['status']) {
        $db->prepare('UPDATE invoices SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$status, $invoiceId]);
    }
    return $status;
}

/**
 * Sibling groups. Students are siblings when any of their parent contacts
 * (email, phone, WhatsApp) match. Returns [student_id => [sibling ids, excluding self]].
 */
function studentSiblings(PDO $db): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $rows = $db->query('SELECT student_id, email, phone, whatsapp FROM student_parents')->fetchAll();
    $parent = [];
    $find = function ($x) use (&$parent, &$find) {
        while ($parent[$x] !== $x) { $parent[$x] = $parent[$parent[$x]]; $x = $parent[$x]; }
        return $x;
    };
    $byContact = [];
    foreach ($rows as $r) {
        $sid = (int) $r['student_id'];
        $parent[$sid] ??= $sid;
        $keys = [];
        if ($e = strtolower(trim((string) $r['email']))) $keys[] = 'e:' . $e;
        foreach (['phone', 'whatsapp'] as $f) {
            $d = preg_replace('/\D/', '', (string) $r[$f]);
            if (strlen($d) >= 9) $keys[] = 'p:' . substr($d, -10);
        }
        foreach ($keys as $k) {
            if (isset($byContact[$k])) {
                $a = $find($sid); $b = $find($byContact[$k]);
                if ($a !== $b) $parent[$a] = $b;
            } else {
                $byContact[$k] = $sid;
            }
        }
    }
    $groups = [];
    foreach (array_keys($parent) as $sid) $groups[$find($sid)][] = $sid;
    $cache = [];
    foreach ($groups as $members) {
        if (count($members) < 2) continue;
        foreach ($members as $sid) $cache[$sid] = array_values(array_diff($members, [$sid]));
    }
    return $cache;
}

/**
 * Open fee months (balance > 0) for the given students, oldest first.
 * Each row: id, student_id, student_ref, student_name, billing_month, period_label, amount_due, paid, balance.
 */
function openFeeMonths(PDO $db, array $studentIds): array {
    $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
    if (!$studentIds) return [];
    $in = implode(',', array_fill(0, count($studentIds), '?'));
    $q = $db->prepare("SELECT i.id, i.student_id, s.student_ref, CONCAT(s.first_name,' ',s.last_name) AS student_name,
                              i.billing_month, i.period_label, i.invoice_number, i.amount_due, COALESCE(pp.paid,0) AS paid,
                              " . FEE_BALANCE_SQL . " AS balance
                       FROM invoices i JOIN students s ON s.id = i.student_id
                       " . FEE_PAID_JOIN . "
                       WHERE i.student_id IN ($in) AND i.status NOT IN ('cancelled','refunded','draft')
                       HAVING balance > 0.005
                       ORDER BY i.billing_month ASC, i.due_date ASC, s.student_ref ASC");
    $q->execute($studentIds);
    return $q->fetchAll();
}

/**
 * Record a bank transfer (or any received sum) split across fee months.
 * $allocations = [[invoice_id, amount], ...]; $credit goes to $creditStudentId's credit balance.
 * Creates one payments row per allocation linked by bank_transaction_id. Returns payment ids.
 * Caller handles the transaction and marking the bank transaction matched.
 */
function applyFeeAllocations(PDO $db, array $allocations, string $paymentDate, string $method, ?int $bankTxId,
                             string $note, ?int $userId, float $credit = 0, ?int $creditStudentId = null, ?string $reference = null): array {
    $ids = [];
    $inv = $db->prepare('SELECT id, student_id, invoice_number FROM invoices WHERE id = ?');
    $ins = $db->prepare('INSERT INTO payments (invoice_id, student_id, amount, payment_date, method, reference, gateway_status, notes, recorded_by, reconciled, bank_transaction_id)
                         VALUES (?,?,?,?,?,?,"succeeded",?,?,1,?)');
    foreach ($allocations as [$invoiceId, $amount]) {
        $amount = round((float) $amount, 2);
        if ($amount <= 0.005) continue;
        $inv->execute([(int) $invoiceId]);
        $row = $inv->fetch();
        if (!$row) throw new RuntimeException("Fee record #$invoiceId not found");
        $ins->execute([$row['id'], $row['student_id'], $amount, $paymentDate, $method, $reference, mb_substr($note, 0, 255), $userId, $bankTxId]);
        $ids[] = (int) $db->lastInsertId();
        recalcInvoiceStatus($db, (int) $row['id']);
    }
    if ($credit > 0.005 && $creditStudentId) {
        $db->prepare('UPDATE students SET credit_balance = credit_balance + ? WHERE id = ?')->execute([round($credit, 2), $creditStudentId]);
    }
    return $ids;
}

// Ways a parent can pay that staff record by hand (payments.method values).
function feePaymentMethods(): array {
    return [
        'bacs'   => 'Bank transfer',
        'cash'   => 'Cash',
        'atm'    => 'ATM / bank deposit',
        'card'   => 'Card',
        'cheque' => 'Cheque',
        'other'  => 'Other',
    ];
}

// The bank's unique number for a transfer: the feed's transaction id, else
// FreeAgent's own id for the line (last part of its URL).
function bankTxRef(array $tx): string {
    $id = trim((string) ($tx['transaction_id'] ?? ''));
    if ($id !== '') return $id;
    $url = (string) ($tx['freeagent_url'] ?? '');
    return $url !== '' && preg_match('~/(\d+)$~', $url, $m) ? 'FA-' . $m[1] : '';
}

// Remember which student kept a transfer's left-over credit (migration 010;
// silently skipped if that hasn't been run yet).
function bankTxRecordCredit(PDO $db, int $txId, ?int $studentId, float $amount): void {
    try {
        $db->prepare('UPDATE bank_transactions SET credit_student_id = ?, credit_amount = ? WHERE id = ?')
           ->execute([$studentId ?: null, round(max(0, $amount), 2), $txId]);
    } catch (Throwable $e) { /* columns not there yet */ }
}

/**
 * Undo a bank match: delete the payments it created, take back any credit it
 * gave, recalculate those months and put the transfer back in "Needs review".
 * Returns a short description of what was undone. Caller handles the DB transaction.
 */
function bankTxUnmatch(PDO $db, int $txId): string {
    $tx = $db->prepare('SELECT * FROM bank_transactions WHERE id = ?');
    $tx->execute([$txId]);
    $tx = $tx->fetch();
    if (!$tx || $tx['status'] !== 'matched') throw new RuntimeException('This transaction is not matched.');

    $pq = $db->prepare("SELECT p.id, p.invoice_id, p.student_id, p.amount, s.student_ref, i.billing_month
                        FROM payments p LEFT JOIN students s ON s.id = p.student_id LEFT JOIN invoices i ON i.id = p.invoice_id
                        WHERE p.bank_transaction_id = ?" . (!empty($tx['matched_payment_id']) ? ' OR p.id = ' . (int) $tx['matched_payment_id'] : ''));
    $pq->execute([$txId]);
    $pays = $pq->fetchAll();

    $parts = [];
    $allocated = 0.0;
    // Month records this match created (within seconds of it) that end up with
    // no payments are removed too, so a wrong month doesn't stay behind as owed.
    $created = $db->prepare("SELECT i.id FROM invoices i WHERE i.id = ? AND ? IS NOT NULL
                               AND i.created_at BETWEEN DATE_SUB(?, INTERVAL 10 SECOND) AND DATE_ADD(?, INTERVAL 10 SECOND)
                               AND i.written_off = 0 AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.invoice_id = i.id)");
    foreach ($pays as $p) {
        $db->prepare('DELETE FROM payments WHERE id = ?')->execute([$p['id']]);
        $allocated += (float) $p['amount'];
        $label = $p['student_ref'] . ' ' . ($p['billing_month'] ? date('M Y', strtotime($p['billing_month'])) : '') . ' £' . number_format((float) $p['amount'], 2);
        if ($p['invoice_id']) {
            $created->execute([$p['invoice_id'], $tx['matched_at'], $tx['matched_at'], $tx['matched_at']]);
            if ($created->fetchColumn()) {
                $db->prepare('UPDATE bank_transactions SET suggested_invoice_id = NULL WHERE suggested_invoice_id = ?')->execute([$p['invoice_id']]);
                $db->prepare('DELETE FROM invoices WHERE id = ?')->execute([$p['invoice_id']]);
                $label .= ' (month entry removed)';
            } else {
                recalcInvoiceStatus($db, (int) $p['invoice_id']);
            }
        }
        $parts[] = $label;
    }

    // Credit the match left on a student's balance
    $creditAmt = round((float) $tx['amount'] - $allocated, 2);
    $creditSid = (int) ($tx['credit_student_id'] ?? 0);
    if ($creditAmt > 0.005 && !$creditSid) {
        $sids = array_values(array_unique(array_map(fn($p) => (int) $p['student_id'], $pays)));
        if (count($sids) === 1) $creditSid = $sids[0];   // older matches: only one possible student
    }
    $note = '';
    if ($creditAmt > 0.005) {
        if ($creditSid) {
            $db->prepare('UPDATE students SET credit_balance = GREATEST(0, credit_balance - ?) WHERE id = ?')->execute([$creditAmt, $creditSid]);
            $parts[] = '£' . number_format($creditAmt, 2) . ' credit removed';
        } else {
            $note = ' £' . number_format($creditAmt, 2) . ' had been kept as credit — check the student\'s credit balance.';
        }
    }

    $db->prepare('UPDATE bank_transactions SET status = "unmatched", matched_invoice_id = NULL, matched_payment_id = NULL,
                  matched_by = NULL, matched_at = NULL WHERE id = ?')->execute([$txId]);
    bankTxRecordCredit($db, $txId, null, 0);
    return ($parts ? implode(', ', $parts) : 'no payments') . '.' . $note;
}

/**
 * Move one payment to another fee month of the same student (e.g. counted for
 * Dec by mistake, should be Nov). Creates that month's fee if none is entered,
 * using $expected (or the original month's fee). Caller handles the DB transaction.
 */
function moveFeePayment(PDO $db, int $paymentId, string $toMonth, ?float $expected = null): string {
    $q = $db->prepare('SELECT p.*, i.billing_month, i.amount_due FROM payments p LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ?');
    $q->execute([$paymentId]);
    $p = $q->fetch();
    if (!$p) throw new RuntimeException('Payment not found.');
    $toMonth = feeMonthStart($toMonth);
    if ($p['billing_month'] === $toMonth) throw new RuntimeException('The payment is already counted for ' . feeMonthLabel($toMonth) . '.');

    $ex = $db->prepare("SELECT id FROM invoices WHERE student_id = ? AND billing_month = ? AND status NOT IN ('cancelled','refunded') ORDER BY id DESC LIMIT 1");
    $ex->execute([$p['student_id'], $toMonth]);
    $toId = (int) $ex->fetchColumn();
    if (!$toId) {
        $fee = round($expected !== null && $expected > 0 ? $expected : ((float) $p['amount_due'] ?: (float) $p['amount']), 2);
        $db->prepare("INSERT INTO invoices (invoice_number, student_id, amount, discount, amount_due, period_label, billing_month, due_date, status, created_by)
                      VALUES (?,?,?,0,?,?,?,?,'unpaid',?)")
           ->execute([generateInvoiceNumber(), $p['student_id'], $fee, $fee, feeMonthLabel($toMonth), $toMonth, feeMonthDueDate($toMonth), currentUserId() ?: null]);
        $toId = (int) $db->lastInsertId();
    }
    $db->prepare('UPDATE payments SET invoice_id = ? WHERE id = ?')->execute([$toId, $paymentId]);
    if ($p['invoice_id']) recalcInvoiceStatus($db, (int) $p['invoice_id']);
    recalcInvoiceStatus($db, $toId);
    return '£' . number_format((float) $p['amount'], 2) . ' moved from ' . ($p['billing_month'] ? feeMonthLabel($p['billing_month']) : 'its old record') . ' to ' . feeMonthLabel($toMonth);
}
