<?php
// =====================================================
// TPA IMS — Cron Job: FreeAgent Bank Feed Sync
// No shebang line here (unlike other admin/cron/*.php) — this one is also
// triggered over HTTP via the Sync Now / Deep Check buttons, and a leading
// "#!/usr/bin/env php" line is only swallowed by the CLI SAPI; served over
// HTTP it prints as literal text before anything else runs.
// Schedule:
//   */15 * * * *  /usr/bin/php /path/to/tpaAG/admin/cron/sync-freeagent-transactions.php
//   0 3   * * *   /usr/bin/php /path/to/tpaAG/admin/cron/sync-freeagent-transactions.php --deep
//
// The 15-minute run pulls new/updated bank_transactions since the last sync
// (or the last 180 days, on first connection) and updates the bank balance.
// The nightly --deep run ignores the incremental cursor and re-pulls the
// full 180-day window, as a consistency check against transactions FreeAgent
// edited/backdated in a way "updated_since" might not surface, or a run that
// silently never happened (a dead cron, a long outage, ...).
//
// Can also be triggered on demand by an admin from Fees → Bank Transactions
// or Settings → FreeAgent ("Sync Now" / "Run Deep Check") — hence the
// web-vs-CLI auth split below, matching admin/cron/auto-invoices.php.
//
// Pulls bank_transactions from FreeAgent for the configured bank account and
// stages every transaction in `bank_transactions`. Money-in transactions go
// through the matching engine below, in priority order:
//
//   1. A payer pattern staff previously confirmed (bank_payer_mappings)
//   2. The invoice number appears in the description — ties to that exact
//      invoice regardless of whose it is
//   3. The student's own student_ref appears in the description — this is
//      what parents are told to use as the bank reference (see auto-invoices.php
//      and reminders/index.php), stable across every payment they ever make
//   4. A parent's name appears in the description and uniquely identifies
//      one student (siblings make this ambiguous — surfaced for staff to
//      pick, not auto-applied)
//   5. The student's own name + an exact amount match, uniquely
//   6. Exactly one open invoice shares the transaction's amount with no
//      other signal — surfaced as a weak suggestion, never auto-applied
//
// Once a student/invoice is identified with enough confidence to act (1-3),
// the amount is applied to that student's oldest open invoice (or the exact
// invoice a reference pinpointed): a short amount records a partial payment,
// an exact amount reconciles it, and any excess is banked as an advance on
// students.credit_balance rather than guessed onto a second invoice — drawn
// down automatically next time admin/cron/auto-invoices.php bills them.
//
// Negative transactions (money out) are staged too, for staff to review as
// a refund or expense, but never go through invoice matching.
//
// Anything staff confirm manually that didn't carry a reference is offered
// back as a "remember this payer" checkbox on Fees → Bank Transactions,
// which writes to bank_payer_mappings for tier 1 above.
// =====================================================

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/FreeAgentService.php';

// If run from web, require an admin session. Real cron (CLI) skips auth.
$isCli = isCronRun();
if (!$isCli) {
    startSecureSession();
    requireRole(['admin']);
    header('Content-Type: text/plain');
}
$deep = $isCli ? cronHasArg('--deep') : isset($_GET['deep']);

$db = getDB();
echo "[" . date('Y-m-d H:i:s') . "] FreeAgent sync started" . ($deep ? ' (deep check)' : '') . "\n";

if (!FreeAgentService::isConnected()) {
    echo "  Not connected — connect FreeAgent under Settings → FreeAgent first. Exiting.\n";
    exit(0);
}

$bankAccountUrl = getSetting('freeagent_bank_account_url');
if ($bankAccountUrl === '') {
    echo "  No bank account selected — pick one under Settings → FreeAgent. Exiting.\n";
    exit(0);
}

// Bank balance — cheap enough to refresh on every run, incremental or deep.
$accounts = FreeAgentService::listBankAccounts();
foreach ($accounts as $acc) {
    if (($acc['url'] ?? '') === $bankAccountUrl) {
        $saveSetting = $db->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
        $saveSetting->execute(['freeagent_bank_balance', $acc['current_balance'] ?? '']);
        $saveSetting->execute(['freeagent_balance_updated_at', date('c')]);
        echo "  Bank balance: £" . number_format((float) ($acc['current_balance'] ?? 0), 2) . "\n";
        break;
    }
}

