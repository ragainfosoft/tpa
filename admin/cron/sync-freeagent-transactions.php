#!/usr/bin/env php
<?php
// =====================================================
// TPA IMS — Cron Job: FreeAgent Bank Feed Sync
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
// web-vs-CLI auth split below, matching admin/cron/process-recurring.php.
//
// Pulls bank_transactions from FreeAgent for the configured bank account,
// stages every money-in transaction in `bank_transactions`, and
// auto-reconciles the ones matched with high confidence:
//
//   - the invoice number appears in the transaction description, or
//   - exactly one open invoice's remaining balance equals the transaction
//     amount AND that student's name appears in the description
//     (parents are told to use the student's name as the bank reference —
//     see the "Ref:" line in admin/cron/auto-invoices.php)
//
// Anything else is staged with a suggested_invoice_id (if any) for staff
// to confirm on Fees → Bank Transactions.
// =====================================================

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/FreeAgentService.php';

// If run from web, require an admin session. Real cron (CLI) skips auth.
$isCli = php_sapi_name() === 'cli';
if (!$isCli) {
    startSecureSession();
    requireRole(['admin']);
    header('Content-Type: text/plain');
}
$deep = $isCli ? in_array('--deep', $argv ?? [], true) : isset($_GET['deep']);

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

$openInvoices = $db->query("
    SELECT i.id, i.invoice_number, i.amount_due,
           COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id AND p.reconciled = 1), 0) AS paid,
           CONCAT(s.first_name,' ',s.last_name) AS student_name, s.first_name, s.last_name
    FROM invoices i
    JOIN students s ON s.id = i.student_id
    WHERE i.status IN ('unpaid','overdue','partial')
")->fetchAll();

$staged = 0; $autoMatched = 0; $suggested = 0;

$insert = $db->prepare('INSERT INTO bank_transactions
    (freeagent_url, bank_account_url, transaction_id, dated_on, amount, description, unexplained_amount, status, suggested_invoice_id, match_confidence, matched_invoice_id, matched_payment_id, matched_at, raw_json)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE description = VALUES(description), unexplained_amount = VALUES(unexplained_amount), raw_json = VALUES(raw_json), updated_at = NOW()');

$exists = $db->prepare('SELECT id FROM bank_transactions WHERE freeagent_url = ?');

foreach ($transactions as $tx) {
    $amount = (float) ($tx['amount'] ?? 0);
    if ($amount <= 0) continue; // money out — not a parent payment

    $exists->execute([$tx['url']]);
    $alreadyKnown = (bool) $exists->fetchColumn();

    $description = $tx['description'] ?? '';
    $match = $alreadyKnown ? null : findInvoiceMatch($description, $amount, $openInvoices);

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
        ($match && $match['auto']) ? $match['invoice']['id'] : null,
        null, // matched_payment_id filled in below once the payment row exists
        ($match && $match['auto']) ? date('Y-m-d H:i:s') : null,
        json_encode($tx),
    ]);
    $staged++;

    if ($match && $match['auto']) {
        $paymentId = recordAutoMatchedPayment($db, $match['invoice'], $amount, $tx);
        $db->prepare('UPDATE bank_transactions SET matched_payment_id = ? WHERE freeagent_url = ?')
           ->execute([$paymentId, $tx['url']]);
        // Remove the invoice from further matching this run and reflect its new balance
        $openInvoices = array_values(array_filter($openInvoices, fn($i) => $i['id'] !== $match['invoice']['id']));
        $autoMatched++;
        echo "  Auto-matched £" . number_format($amount,2) . " ({$match['confidence']}) -> invoice {$match['invoice']['invoice_number']}\n";
    } elseif ($match) {
        $suggested++;
        echo "  Suggested (needs confirmation) £" . number_format($amount,2) . " -> invoice {$match['invoice']['invoice_number']}\n";
    }
}

$db->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
   ->execute(['freeagent_last_synced_at', date('c')]);

echo "[" . date('Y-m-d H:i:s') . "] Done. Staged $staged, auto-matched $autoMatched, suggested $suggested.\n";

// ── Helpers ──────────────────────────────────────────

/**
 * @param array[] $openInvoices rows with id, invoice_number, amount_due, paid, student_name, first_name, last_name
 * @return array{invoice:array,confidence:string,auto:bool}|null
 */
function findInvoiceMatch(string $description, float $amount, array $openInvoices): ?array {
    $desc = mb_strtolower($description);

    // 1) Invoice number literally present in the description — unambiguous.
    foreach ($openInvoices as $inv) {
        if ($inv['invoice_number'] !== '' && stripos($desc, mb_strtolower($inv['invoice_number'])) !== false) {
            return ['invoice' => $inv, 'confidence' => 'reference', 'auto' => true];
        }
    }

    // 2) Exact remaining-balance match + the student's name appears in the description.
    //    This is what parents are actually told to use as the bank reference.
    $amountMatches = array_values(array_filter($openInvoices, function ($inv) use ($amount) {
        return abs(((float)$inv['amount_due'] - (float)$inv['paid']) - $amount) < 0.005;
    }));

    $nameMatches = array_filter($amountMatches, function ($inv) use ($desc) {
        $last  = mb_strtolower(trim($inv['last_name']));
        $first = mb_strtolower(trim($inv['first_name']));
        return ($last !== '' && stripos($desc, $last) !== false)
            || ($first !== '' && stripos($desc, $first) !== false);
    });

    if (count($nameMatches) === 1) {
        return ['invoice' => reset($nameMatches), 'confidence' => 'amount_name', 'auto' => true];
    }

    // 3) Exactly one open invoice shares this amount, but no name confirms it — surface, don't act.
    if (count($amountMatches) === 1) {
        return ['invoice' => reset($amountMatches), 'confidence' => 'amount_only', 'auto' => false];
    }

    return null;
}

function recordAutoMatchedPayment(PDO $db, array $invoice, float $amount, array $tx): int {
    $db->prepare('INSERT INTO payments (invoice_id, student_id, amount, payment_date, method, reference, gateway_status, notes, reconciled)
                  SELECT i.id, i.student_id, ?, ?, "bacs", ?, "succeeded", ?, 1
                  FROM invoices i WHERE i.id = ?')
       ->execute([
           $amount,
           $tx['dated_on'] ?? date('Y-m-d'),
           $tx['transaction_id'] ?? null,
           'Auto-matched via FreeAgent bank feed: ' . ($tx['description'] ?? ''),
           $invoice['id'],
       ]);
    $paymentId = (int) $db->lastInsertId();

    $paidStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = ? AND reconciled = 1');
    $paidStmt->execute([$invoice['id']]);
    $totalPaid = (float) $paidStmt->fetchColumn();

    $newStatus = $totalPaid >= (float) $invoice['amount_due'] ? 'paid' : 'partial';
    $db->prepare('UPDATE invoices SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$newStatus, $invoice['id']]);

    logActivity('freeagent_auto_matched', "FreeAgent bank feed auto-matched £" . number_format($amount,2) . " to invoice {$invoice['invoice_number']}");
    return $paymentId;
}
