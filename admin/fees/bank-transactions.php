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

// ── Who does this transfer belong to? ──
// Students named directly (every TPA ref in the description, the sync job's
// suggestion, remembered payer names) plus their siblings — one parent often
// pays for 2–3 children in a single transfer.
function bankTxGuessStudents(PDO $db, array $tx): array {
    static $students = null, $byNum = null, $maps = null;
    if ($students === null) {
        $students = [];
        $byNum = [];
        foreach ($db->query("SELECT id, student_ref, CONCAT(first_name,' ',last_name) AS name, status FROM students ORDER BY student_ref") as $s) {
            $students[(int) $s['id']] = $s;
            if (preg_match('/(\d+)$/', $s['student_ref'], $m) && ($s['status'] === 'active' || !isset($byNum[(int) $m[1]]))) {
                $byNum[(int) $m[1]] = (int) $s['id'];
            }
        }
        $maps = $db->query('SELECT payer_pattern, student_id FROM bank_payer_mappings')->fetchAll();
    }
    $desc = (string) ($tx['description'] ?? '');
    $ids = [];
    if (preg_match_all('/(?:^|[^a-zA-Z0-9]|id)TPA[\s-]*(\d+)/i', $desc, $mm)) {
        foreach ($mm[1] as $num) if (isset($byNum[(int) $num])) $ids[] = $byNum[(int) $num];
    }
    if (!empty($tx['suggested_student_id'])) $ids[] = (int) $tx['suggested_student_id'];
    foreach ($maps as $mp) {
        if ($mp['payer_pattern'] !== '' && stripos($desc, $mp['payer_pattern']) !== false) $ids[] = (int) $mp['student_id'];
    }
    $ids = array_values(array_unique(array_filter($ids, fn($i) => isset($students[$i]))));
    $siblings = studentSiblings($db);
    $all = $ids;
    foreach ($ids as $i) foreach ($siblings[$i] ?? [] as $sib) $all[] = $sib;
    return [
        'direct' => array_map(fn($i) => $students[$i], $ids),
        'all'    => array_values(array_unique($all)),
    ];
}

