<?php
// =====================================================
// TPA IMS — Global Helper Functions
// =====================================================

require_once __DIR__ . '/db.php';
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
}

// ── Formatting ──────────────────────────────────────

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function formatMoney($amount): string { return '£' . number_format((float)$amount, 2); }

function formatDate(?string $date, string $format = 'd M Y'): string {
    if (!$date) return '—';
    return date($format, strtotime($date));
}

function formatDateTime(?string $dt): string {
    if (!$dt) return '—';
    return date('d M Y H:i', strtotime($dt));
}

function timeAgo(string $datetime): string {
    $diff = time() - strtotime($datetime);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff/60) . 'm ago';
    if ($diff < 86400) return floor($diff/3600) . 'h ago';
    return floor($diff/86400) . 'd ago';
}

// ── Student Ref Generator ───────────────────────────

// Atomically take the next value of a counter setting. Reads straight from the
// DB (never getSetting()'s per-request cache), so calling it several times in
// one request — e.g. the auto-invoice cron billing many plans — or from two
// overlapping requests always yields distinct numbers.
function nextSettingCounter(string $key): int {
    $db = getDB();
    $db->prepare('UPDATE settings SET value = LAST_INSERT_ID(CAST(value AS UNSIGNED) + 1) WHERE `key` = ?')
       ->execute([$key]);
    return (int) $db->query('SELECT LAST_INSERT_ID()')->fetchColumn() - 1;
}

function generateStudentRef(): string {
    $val = nextSettingCounter('student_ref_next');
    return getSetting('student_ref_prefix') . '-'. str_pad($val, 4, '0', STR_PAD_LEFT);
}

function generateInvoiceNumber(): string {
    $val = nextSettingCounter('invoice_next_number');
    return getSetting('invoice_prefix') . '-' . date('Y') . '-' . str_pad($val, 4, '0', STR_PAD_LEFT);
}

// ── Cron helpers ────────────────────────────────────

// True when the script was started by a scheduler rather than a browser.
// php_sapi_name() alone isn't enough: on cPanel hosting /usr/bin/php is often
// the CGI binary (SAPI "cgi-fcgi"), which would otherwise be treated as a web
// request, bounced to the login page, and silently do nothing.
function isCronRun(): bool {
    return PHP_SAPI === 'cli' || (empty($_SERVER['REQUEST_METHOD']) && empty($_SERVER['HTTP_HOST']));
}

// CLI argument check that also works under CGI binaries (php-cgi exposes
// command-line arguments as $_GET keys instead of $argv).
function cronHasArg(string $arg): bool {
    global $argv;
    $args = $argv ?? ($_SERVER['argv'] ?? []);
    if (in_array($arg, (array) $args, true)) return true;
    return PHP_SAPI !== 'cli' && isCronRun() && array_key_exists($arg, $_GET);
}

