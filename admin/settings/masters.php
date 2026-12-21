<?php
// =====================================================
// TPA IMS — Masters: courses, lead statuses, lead sources
// One central list each, used by admin forms, the website forms,
// Facebook/Instagram lead ads and student records.
// =====================================================

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
startSecureSession();
requireRole(['admin']);
$db = getDB();

$tabs = ['courses' => 'Courses', 'statuses' => 'Lead statuses', 'sources' => 'Lead sources'];
$tab  = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'courses';

$fail = function (string $msg) use ($tab) { setFlash('danger', $msg); header('Location: masters.php?tab=' . $tab); exit; };
$slug = fn(string $s) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($s)), '_');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $id     = (int) ($_POST['id'] ?? 0);
    try {
        // ── Courses ──
        if ($action === 'course_save') {
            $name = trim($_POST['name'] ?? '');
            if ($name === '') $fail('Enter the course name.');
            $code = $slug(trim($_POST['short_code'] ?? '') ?: $name);
            $vals = [$name, substr($code, 0, 30), trim($_POST['year_range'] ?? '') ?: null, max(0, (int) ($_POST['sort_order'] ?? 0)), !empty($_POST['is_active']) ? 1 : 0];
            if ($id) {
                $db->prepare('UPDATE programmes SET name=?, short_code=?, year_range=?, sort_order=?, is_active=? WHERE id=?')->execute([...$vals, $id]);
            } else {
                $db->prepare('INSERT INTO programmes (name, short_code, year_range, sort_order, is_active) VALUES (?,?,?,?,?)')->execute($vals);
            }
            logActivity('master_course_saved', "Course saved: {$name}");
            setFlash('success', "Course “{$name}” saved.");
        } elseif ($action === 'course_delete') {
            $used = (int) $db->query("SELECT (SELECT COUNT(*) FROM students WHERE programme_id = $id) + (SELECT COUNT(*) FROM leads WHERE programme_id = $id)")->fetchColumn();
            if ($used) $fail("This course is used by {$used} student/lead record(s) — switch it off instead, so old records keep their course.");
            $db->prepare('DELETE FROM programmes WHERE id = ?')->execute([$id]);
            setFlash('success', 'Course removed.');
        } elseif ($action === 'fill_courses') {
            $r = fillCoursesFromLeads($db, true);
            logActivity('courses_filled_from_leads', json_encode($r));
            setFlash('success', "Filled courses: {$r['students']} student(s) and {$r['leads']} lead(s). {$r['students_left']} student(s) have no matching lead — set their course on the student's Edit tab.");

        // ── Lead statuses ──
        } elseif ($action === 'status_save') {
            $label = trim($_POST['label'] ?? '');
            if ($label === '') $fail('Enter the status name.');
            $color = preg_match('/^#[0-9a-f]{6}$/i', $_POST['color'] ?? '') ? $_POST['color'] : '#6c757d';
            $board = !empty($_POST['show_on_board']) ? 1 : 0;
            $closed = !empty($_POST['is_closed']) ? 1 : 0;
            $order = max(0, (int) ($_POST['sort_order'] ?? 0));
            if ($id) {
                $cur = $db->prepare('SELECT * FROM lead_statuses WHERE id = ?'); $cur->execute([$id]); $cur = $cur->fetch();
                if (!$cur) $fail('Status not found.');
                $active = $cur['is_system'] ? 1 : (!empty($_POST['is_active']) ? 1 : 0);
                if ($cur['is_system']) $closed = (int) $cur['is_closed'] || in_array($cur['status_key'], ['enrolled', 'lost', 'spam'], true) ? 1 : $closed;
                $db->prepare('UPDATE lead_statuses SET label=?, color=?, sort_order=?, show_on_board=?, is_closed=?, is_active=? WHERE id=?')
                   ->execute([$label, $color, $order, $board, $closed, $active, $id]);
            } else {
                $key = substr($slug($label), 0, 40);
                if ($key === '') $fail('Use letters or numbers in the status name.');
                $ex = $db->prepare('SELECT COUNT(*) FROM lead_statuses WHERE status_key = ?'); $ex->execute([$key]);
                if ($ex->fetchColumn()) $fail("A status called “{$label}” already exists.");
                $db->prepare('INSERT INTO lead_statuses (status_key, label, color, sort_order, show_on_board, is_closed, is_active) VALUES (?,?,?,?,?,?,1)')
                   ->execute([$key, $label, $color, $order, $board, $closed]);
            }
            logActivity('master_status_saved', "Lead status saved: {$label}");
            setFlash('success', "Status “{$label}” saved.");
        } elseif ($action === 'status_delete') {
            $cur = $db->prepare('SELECT * FROM lead_statuses WHERE id = ?'); $cur->execute([$id]); $cur = $cur->fetch();
            if (!$cur || $cur['is_system']) $fail('This status is used by the system and can\'t be removed.');
            $n = $db->prepare('SELECT COUNT(*) FROM leads WHERE status = ?'); $n->execute([$cur['status_key']]); $n = (int) $n->fetchColumn();
            if ($n) $fail("{$n} lead(s) have this status — move them to another status first, or switch it off.");
            $db->prepare('DELETE FROM lead_statuses WHERE id = ?')->execute([$id]);
            setFlash('success', 'Status removed.');

        // ── Lead sources ──
        } elseif ($action === 'source_save') {
            $name = trim($_POST['name'] ?? '');
            if ($name === '') $fail('Enter the source name.');
            $vals = [mb_substr($name, 0, 100), max(0, (int) ($_POST['sort_order'] ?? 0)), !empty($_POST['is_active']) ? 1 : 0];
            if ($id) {
                $old = $db->prepare('SELECT name FROM lead_sources WHERE id = ?'); $old->execute([$id]); $old = $old->fetchColumn();
                $db->prepare('UPDATE lead_sources SET name=?, sort_order=?, is_active=? WHERE id=?')->execute([...$vals, $id]);
                if ($old !== false && $old !== $name) $db->prepare('UPDATE leads SET source = ? WHERE source = ?')->execute([$name, $old]);
            } else {
                $db->prepare('INSERT INTO lead_sources (name, sort_order, is_active) VALUES (?,?,?)')->execute($vals);
            }
            setFlash('success', "Source “{$name}” saved.");
        } elseif ($action === 'source_delete') {
            $old = $db->prepare('SELECT name FROM lead_sources WHERE id = ?'); $old->execute([$id]); $old = $old->fetchColumn();
            $n = $db->prepare('SELECT COUNT(*) FROM leads WHERE source = ?'); $n->execute([$old]); $n = (int) $n->fetchColumn();
            if ($n) $fail("{$n} lead(s) use this source — switch it off instead.");
            $db->prepare('DELETE FROM lead_sources WHERE id = ?')->execute([$id]);
            setFlash('success', 'Source removed.');
        }
    } catch (Throwable $e) {
        error_log('masters: ' . $e->getMessage());
        $fail('Could not save: ' . $e->getMessage());
    }
    header('Location: masters.php?tab=' . $tab); exit;
}