// "TPA-0133 · Nov 2026 · £80" badges for a matched transaction
function bankTxSplitHtml(PDO $db, array $tx): string {
    $q = $db->prepare("SELECT p.amount, s.student_ref, i.billing_month, i.period_label FROM payments p
                       JOIN invoices i ON i.id = p.invoice_id JOIN students s ON s.id = p.student_id
                       WHERE p.bank_transaction_id = ? ORDER BY s.student_ref, i.billing_month");
    $q->execute([$tx['id']]);
    $parts = [];
    $sum = 0;
    foreach ($q->fetchAll() as $p) {
        $label = $p['billing_month'] ? date('M Y', strtotime($p['billing_month'])) : ($p['period_label'] ?: '');
        $parts[] = '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle me-1 mb-1">' . h($p['student_ref']) . ' · ' . h($label) . ' · ' . formatMoney($p['amount']) . '</span>';
        $sum += (float) $p['amount'];
    }
    if (!$parts) {
        return !empty($tx['matched_invoice_number'])
            ? '<span class="badge bg-success">' . h($tx['matched_invoice_number']) . '</span>'
            : '<span class="badge bg-secondary">Credit</span>';
    }
    $credit = round((float) $tx['amount'] - $sum, 2);
    if ($credit > 0.005) $parts[] = '<span class="badge bg-info-subtle text-info-emphasis border me-1">' . formatMoney($credit) . ' credit</span>';
    return implode('', $parts);
}

// ── Allocation editor (modal body) ──
if (isset($_GET['alloc'])) {
    $txQ = $db->prepare("SELECT bt.*, si.student_id AS suggested_student_id FROM bank_transactions bt
                         LEFT JOIN invoices si ON si.id = bt.suggested_invoice_id WHERE bt.id = ? AND bt.status = 'unmatched'");
    $txQ->execute([(int) $_GET['alloc']]);
    $tx = $txQ->fetch();
    if (!$tx) { echo '<div class="alert alert-warning m-0">This transaction has already been matched or ignored.</div>'; exit; }

    $guess = bankTxGuessStudents($db, $tx);
    $ids = $guess['all'];
    foreach (explode(',', (string) ($_GET['students'] ?? '')) as $extra) if ((int) $extra) $ids[] = (int) $extra;
    $ids = array_values(array_unique($ids));

    // Fee period this payment is for — default: the transfer's own month
    // (fees are paid in advance, so a December transfer pays December).
    $period = preg_match('/^\d{4}-\d{2}$/', $_GET['period'] ?? '') ? feeMonthStart($_GET['period'])
            : date('Y-m-01', strtotime($tx['dated_on']));
    $periodOpts = [];
    for ($k = -12; $k <= 2; $k++) $periodOpts[] = date('Y-m-01', strtotime(date('Y-m-01', strtotime($tx['dated_on'])) . " $k month"));
    if (!in_array($period, $periodOpts, true)) $periodOpts[] = $period;
    rsort($periodOpts);

    $months = openFeeMonths($db, $ids);
    // Selected period first, then the rest oldest first
    usort($months, fn($a, $b) => [($a['billing_month'] === $period) ? 0 : 1, $a['billing_month'], $a['student_ref']]
                              <=> [($b['billing_month'] === $period) ? 0 : 1, $b['billing_month'], $b['student_ref']]);

    $stu = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sq = $db->prepare("SELECT s.id, s.student_ref, CONCAT(s.first_name,' ',s.last_name) AS name,
                                   (SELECT COUNT(*) FROM invoices i WHERE i.student_id = s.id AND i.billing_month = ? AND i.status NOT IN ('cancelled','refunded')) AS has_period,
                                   (SELECT pi.amount_due FROM invoices pi WHERE pi.student_id = s.id AND pi.billing_month < ? AND pi.status NOT IN ('cancelled','refunded')
                                      ORDER BY pi.billing_month DESC, pi.id DESC LIMIT 1) AS last_fee
                            FROM students s WHERE s.id IN ($in) ORDER BY s.student_ref");
        $sq->execute(array_merge([$period, $period], $ids));
        foreach ($sq->fetchAll() as $s) $stu[(int) $s['id']] = $s;
    }
    $withOpen = array_unique(array_map(fn($m) => (int) $m['student_id'], $months));
    // Chosen month already fully paid (e.g. weekly payers) — still listed so
    // another payment can be added by raising the expected fee.
    $paidPeriod = [];
    if ($stu) {
        $in = implode(',', array_fill(0, count($stu), '?'));
        $pq = $db->prepare("SELECT i.id, i.student_id, i.amount_due, COALESCE(pp.paid,0) AS paid, " . FEE_BALANCE_SQL . " AS balance
                            FROM invoices i " . FEE_PAID_JOIN . "
                            WHERE i.student_id IN ($in) AND i.billing_month = ? AND i.status NOT IN ('cancelled','refunded','draft')
                            HAVING balance <= 0.005");
        $pq->execute(array_merge(array_keys($stu), [$period]));
        foreach ($pq->fetchAll() as $r) $paidPeriod[(int) $r['student_id']] = $r;
    }
    $allActive = $db->query("SELECT id, student_ref, CONCAT(first_name,' ',last_name) AS name, centre FROM students WHERE status = 'active' ORDER BY student_ref")->fetchAll();

    $remaining = round((float) $tx['amount'], 2);
    $payerName = trim(explode('//', (string) ($tx['description'] ?? ''))[0]);
    $directIds = array_map(fn($s) => (int) $s['id'], $guess['direct']);
    // Students with no fee entered for the chosen period — can be created right here
    $newRows = array_filter($stu, fn($s) => (int) $s['has_period'] === 0);
    $periodLabel = date('M Y', strtotime($period));
    ?>
    <form id="allocForm" data-no-ajax="1" data-amount="<?= h($tx['amount']) ?>" data-students="<?= h(implode(',', $ids)) ?>">
      <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
      <input type="hidden" name="tx_id" value="<?= (int) $tx['id'] ?>">
      <input type="hidden" name="action" value="allocate">
      <div class="p-3 rounded mb-3" style="background:#f6f8fb;">
        <div class="d-flex justify-content-between flex-wrap gap-2">
          <div><div class="small text-muted"><?= formatDate($tx['dated_on']) ?><?php if ($ref = bankTxRef($tx)): ?> · Transfer no. <span class="font-monospace text-dark"><?= h($ref) ?></span><?php endif; ?></div><div class="fw-600"><?= h($tx['description'] ?? '') ?></div></div>
          <div class="text-end"><div class="small text-muted">Transfer</div><div class="fs-5 fw-700 text-success"><?= formatMoney($tx['amount']) ?></div></div>
        </div>
      </div>

      <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <label class="fw-600 small mb-0" for="allocPeriod"><i class="bi bi-calendar2-check me-1"></i>Count this payment for:</label>
        <select id="allocPeriod" name="period" class="form-select form-select-sm js-alloc-period fw-700" style="width:auto;">
          <?php foreach ($periodOpts as $po): ?><option value="<?= substr($po, 0, 7) ?>" <?= $po === $period ? 'selected' : '' ?>><?= date('M Y', strtotime($po)) ?></option><?php endforeach; ?>
        </select>
        <span class="small text-muted">Filled first; tick other months below if it also covers them.</span>
      </div>

      <?php if (!$months && !$newRows && !$paidPeriod): ?>
        <div class="alert alert-light border small">No unpaid months found<?= $stu ? ' for ' . h(implode(', ', array_map(fn($s) => $s['student_ref'], $stu))) : '' ?>.
          Add a student below, or keep the money as credit.</div>
      <?php else: ?>
      <table class="table table-sm align-middle mb-2" style="font-size:.86rem;">
        <thead class="table-light"><tr><th style="width:30px;"></th><th>Student</th><th>Month</th><th class="text-end">Expected</th><th class="text-end">Still owed</th><th style="width:130px;">Pay now</th></tr></thead>
        <tbody>
        <?php
          // Rows for the chosen period (existing fees + not-yet-entered ones), the
          // student named in the reference first, then siblings. Pre-filled in that
          // order; other months start unticked.
          $periodRows = [];
          foreach ($months as $m) if ($m['billing_month'] === $period) {
              $periodRows[] = ['sid' => (int) $m['student_id'], 'ref' => $m['student_ref'], 'name' => $m['student_name'], 'inv' => (int) $m['id'],
                               'fee' => (float) $m['amount_due'], 'paid' => (float) $m['paid'], 'bal' => round((float) $m['balance'], 2)];
          }
          foreach ($newRows as $sid => $sr) {
              $periodRows[] = ['sid' => $sid, 'ref' => $sr['student_ref'], 'name' => $sr['name'], 'inv' => 0,
                               'fee' => (float) $sr['last_fee'], 'paid' => 0.0, 'bal' => null];
          }
          foreach ($paidPeriod as $sid => $pr) {
              $periodRows[] = ['sid' => $sid, 'ref' => $stu[$sid]['student_ref'], 'name' => $stu[$sid]['name'], 'inv' => (int) $pr['id'],
                               'fee' => (float) $pr['amount_due'], 'paid' => (float) $pr['paid'], 'bal' => 0.0, 'full' => true];
          }
          usort($periodRows, fn($a, $b) => [in_array($a['sid'], $directIds, true) ? 0 : 1, $a['ref']] <=> [in_array($b['sid'], $directIds, true) ? 0 : 1, $b['ref']]);
          foreach ($periodRows as $pr):
            $isNew = $pr['inv'] === 0;
            $cap = $isNew ? ($pr['fee'] > 0 ? $pr['fee'] : (float) $tx['amount']) : $pr['bal'];
            $pre = min($cap, max(0, $remaining)); $remaining = round($remaining - $pre, 2);
            $feeName = $isNew ? "newfee[{$pr['sid']}]" : "setfee[{$pr['inv']}]";
            $amtName = $isNew ? "newalloc[{$pr['sid']}]" : "alloc[{$pr['inv']}]"; ?>
          <tr class="table-warning-subtle" data-sid="<?= $pr['sid'] ?>">
            <td><input type="checkbox" class="form-check-input js-alloc-check" <?= $pre > 0 ? 'checked' : '' ?>></td>
            <td class="text-nowrap"><span class="badge bg-light text-dark border"><?= h($pr['ref']) ?></span> <?= h($pr['name']) ?>
              <?php if ($directIds && !in_array($pr['sid'], $directIds, true)): ?><span class="badge bg-info-subtle text-info-emphasis">sibling</span><?php endif; ?></td>
            <td class="text-nowrap fw-700"><?= h($periodLabel) ?><?php if ($isNew): ?> <span class="badge bg-warning-subtle text-warning-emphasis" title="No fee entered for this month yet">new</span><?php endif; ?>
              <?php if (!empty($pr['full'])): ?><div class="small fw-400 text-success">Paid <?= formatMoney($pr['paid']) ?> already — to add this payment, raise Expected</div><?php endif; ?></td>
            <td class="text-end"><div class="input-group input-group-sm ms-auto" style="width:115px;"><span class="input-group-text px-2">£</span>
              <input type="number" step="0.01" min="0" class="form-control js-fee-input" name="<?= $feeName ?>" data-paid="<?= $pr['paid'] ?>"
                     value="<?= $pr['fee'] > 0 ? number_format($pr['fee'], 2, '.', '') : '' ?>"
                     placeholder="<?= $isNew ? 'optional' : '' ?>"
                     title="<?= $isNew ? 'Expected fee for ' . h($periodLabel) . ' (optional — if blank, the amount paid is used)' : 'Expected fee — change it here if this month\'s fee is different' ?>"></div></td>
            <td class="text-end fw-600 text-danger js-owed-cell"><?= $isNew ? '<span class="text-muted small fw-400">not entered</span>' : formatMoney($pr['bal']) ?></td>
            <td><div class="input-group input-group-sm"><span class="input-group-text px-2">£</span>
              <input type="number" step="0.01" min="0" class="form-control js-alloc-amt" name="<?= $amtName ?>" data-balance="<?= $isNew ? ($pr['fee'] > 0 ? $pr['fee'] : 999999) : $pr['bal'] ?>" <?= $isNew ? 'data-new="1"' : '' ?> value="<?= $pre > 0 ? number_format($pre, 2, '.', '') : '' ?>"></div></td>
          </tr>
        <?php endforeach; ?>
        <?php
          $others = array_filter($months, fn($m) => $m['billing_month'] !== $period);
          if ($others): ?>
          <tr><td colspan="6" class="small text-muted pt-3">Other unpaid months</td></tr>
          <?php foreach ($others as $m): $bal = round((float) $m['balance'], 2); ?>
          <tr>
            <td><input type="checkbox" class="form-check-input js-alloc-check"></td>
            <td class="text-nowrap"><span class="badge bg-light text-dark border"><?= h($m['student_ref']) ?></span> <?= h($m['student_name']) ?>
              <?php if ($directIds && !in_array((int) $m['student_id'], $directIds, true)): ?><span class="badge bg-info-subtle text-info-emphasis">sibling</span><?php endif; ?></td>
            <td class="text-nowrap"><?= h($m['billing_month'] ? date('M Y', strtotime($m['billing_month'])) : ($m['period_label'] ?: $m['invoice_number'])) ?></td>
            <td class="text-end"><?= formatMoney($m['amount_due']) ?></td>
            <td class="text-end fw-600 text-danger"><?= formatMoney($bal) ?></td>
            <td><div class="input-group input-group-sm"><span class="input-group-text px-2">£</span>
              <input type="number" step="0.01" min="0" class="form-control js-alloc-amt" name="alloc[<?= (int) $m['id'] ?>]" data-balance="<?= $bal ?>" value=""></div></td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
      </table>
      <?php endif; ?>

      <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <label class="small fw-600 mb-0" for="allocSearch">Add another student:</label>
        <div class="position-relative" style="width:320px;max-width:100%;">
          <div class="input-group input-group-sm">
            <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
            <input type="search" id="allocSearch" class="form-control js-alloc-search" placeholder="Search name or TPA ref (e.g. 2551)…" autocomplete="off">
          </div>
          <div class="list-group position-absolute w-100 shadow-sm js-alloc-results" style="z-index:1060;max-height:260px;overflow-y:auto;display:none;">
            <?php foreach ($allActive as $s): $loaded = isset($stu[(int) $s['id']]); ?>
              <button type="button" class="list-group-item list-group-item-action py-1 small js-alloc-add-btn" data-sid="<?= (int) $s['id'] ?>" <?= $loaded ? 'data-loaded="1"' : '' ?>
                      data-text="<?= h(strtolower($s['student_ref'] . ' ' . preg_replace('/[^a-z0-9]/i', '', $s['student_ref']) . ' ' . $s['name'])) ?>" style="display:none;">
                <span class="badge bg-light text-dark border me-1"><?= h($s['student_ref']) ?></span><?= h($s['name']) ?><?php if ($s['centre']): ?> <span class="text-muted">· <?= h($s['centre']) ?></span><?php endif; ?><?php if ($loaded): ?> <span class="badge bg-success-subtle text-success-emphasis">listed above</span><?php endif; ?>
              </button>
            <?php endforeach; ?>
            <div class="list-group-item small text-muted js-alloc-noresults" style="display:none;">No matching active student</div>
          </div>
        </div>
        <?php foreach ($stu as $sid => $s): if (in_array($sid, $withOpen, true) || isset($paidPeriod[$sid]) || (int) $s['has_period'] === 0) continue; ?>
          <span class="badge bg-light text-muted border" title="No unpaid months"><?= h($s['student_ref']) ?>: nothing owed</span>
        <?php endforeach; ?>
      </div>

      <div class="border rounded p-3 mb-3">
        <div class="d-flex justify-content-between small"><span>Allocated to months</span><strong class="js-alloc-total">£0.00</strong></div>
        <div class="d-flex justify-content-between small"><span>Transfer amount</span><strong><?= formatMoney($tx['amount']) ?></strong></div>
        <div class="js-alloc-left-row d-flex justify-content-between align-items-center small mt-2 pt-2 border-top flex-wrap gap-2">
          <span class="js-alloc-left-label">Left over</span>
          <span class="d-flex align-items-center gap-2">
            <strong class="js-alloc-left">£0.00</strong>
            <select name="credit_student_id" class="form-select form-select-sm js-credit-student" style="max-width:240px;">
              <option value="">Keep as credit for…</option>
              <?php foreach ($stu ?: [] as $sid => $s): ?><option value="<?= $sid ?>" <?= $sid === ($directIds[0] ?? 0) ? 'selected' : '' ?>><?= h($s['student_ref'] . ' — ' . $s['name']) ?></option><?php endforeach; ?>
            </select>
          </span>
        </div>
      </div>

      <div class="small d-flex align-items-center gap-2 flex-wrap">
        <input type="checkbox" name="remember_payer" value="1" id="allocRemember" class="form-check-input mt-0" checked>
        <label for="allocRemember" class="form-check-label">Remember payer so future transfers are suggested automatically:</label>
        <input type="text" name="payer_pattern" class="form-control form-control-sm" style="width:200px;" value="<?= h($payerName) ?>">
      </div>
    </form>
    <?php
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

    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        // Searching (transfer no., name, amount, TPA ref) looks at every date
        $like = '%' . $q . '%';
        $where  = "(bt.transaction_id LIKE ? OR bt.description LIKE ? OR bt.freeagent_url LIKE ? OR CAST(bt.amount AS CHAR) LIKE ?
                    OR EXISTS (SELECT 1 FROM payments xp JOIN students xs ON xs.id = xp.student_id
                               WHERE xp.bank_transaction_id = bt.id AND (xs.student_ref LIKE ? OR CONCAT(xs.first_name,' ',xs.last_name) LIKE ?)))";
        $params = [$like, $like, '%/' . ltrim(preg_replace('/^FA-/i', '', $q)), $q . '%', $like, $like];
    } else {
        $where  = 'bt.dated_on BETWEEN ? AND ?';
        $params = [$dateFrom, $dateTo];
    }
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
        ['bt.id', 'bt.dated_on', 'bt.amount', 'bt.description', 'bt.id', 'bt.id'],
        function (array $r) use ($filter, $db): array {
            $isExpense = (float) $r['amount'] < 0;
            $amountCell = '<span class="fw-700 ' . ($isExpense ? 'text-danger' : 'text-success') . '">' . formatMoney($r['amount']) . '</span>';

            if ($filter === 'money_out') {
                $matchCell = '<span class="text-muted small">Money out — no action needed</span>';
            } elseif ($filter === 'matched') {
                $matchCell = bankTxSplitHtml($db, $r);
            } elseif ($r['suggested_invoice_id']) {
                $matchCell = '<span class="badge bg-info text-dark">' . h($r['suggested_invoice_number']) . '</span>'
                    . '<span class="text-muted small d-block">' . h($r['suggested_student_name']) . ' — ' . formatMoney($r['suggested_amount_due']) . ' (' . h($r['match_confidence'] ?? '') . ')</span>';
            } else {
                $matchCell = '<span class="text-muted">—</span>';
            }

            $ref = bankTxRef($r);
            $row = [
                (string) $r['id'],
                '<span class="text-nowrap">' . formatDate($r['dated_on']) . '</span>',
                $amountCell,
                '<span class="text-muted">' . h($r['description'] ?? '') . '</span>'
                  . ($ref !== '' ? '<div class="small text-nowrap"><i class="bi bi-hash text-muted"></i><span class="font-monospace user-select-all" title="Bank transfer no.">' . h($ref) . '</span></div>' : ''),
                $matchCell,
            ];

            if ($filter === 'unmatched') {
                $guess = bankTxGuessStudents($db, $r);
                $hint = '';
                if ($guess['direct']) {
                    $hint = '<div class="small text-muted mt-1"><i class="bi bi-person-check me-1"></i>' . h(implode(', ', array_map(fn($s) => $s['student_ref'], $guess['direct'])))
                          . (count($guess['all']) > count($guess['direct']) ? ' <span class="text-info">+ siblings</span>' : '') . '</div>';
                }
                $row[] = '<div class="d-flex gap-1 align-items-start flex-wrap">'
                    . '<button type="button" class="btn btn-sm btn-success py-0 js-alloc" data-tx="' . (int) $r['id'] . '" style="font-size:.78rem;"><i class="bi bi-diagram-3 me-1"></i>Match</button>'
                    . '<form method="POST" class="d-inline" data-no-ajax="1">'
                    . '<input type="hidden" name="csrf_token" value="' . h(csrfToken()) . '">'
                    . '<input type="hidden" name="tx_id" value="' . (int) $r['id'] . '">'
                    . '<button type="submit" name="action" value="ignore" class="btn btn-sm btn-outline-secondary py-0" style="font-size:.78rem;" data-confirm="Ignore this transaction? It won\'t be suggested again.">Ignore</button>'
                    . '</form></div>' . $hint;
            } elseif ($filter === 'matched' || $filter === 'ignored') {
                $isM = $filter === 'matched';
                $row[] = '<form method="POST" class="d-inline" data-no-ajax="1">'
                    . '<input type="hidden" name="csrf_token" value="' . h(csrfToken()) . '">'
                    . '<input type="hidden" name="tx_id" value="' . (int) $r['id'] . '">'
                    . '<button type="submit" name="action" value="' . ($isM ? 'unmatch' : 'restore') . '" class="btn btn-sm btn-outline-danger py-0 text-nowrap" style="font-size:.78rem;" data-confirm="'
                    . ($isM ? 'Undo this match? The payments it recorded are removed (and any credit it gave) and the transfer goes back to Needs Review so you can match it again — e.g. to the right month.'
                            : 'Move this transaction back to Needs Review?') . '">'
                    . '<i class="bi bi-arrow-counterclockwise me-1"></i>' . ($isM ? 'Undo match' : 'Restore') . '</button></form>';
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

    if ($action === 'unmatch' || $action === 'restore') {
        try {
            $db->beginTransaction();
            if ($action === 'unmatch') {
                $what = bankTxUnmatch($db, $txId);
                $msg = 'Match undone: ' . $what . ' The transfer is back in Needs Review.';
            } else {
                $db->prepare('UPDATE bank_transactions SET status = "unmatched", matched_by = NULL, matched_at = NULL WHERE id = ? AND status = "ignored"')->execute([$txId]);
                $msg = 'Transaction moved back to Needs Review.';
            }
            $db->commit();
            logActivity($action === 'unmatch' ? 'bank_tx_unmatched' : 'bank_tx_restored', "Bank transaction #{$txId}: {$msg}");
            setFlash('success', $msg);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            setFlash('danger', 'Could not undo: ' . $e->getMessage());
        }
        header('Location: bank-transactions.php?' . http_build_query($_GET)); exit;
    }

    $tx = $db->prepare('SELECT * FROM bank_transactions WHERE id = ? AND status = "unmatched"');
    $tx->execute([$txId]); $tx = $tx->fetch();

    if ($tx) {
        if ($action === 'allocate') {
            $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
            $fail = function (string $msg) use ($isAjax) {
                if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => $msg]); exit; }
                setFlash('danger', $msg); header('Location: bank-transactions.php?' . http_build_query($_GET)); exit;
            };
            $txAmount = round((float) $tx['amount'], 2);
            $allocs = [];
            $total = 0.0;
            $balStmt = $db->prepare('SELECT i.id, i.student_id, ' . FEE_BALANCE_SQL . ' AS balance FROM invoices i ' . FEE_PAID_JOIN . ' WHERE i.id = ?');
            // Expected fees changed in the popup: apply first so balances reflect them
            $feeChanges = [];
            foreach ((array) ($_POST['setfee'] ?? []) as $invId => $fee) {
                if (trim((string) $fee) === '') continue;
                $fee = round((float) $fee, 2);
                $cur = $db->prepare('SELECT i.amount_due, COALESCE(pp.paid,0) AS paid FROM invoices i ' . FEE_PAID_JOIN . ' WHERE i.id = ?');
                $cur->execute([(int) $invId]);
                $c = $cur->fetch();
                if (!$c || abs((float) $c['amount_due'] - $fee) < 0.005) continue;
                if ($fee < (float) $c['paid'] - 0.005) $fail('An expected fee can\'t be less than what has already been paid for that month.');
                $feeChanges[(int) $invId] = [$fee, round($fee - (float) $c['amount_due'], 2)];
            }
            foreach ((array) ($_POST['alloc'] ?? []) as $invId => $amt) {
                $amt = round((float) $amt, 2);
                if ($amt <= 0) continue;
                $balStmt->execute([(int) $invId]);
                $b = $balStmt->fetch();
                if (!$b) $fail('One of the selected months no longer exists — reload and try again.');
                if (isset($feeChanges[(int) $invId])) $b['balance'] = (float) $b['balance'] + $feeChanges[(int) $invId][1];
                if ($amt > (float) $b['balance'] + 0.005) $fail('An amount is more than that month\'s balance — put the extra into credit instead.');
                $allocs[] = [(int) $invId, $amt, (int) $b['student_id']];
                $total += $amt;
            }
            // Months with no fee entered yet for the chosen period: create them now
            $period = feeMonthStart(preg_match('/^\d{4}-\d{2}$/', $_POST['period'] ?? '') ? $_POST['period'] : date('Y-m'));
            $newFees = [];
            foreach ((array) ($_POST['newalloc'] ?? []) as $sid => $amt) {
                $amt = round((float) $amt, 2);
                if ($amt <= 0) continue;
                $fee = round((float) ($_POST['newfee'][$sid] ?? 0), 2);
                if ($fee <= 0) $fee = $amt;   // optional: no expected fee given → the amount paid is the fee
                if ($amt > $fee + 0.005) $fail('A payment is more than that month\'s fee — put the extra into credit instead.');
                $newFees[] = [(int) $sid, $fee, $amt];
                $total += $amt;
            }
            $credit = round($txAmount - $total, 2);
            if ($credit < -0.005) $fail('Allocated £' . number_format($total, 2) . ' is more than the transfer (£' . number_format($txAmount, 2) . ').');
            $creditStudent = (int) ($_POST['credit_student_id'] ?? 0);
            if ($credit > 0.005 && !$creditStudent) $fail('£' . number_format($credit, 2) . ' is unallocated — choose which student keeps it as credit, or allocate it to a month.');
            if (!$allocs && !$newFees && $credit <= 0.005) $fail('Nothing allocated.');

            try {
                $db->beginTransaction();
                foreach ($feeChanges as $invId => [$fee, $delta]) {
                    $db->prepare('UPDATE invoices SET amount = ?, discount = 0, amount_due = ?, updated_at = NOW() WHERE id = ?')->execute([$fee, $fee, $invId]);
                    recalcInvoiceStatus($db, $invId);
                }
                foreach ($newFees as [$sid, $fee, $amt]) {
                    $ex = $db->prepare("SELECT id FROM invoices WHERE student_id = ? AND billing_month = ? AND status NOT IN ('cancelled','refunded') ORDER BY id DESC LIMIT 1");
                    $ex->execute([$sid, $period]);
                    $invId = (int) $ex->fetchColumn();
                    if (!$invId) {
                        $db->prepare("INSERT INTO invoices (invoice_number, student_id, amount, discount, amount_due, period_label, billing_month, due_date, status, created_by)
                                      VALUES (?,?,?,0,?,?,?,?,'unpaid',?)")
                           ->execute([generateInvoiceNumber(), $sid, $fee, $fee, feeMonthLabel($period), $period, feeMonthDueDate($period), currentUserId() ?: null]);
                        $invId = (int) $db->lastInsertId();
                    }
                    $allocs[] = [$invId, $amt, $sid];
                }
                $paymentIds = applyFeeAllocations($db, array_map(fn($a) => [$a[0], $a[1]], $allocs), $tx['dated_on'], 'bacs', $txId,
                    'Bank transfer: ' . ($tx['description'] ?? ''), currentUserId() ?: null, max(0, $credit), $creditStudent ?: null,
                    bankTxRef($tx) ?: null);
                bankTxRecordCredit($db, $txId, $credit > 0.005 ? $creditStudent : null, max(0, $credit));
                $db->prepare('UPDATE bank_transactions SET status = "matched", matched_invoice_id = ?, matched_payment_id = ?, matched_by = ?, matched_at = NOW() WHERE id = ?')
                   ->execute([$allocs[0][0] ?? null, $paymentIds[0] ?? null, currentUserId() ?: null, $txId]);

                if (!empty($_POST['remember_payer'])) {
                    $pattern = trim((string) ($_POST['payer_pattern'] ?? ''));
                    $rememberStudent = $allocs[0][2] ?? $creditStudent;
                    if ($pattern !== '' && $rememberStudent) {
                        $db->prepare('INSERT INTO bank_payer_mappings (payer_pattern, student_id, created_by, last_used_at)
                                      VALUES (?,?,?,NOW())
                                      ON DUPLICATE KEY UPDATE student_id = VALUES(student_id), hit_count = hit_count + 1, last_used_at = NOW()')
                           ->execute([$pattern, $rememberStudent, currentUserId() ?: null]);
                    }
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $fail('Could not save: ' . $e->getMessage());
            }
            $msg = 'Matched £' . number_format($txAmount, 2) . ' across ' . count($allocs) . ' month' . (count($allocs) === 1 ? '' : 's')
                 . ($credit > 0.005 ? ' (£' . number_format($credit, 2) . ' kept as credit)' : '') . '.';
            logActivity('bank_tx_matched', "Bank transaction #{$txId}: {$msg}");
            if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok' => true, 'message' => $msg]); exit; }
            setFlash('success', $msg);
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
  <a href="monthly.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Monthly Fees</a>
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

<div class="mb-2" style="max-width:520px;">
  <div class="input-group input-group-sm">
    <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
    <input type="search" data-dt-filter="q" class="form-control" placeholder="Search transfer no., payer name, amount or TPA ID — all dates">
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
        <?php if (in_array($filter, ['unmatched', 'matched', 'ignored'], true)): ?><th class="pe-3 no-sort">Action</th><?php endif; ?>
      </tr>
    </thead>
    <tbody></tbody>
  </table>
</div>

<!-- Allocation modal: split one transfer across siblings / months -->
<div class="modal fade" id="allocModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header"><h5 class="modal-title"><i class="bi bi-diagram-3 me-2"></i>Match bank payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="allocBody"></div>
      <div class="modal-footer">
        <span class="small text-danger me-auto js-alloc-error"></span>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-success js-alloc-save"><i class="bi bi-check-lg me-1"></i>Save match</button>
      </div>
    </div>
  </div>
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

// ── Allocation editor ──
(function () {
  const modalEl = document.getElementById('allocModal');
  const body = document.getElementById('allocBody');
  const saveBtn = modalEl.querySelector('.js-alloc-save');
  const errEl = modalEl.querySelector('.js-alloc-error');
  let currentTx = null;
  const money = v => '£' + (Math.round(v * 100) / 100).toFixed(2);

  const load = (txId, students, period) => {
    currentTx = txId;
    body.innerHTML = '<div class="text-center py-5"><div class="spinner-border" style="color:var(--navy);"></div></div>';
    const q = new URLSearchParams({ alloc: txId });
    if (students) q.set('students', students);
    if (period) q.set('period', period);
    fetch('bank-transactions.php?' + q).then(r => r.text()).then(html => { body.innerHTML = html; recalc(); });
  };

  const recalc = () => {
    const form = document.getElementById('allocForm');
    if (!form) { saveBtn.disabled = true; return; }
    const amount = parseFloat(form.dataset.amount);
    let total = 0, over = false, needFee = false;
    form.querySelectorAll('.js-alloc-amt').forEach(i => {
      const v = parseFloat(i.value) || 0;
      if (v > parseFloat(i.dataset.balance) + 0.005) over = true;
      total += v;
    });
    const left = Math.round((amount - total) * 100) / 100;
    form.querySelector('.js-alloc-total').textContent = money(total);
    form.querySelector('.js-alloc-left').textContent = money(Math.abs(left));
    form.querySelector('.js-alloc-left-label').textContent = left < 0 ? 'Over-allocated by' : 'Left over → credit';
    const creditSel = form.querySelector('.js-credit-student');
    creditSel.style.display = left > 0.005 ? '' : 'none';
    let err = '';
    if (needFee) err = 'Enter the expected fee for the new month.';
    else if (over) err = 'An amount is more than that month owes — reduce it; the extra goes to credit.';
    else if (left < -0.005) err = 'Allocated more than the transfer amount.';
    else if (left > 0.005 && !creditSel.value) err = 'Choose who keeps the ' + money(left) + ' left over, or allocate it to a month.';
    else if (total <= 0 && left <= 0.005) err = 'Nothing allocated.';
    errEl.textContent = err;
    saveBtn.disabled = !!err;
  };

  document.addEventListener('click', e => {
    const b = e.target.closest('.js-alloc');
    if (!b) return;
    errEl.textContent = '';
    load(b.dataset.tx, '');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  });

  // Student search (Add another student)
  body.addEventListener('input', e => {
    if (!e.target.classList.contains('js-alloc-search')) return;
    const box = body.querySelector('.js-alloc-results');
    const terms = e.target.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
    let shown = 0;
    box.querySelectorAll('.js-alloc-add-btn').forEach(b => {
      const ok = terms.length && shown < 30 && terms.every(t => b.dataset.text.includes(t));
      b.style.display = ok ? '' : 'none';
      if (ok) shown++;
    });
    box.querySelector('.js-alloc-noresults').style.display = terms.length && !shown ? '' : 'none';
    box.style.display = terms.length ? '' : 'none';
  });
  body.addEventListener('keydown', e => {
    if (e.target.classList.contains('js-alloc-search') && e.key === 'Enter') {
      e.preventDefault();
      const first = [...body.querySelectorAll('.js-alloc-add-btn')].find(b => b.style.display !== 'none');
      if (first) first.click();
    }
  });
  body.addEventListener('click', e => {
    const b = e.target.closest('.js-alloc-add-btn');
    if (!b) return;
    const form = document.getElementById('allocForm');
    if (b.dataset.loaded) {
      body.querySelector('.js-alloc-results').style.display = 'none';
      const tr = form.querySelector('tr[data-sid="' + b.dataset.sid + '"]');
      if (tr) { tr.scrollIntoView({ block: 'center' }); tr.classList.add('table-info'); setTimeout(() => tr.classList.remove('table-info'), 1500); tr.querySelector('.js-fee-input')?.focus(); }
      return;
    }
    load(currentTx, [form.dataset.students, b.dataset.sid].filter(Boolean).join(','), form.querySelector('.js-alloc-period').value);
  });

  body.addEventListener('input', e => { if (e.target.classList.contains('js-fee-input')) {
    const tr = e.target.closest('tr'), amt = tr.querySelector('.js-alloc-amt');
    const fee = parseFloat(e.target.value) || 0, paid = parseFloat(e.target.dataset.paid) || 0;
    if (amt.dataset.new) {
      amt.dataset.balance = fee > 0 ? fee : 999999;   // blank fee = the amount paid becomes the fee
    } else {
      amt.dataset.balance = Math.max(0, fee - paid);
      tr.querySelector('.js-owed-cell').textContent = money(Math.max(0, fee - paid));
    }
    recalc();
  } else if (e.target.classList.contains('js-alloc-amt')) {
    e.target.closest('tr').querySelector('.js-alloc-check').checked = (parseFloat(e.target.value) || 0) > 0;
    recalc();
  }});
  body.addEventListener('change', e => {
    const form = document.getElementById('allocForm');
    if (e.target.classList.contains('js-alloc-check')) {
      const amt = e.target.closest('tr').querySelector('.js-alloc-amt');
      if (!e.target.checked) { amt.value = ''; }
      else {
        let used = 0;
        form.querySelectorAll('.js-alloc-amt').forEach(i => { if (i !== amt) used += parseFloat(i.value) || 0; });
        const left = Math.max(0, parseFloat(form.dataset.amount) - used);
        amt.value = Math.min(parseFloat(amt.dataset.balance), left).toFixed(2);
      }
      recalc();
    } else if (e.target.classList.contains('js-alloc-period')) {
      load(currentTx, form.dataset.students, e.target.value);
    } else if (e.target.classList.contains('js-credit-student')) {
      recalc();
    }
  });

  saveBtn.addEventListener('click', () => {
    const form = document.getElementById('allocForm');
    if (!form) return;
    saveBtn.disabled = true;
    fetch('bank-transactions.php', { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(r => r.json()).then(res => {
        if (!res.ok) { errEl.textContent = res.error || 'Could not save'; saveBtn.disabled = false; return; }
        bootstrap.Modal.getInstance(modalEl).hide();
        if (window.showToast) showToast(res.message, 'success');
        $('.dt-table-ajax').DataTable().ajax.reload(null, false);
      }).catch(() => { errEl.textContent = 'Could not save — please try again.'; saveBtn.disabled = false; });
  });
})();
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
?>
