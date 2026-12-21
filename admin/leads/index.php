<?php
// =====================================================
// TPA IMS — Leads CRM Index (Kanban + Table view)
// =====================================================

// ── AJAX: leads table view (DataTables server-side) ──
// Handled before header.php (which prints the full HTML document) so the
// JSON response isn't preceded by markup. The kanban view's own fetch()
// drag-drop update (further below) is untouched.
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    startSecureSession();
    requireLogin();
    $db = getDB();

    $search  = trim($_GET['q'] ?? '');
    $fStatus = $_GET['status'] ?? '';
    $fSource = $_GET['source'] ?? '';
    $where   = '1=1';
    $params  = [];
    if ($search)  { $where .= ' AND (l.name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.child_name LIKE ?)'; $p = "%$search%"; $params = array_merge($params, [$p,$p,$p,$p]); }
    if ($fStatus) { $where .= ' AND l.status = ?'; $params[] = $fStatus; }
    if ($fSource) { $where .= ' AND l.source = ?'; $params[] = $fSource; }

    require_once __DIR__ . '/../includes/datatable-helper.php';
    handleDataTableRequest(
        $db,
        "SELECT l.id, l.name, l.email, l.phone, l.child_name, l.child_year,
                l.course_interest, l.centre, l.source, l.status, l.next_followup_date, l.created_at
         FROM leads l WHERE $where",
        $params,
        ['l.id', 'l.name', 'l.child_name', 'l.course_interest', 'l.centre', 'l.source', 'l.status', 'l.created_at', 'l.next_followup_date'],
        function (array $l): array {
            $followUp = '<span class="text-muted small">—</span>';
            if ($l['next_followup_date']) {
                $over = $l['next_followup_date'] < date('Y-m-d');
                $followUp = '<span class="' . ($over ? 'text-danger fw-700' : '') . ' small">' . formatDate($l['next_followup_date']) . '</span>';
            }
            return [
                (string) $l['id'],
                '<div class="fw-600">' . h($l['name']) . '</div><div class="small text-muted">' . h($l['email'] ?? '') . ' ' . h($l['phone'] ?? '') . '</div>',
                h($l['child_name'] ?? '—') . ' <span class="badge bg-light text-dark border">' . h($l['child_year'] ?? '') . '</span>',
                h($l['course_interest'] ?? '—'),
                h($l['centre'] ?? '—'),
                '<span class="badge bg-light text-dark border">' . h($l['source'] ?? '') . '</span>',
                leadStatusBadge($l['status']),
                '<span class="small text-muted">' . formatDate($l['created_at']) . '</span>',
                $followUp,
            ];
        },
        'l.created_at DESC'
    );
}

