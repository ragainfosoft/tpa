<?php
if (function_exists('currentRole') && currentRole() === 'teacher') {
    require_once __DIR__ . '/../../teacher/includes/footer.php';
    return;
}
?>
  </div><!-- /.content-area -->
</main>

<!-- ── Toast stack ──────────────────────────────────────── -->
<div id="toast-stack" aria-live="polite" aria-atomic="true"></div>

<!-- ── Shared confirmation modal (replaces native confirm()) ── -->
<div class="modal fade" id="confirm-modal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-body py-4">
        <div class="d-flex align-items-start gap-3">
          <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width:40px;height:40px;background:rgba(229,72,77,.1);color:var(--danger,#e5484d);">
            <i class="bi bi-exclamation-triangle-fill"></i>
          </div>
          <div id="confirm-modal-text" class="pt-1"></div>
        </div>
      </div>
      <div class="modal-footer border-0 pt-0">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-sm btn-danger" id="confirm-modal-ok">Confirm</button>
      </div>
    </div>
  </div>
</div>

<!-- ── Scripts ───────────────────────────────────────── -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.0/Sortable.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@formkit/auto-animate@0.8.1/dist/auto-animate.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/countup.js@2.8.0/dist/countUp.umd.js"></script>
<script>
// Chart.js brand defaults — applies to every chart on every page automatically
if (window.Chart) {
  Chart.defaults.font.family = "'Plus Jakarta Sans', system-ui, sans-serif";
  Chart.defaults.color = '#5b6472';
}

// ── Sidebar mobile toggle + backdrop ─────────────────
(() => {
  const sidebar  = document.getElementById('sidebar');
  const backdrop = document.getElementById('sidebar-backdrop');
  const toggle   = document.getElementById('sidebarToggle');
  if (!sidebar || !backdrop) return;

  const open  = () => { sidebar.classList.add('show'); backdrop.classList.add('show'); };
  const close = () => { sidebar.classList.remove('show'); backdrop.classList.remove('show'); };

  toggle?.addEventListener('click', () => sidebar.classList.contains('show') ? close() : open());
  backdrop.addEventListener('click', close);
  sidebar.querySelectorAll('.sidebar-nav a').forEach(a => a.addEventListener('click', () => {
    if (window.innerWidth < 992) close();
  }));
})();

// ── Toasts (layered on top of existing flash banners, which still render) ──
function showToast(message, type) {
  type = type || 'info';
  const iconMap = { success: 'check-circle-fill', danger: 'x-circle-fill', warning: 'exclamation-triangle-fill', info: 'info-circle-fill' };
  const colorMap = { success: '#1aab5f', danger: '#e5484d', warning: '#f5a623', info: '#3b82f6' };
  const stack = document.getElementById('toast-stack');
  if (!stack) return;
  const el = document.createElement('div');
  el.className = 'toast align-items-center border-0 show';
  el.setAttribute('role', 'alert');
  el.innerHTML = `<div class="d-flex">
      <div class="toast-body d-flex align-items-center gap-2">
        <i class="bi bi-${iconMap[type] || iconMap.info}" style="color:${colorMap[type] || colorMap.info}"></i>${message}
      </div>
      <button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast"></button>
    </div>`;
  stack.appendChild(el);
  const t = new bootstrap.Toast(el, { delay: 4500 });
  t.show();
  el.addEventListener('hidden.bs.toast', () => el.remove());
}

// Mirror any server-rendered flash banner into a toast, once, on load
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.content-area > .alert[role="alert"]').forEach(banner => {
    const type = ['success','danger','warning','info'].find(t => banner.classList.contains('alert-' + t)) || 'info';
    showToast(banner.textContent.trim(), type);
  });
});

