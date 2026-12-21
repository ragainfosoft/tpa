<?php
// =====================================================
// TPA IMS — Student Directory
// =====================================================

// ── AJAX: student directory table (DataTables server-side) ──
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    startSecureSession();
    requireLogin();
    $db = getDB();

    $search  = trim($_GET['q'] ?? '');
    $fYear   = $_GET['year'] ?? '';
    $fStatus = $_GET['status'] ?? '';
    $fCentre = $_GET['centre'] ?? '';
    $fCourse = $_GET['course'] ?? '';

    $where  = '1=1';
    $params = [];
    if ($fCourse === 'none') { $where .= ' AND s.programme_id IS NULL'; }
    elseif ((int) $fCourse) { $where .= ' AND s.programme_id = ?'; $params[] = (int) $fCourse; }
    if ($search)  { $where .= ' AND (s.first_name LIKE ? OR s.last_name LIKE ? OR s.student_ref LIKE ? OR p.email LIKE ? OR p.phone LIKE ?)'; $p = "%$search%"; array_push($params, $p, $p, $p, $p, $p); }
    if ($fYear)   { $where .= ' AND s.year_group = ?'; $params[] = $fYear; }
    if ($fStatus) { $where .= ' AND s.status = ?'; $params[] = $fStatus; }
    if ($fCentre) { $where .= ' AND s.centre = ?'; $params[] = $fCentre; }

    require_once __DIR__ . '/../includes/datatable-helper.php';
    handleDataTableRequest(
        $db,
        "SELECT s.id, s.student_ref, CONCAT(s.first_name,' ',s.last_name) AS full_name, s.school, s.year_group,
                s.centre, s.status, s.join_date, p.parent_name, p.phone AS parent_phone, p.whatsapp AS parent_wa,
                pr.name AS course_name
         FROM students s
         LEFT JOIN student_parents p ON p.student_id = s.id AND p.is_primary = 1
         LEFT JOIN programmes pr ON pr.id = s.programme_id
         WHERE $where GROUP BY s.id",
        $params,
        ['s.id', 's.student_ref', 'full_name', 's.year_group', 'course_name', 's.centre', 'p.parent_name', 's.status', 's.join_date'],
        function (array $s): array {
            $course = $s['course_name'] ? '<span class="small fw-600">' . h($s['course_name']) . '</span>' : '<span class="small text-muted">—</span>';
            return [
                (string) $s['id'],
                h($s['student_ref']),
                '<div class="fw-600">' . h($s['full_name']) . '</div><div class="small text-muted">' . h($s['school'] ?? '') . '</div>',
                '<span class="badge bg-light text-dark border">' . h($s['year_group'] ?? '—') . '</span>',
                $course,
                h($s['centre'] ?? '—'),
                '<div class="small fw-600">' . h($s['parent_name'] ?? '—') . '</div><div class="small text-muted">' . h($s['parent_phone'] ?? '') . '</div>',
                studentStatusBadge($s['status']),
                '<span class="small text-muted">' . formatDate($s['join_date']) . '</span>',
            ];
        },
        's.id DESC'
    );
}

$page_title   = 'Students';
$page_section = 'students';
require_once __DIR__ . '/../includes/header.php';

$db = getDB();
$search   = trim($_GET['q'] ?? '');
$fYear    = $_GET['year'] ?? '';
$fStatus  = $_GET['status'] ?? 'active';
$fCentre  = $_GET['centre'] ?? '';

$where  = '1=1';
$params = [];
if ($search)  { $where .= ' AND (s.first_name LIKE ? OR s.last_name LIKE ? OR s.student_ref LIKE ? OR p.email LIKE ? OR p.phone LIKE ?)'; $p = "%$search%"; array_push($params, $p, $p, $p, $p, $p); }
if ($fYear)   { $where .= ' AND s.year_group = ?'; $params[] = $fYear; }
if ($fStatus) { $where .= ' AND s.status = ?'; $params[] = $fStatus; }
if ($fCentre) { $where .= ' AND s.centre = ?'; $params[] = $fCentre; }

$countStmt = $db->prepare("SELECT COUNT(DISTINCT s.id) FROM students s LEFT JOIN student_parents p ON p.student_id = s.id AND p.is_primary = 1 WHERE $where");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();

// Lookups for the embedded Enrol Student modal (same helpers add.php uses)
$branches   = getBranchNames(false);
$yearGroups = getYearGroups();
?>