// ── Facebook / Instagram lead sync (button + auto-sync when this page opens) ──
if (isset($_GET['fb_sync']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    require_once __DIR__ . '/../includes/FacebookLeadService.php';
    startSecureSession();
    requireLogin();
    header('Content-Type: application/json');
    if (!verifyCsrf(false)) { echo json_encode(['ok' => false, 'message' => 'Session expired — refresh the page.']); exit; }
    $auto = $_GET['fb_sync'] === 'auto';
    $last = FacebookLeadService::lastSync();
    // Auto-sync at most every 10 minutes, and only when the integration is on
    if ($auto && (getSetting('fb_leads_enabled', '0') !== '1' || ($last && strtotime($last['at']) > time() - 600))) {
        echo json_encode(['ok' => true, 'skipped' => true, 'created' => 0]); exit;
    }
    @set_time_limit(60);
    $res = (new FacebookLeadService())->syncRecent(50);
    if (!$auto) logActivity('fb_leads_synced', $res['message']);
    echo json_encode($res);
    exit;
}

$page_title   = 'Lead CRM';
$page_section = 'leads';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/FacebookLeadService.php';
$fbOn   = getSetting('fb_leads_enabled', '0') === '1';
$fbLast = FacebookLeadService::lastSync();

$db = getDB();

// Statuses come from Masters → Lead statuses. $allStatuses: every active one
// (KPI cards, filter); $columns: the ones shown as pipeline columns.
$allStatuses = array_map(fn($st) => ['label' => $st['label'], 'color' => $st['color'], 'closed' => $st['closed'], 'board' => $st['board']], leadStatuses(true));
$columns     = array_filter($allStatuses, fn($st) => $st['board']);

// Fetch all active staff for assign (include branch managers)
$staffList = $db->query('SELECT id, name FROM users WHERE role IN ("admin","staff","branch_manager") AND is_active = 1 ORDER BY name')->fetchAll();

// Lookups for the embedded Add Lead modal (same helpers add.php uses)
$branches    = getBranchNames(true);
$programmes  = getProgrammes();
$leadSources = getLeadSources();
$yearGroups  = getYearGroups();

// View toggle
$view = $_GET['view'] ?? '';

// Filters for table view — only used to pre-populate the filter bar; the
// table itself is fetched via AJAX (see the ajax branch above).
$search  = trim($_GET['q'] ?? '');
$fStatus = $_GET['status'] ?? '';
$fSource = $_GET['source'] ?? '';

$where  = '1=1';
$params = [];
if ($search)  { $where .= ' AND (l.name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.child_name LIKE ?)'; $p = "%$search%"; $params = array_merge($params, [$p,$p,$p,$p]); }
if ($fStatus) { $where .= ' AND l.status = ?'; $params[] = $fStatus; }
if ($fSource) { $where .= ' AND l.source = ?'; $params[] = $fSource; }

$countStmt = $db->prepare("SELECT COUNT(*) FROM leads l WHERE $where");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();

// KPI counts — one query, all statuses, defaulting missing ones to 0
$statusCounts = array_fill_keys(array_keys($allStatuses), 0);
foreach ($db->query('SELECT status, COUNT(*) c FROM leads GROUP BY status')->fetchAll() as $row) {
    if (isset($statusCounts[$row['status']])) $statusCounts[$row['status']] = (int) $row['c'];
}

// Kanban data
$kanbanData = [];
foreach (array_keys($columns) as $s) $kanbanData[$s] = [];

$allLeads = $db->query("SELECT l.*, u.name as assigned_name FROM leads l
    LEFT JOIN users u ON l.assigned_to = u.id
    WHERE status NOT IN (" . leadClosedStatusesSql() . ")
    ORDER BY created_at DESC")->fetchAll();
foreach ($allLeads as $l) if (isset($kanbanData[$l['status']])) $kanbanData[$l['status']][] = $l;

// Update status via AJAX POST (CSRF-protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update_status'])) {
    header('Content-Type: application/json');
    if (!verifyCsrf(false)) { echo json_encode(['ok'=>false,'error'=>'CSRF']); exit; }
    $id  = (int)$_POST['lead_id'];
    $st  = $_POST['new_status'];
    if ($id > 0 && array_key_exists($st, leadStatuses(true))) {
        $db->prepare('UPDATE leads SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$st, $id]);
        logActivity('lead_status_change', "Lead #$id moved to $st");
    }
    echo json_encode(['ok' => true]);
    exit;
}
?>

<div class="page-header">
  <div>
    <h1><i class="bi bi-funnel me-2" style="color:var(--gold);"></i>Lead CRM</h1>
    <p class="text-muted mb-0 small"><?= number_format($total) ?> leads total
      <span class="ms-2" id="fbSyncInfo" title="<?= h($fbLast['message'] ?? '') ?>">
        <i class="bi bi-meta"></i>
        <?php if (!$fbOn): ?><a href="../settings/index.php?tab=facebook" class="text-muted">Facebook/Instagram leads off — set up</a>
        <?php elseif ($fbLast): ?>Meta leads synced <?= h(timeAgo($fbLast['at'])) ?><?= !$fbLast['ok'] ? ' — <span class="text-danger">' . h(mb_strimwidth($fbLast['message'], 0, 90, '…')) . '</span>' : '' ?>
        <?php else: ?>Meta leads not synced yet<?php endif; ?>
      </span>
    </p>
  </div>
  <div class="d-flex gap-2 align-items-center flex-wrap">
    <!-- View toggle -->
    <div class="btn-group btn-group-sm">
      <a href="?view=kanban" class="btn <?= $view==='kanban'?'btn-dark':'btn-outline-secondary' ?>"><i class="bi bi-columns-gap me-1"></i>Kanban</a>
      <a href="?view=table" class="btn <?= $view==='table'?'btn-dark':'btn-outline-secondary' ?>"><i class="bi bi-table me-1"></i>Table</a>
    </div>
    <button type="button" class="btn btn-sm btn-outline-primary" id="fbSyncBtn" title="Fetch new Facebook / Instagram lead form submissions now"><i class="bi bi-arrow-repeat me-1"></i>Sync Meta leads</button>
    <button type="button" class="btn btn-sm btn-dark" data-bs-toggle="modal" data-bs-target="#addLeadModal"><i class="bi bi-plus-lg me-1"></i>New Lead</button>
  </div>
</div>

<!-- KPI cards — click filters the table view by that status -->
<div class="row g-3 mb-4">
  <?php foreach ($allStatuses as $status => $col): ?>
    <div class="col-6 col-md-4 col-lg">
      <a href="?view=table&status=<?= $status ?>" class="text-decoration-none">
        <div class="kpi-card">
          <div class="kpi-label"><?= h($col['label']) ?></div>
          <div class="kpi-value" data-countup="<?= $statusCounts[$status] ?>" style="color:<?= $col['color'] ?>;"><?= $statusCounts[$status] ?></div>
        </div>
      </a>
    </div>
  <?php endforeach; ?>
</div>

<?php if ($view === 'kanban'): ?>

<!-- ── KANBAN VIEW ─────────────────────────────────── -->
<div class="kanban-board">
  <?php
  $avatarColors = array_map(fn($c) => $c['color'], $allStatuses);
  foreach ($columns as $status => $col): if ($col['closed']) continue;
    $count = count($kanbanData[$status]);
  ?>
    <div class="kanban-col" id="col-<?= $status ?>" data-status="<?= $status ?>">
      <div class="kanban-col-header">
        <h6 style="color:<?= $col['color'] ?>;"><?= h($col['label']) ?></h6>
        <span style="background:<?= $col['color'] ?>22;color:<?= $col['color'] ?>;font-size:.65rem;font-weight:800;padding:2px 8px;border-radius:20px;border:1px solid <?= $col['color'] ?>44;"><?= $count ?></span>
      </div>
      <div class="kanban-drop" id="drop-<?= $status ?>">
        <?php foreach ($kanbanData[$status] as $l):
          $words = array_filter(explode(' ', trim($l['name'])));
          $initials = implode('', array_map(fn($w) => strtoupper($w[0]), array_slice(array_values($words), 0, 2)));
          $avatarBg = $avatarColors[$status] ?? '#0A1628';
          $over = $l['next_followup_date'] && $l['next_followup_date'] < date('Y-m-d');
        ?>
          <div class="kanban-card js-open-lead" data-id="<?= $l['id'] ?>" draggable="true" style="border-left-color:<?= $col['color'] ?>;cursor:pointer;">
            <div class="d-flex align-items-center gap-2 mb-2">
              <div class="kanban-avatar" style="background:<?= $avatarBg ?>;"><?= h($initials) ?></div>
              <span class="kanban-name"><?= h($l['name']) ?></span>
            </div>
            <?php if ($l['child_name']): ?>
              <div class="kanban-meta"><i class="bi bi-person-fill me-1"></i><?= h($l['child_name']) ?><?= $l['child_year'] ? ' · ' . h($l['child_year']) : '' ?></div>
            <?php endif; ?>
            <?php if ($l['course_interest']): ?>
              <div class="kanban-course"><i class="bi bi-book me-1"></i><?= h($l['course_interest']) ?></div>
            <?php endif; ?>
            <?php if ($l['centre'] ?? ''): ?>
              <div class="kanban-meta mt-1"><i class="bi bi-geo-alt me-1"></i><?= h($l['centre']) ?></div>
            <?php endif; ?>
            <?php if ($over): ?>
              <div style="margin-top:7px;background:#fff3cd;border:1px solid #ffc107;border-radius:6px;padding:3px 8px;font-size:.68rem;font-weight:700;color:#856404;"><i class="bi bi-alarm me-1"></i>Overdue: <?= formatDate($l['next_followup_date'],'d M') ?></div>
            <?php elseif ($l['next_followup_date']): ?>
              <div style="margin-top:7px;font-size:.68rem;color:#0d6efd;font-weight:700;"><i class="bi bi-alarm me-1"></i>Follow-up: <?= formatDate($l['next_followup_date'],'d M') ?></div>
            <?php endif; ?>
            <div class="kanban-footer">
              <span class="kanban-time"><?= timeAgo($l['created_at']) ?></span>
              <div class="kanban-actions">
                <?php if ($l['whatsapp'] ?? $l['phone']): ?>
                  <a href="<?= h(waLink($l['whatsapp'] ?: $l['phone'])) ?>" target="_blank" class="btn btn-xs py-0 px-1 btn-success" style="font-size:.7rem;" title="WhatsApp" onclick="event.stopPropagation()"><i class="bi bi-whatsapp"></i></a>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<?php else: ?>

<!-- ── TABLE VIEW ─────────────────────────────────── -->
<div class="stat-card mb-3">
  <div class="row g-2 align-items-end">
    <div class="col-sm-4">
      <div class="position-relative">
        <input type="search" data-dt-filter="q" id="leadSearch" class="form-control form-control-sm" placeholder="Search name, email, phone…" value="<?= h($search) ?>" style="padding-right:28px;">
        <button type="button" id="leadSearchClear" class="btn btn-sm p-0 position-absolute top-50 end-0 translate-middle-y me-2 text-muted" style="border:none;background:none;<?= $search ? '' : 'display:none;' ?>" title="Clear search" onclick="document.getElementById('leadSearch').value='';document.getElementById('leadSearch').dispatchEvent(new Event('input'));this.style.display='none';"><i class="bi bi-x-circle-fill"></i></button>
      </div>
    </div>
    <div class="col-sm-2">
      <select data-dt-filter="status" class="form-select form-select-sm">
        <option value="">All statuses</option>
        <?php foreach ($allStatuses as $s => $c): ?><option value="<?= $s ?>" <?= $fStatus===$s?'selected':'' ?>><?= h($c['label']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="col-sm-2">
      <select data-dt-filter="source" class="form-select form-select-sm">
        <option value="">All sources</option>
        <?php foreach (getLeadSources() as $src): ?>
          <option <?= $fSource===$src?'selected':'' ?>><?= $src ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-sm-auto"><a href="index.php?view=table" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-lg me-1"></i>Clear</a></div>
  </div>
</div>

<div class="tpa-table table-responsive mb-3">
  <table class="table table-hover mb-0 dt-table-ajax" data-ajax-url="?view=table&ajax=1" data-id-col="0" data-order-col="7" data-order-dir="desc" data-row-modal="#leadViewModal" data-row-modal-url="view.php?id=__ID__&ajax=1">
    <thead><tr><th class="d-none">ID</th><th>Name / Contact</th><th>Child</th><th>Course</th><th>Centre</th><th>Source</th><th>Status</th><th>Lead Date</th><th>Follow-Up</th></tr></thead>
    <tbody></tbody>
  </table>
</div>

<?php endif; ?>

<!-- ── New Lead Modal ───────────────────────────────── -->
<div class="modal fade" id="addLeadModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header bg-light">
        <h5 class="modal-title fw-700"><i class="bi bi-person-plus me-2"></i>New Lead</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form id="addLeadForm">
        <div class="modal-body">
          <div id="addLeadErrors" class="alert alert-danger d-none"></div>

          <h6 class="fw-700 mb-3 text-uppercase" style="font-size:.7rem;letter-spacing:.1em;color:#888;">Parent / Guardian Details</h6>
          <div class="row g-3 mb-4">
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Full Name *</label>
              <input type="text" name="name" class="form-control" required placeholder="Jane Smith">
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Email</label>
              <input type="email" name="email" class="form-control" placeholder="jane@example.com">
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Phone *</label>
              <input type="tel" name="phone" class="form-control" placeholder="07xxx xxxxxx">
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">WhatsApp <span class="text-muted fw-400">(if different)</span></label>
              <input type="tel" name="whatsapp" class="form-control" placeholder="07xxx xxxxxx">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Mother's Number <span class="text-muted fw-400">(optional)</span></label>
              <input type="tel" name="mother_phone" class="form-control" placeholder="07xxx xxxxxx">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Father's Number <span class="text-muted fw-400">(optional)</span></label>
              <input type="tel" name="father_phone" class="form-control" placeholder="07xxx xxxxxx">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Caretaker / Emergency</label>
              <input type="tel" name="emergency_phone" class="form-control" placeholder="07xxx xxxxxx">
            </div>
          </div>

          <h6 class="fw-700 mb-3 text-uppercase" style="font-size:.7rem;letter-spacing:.1em;color:#888;">Child Details</h6>
          <div class="row g-3 mb-4">
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Child's Name</label>
              <input type="text" name="child_name" class="form-control" placeholder="First name">
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Year Group</label>
              <select name="child_year" class="form-select">
                <option value="">Select…</option>
                <?php foreach ($yearGroups as $yg): ?><option value="<?= $yg ?>"><?= $yg ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Course Interest</label>
              <select name="course_interest" class="form-select">
                <option value="">Select…</option>
                <?php foreach ($programmes as $p): ?>
                  <option value="<?= h($p['name']) ?>"><?= h($p['name']) ?><?= $p['year_range'] ? ' ('.$p['year_range'].')' : '' ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Preferred Centre</label>
              <select name="centre" class="form-select">
                <?php foreach ($branches as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?>
              </select>
            </div>
          </div>

          <h6 class="fw-700 mb-3 text-uppercase" style="font-size:.7rem;letter-spacing:.1em;color:#888;">CRM Details</h6>
          <div class="row g-3">
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Source</label>
              <select name="source" class="form-select">
                <?php foreach ($leadSources as $s): ?><option value="<?= h($s) ?>"><?= h($s) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Assign To</label>
              <select name="assigned_to" class="form-select">
                <option value="">Unassigned</option>
                <?php foreach ($staffList as $s): ?><option value="<?= $s['id'] ?>"><?= h($s['name']) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Next Follow-Up Date</label>
              <input type="date" name="next_followup_date" class="form-control" min="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-12">
              <label class="form-label fw-600 small">Notes</label>
              <textarea name="notes" class="form-control" rows="2" placeholder="Any additional information…"></textarea>
            </div>
          </div>
        </div>
        <div class="modal-footer bg-light">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-dark"><i class="bi bi-check-lg me-1"></i>Save Lead</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── View Lead Modal (content loaded via fetch) ──── -->
<div class="modal fade" id="leadViewModal" tabindex="-1">
  <div class="modal-dialog modal-xl">
    <div class="modal-content">
      <div class="modal-header bg-light">
        <h5 class="modal-title fw-700">Lead Detail</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body"></div>
    </div>
  </div>
</div>

<?php
$extra_js = <<<'JS'
<script>
// ── Meta (Facebook/Instagram) lead sync: button + quiet auto-sync on page open ──
(function () {
  const btn = document.getElementById('fbSyncBtn');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const run = (mode) => {
    const fd = new FormData(); fd.append('csrf_token', csrf);
    return fetch('index.php?fb_sync=' + mode, { method: 'POST', body: fd }).then(r => r.json());
  };
  const reloadIfNew = (res) => { if (res && res.created > 0) setTimeout(() => location.reload(), 1200); };
  btn?.addEventListener('click', () => {
    btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Syncing…';
    run('now').then(res => {
      btn.disabled = false; btn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Sync Meta leads';
      if (window.showToast) showToast(res.message || 'Done', res.ok ? 'success' : 'danger');
      reloadIfNew(res);
    }).catch(() => { btn.disabled = false; btn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Sync Meta leads'; });
  });
  run('auto').then(res => {
    if (res && !res.skipped && res.created > 0 && window.showToast) showToast(res.message, 'success');
    reloadIfNew(res);
  }).catch(() => {});
})();
// ── Kanban drag-and-drop ─────────────────────────────
document.querySelectorAll('.kanban-drop').forEach(zone => {
  Sortable.create(zone, {
    group: 'kanban',
    animation: 150,
    ghostClass: 'opacity-50',
    onEnd: function(evt) {
      const id     = evt.item.dataset.id;
      const newCol = evt.to.closest('.kanban-col')?.dataset.status;
      if (!newCol) return;
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
      fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: `ajax_update_status=1&lead_id=${id}&new_status=${newCol}&csrf_token=${encodeURIComponent(csrf)}`
      });
    }
  });
});

// ── Kanban card click opens the same View modal used by the table ──
document.querySelectorAll('.js-open-lead').forEach(card => {
  card.addEventListener('click', function () {
    const modalEl = document.getElementById('leadViewModal');
    const body = modalEl.querySelector('.modal-body');
    const url = 'view.php?id=' + this.dataset.id + '&ajax=1';
    modalEl.dataset.currentUrl = url;
    body.innerHTML = '<div class="text-center py-5"><div class="spinner-border" style="color:var(--navy);"></div></div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    fetch(url).then(r => r.text()).then(html => { body.innerHTML = html; });
  });
});

// ── New Lead modal — submit via fetch, keep the modal in context ──
document.getElementById('addLeadForm').addEventListener('submit', function (e) {
  e.preventDefault();
  const form = this;
  const errBox = document.getElementById('addLeadErrors');
  errBox.classList.add('d-none');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const fd = new FormData(form);
  fd.append('csrf_token', csrf);
  fetch('add.php?ajax=1', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(data => {
      if (data.ok) {
        bootstrap.Modal.getInstance(document.getElementById('addLeadModal')).hide();
        form.reset();
        if (window.showToast) showToast('Lead added successfully.', 'success');
        $('.dt-table-ajax').each(function () { $(this).DataTable().ajax.reload(); });
      } else {
        errBox.innerHTML = (data.errors || ['Please check the form and try again.']).map(e => '<div>' + e + '</div>').join('');
        errBox.classList.remove('d-none');
      }
    })
    .catch(() => { errBox.textContent = 'Something went wrong. Please try again.'; errBox.classList.remove('d-none'); });
});

// Search-clear icon visibility
const leadSearchEl = document.getElementById('leadSearch');
if (leadSearchEl) {
  leadSearchEl.addEventListener('input', function () {
    document.getElementById('leadSearchClear').style.display = this.value ? '' : 'none';
  });
}
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
?>