// ── Confirmation modal: intercepts [data-confirm] instead of native confirm() ──
document.addEventListener('DOMContentLoaded', () => {
  const modalEl = document.getElementById('confirm-modal');
  if (!modalEl || !window.bootstrap) return;
  const modal = new bootstrap.Modal(modalEl);
  const textEl = document.getElementById('confirm-modal-text');
  const okBtn  = document.getElementById('confirm-modal-ok');
  let pendingEl = null;

  // Delegated so it also covers AJAX-loaded table rows and modal partials
  document.addEventListener('click', e => {
    const el = e.target.closest('[data-confirm]');
    if (!el) return;
    if (el.dataset.confirmed === '1') { delete el.dataset.confirmed; return; }
    e.preventDefault();
    e.stopPropagation();
    pendingEl = el;
    textEl.textContent = el.dataset.confirm;
    modal.show();
  }, true);

  okBtn?.addEventListener('click', () => {
    modal.hide();
    if (!pendingEl) return;
    pendingEl.dataset.confirmed = '1';
    if (pendingEl.tagName === 'FORM' || pendingEl.closest('form') && pendingEl.type === 'submit') {
      (pendingEl.tagName === 'FORM' ? pendingEl : pendingEl.closest('form')).requestSubmit ?
        (pendingEl.tagName === 'FORM' ? pendingEl : pendingEl.closest('form')).requestSubmit(pendingEl.tagName === 'FORM' ? undefined : pendingEl) :
        (pendingEl.tagName === 'FORM' ? pendingEl : pendingEl.closest('form')).submit();
    } else {
      pendingEl.click();
    }
    delete pendingEl.dataset.confirmed;
    pendingEl = null;
  });
});

// Loading skeleton: tables stay hidden (CSS: table:not(.dt-ready)) until their
// first data is drawn, with a shimmer placeholder in their place — so raw column
// headers / unstyled rows never flash on screen.
function dtSkeleton(el) {
  const cols = Math.min(Math.max(el.querySelectorAll('thead th').length, 3), 8);
  const shell = document.createElement('div');
  shell.className = 'dt-shell';
  el.parentNode.insertBefore(shell, el);
  shell.appendChild(el);
  const sk = document.createElement('div');
  sk.className = 'dt-skeleton';
  sk.setAttribute('aria-label', 'Loading…');
  let rows = '<div class="dt-skeleton-row dt-skeleton-head">' + '<div class="dt-skeleton-cell"></div>'.repeat(cols) + '</div>';
  for (let i = 0; i < 6; i++) rows += '<div class="dt-skeleton-row">' + '<div class="dt-skeleton-cell"></div>'.repeat(cols) + '</div>';
  sk.innerHTML = rows;
  shell.appendChild(sk);
  let done = false;
  function ready(api) {
    if (done) return; done = true;
    el.classList.add('dt-ready');
    sk.remove();
    shell.classList.add('dt-shell-ready');
    if (api) { api.columns.adjust(); if (api.responsive) api.responsive.recalc(); }
  }
  $(el).one('error.dt', () => ready());      // never leave a skeleton up if loading fails
  setTimeout(() => ready(), 20000);
  return ready;
}