$lastSynced = getSetting('freeagent_last_synced_at');
$lookbackDays = 180;
if ($deep) {
    // Ignore the incremental cursor entirely and re-pull the full window.
    $transactions = FreeAgentService::listBankTransactions($bankAccountUrl, null, date('Y-m-d', strtotime("-{$lookbackDays} days")));
} else {
    $transactions = FreeAgentService::listBankTransactions(
        $bankAccountUrl,
        $lastSynced !== '' ? $lastSynced : null,
        $lastSynced === '' ? date('Y-m-d', strtotime("-{$lookbackDays} days")) : null
    );
}
echo "  Fetched " . count($transactions) . " transaction(s) from FreeAgent\n";

$openInvoiceRows = $db->query("
    SELECT i.id, i.invoice_number, i.due_date,
           (i.amount_due - i.written_off - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id AND p.reconciled = 1), 0)) AS remaining,
           s.id AS student_id, s.student_ref, s.first_name, s.last_name,
           CONCAT(s.first_name,' ',s.last_name) AS student_name
    FROM invoices i
    JOIN students s ON s.id = i.student_id
    WHERE i.status IN ('unpaid','overdue','partial')
    ORDER BY i.billing_month ASC, i.due_date ASC
")->fetchAll();

// TPA ref number → student id, for transfers that name several children
$refNumToStudent = [];
foreach ($db->query("SELECT id, student_ref, status FROM students") as $srow) {
    if (preg_match('/(\d+)$/', $srow['student_ref'], $mm) && ($srow['status'] === 'active' || !isset($refNumToStudent[(int) $mm[1]]))) {
        $refNumToStudent[(int) $mm[1]] = (int) $srow['id'];
    }
}

// Group into per-student records — "primary" is the oldest-due open invoice,
// used whenever a match identifies the student but not a specific invoice.
$students = [];
foreach ($openInvoiceRows as $row) {
    $sid = $row['student_id'];
    if (!isset($students[$sid])) {
        $students[$sid] = [
            'student_id'    => $sid,
            'student_ref'   => $row['student_ref'],
            'first_name'    => $row['first_name'],
            'last_name'     => $row['last_name'],
            'student_name'  => $row['student_name'],
            'open_invoices' => [],
        ];
    }
    $students[$sid]['open_invoices'][] = ['id' => $row['id'], 'invoice_number' => $row['invoice_number'], 'remaining' => (float) $row['remaining']];
}

