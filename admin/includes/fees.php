<?php
// =====================================================
// TPA IMS — Monthly fee reconciliation helpers
//
// Each student's expected fee for a month is a row in `invoices`
// (billing_month = first day of that month). It is never sent to parents —
// staff enter the expected amount, money received is recorded as `payments`
// rows against it, and the status below is derived from expected vs received.
// =====================================================

// Day of the following month by which a month's fee counts as paid on time.
function feeDueDay(): int {
    return max(1, min(28, (int) getSetting('fee_due_day', '10')));
}

// Normalise 'YYYY-MM', 'YYYY-MM-DD' or any date string to 'YYYY-MM-01'.
function feeMonthStart(string $month): string {
    if (preg_match('/^\d{4}-\d{2}$/', $month)) $month .= '-01';
    $ts = strtotime($month);
    return $ts ? date('Y-m-01', $ts) : date('Y-m-01');
}

// November 2026 → 2026-12-10 (with fee_due_day = 10)
function feeMonthDueDate(string $month): string {
    $next = date('Y-m', strtotime(feeMonthStart($month) . ' +1 month'));
    return $next . '-' . str_pad((string) feeDueDay(), 2, '0', STR_PAD_LEFT);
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

// SQL CASE giving the reconciliation status for alias `i` (may be NULL = no fee entered).
function feeStatusSql(): string {
    return "(CASE
        WHEN i.id IS NULL THEN 'not_set'
        WHEN i.status IN ('cancelled','refunded') THEN 'cancelled'
        WHEN i.amount_due - COALESCE(pp.paid, 0) - i.written_off <= 0.005 THEN
            (CASE WHEN i.written_off > 0 THEN 'written_off'
                  WHEN COALESCE(pp.last_paid, i.due_date) <= i.due_date THEN 'paid_on_time'
                  ELSE 'paid_late' END)
        WHEN COALESCE(pp.paid, 0) > 0 THEN 'part_paid'
        WHEN CURDATE() > i.due_date THEN 'overdue'
        ELSE 'owed' END)";
}

// Labels/colours for each status, in display order.
function feeStatuses(): array {
    return [
        'paid_on_time' => ['Paid on time', 'success',   'bi-check-circle-fill'],
        'paid_late'    => ['Paid late',    'warning',   'bi-clock-history'],
        'part_paid'    => ['Part paid',    'orange',    'bi-pie-chart-fill'],
        'owed'         => ['Owed',         'info',      'bi-hourglass-split'],
        'overdue'      => ['Overdue',      'danger',    'bi-exclamation-triangle-fill'],
        'written_off'  => ['Written off',  'secondary', 'bi-check2-square'],
        'not_set'      => ['Not set',      'light',     'bi-dash-circle'],
        'cancelled'    => ['Cancelled',    'secondary', 'bi-x-circle'],
    ];
}

function feeStatusBadge(string $status): string {
    $s = feeStatuses()[$status] ?? [ucfirst($status), 'secondary', 'bi-circle'];
    $special = [
        'orange' => 'bg-warning text-dark',
        'light'  => 'bg-light text-muted border',
    ];
    $cls = $special[$s[1]] ?? "bg-{$s[1]}-subtle text-{$s[1]}-emphasis border border-{$s[1]}-subtle";
    return '<span class="badge ' . $cls . '"><i class="bi ' . $s[2] . ' me-1"></i>' . h($s[0]) . '</span>';
}

// Re-derive invoices.status (paid/partial/unpaid/overdue) from payments + write-off.
function recalcInvoiceStatus(PDO $db, int $invoiceId): ?string {
    $q = $db->prepare('SELECT i.amount_due, i.written_off, i.due_date, i.status,
                              (SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = i.id AND reconciled = 1) AS paid
                       FROM invoices i WHERE i.id = ?');
    $q->execute([$invoiceId]);
    $r = $q->fetch();
    if (!$r || in_array($r['status'], ['cancelled', 'refunded', 'draft'], true)) return $r['status'] ?? null;
    $balance = (float) $r['amount_due'] - (float) $r['paid'] - (float) $r['written_off'];
    if ($balance <= 0.005)               $status = 'paid';
    elseif ((float) $r['paid'] > 0.005)  $status = 'partial';
    elseif ($r['due_date'] < date('Y-m-d')) $status = 'overdue';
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
