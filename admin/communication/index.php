<?php
// =====================================================
// TPA IMS — Communications
// =====================================================

// ── AJAX: communications log table (DataTables server-side) ──
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    startSecureSession();
    requireLogin();
    $db = getDB();

    $filter = $_GET['type'] ?? '';
    $where  = '1=1';
    $params = [];
    if ($filter) { $where .= ' AND c.type = ?'; $params[] = $filter; }

    $sBadge = ['pending' => 'warning text-dark', 'sent' => 'info text-dark', 'delivered' => 'success', 'failed' => 'danger'];

    require_once __DIR__ . '/../includes/datatable-helper.php';
    handleDataTableRequest(
        $db,
        "SELECT c.type, c.to_number_or_email, c.message, c.status, c.created_at,
                COALESCE(u.name,'System') AS sent_by_name
         FROM communications c LEFT JOIN users u ON u.id = c.sent_by WHERE $where",
        $params,
        ['c.type', 'c.to_number_or_email', 'c.message', 'c.status', 'sent_by_name', 'c.created_at'],
        function (array $c) use ($sBadge): array {
            if ($c['type'] === 'whatsapp')     $typeBadge = '<span class="badge bg-success"><i class="bi bi-whatsapp me-1"></i>WhatsApp</span>';
            elseif ($c['type'] === 'email')    $typeBadge = '<span class="badge bg-primary"><i class="bi bi-envelope me-1"></i>Email</span>';
            else                                $typeBadge = '<span class="badge bg-secondary">' . h(ucfirst($c['type'])) . '</span>';
            $cls = $sBadge[$c['status']] ?? 'secondary';
            return [
                $typeBadge,
                h($c['to_number_or_email'] ?? '—'),
                '<span class="small text-muted" style="max-width:300px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;display:inline-block;" title="' . h($c['message']) . '">' . h($c['message']) . '</span>',
                '<span class="badge bg-' . $cls . '">' . h(ucfirst($c['status'])) . '</span>',
                h($c['sent_by_name']),
                '<span class="small text-muted">' . formatDateTime($c['created_at']) . '</span>',
            ];
        }
    );
}

$page_title   = 'Communications';
$page_section = 'communications';
require_once __DIR__ . '/../includes/header.php';

$db = getDB();

$filter = $_GET['type'] ?? '';
?>

<div class="page-header">
  <h1><i class="bi bi-chat-dots me-2" style="color:var(--gold);"></i>Communications Log</h1>
</div>

<!-- Filter tabs (toggle feeds a hidden data-dt-filter input — no page reload) -->
<div class="d-flex gap-2 mb-4 flex-wrap" id="comms-filter-tabs">
  <input type="hidden" data-dt-filter="type" id="comms-type-filter" value="<?= h($filter) ?>">
  <?php foreach (['' => 'All', 'whatsapp' => 'WhatsApp', 'email' => 'Email'] as $v => $l): ?>
    <button type="button" class="btn btn-sm comms-tab <?= $filter === $v ? 'btn-dark' : 'btn-outline-secondary' ?>" data-value="<?= h($v) ?>"><?= $l ?></button>
  <?php endforeach; ?>
</div>

<div class="tpa-table table-responsive">
  <table class="table table-hover mb-0 dt-table-ajax" data-ajax-url="?ajax=1" data-order-col="5" data-order-dir="desc">
    <thead><tr><th>Type</th><th>To</th><th>Message</th><th>Status</th><th>Sent By</th><th>Date</th></tr></thead>
    <tbody></tbody>
  </table>
</div>

<?php
$extra_js = <<<'JS'
<script>
document.querySelectorAll('#comms-filter-tabs .comms-tab').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('#comms-filter-tabs .comms-tab').forEach(b => b.classList.remove('btn-dark') || b.classList.add('btn-outline-secondary'));
    btn.classList.remove('btn-outline-secondary'); btn.classList.add('btn-dark');
    const input = document.getElementById('comms-type-filter');
    input.value = btn.dataset.value;
    input.dispatchEvent(new Event('change'));
  });
});
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
?>