// Record when a cron job last ran (and how), so the admin UI can show whether
// the scheduled jobs are actually firing.
function cronHeartbeat(string $job, string $summary = ''): void {
    try {
        $via = isCronRun() ? 'cron' : 'manual';
        $up  = getDB()->prepare('INSERT INTO settings (`key`, value, description) VALUES (?, ?, ?)
                                 ON DUPLICATE KEY UPDATE value = VALUES(value)');
        $up->execute(["cron_last_{$job}", json_encode(['at' => date('Y-m-d H:i:s'), 'via' => $via, 'summary' => $summary]),
                      "Last run of cron job {$job}"]);
        if ($via === 'cron') {
            $up->execute(["cron_lastauto_{$job}", date('Y-m-d H:i:s'), "Last scheduled (automatic) run of {$job}"]);
        }
    } catch (Throwable $e) { /* never let bookkeeping break the job */ }
}

// Last-run info for display: ['at','via','summary'] or null.
function cronLastRun(string $job): ?array {
    $row = getDB()->prepare('SELECT value FROM settings WHERE `key` = ?');
    $row->execute(["cron_last_{$job}"]);
    $v = $row->fetchColumn();
    $d = $v ? json_decode($v, true) : null;
    return is_array($d) ? $d : null;
}

// Small badge HTML: "Last cron run: 3h ago" (red if older than $staleHours).
function cronStatusBadge(string $job, int $staleHours = 26): string {
    $last = cronLastRun($job);
    $q = getDB()->prepare('SELECT value FROM settings WHERE `key` = ?');
    $q->execute(["cron_lastauto_{$job}"]);
    $autoAt = $q->fetchColumn() ?: null;
    if (!$autoAt) {
        $msg = 'Scheduled job has never run automatically';
        return '<span class="badge bg-danger-subtle text-danger-emphasis border border-danger-subtle" title="' . h($msg . ($last ? ' — last manual run ' . $last['at'] : '')) . '"><i class="bi bi-exclamation-triangle me-1"></i>Cron not running</span>';
    }
    $stale = (time() - strtotime($autoAt)) > $staleHours * 3600;
    return '<span class="badge ' . ($stale ? 'bg-danger-subtle text-danger-emphasis border border-danger-subtle' : 'bg-success-subtle text-success-emphasis border border-success-subtle')
         . '" title="Last automatic run ' . h($autoAt) . '"><i class="bi ' . ($stale ? 'bi-exclamation-triangle' : 'bi-check-circle') . ' me-1"></i>Auto-run ' . h(timeAgo($autoAt)) . '</span>';
}

// ── Settings ────────────────────────────────────────

function getSetting(string $key, string $default = ''): string {
    static $cache = [];
    if (!isset($cache[$key])) {
        $db = getDB();
        $stmt = $db->prepare('SELECT value FROM settings WHERE `key` = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        $cache[$key] = $row ? (string)$row['value'] : $default;
    }
    return $cache[$key];
}

// ── Status Badges ───────────────────────────────────

function leadStatusBadge(string $status): string {
    $s = leadStatuses()[$status] ?? ['label' => ucfirst(str_replace('_', ' ', $status)), 'color' => '#6c757d'];
    return '<span class="badge" style="background:' . h($s['color']) . ';color:' . contrastText($s['color']) . ';">' . h($s['label']) . '</span>';
}

function invoiceStatusBadge(string $status): string {
    $map = [
        'draft'     => 'badge bg-light text-dark border',
        'unpaid'    => 'badge bg-warning text-dark',
        'partial'   => 'badge bg-info text-dark',
        'paid'      => 'badge bg-success',
        'overdue'   => 'badge bg-danger',
        'cancelled' => 'badge bg-secondary',
        'refunded'  => 'badge bg-dark',
    ];
    $class = $map[$status] ?? 'badge bg-secondary';
    return '<span class="' . $class . '">' . h(ucfirst($status)) . '</span>';
}

function attendanceBadge(string $status): string {
    $map = [
        'present' => 'badge bg-success',
        'absent'  => 'badge bg-danger',
        'late'    => 'badge bg-warning text-dark',
        'excused' => 'badge bg-info text-dark',
    ];
    $class = $map[$status] ?? 'badge bg-secondary';
    return '<span class="' . $class . '">' . h(ucfirst($status)) . '</span>';
}

function studentStatusBadge(string $status): string {
    $map = [
        'active'    => 'badge bg-success',
        'inactive'  => 'badge bg-secondary',
        'suspended' => 'badge bg-warning text-dark',
        'left'      => 'badge bg-dark',
    ];
    $class = $map[$status] ?? 'badge bg-secondary';
    return '<span class="' . $class . '">' . h(ucfirst($status)) . '</span>';
}

// ── UK Grade Calculator ─────────────────────────────

function calculateGrade(float $percentage): string {
    if ($percentage >= 90) return 'A*';
    if ($percentage >= 80) return 'A';
    if ($percentage >= 70) return 'B';
    if ($percentage >= 60) return 'C';
    if ($percentage >= 50) return 'D';
    if ($percentage >= 40) return 'E';
    return 'F';
}

// ── Flash Messages ──────────────────────────────────

function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array {
    if (!empty($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

function renderFlash(): string {
    $flash = getFlash();
    if (!$flash) return '';
    $icons = ['success' => 'check-circle', 'danger' => 'x-circle', 'warning' => 'exclamation-triangle', 'info' => 'info-circle'];
    $icon  = $icons[$flash['type']] ?? 'info-circle';
    return '<div class="alert alert-' . h($flash['type']) . ' alert-dismissible fade show d-flex align-items-center gap-2" role="alert">
        <i class="bi bi-' . $icon . '-fill"></i>' . h($flash['message']) . '
        <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"></button>
    </div>';
}

// ── Pagination ──────────────────────────────────────

function paginate(int $total, int $page, int $perPage, string $url): string {
    $totalPages = (int) ceil($total / $perPage);
    if ($totalPages <= 1) return '';
    $out = '<nav><ul class="pagination pagination-sm mb-0">';
    for ($i = 1; $i <= $totalPages; $i++) {
        $active = $i === $page ? ' active' : '';
        $sep = strpos($url, '?') !== false ? '&' : '?';
        $out .= '<li class="page-item' . $active . '"><a class="page-link" href="' . h($url . $sep . 'page=' . $i) . '">' . $i . '</a></li>';
    }
    $out .= '</ul></nav>';
    return $out;
}

// ── WhatsApp deep link ──────────────────────────────

function waLink(string $number, string $message = ''): string {
    $number  = preg_replace('/\D/', '', $number);
    if (strlen($number) === 11 && $number[0] === '0') $number = '44' . substr($number, 1);
    $encoded = urlencode($message);
    return 'https://wa.me/' . $number . ($message ? '?text=' . $encoded : '');
}

// ── Monthly fee reconciliation ──────────────────────
require_once __DIR__ . '/fees.php';
// ── Courses / lead statuses / lead sources masters ──
require_once __DIR__ . '/masters.php';

/**
 * Clean the student form fields before saving. Blank optional fields become
 * NULL — MySQL strict mode rejects '' for ENUM/DATE columns (gender, dob…),
 * which used to make "Save" fail silently.
 */
function studentFormValues(array $in): array {
    $date = function ($v) {
        $v = trim((string) $v);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    };
    $opt = fn($v) => ($v = trim((string) $v)) === '' ? null : $v;
    $pid = (int) ($in['programme_id'] ?? 0);
    if ($pid && programmeName($pid) === '') $pid = 0;
    return [
        'first_name'    => trim((string) ($in['first_name'] ?? '')),
        'last_name'     => trim((string) ($in['last_name'] ?? '')),
        'dob'           => $date($in['dob'] ?? ''),
        'year_group'    => $opt($in['year_group'] ?? ''),
        'programme_id'  => $pid ?: null,
        'school'        => $opt($in['school'] ?? ''),
        'gender'        => in_array($in['gender'] ?? '', ['Male', 'Female', 'Other', 'Prefer not to say'], true) ? $in['gender'] : null,
        'centre'        => $opt($in['centre'] ?? ''),
        'join_date'     => $date($in['join_date'] ?? ''),
        'notes'         => $opt($in['notes'] ?? ''),
        'medical_notes' => $opt($in['medical_notes'] ?? ''),
        'status'        => in_array($in['status'] ?? '', ['active', 'inactive', 'suspended', 'left'], true) ? $in['status'] : 'active',
    ];
}