$parentRows = $db->query("
    SELECT sp.parent_name, sp.student_id
    FROM student_parents sp
    JOIN students s ON s.id = sp.student_id AND s.status = 'active'
")->fetchAll();
$parentNameToStudents = [];
foreach ($parentRows as $p) {
    $key = mb_strtolower(trim($p['parent_name']));
    if ($key === '') continue;
    $parentNameToStudents[$key][] = (int) $p['student_id'];
}

$payerMappings = $db->query('SELECT payer_pattern, student_id FROM bank_payer_mappings')->fetchAll();

$staged = 0; $autoMatched = 0; $suggested = 0;

$insert = $db->prepare('INSERT INTO bank_transactions
    (freeagent_url, bank_account_url, transaction_id, dated_on, amount, description, unexplained_amount, status, suggested_invoice_id, match_confidence, matched_invoice_id, matched_payment_id, matched_at, raw_json)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE description = VALUES(description), unexplained_amount = VALUES(unexplained_amount), raw_json = VALUES(raw_json), updated_at = NOW()');

$exists = $db->prepare('SELECT id, status FROM bank_transactions WHERE freeagent_url = ?');
$updateSuggestion = $db->prepare('UPDATE bank_transactions SET suggested_invoice_id = ?, match_confidence = ? WHERE freeagent_url = ?');

foreach ($transactions as $tx) {
    $amount = (float) ($tx['amount'] ?? 0);
    $exists->execute([$tx['url']]);
    $existingRow = $exists->fetch();
    $alreadyKnown = (bool) $existingRow;
    $description = $tx['description'] ?? '';

    if ($amount <= 0) {
        // Money out — stage for review as a possible expense/refund, never auto-matched.
        if (!$alreadyKnown) {
            $insert->execute([
                $tx['url'], $tx['bank_account'] ?? $bankAccountUrl, $tx['transaction_id'] ?? null,
                $tx['dated_on'] ?? date('Y-m-d'), $amount, $description,
                (float) ($tx['unexplained_amount'] ?? 0), 'unmatched', null, null, null, null, null,
                json_encode($tx),
            ]);
            $staged++;
        }
        continue;
    }

    // A transaction staff haven't actioned yet (still 'unmatched') is re-run
    // through the matcher every sync — not just once on first import — so a
    // matching-logic fix (e.g. a regex correction) or a newly learned payer
    // pattern retroactively resolves transactions that were stuck unmatched,
    // instead of only ever helping transactions imported after the fix.
    // Transactions staff have already matched/ignored are never re-touched.
    $needsMatch = !$alreadyKnown || $existingRow['status'] === 'unmatched';

    // One transfer naming several children (e.g. "TPA2836 TPA2837"): split it
    // across their open months automatically, but only when the amount is
    // exactly what they owe in total — anything else is left for staff to
    // split in the Bank Transactions "Match" editor.
    $split = $needsMatch ? findSiblingSplit($db, $description, $amount, $refNumToStudent) : null;
    if ($split) {
        if (!$alreadyKnown) {
            $insert->execute([
                $tx['url'], $tx['bank_account'] ?? $bankAccountUrl, $tx['transaction_id'] ?? null,
                $tx['dated_on'] ?? date('Y-m-d'), $amount, $description, (float) ($tx['unexplained_amount'] ?? 0),
                'matched', $split[0][0], 'student_ref', $split[0][0], null, date('Y-m-d H:i:s'), json_encode($tx),
            ]);
            $staged++;
        } else {
            $db->prepare("UPDATE bank_transactions SET status = 'matched', suggested_invoice_id = ?, match_confidence = 'student_ref', matched_invoice_id = ?, matched_at = NOW() WHERE freeagent_url = ?")
               ->execute([$split[0][0], $split[0][0], $tx['url']]);
        }
        $btIdQ = $db->prepare('SELECT id FROM bank_transactions WHERE freeagent_url = ?');
        $btIdQ->execute([$tx['url']]);
        $btId = (int) $btIdQ->fetchColumn();
        $pids = applyFeeAllocations($db, $split, $tx['dated_on'] ?? date('Y-m-d'), 'bacs', $btId,
                                    'Auto-matched sibling transfer via FreeAgent bank feed: ' . $description, null, 0, null, $tx['transaction_id'] ?? null);
        $db->prepare('UPDATE bank_transactions SET matched_payment_id = ? WHERE id = ?')->execute([$pids[0] ?? null, $btId]);
        // These months are now paid — drop them from this run's in-memory open list
        $paidIds = array_map(fn($a) => (int) $a[0], $split);
        foreach ($students as &$st) {
            $st['open_invoices'] = array_values(array_filter($st['open_invoices'], fn($i) => !in_array((int) $i['id'], $paidIds, true)));
        }
        unset($st);
        logActivity('freeagent_auto_matched', "FreeAgent bank feed split £" . number_format($amount, 2) . " across " . count($split) . " sibling months");
        echo "  Auto-matched £" . number_format($amount, 2) . " split across " . count($split) . " sibling month(s)\n";
        $autoMatched++;
        continue;
    }
    $match = $needsMatch ? findMatch($description, $amount, $students, $parentNameToStudents, $payerMappings) : null;

    if (!$alreadyKnown) {
        $insert->execute([
            $tx['url'],
            $tx['bank_account'] ?? $bankAccountUrl,
            $tx['transaction_id'] ?? null,
            $tx['dated_on'] ?? date('Y-m-d'),
            $amount,
            $description,
            (float) ($tx['unexplained_amount'] ?? 0),
            ($match && $match['auto']) ? 'matched' : 'unmatched',
            $match['invoice']['id'] ?? null,
            $match['confidence'] ?? null,
            ($match && $match['auto']) ? ($match['invoice']['id'] ?? null) : null,
            null, // matched_payment_id filled in below once the payment row exists
            ($match && $match['auto']) ? date('Y-m-d H:i:s') : null,
            json_encode($tx),
        ]);
        $staged++;
    } elseif ($needsMatch && $match && $match['auto']) {
        // Promote a previously-unmatched transaction straight to matched.
        $db->prepare("UPDATE bank_transactions SET status = 'matched', suggested_invoice_id = ?, match_confidence = ?, matched_invoice_id = ?, matched_at = NOW() WHERE freeagent_url = ?")
           ->execute([$match['invoice']['id'] ?? null, $match['confidence'], $match['invoice']['id'] ?? null, $tx['url']]);
    } elseif ($needsMatch && $match) {
        // Still not confident enough to auto-apply, but refresh the suggestion
        // shown to staff (e.g. the student dropdown's default) with the
        // corrected match.
        $updateSuggestion->execute([$match['invoice']['id'] ?? null, $match['confidence'], $tx['url']]);
    }

    if ($match && $match['auto']) {
        $paymentId = applyMatchedPayment($db, $match, $amount, $tx);
        if ($paymentId) {
            $db->prepare('UPDATE bank_transactions SET matched_payment_id = ? WHERE freeagent_url = ?')
               ->execute([$paymentId, $tx['url']]);
        }
        // Reflect the updated balance(s) for the rest of this run.
        if (isset($match['invoices'])) {
            $sid = $match['invoice']['student_id'];
            $remainingAmount = $amount;
            foreach ($students[$sid]['open_invoices'] as &$oi) {
                if ($remainingAmount <= 0.005) break;
                $pay = min($oi['remaining'], $remainingAmount);
                $oi['remaining'] = max(0, $oi['remaining'] - $pay);
                $remainingAmount = round($remainingAmount - $pay, 2);
            }
            unset($oi);
            $students[$sid]['open_invoices'] = array_values(array_filter($students[$sid]['open_invoices'], fn($i) => $i['remaining'] > 0.005));
        } elseif (isset($match['invoice'])) {
            $sid = $match['invoice']['student_id'];
            foreach ($students[$sid]['open_invoices'] as &$oi) {
                if ($oi['id'] === $match['invoice']['id']) {
                    $oi['remaining'] = max(0, $oi['remaining'] - $amount);
                }
            }
            unset($oi);
            $students[$sid]['open_invoices'] = array_values(array_filter($students[$sid]['open_invoices'], fn($i) => $i['remaining'] > 0.005));
        }
        $autoMatched++;
        echo "  Auto-matched £" . number_format($amount,2) . " ({$match['confidence']})" . (isset($match['invoice']) ? " -> invoice {$match['invoice']['invoice_number']}" : " -> credit (no open invoice)") . "\n";
    } elseif ($match) {
        $suggested++;
        echo "  Suggested (needs confirmation) £" . number_format($amount,2) . " -> invoice {$match['invoice']['invoice_number']}\n";
    }
}

$db->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
   ->execute(['freeagent_last_synced_at', date('c')]);

echo "[" . date('Y-m-d H:i:s') . "] Done. Staged $staged, auto-matched $autoMatched, suggested $suggested.\n";
cronHeartbeat($deep ? 'freeagent_deep' : 'freeagent_sync', "Staged $staged, auto-matched $autoMatched, suggested $suggested");

// ── Helpers ──────────────────────────────────────────

/**
 * Extracts the numeric suffix from a TPA student reference embedded in a
 * bank description, tolerant of missing hyphen/spacing, case, and an
 * optional leading "id" word — e.g. matches "TPA-0070", "TPA2836",
 * "Student idTPA-0070". Returns null when no such pattern is present.
 */
function extractStudentRefNumber(string $description): ?int {
    // No trailing \b — a digit run immediately followed by a letter (e.g.
    // "TPA2733ENISA", "TPA-0098-OCT") has no word boundary right after the
    // digits, since digit and letter are both word characters; \d+ already
    // stops cleanly at the first non-digit, so the boundary isn't needed.
    if (preg_match('/(?:^|[^a-zA-Z0-9]|id)TPA[\s-]*(\d+)/i', $description, $m)) {
        return (int) $m[1];
    }
    return null;
}

/**
 * @param array $students   student_id => ['student_id','student_ref','first_name','last_name','student_name','open_invoices'=>[['id','invoice_number','remaining'],...]]
 * @param array $parentNameToStudents lowercase parent name => [student_id, ...]
 * @param array $payerMappings [['payer_pattern'=>..., 'student_id'=>...], ...]
 * @return array{invoice?:array,confidence:string,auto:bool}|null  'invoice' (when present) is ['id','invoice_number','remaining','student_id']
 */
function findMatch(string $description, float $amount, array $students, array $parentNameToStudents, array $payerMappings): ?array {
    $desc = mb_strtolower($description);

    // Tier 1: a payer pattern staff previously confirmed on an earlier transaction.
    foreach ($payerMappings as $m) {
        $pattern = mb_strtolower(trim($m['payer_pattern']));
        $sid = (int) $m['student_id'];
        if ($pattern !== '' && stripos($desc, $pattern) !== false && isset($students[$sid])) {
            return matchAgainstStudent($students[$sid], $amount, 'learned');
        }
    }

    // Tier 2: the invoice number literally present — pinpoints one exact invoice,
    // regardless of which student's oldest invoice that happens to be.
    foreach ($students as $student) {
        foreach ($student['open_invoices'] as $inv) {
            if ($inv['invoice_number'] !== '' && stripos($desc, mb_strtolower($inv['invoice_number'])) !== false) {
                return ['invoice' => $inv + ['student_id' => $student['student_id']], 'confidence' => 'reference', 'auto' => true];
            }
        }
    }

    // Tier 3: the student's own permanent reference — what parents are told to
    // use as the bank reference on every payment (see auto-invoices.php).
    // Real-world bank descriptions vary in spacing/hyphenation/case and
    // sometimes prepend a word like "id" (e.g. "Student idTPA-0070",
    // "TPA2836", "TPA-0106") — extractStudentRefNumber() pulls the numeric
    // id out regardless of that formatting; a literal substring check is
    // kept as a fallback for any format the regex doesn't catch.
    $descRefNum = extractStudentRefNumber($description);
    foreach ($students as $student) {
        if ($student['student_ref'] === '') continue;
        $refNum = (int) preg_replace('/\D/', '', $student['student_ref']);
        $refMatches = ($descRefNum !== null && $refNum > 0 && $descRefNum === $refNum)
            || stripos($desc, mb_strtolower($student['student_ref'])) !== false;
        if ($refMatches) {
            return matchAgainstStudentAllInvoices($student, 'student_ref');
        }
    }

    // Tier 4: a parent's name, uniquely identifying one student. A parent
    // with more than one child enrolled makes this ambiguous — surfaced with
    // one of their children as a starting suggestion, never auto-applied.
    foreach ($parentNameToStudents as $name => $studentIds) {
        if (stripos($desc, $name) === false) continue;
        $uniqueIds = array_values(array_unique($studentIds));
        if (count($uniqueIds) > 1) {
            foreach ($uniqueIds as $sid) {
                if (!empty($students[$sid]['open_invoices'])) {
                    return ['invoice' => $students[$sid]['open_invoices'][0] + ['student_id' => $sid], 'confidence' => 'parent_multiple_children', 'auto' => false];
                }
            }
            continue;
        }
        $sid = reset($uniqueIds);
        if (isset($students[$sid])) {
            $result = matchAgainstStudent($students[$sid], $amount, 'parent_name', true);
            if ($result) return $result;
        }
    }

    // Tier 5: the student's own name + an exact amount match, uniquely.
    // Weaker identity signal than 1-3, so no partial/excess handling here.
    $amountMatches = [];
    foreach ($students as $student) {
        $last  = mb_strtolower(trim($student['last_name']));
        $first = mb_strtolower(trim($student['first_name']));
        if (!(($last !== '' && stripos($desc, $last) !== false) || ($first !== '' && stripos($desc, $first) !== false))) continue;
        foreach ($student['open_invoices'] as $inv) {
            if (abs($inv['remaining'] - $amount) < 0.005) {
                $amountMatches[] = $inv + ['student_id' => $student['student_id']];
            }
        }
    }
    if (count($amountMatches) === 1) {
        return ['invoice' => $amountMatches[0], 'confidence' => 'amount_name', 'auto' => true];
    }

    // Tier 6: exactly one open invoice anywhere shares this amount, no other
    // signal at all. Surfaced as a weak suggestion, never auto-applied —
    // more than one invoice sharing the amount means manual verification.
    $allAmountMatches = [];
    foreach ($students as $student) {
        foreach ($student['open_invoices'] as $inv) {
            if (abs($inv['remaining'] - $amount) < 0.005) {
                $allAmountMatches[] = $inv + ['student_id' => $student['student_id']];
            }
        }
    }
    if (count($allAmountMatches) === 1) {
        return ['invoice' => $allAmountMatches[0], 'confidence' => 'amount_only', 'auto' => false];
    }

    return null;
}

/**
 * A transfer whose description names two or more students by TPA ref, and
 * whose amount exactly equals everything those students currently owe, is
 * split across their open months. Returns [[invoice_id, amount], ...] or null.
 */
function findSiblingSplit(PDO $db, string $description, float $amount, array $refNumToStudent): ?array {
    if (!preg_match_all('/(?:^|[^a-zA-Z0-9]|id)TPA[\s-]*(\d+)/i', $description, $m)) return null;
    $ids = [];
    foreach ($m[1] as $num) if (isset($refNumToStudent[(int) $num])) $ids[] = $refNumToStudent[(int) $num];
    $ids = array_values(array_unique($ids));
    if (count($ids) < 2) return null;
    $months = openFeeMonths($db, $ids);
    if (!$months) return null;
    $total = array_sum(array_map(fn($r) => (float) $r['balance'], $months));
    if (abs($total - $amount) >= 0.005) return null;
    return array_map(fn($r) => [(int) $r['id'], round((float) $r['balance'], 2)], $months);
}

/**
 * A student has been identified with confidence — apply the amount to their
 * oldest open invoice. Returns null (no usable match) if they have none,
 * rather than silently banking the whole amount as credit with nothing to
 * anchor it to.
 */
function matchAgainstStudent(array $student, float $amount, string $confidence, bool $exactAmountOnly = false): ?array {
    if (empty($student['open_invoices'])) return null;
    $primary = $student['open_invoices'][0]; // oldest due date first
    if ($exactAmountOnly && abs($primary['remaining'] - $amount) >= 0.005) return null;
    return ['invoice' => $primary + ['student_id' => $student['student_id']], 'confidence' => $confidence, 'auto' => true];
}

/**
 * Identity-level match (student_ref) — reconciles against ALL of the
 * student's open invoices, oldest first, rather than just the one. A
 * transaction that doesn't fully cover an invoice leaves it 'partial';
 * one that overshoots rolls on to the next open invoice; any true leftover
 * after every open invoice is covered is banked as advance credit exactly
 * like the single-invoice case.
 */
function matchAgainstStudentAllInvoices(array $student, string $confidence): ?array {
    if (empty($student['open_invoices'])) return null;
    $primary = $student['open_invoices'][0];
    return [
        'invoice'    => $primary + ['student_id' => $student['student_id']],
        'invoices'   => array_map(fn($inv) => $inv + ['student_id' => $student['student_id']], $student['open_invoices']),
        'confidence' => $confidence,
        'auto'       => true,
    ];
}

/**
 * Records the payment against the matched invoice. A short amount is a
 * partial payment; an exact amount reconciles the invoice; any excess is
 * banked on students.credit_balance rather than guessed onto another
 * invoice, and drawn down automatically next time auto-invoices.php runs.
 */
function applyMatchedPayment(PDO $db, array $match, float $amount, array $tx): ?int {
    if (!isset($match['invoice'])) return null;

    // Identity-level matches (student_ref) reconcile against every open
    // invoice for that student, oldest first, instead of just the one.
    if (isset($match['invoices'])) {
        return applyMatchedPaymentAcrossInvoices($db, $match, $amount, $tx);
    }

    $invoice   = $match['invoice'];
    $remaining = (float) $invoice['remaining'];
    $payAmount = min($remaining, $amount);
    $credit    = round($amount - $payAmount, 2);

    $paymentId = null;
    if ($payAmount > 0.005) {
        $db->prepare('INSERT INTO payments (invoice_id, student_id, amount, payment_date, method, reference, gateway_status, notes, reconciled, bank_transaction_id)
                      VALUES (?,?,?,?,"bacs",?,"succeeded",?,1,(SELECT id FROM bank_transactions WHERE freeagent_url = ?))')
           ->execute([
               $invoice['id'], $invoice['student_id'], $payAmount,
               $tx['dated_on'] ?? date('Y-m-d'),
               $tx['transaction_id'] ?? null,
               'Auto-matched via FreeAgent bank feed (' . $match['confidence'] . '): ' . ($tx['description'] ?? ''),
               $tx['url'] ?? '',
           ]);
        $paymentId = (int) $db->lastInsertId();

        $newStatus = recalcInvoiceStatus($db, (int) $invoice['id']);
    }

    if ($credit > 0.005) {
        $db->prepare('UPDATE students SET credit_balance = credit_balance + ? WHERE id = ?')->execute([$credit, $invoice['student_id']]);
        logActivity('freeagent_advance_credit', "FreeAgent bank feed banked £" . number_format($credit,2) . " advance credit for student #{$invoice['student_id']} (overpaid invoice {$invoice['invoice_number']})");
        echo "    + £" . number_format($credit,2) . " banked as advance credit\n";
    }

    logActivity('freeagent_auto_matched', "FreeAgent bank feed auto-matched £" . number_format($payAmount,2) . " ({$match['confidence']}) to invoice {$invoice['invoice_number']}");
    return $paymentId;
}

/**
 * Same accounting as applyMatchedPayment(), but walks every open invoice for
 * the student (oldest first) instead of stopping at one — a transaction that
 * only partly covers the first invoice marks it 'partial' and stops there;
 * one that covers it rolls the remainder onto the next invoice, and so on;
 * anything left after every open invoice is covered is banked as credit.
 * Returns the payment id of the first invoice touched, for
 * bank_transactions.matched_payment_id traceability.
 */
function applyMatchedPaymentAcrossInvoices(PDO $db, array $match, float $amount, array $tx): ?int {
    $remainingAmount = $amount;
    $firstPaymentId  = null;

    foreach ($match['invoices'] as $invoice) {
        if ($remainingAmount <= 0.005) break;
        $due       = (float) $invoice['remaining'];
        if ($due <= 0.005) continue;
        $payAmount = min($due, $remainingAmount);

        $db->prepare('INSERT INTO payments (invoice_id, student_id, amount, payment_date, method, reference, gateway_status, notes, reconciled, bank_transaction_id)
                      VALUES (?,?,?,?,"bacs",?,"succeeded",?,1,(SELECT id FROM bank_transactions WHERE freeagent_url = ?))')
           ->execute([
               $invoice['id'], $invoice['student_id'], $payAmount,
               $tx['dated_on'] ?? date('Y-m-d'),
               $tx['transaction_id'] ?? null,
               'Auto-matched via FreeAgent bank feed (' . $match['confidence'] . '): ' . ($tx['description'] ?? ''),
               $tx['url'] ?? '',
           ]);
        $paymentId = (int) $db->lastInsertId();
        $firstPaymentId ??= $paymentId;

        $newStatus = recalcInvoiceStatus($db, (int) $invoice['id']);

        logActivity('freeagent_auto_matched', "FreeAgent bank feed auto-matched £" . number_format($payAmount,2) . " ({$match['confidence']}) to invoice {$invoice['invoice_number']}" . ($newStatus === 'partial' ? ' (partial)' : ''));
        echo "    -> £" . number_format($payAmount,2) . " to invoice {$invoice['invoice_number']}" . ($newStatus === 'partial' ? ' (partially paid)' : '') . "\n";

        $remainingAmount = round($remainingAmount - $payAmount, 2);
    }

    if ($remainingAmount > 0.005) {
        $studentId = $match['invoice']['student_id'];
        $db->prepare('UPDATE students SET credit_balance = credit_balance + ? WHERE id = ?')->execute([$remainingAmount, $studentId]);
        logActivity('freeagent_advance_credit', "FreeAgent bank feed banked £" . number_format($remainingAmount,2) . " advance credit for student #{$studentId} (all open invoices covered)");
        echo "    + £" . number_format($remainingAmount,2) . " banked as advance credit\n";
    }

    return $firstPaymentId;
}