<div class="page-header">
  <div>
    <h1><i class="bi bi-people me-2" style="color:var(--gold);"></i>Students</h1>
    <p class="text-muted mb-0 small"><?= number_format($total) ?> students</p>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <button type="button" class="btn btn-sm btn-dark" data-bs-toggle="modal" data-bs-target="#addStudentModal"><i class="bi bi-person-plus me-1"></i>Enrol Student</button>
    <a href="export.php?q=<?= urlencode($search) ?>&year=<?= urlencode($fYear) ?>&status=<?= urlencode($fStatus) ?>&centre=<?= urlencode($fCentre) ?>" class="btn btn-sm btn-outline-success"><i class="bi bi-download me-1"></i>Export CSV</a>
  </div>
</div>

<!-- Filters (live — table reloads via AJAX as you type/select, no page reload) -->
<div class="stat-card mb-3">
  <div class="row g-2 align-items-end">
    <div class="col-12 col-lg">
      <div class="position-relative">
        <input type="search" data-dt-filter="q" id="studentSearch" class="form-control form-control-sm" placeholder="Search name, ref, parent phone…" value="<?= h($search) ?>" style="padding-right:28px;">
        <button type="button" id="studentSearchClear" class="btn btn-sm p-0 position-absolute top-50 end-0 translate-middle-y me-2 text-muted" style="border:none;background:none;<?= $search ? '' : 'display:none;' ?>" title="Clear search" onclick="document.getElementById('studentSearch').value='';document.getElementById('studentSearch').dispatchEvent(new Event('input'));this.style.display='none';"><i class="bi bi-x-circle-fill"></i></button>
      </div>
    </div>
    <div class="col-6 col-md-auto" style="min-width:130px;">
      <select data-dt-filter="year" class="form-select form-select-sm">
        <option value="">All years</option>
        <option value="Reception" <?= $fYear==='Reception'?'selected':'' ?>>Reception</option>
        <?php for ($y=1;$y<=13;$y++): ?><option value="Year <?= $y ?>" <?= $fYear==="Year $y"?'selected':'' ?>>Year <?= $y ?></option><?php endfor; ?>
        <option value="Adult" <?= $fYear==='Adult'?'selected':'' ?>>Adult</option>
      </select>
    </div>
    <div class="col-6 col-md-auto" style="min-width:150px;">
      <select data-dt-filter="status" class="form-select form-select-sm">
        <option value="">All statuses</option>
        <?php foreach (['active','inactive','suspended','left'] as $s): ?><option value="<?= $s ?>" <?= $fStatus===$s?'selected':'' ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="col-6 col-md-auto" style="min-width:150px;">
      <select data-dt-filter="centre" class="form-select form-select-sm">
        <option value="">All centres</option>
        <?php foreach (getBranchNames(false) as $c): ?>
          <option value="<?= h($c) ?>" <?= $fCentre===$c?'selected':'' ?>><?= h($c) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-6 col-md-auto" style="min-width:150px;">
      <select data-dt-filter="course" class="form-select form-select-sm">
        <?= str_replace('<option value="">All courses</option>', '<option value="">All courses</option><option value="none">No course set</option>', programmeOptions(null, 'All courses')) ?>
      </select>
    </div>
    <div class="col-sm-auto"><a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-lg me-1"></i>Clear</a></div>
  </div>
</div>

<div class="tpa-table table-responsive mb-3">
  <table class="table table-hover mb-0 dt-table-ajax" data-ajax-url="?ajax=1" data-id-col="0" data-order-col="0" data-order-dir="desc" data-row-modal="#studentViewModal" data-row-modal-url="view.php?id=__ID__&ajax=1">
    <thead><tr><th class="d-none">ID</th><th>Ref</th><th>Student</th><th>Year</th><th>Course</th><th>Centre</th><th>Parent</th><th>Status</th><th>Joined</th></tr></thead>
    <tbody></tbody>
  </table>
</div>