// Auto-init DataTables on any .dt-table (existing client-side convention)
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.dt-table').forEach(el => {
    const ready = dtSkeleton(el);
    $(el).one('init.dt', function () { ready($(el).DataTable()); });
    $(el).DataTable({
      pageLength: 50, order: [], responsive: true,
      language: { emptyTable: '<div class="empty-state"><i class="bi bi-inbox"></i><p>No records found</p></div>' }
    });
  });

  // AJAX-powered DataTables (Phase C pages opt in via .dt-table-ajax + data-ajax-url)
  document.querySelectorAll('.dt-table-ajax').forEach(el => {
    const $t = $(el);
    const orderCol = el.dataset.orderCol;
    const idCol = el.dataset.idCol !== undefined ? parseInt(el.dataset.idCol, 10) : null;
    const ready = dtSkeleton(el);
    $t.one('init.dt', function () { ready($t.DataTable()); });
    const table = $t.DataTable({
      processing: true, serverSide: true, pageLength: 50, responsive: true,
      // Built-in search box is never read server-side; pages use their own [data-dt-filter] inputs
      searching: false,
      order: orderCol !== undefined ? [[parseInt(orderCol, 10), el.dataset.orderDir || 'asc']] : [],
      columnDefs: [{ targets: 'no-sort', orderable: false }]
        .concat(idCol !== null ? [{ targets: idCol, visible: false, searchable: false }] : []),
      ajax: {
        url: $t.data('ajax-url'),
        data: function (d) {
          document.querySelectorAll('[data-dt-filter]').forEach(f => { d[f.dataset.dtFilter] = f.value; });
        }
      },
      language: {
        processing: '<div class="dt-processing-overlay"><div class="spinner-border spinner-border-sm" style="color:var(--navy);"></div><span>Loading…</span></div>',
        emptyTable: '<div class="empty-state"><i class="bi bi-inbox"></i><p>No records found</p></div>'
      },
      createdRow: function (row, data) {
        if (idCol !== null && data[idCol] !== undefined) {
          row.setAttribute('data-id', data[idCol]);
          if (el.dataset.rowModal) row.style.cursor = 'pointer';
        }
      }
    });
    if (window.autoAnimate) {
      table.on('draw', () => { const body = el.querySelector('tbody'); if (body) autoAnimate(body); });
    }
    // Reload only when a filter value really changed. (Typing fires "input",
    // then leaving the box fires "change" — that second, needless reload put the
    // loading overlay over the table just as a row was clicked, so the click
    // never reached the row.)
    let debounceTimer;
    const filterState = () => [...document.querySelectorAll('[data-dt-filter]')].map(f => f.dataset.dtFilter + '=' + f.value).join('&');
    let lastState = filterState();
    const reloadIfChanged = () => {
      clearTimeout(debounceTimer);
      const st = filterState();
      if (st === lastState) return;
      lastState = st;
      table.ajax.reload();
    };
    table.on('preXhr.dt', () => { lastState = filterState(); });
    document.querySelectorAll('[data-dt-filter]').forEach(f => {
      const isText = f.tagName === 'INPUT' && !['checkbox', 'radio', 'hidden'].includes(f.type);
      f.addEventListener('input', () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(reloadIfChanged, isText ? 300 : 0);
      });
      f.addEventListener('change', reloadIfChanged);
    });
  });

  // Row-click-to-modal: a .dt-table-ajax table with data-row-modal="#selector"
  // and data-row-modal-url="partial.php?id=__ID__&ajax=1" opens that modal and
  // loads its body from the templated URL when a row (outside its own
  // buttons/links) is clicked. data-id-col tells the table above which column
  // index holds the row's primary key.
  document.addEventListener('click', e => {
    const row = e.target.closest('.dt-table-ajax tr[data-id]');
    if (!row || e.target.closest('a,button,.btn,input,select')) return;
    const tbl = row.closest('table[data-row-modal]');
    if (!tbl) return;
    const modalEl = document.querySelector(tbl.dataset.rowModal);
    if (!modalEl || !window.bootstrap) return;
    const body = modalEl.querySelector('.modal-body') || modalEl;
    const url = tbl.dataset.rowModalUrl.replace('__ID__', row.dataset.id);
    modalEl.dataset.currentUrl = url;
    body.innerHTML = '<div class="text-center py-5"><div class="spinner-border" style="color:var(--navy);"></div></div>';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
    fetch(url)
      .then(r => r.text())
      .then(html => { body.innerHTML = html; })
      .catch(() => { body.innerHTML = '<div class="alert alert-danger m-3">Failed to load.</div>'; });
  });

  // ── Open a nested modal (one whose markup lives inside another modal's
  // DOM, e.g. "Setup Recurring" inside the Student Profile modal) via plain
  // JS instead of data-bs-toggle="modal". Bootstrap's own data-api click
  // handler auto-hides whatever modal is currently open before showing the
  // new target — fine for two top-level modals, but fatal for a nested one:
  // hiding the ancestor modal sets it to display:none, which hides the
  // "shown" nested modal along with it since display:none hides all
  // descendants regardless of their own styles. Calling .show() directly
  // bypasses that auto-close entirely, so the outer modal stays open and
  // both stack normally (matching z-index, later backdrop paints on top).
  document.addEventListener('click', e => {
    const trigger = e.target.closest('[data-js-modal-target]');
    if (!trigger) return;
    const target = document.querySelector(trigger.dataset.jsModalTarget);
    if (target && window.bootstrap) bootstrap.Modal.getOrCreateInstance(target).show();
  });

  // ── Tab switching inside any AJAX-loaded profile partial (students/leads
  // view.php) — delegated so it works whether the markup was rendered as a
  // normal page or injected into a modal via innerHTML (inline <script> tags
  // in fetched HTML never execute, so this can't live in the partial itself).
  document.addEventListener('click', e => {
    const btn = e.target.closest('.js-profile-tab');
    if (!btn) return;
    const scope = btn.closest('.modal-body') || document;
    scope.querySelectorAll('.js-profile-tab').forEach(b => b.classList.toggle('active', b === btn));
    scope.querySelectorAll('.profile-tab-pane').forEach(p => p.classList.toggle('active', p.dataset.tab === btn.dataset.tab));
  });

  // ── Generic AJAX form submission inside a row-click-to-modal modal ──
  // Any POST form inside a modal opened via the row-click mechanism above is
  // intercepted by default: submitted via fetch, then the modal content is
  // reloaded from its data-current-url. Opt out with data-no-ajax="1" for a
  // form that should navigate to a genuinely separate full-page flow.
  document.addEventListener('submit', e => {
    const form = e.target;
    // getAttribute, not form.method: a field named "method" shadows that property
    if (form.tagName !== 'FORM' || (form.getAttribute('method') || '').toLowerCase() !== 'post') return;
    if (form.dataset.noAjax) return;
    const urlHolder = form.closest('[data-current-url]');
    if (!urlHolder) return;
    const action = form.getAttribute('action');
    e.preventDefault();
    const modalBody = urlHolder.querySelector('.modal-body');
    const reloadUrl = urlHolder.dataset.currentUrl;
    const submitUrl = action ? (action + (action.includes('?') ? '&' : '?') + 'ajax=1') : reloadUrl;
    const fd = new FormData(form);
    fd.append('ajax', '1');
    const submitBtn = form.querySelector('[type=submit]');
    if (submitBtn) submitBtn.disabled = true;
    fetch(submitUrl, { method: 'POST', body: fd })
      // A server error (500) or an HTML error page must not be reported as "Saved."
      .then(r => r.json().catch(() => (r.ok ? {} : { ok: false, errors: ['Could not save (server error ' + r.status + '). Please check the form and try again.'] })))
      .then(data => {
        if (submitBtn) submitBtn.disabled = false;
        if (data && data.redirect) { window.location.href = data.redirect; return null; }
        if (data && data.ok === false) {
          const msg = (data.errors || ['Please check the form and try again.']).join(' ');
          if (window.showToast) showToast(msg, 'danger'); else alert(msg);
          return null;
        }
        if (window.showToast) showToast('Saved.', 'success');
        return fetch(reloadUrl).then(r => r.text()).then(html => { modalBody.innerHTML = html; });
      })
      .catch(() => { if (submitBtn) submitBtn.disabled = false; if (window.showToast) showToast('Something went wrong. Please try again.', 'danger'); });
  });

  // Auto-animate on plain filter-bar containers (non-table interactions)
  if (window.autoAnimate) {
    document.querySelectorAll('[data-autoanimate]').forEach(el => autoAnimate(el));
  }

  // CountUp.js on KPI numbers — [data-countup] for plain integers, [data-countup-money] for £ values
  if (window.countUp) {
    document.querySelectorAll('[data-countup]').forEach(el => {
      new countUp.CountUp(el, parseFloat(el.dataset.countup) || 0, { duration: 0.8, separator: ',' }).start();
    });
    document.querySelectorAll('[data-countup-money]').forEach(el => {
      new countUp.CountUp(el, parseFloat(el.dataset.countupMoney) || 0, { duration: 0.8, separator: ',', decimalPlaces: 0, prefix: '£' }).start();
    });
  }
});
</script>
<?php if (isset($extra_js)) echo $extra_js; ?>
</body>
</html>