// ── Data ──
$tablesOk = true;
try {
    $courses = $db->query("SELECT p.*, (SELECT COUNT(*) FROM students s WHERE s.programme_id = p.id AND s.status = 'active') AS n_students,
                                  (SELECT COUNT(*) FROM leads l WHERE l.programme_id = p.id) AS n_leads
                           FROM programmes p ORDER BY p.sort_order, p.name")->fetchAll();
    $statuses = $db->query('SELECT ls.*, (SELECT COUNT(*) FROM leads l WHERE l.status = ls.status_key) AS n FROM lead_statuses ls ORDER BY ls.sort_order, ls.id')->fetchAll();
    $sources = $db->query('SELECT s.*, (SELECT COUNT(*) FROM leads l WHERE l.source = s.name) AS n FROM lead_sources s ORDER BY s.sort_order, s.name')->fetchAll();
    $fillPreview = $tab === 'courses' ? fillCoursesFromLeads($db, false) : null;
    $noCourse = (int) $db->query("SELECT COUNT(*) FROM students WHERE status = 'active' AND programme_id IS NULL")->fetchColumn();
} catch (Throwable $e) {
    $tablesOk = false;
}

$page_title   = 'Masters';
$page_section = 'masters';
require_once __DIR__ . '/../includes/header.php';
$csrf = h(csrfToken());
$hidden = fn(string $action, int $id = 0) => '<input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="action" value="' . $action . '">' . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');
?>

<div class="page-header">
  <div>
    <h1><i class="bi bi-sliders me-2" style="color:var(--gold);"></i>Masters</h1>
    <p class="text-muted mb-0 small">One central list for each dropdown — used on the website forms, Facebook/Instagram leads, Lead CRM and student records.</p>
  </div>
</div>

<?php if (!$tablesOk): ?>
  <div class="alert alert-danger"><strong>Setup needed:</strong> run <code>migrations/011_masters_courses_statuses.sql</code> in phpMyAdmin, then reload this page.</div>
<?php require_once __DIR__ . '/../includes/footer.php'; exit; endif; ?>

<ul class="nav nav-tabs mb-3">
  <?php foreach ($tabs as $k => $label): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="?tab=<?= $k ?>"><?= $label ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($tab === 'courses'): ?>
  <?php if ($fillPreview['students'] || $fillPreview['leads']): ?>
  <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2">
    <div><i class="bi bi-magic me-1"></i><?php
      $bits = [];
      if ($fillPreview['students']) $bits[] = '<strong>' . $fillPreview['students'] . ' student' . ($fillPreview['students'] === 1 ? '' : 's') . '</strong> without a course can take it from the lead they came from';
      if ($fillPreview['leads'])    $bits[] = '<strong>' . $fillPreview['leads'] . ' lead' . ($fillPreview['leads'] === 1 ? '' : 's') . '</strong> can be linked to a course from what they typed';
      echo ucfirst(implode('; ', $bits)) . '.'; ?></div>
    <form method="POST" class="m-0"><?= $hidden('fill_courses') ?><button class="btn btn-sm btn-primary" data-confirm="Fill missing courses from leads? Courses already set are not changed."><i class="bi bi-magic me-1"></i>Fill from leads</button></form>
  </div>
  <?php elseif ($noCourse): ?>
  <div class="alert alert-light border small"><i class="bi bi-info-circle me-1"></i><?= $noCourse ?> active student<?= $noCourse === 1 ? ' has' : 's have' ?> no course and no matching lead — set it on each student's <strong>Edit</strong> tab.</div>
  <?php endif; ?>

  <div class="stat-card p-0">
    <table class="table align-middle mb-0" style="font-size:.88rem;">
      <thead class="table-light"><tr><th style="width:70px;">Order</th><th>Course name</th><th style="width:150px;">Code</th><th style="width:150px;">Years / ages</th><th class="text-center" style="width:110px;">Students</th><th class="text-center" style="width:90px;">Leads</th><th class="text-center" style="width:80px;">Active</th><th style="width:150px;"></th></tr></thead>
      <tbody>
      <?php foreach ($courses as $c): $fid = 'c' . $c['id']; ?>
        <tr class="<?= $c['is_active'] ? '' : 'text-muted' ?>">
          <td><input form="<?= $fid ?>" type="number" name="sort_order" class="form-control form-control-sm" value="<?= (int) $c['sort_order'] ?>" min="0"></td>
          <td><input form="<?= $fid ?>" type="text" name="name" class="form-control form-control-sm fw-600" value="<?= h($c['name']) ?>" required></td>
          <td><input form="<?= $fid ?>" type="text" name="short_code" class="form-control form-control-sm font-monospace" value="<?= h($c['short_code']) ?>"></td>
          <td><input form="<?= $fid ?>" type="text" name="year_range" class="form-control form-control-sm" value="<?= h($c['year_range'] ?? '') ?>" placeholder="e.g. Year 3–6"></td>
          <td class="text-center"><span class="badge bg-light text-dark border"><?= (int) $c['n_students'] ?></span></td>
          <td class="text-center"><span class="badge bg-light text-dark border"><?= (int) $c['n_leads'] ?></span></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="is_active" value="1" <?= $c['is_active'] ? 'checked' : '' ?>></div></td>
          <td class="text-end text-nowrap">
            <form id="<?= $fid ?>" method="POST" class="d-inline"><?= $hidden('course_save', (int) $c['id']) ?><button class="btn btn-sm btn-dark py-0">Save</button></form>
            <?php if (!$c['n_students'] && !$c['n_leads']): ?>
            <form method="POST" class="d-inline"><?= $hidden('course_delete', (int) $c['id']) ?><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Remove “<?= h($c['name']) ?>”?"><i class="bi bi-trash"></i></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
        <tr class="table-light">
          <td><input form="cnew" type="number" name="sort_order" class="form-control form-control-sm" value="<?= count($courses) + 1 ?>" min="0"></td>
          <td><input form="cnew" type="text" name="name" class="form-control form-control-sm" placeholder="New course name" required></td>
          <td><input form="cnew" type="text" name="short_code" class="form-control form-control-sm font-monospace" placeholder="auto"></td>
          <td><input form="cnew" type="text" name="year_range" class="form-control form-control-sm" placeholder="e.g. Year 7–9"></td>
          <td colspan="2"></td>
          <td class="text-center"><input form="cnew" type="hidden" name="is_active" value="1"></td>
          <td class="text-end"><form id="cnew" method="POST" class="d-inline"><?= $hidden('course_save') ?><button class="btn btn-sm btn-success py-0"><i class="bi bi-plus-lg me-1"></i>Add</button></form></td>
        </tr>
      </tbody>
    </table>
  </div>
  <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i>Switching a course off hides it from new choices (website forms, lead and student forms) — existing records keep it. A course can only be removed while nothing uses it.</div>

<?php elseif ($tab === 'statuses'): ?>
  <div class="stat-card p-0">
    <table class="table align-middle mb-0" style="font-size:.88rem;">
      <thead class="table-light"><tr><th style="width:70px;">Order</th><th>Status</th><th style="width:90px;">Colour</th><th class="text-center" style="width:120px;" title="Shown as a column on the Leads pipeline board">On board</th><th class="text-center" style="width:120px;" title="Finished: not counted as open, no follow-up reminders">Closed</th><th class="text-center" style="width:80px;">Active</th><th class="text-center" style="width:80px;">Leads</th><th style="width:150px;"></th></tr></thead>
      <tbody>
      <?php foreach ($statuses as $st): $fid = 's' . $st['id']; ?>
        <tr>
          <td><input form="<?= $fid ?>" type="number" name="sort_order" class="form-control form-control-sm" value="<?= (int) $st['sort_order'] ?>" min="0"></td>
          <td>
            <div class="d-flex align-items-center gap-2">
              <input form="<?= $fid ?>" type="text" name="label" class="form-control form-control-sm fw-600" value="<?= h($st['label']) ?>" required>
              <?= leadStatusBadge($st['status_key']) ?>
            </div>
            <?php if ($st['is_system']): ?><div class="small text-muted mt-1"><i class="bi bi-lock me-1"></i>Used by the system (<code><?= h($st['status_key']) ?></code>) — can be renamed, not removed</div><?php endif; ?>
          </td>
          <td><input form="<?= $fid ?>" type="color" name="color" class="form-control form-control-sm form-control-color" value="<?= h($st['color']) ?>"></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="show_on_board" value="1" <?= $st['show_on_board'] ? 'checked' : '' ?>></div></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="is_closed" value="1" <?= $st['is_closed'] ? 'checked' : '' ?> <?= $st['is_system'] && in_array($st['status_key'], ['enrolled', 'lost', 'spam'], true) ? 'disabled' : '' ?>></div></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="is_active" value="1" <?= $st['is_active'] ? 'checked' : '' ?> <?= $st['is_system'] ? 'disabled' : '' ?>></div></td>
          <td class="text-center"><a href="../leads/index.php?status=<?= urlencode($st['status_key']) ?>" class="badge bg-light text-dark border text-decoration-none"><?= (int) $st['n'] ?></a></td>
          <td class="text-end text-nowrap">
            <form id="<?= $fid ?>" method="POST" class="d-inline"><?= $hidden('status_save', (int) $st['id']) ?><button class="btn btn-sm btn-dark py-0">Save</button></form>
            <?php if (!$st['is_system'] && !$st['n']): ?>
            <form method="POST" class="d-inline"><?= $hidden('status_delete', (int) $st['id']) ?><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Remove the “<?= h($st['label']) ?>” status?"><i class="bi bi-trash"></i></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
        <tr class="table-light">
          <td><input form="snew" type="number" name="sort_order" class="form-control form-control-sm" value="<?= count($statuses) + 1 ?>" min="0"></td>
          <td><input form="snew" type="text" name="label" class="form-control form-control-sm" placeholder="New status, e.g. Waiting list" required></td>
          <td><input form="snew" type="color" name="color" class="form-control form-control-sm form-control-color" value="#0aa2c0"></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="snew" class="form-check-input" type="checkbox" name="show_on_board" value="1" checked></div></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="snew" class="form-check-input" type="checkbox" name="is_closed" value="1"></div></td>
          <td colspan="2"></td>
          <td class="text-end"><form id="snew" method="POST" class="d-inline"><?= $hidden('status_save') ?><button class="btn btn-sm btn-success py-0"><i class="bi bi-plus-lg me-1"></i>Add</button></form></td>
        </tr>
      </tbody>
    </table>
  </div>
  <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i><strong>Spam</strong>: website submissions caught by the spam filter are saved with this status so nothing real is lost — review them under Lead CRM → Spam. <strong>Closed</strong> statuses don't count as open leads and get no follow-up reminders.</div>

<?php else: ?>
  <div class="stat-card p-0" style="max-width:760px;">
    <table class="table align-middle mb-0" style="font-size:.88rem;">
      <thead class="table-light"><tr><th style="width:70px;">Order</th><th>Source</th><th class="text-center" style="width:80px;">Leads</th><th class="text-center" style="width:80px;">Active</th><th style="width:150px;"></th></tr></thead>
      <tbody>
      <?php foreach ($sources as $so): $fid = 'o' . $so['id']; ?>
        <tr>
          <td><input form="<?= $fid ?>" type="number" name="sort_order" class="form-control form-control-sm" value="<?= (int) $so['sort_order'] ?>" min="0"></td>
          <td><input form="<?= $fid ?>" type="text" name="name" class="form-control form-control-sm fw-600" value="<?= h($so['name']) ?>" required></td>
          <td class="text-center"><span class="badge bg-light text-dark border"><?= (int) $so['n'] ?></span></td>
          <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="is_active" value="1" <?= $so['is_active'] ? 'checked' : '' ?>></div></td>
          <td class="text-end text-nowrap">
            <form id="<?= $fid ?>" method="POST" class="d-inline"><?= $hidden('source_save', (int) $so['id']) ?><button class="btn btn-sm btn-dark py-0">Save</button></form>
            <?php if (!$so['n']): ?>
            <form method="POST" class="d-inline"><?= $hidden('source_delete', (int) $so['id']) ?><button class="btn btn-sm btn-outline-danger py-0" data-confirm="Remove “<?= h($so['name']) ?>”?"><i class="bi bi-trash"></i></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
        <tr class="table-light">
          <td><input form="onew" type="number" name="sort_order" class="form-control form-control-sm" value="<?= count($sources) + 1 ?>" min="0"></td>
          <td><input form="onew" type="text" name="name" class="form-control form-control-sm" placeholder="New source, e.g. TikTok" required></td>
          <td></td>
          <td class="text-center"><input form="onew" type="hidden" name="is_active" value="1"></td>
          <td class="text-end"><form id="onew" method="POST" class="d-inline"><?= $hidden('source_save') ?><button class="btn btn-sm btn-success py-0"><i class="bi bi-plus-lg me-1"></i>Add</button></form></td>
        </tr>
      </tbody>
    </table>
  </div>
  <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i>Renaming a source also updates the leads that use it.</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