<!-- ── Enrol Student Modal ──────────────────────────── -->
<div class="modal fade" id="addStudentModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header bg-light">
        <h5 class="modal-title fw-700"><i class="bi bi-person-plus me-2"></i>Enrol Student</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form id="addStudentForm">
        <div class="modal-body">
          <div id="addStudentErrors" class="alert alert-danger d-none"></div>

          <h6 class="fw-700 mb-3 text-uppercase" style="font-size:.7rem;letter-spacing:.1em;color:#888;">Student Information</h6>
          <div class="row g-3 mb-4">
            <div class="col-sm-6">
              <label class="form-label fw-600 small">First Name *</label>
              <input type="text" name="first_name" class="form-control" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Last Name *</label>
              <input type="text" name="last_name" class="form-control" required>
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Date of Birth</label>
              <input type="date" name="dob" class="form-control">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Year Group</label>
              <select name="year_group" class="form-select">
                <option value="">Select…</option>
                <?php foreach ($yearGroups as $yg): ?><option value="<?= h($yg) ?>"><?= h($yg) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Gender</label>
              <select name="gender" class="form-select">
                <option value="">Select…</option>
                <?php foreach (['Male','Female','Other','Prefer not to say'] as $g): ?><option value="<?= $g ?>"><?= $g ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-8">
              <label class="form-label fw-600 small">Current School</label>
              <input type="text" name="school" class="form-control">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Centre</label>
              <select name="centre" class="form-select">
                <option value="">Select…</option>
                <?php foreach ($branches as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Join Date</label>
              <input type="date" name="join_date" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-sm-8">
              <label class="form-label fw-600 small">Course</label>
              <select name="programme_id" class="form-select"><?= programmeOptions(null) ?></select>
            </div>
            <div class="col-12">
              <label class="form-label fw-600 small">Notes</label>
              <textarea name="notes" class="form-control" rows="2"></textarea>
            </div>
            <div class="col-12">
              <label class="form-label fw-600 small">Medical / SEN Notes</label>
              <textarea name="medical_notes" class="form-control" rows="2"></textarea>
            </div>
          </div>

          <h6 class="fw-700 mb-3 text-uppercase" style="font-size:.7rem;letter-spacing:.1em;color:#888;">Parent / Guardian</h6>
          <div class="row g-3">
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Full Name *</label>
              <input type="text" name="parent_name" class="form-control" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-600 small">Relationship</label>
              <select name="parent_relationship" class="form-select">
                <?php foreach (['Mother','Father','Guardian','Other'] as $r): ?><option value="<?= $r ?>"><?= $r ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Email</label>
              <input type="email" name="parent_email" class="form-control">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">Phone</label>
              <input type="tel" name="parent_phone" class="form-control">
            </div>
            <div class="col-sm-4">
              <label class="form-label fw-600 small">WhatsApp</label>
              <input type="tel" name="parent_whatsapp" class="form-control" placeholder="Same as phone if identical">
            </div>
          </div>
        </div>
        <div class="modal-footer bg-light">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-success"><i class="bi bi-person-check me-1"></i>Save Student</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── View Student Modal (content loaded via fetch) ── -->
<div class="modal fade" id="studentViewModal" tabindex="-1">
  <div class="modal-dialog modal-xl">
    <div class="modal-content">
      <div class="modal-header bg-light">
        <h5 class="modal-title fw-700">Student Profile</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body"></div>
    </div>
  </div>
</div>

<?php
$extra_js = <<<'JS'
<script>
document.getElementById('addStudentForm').addEventListener('submit', function (e) {
  e.preventDefault();
  const form = this;
  const errBox = document.getElementById('addStudentErrors');
  errBox.classList.add('d-none');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const fd = new FormData(form);
  fd.append('csrf_token', csrf);
  fetch('add.php?ajax=1', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(data => {
      if (data.ok) {
        bootstrap.Modal.getInstance(document.getElementById('addStudentModal')).hide();
        form.reset();
        if (window.showToast) showToast('Student enrolled successfully.', 'success');
        $('.dt-table-ajax').each(function () { $(this).DataTable().ajax.reload(); });
      } else {
        errBox.innerHTML = (data.errors || ['Please check the form and try again.']).map(e => '<div>' + e + '</div>').join('');
        errBox.classList.remove('d-none');
      }
    })
    .catch(() => { errBox.textContent = 'Something went wrong. Please try again.'; errBox.classList.remove('d-none'); });
});

const studentSearchEl = document.getElementById('studentSearch');
if (studentSearchEl) {
  studentSearchEl.addEventListener('input', function () {
    document.getElementById('studentSearchClear').style.display = this.value ? '' : 'none';
  });
}
</script>
JS;
require_once __DIR__ . '/../includes/footer.php';
?>
