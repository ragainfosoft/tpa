// =====================================================
// Box Music Academy — site behaviour (no dependencies)
// =====================================================
(function () {
  'use strict';
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // ── Sticky header shadow ──
  const header = document.getElementById('siteHeader');
  if (header) {
    const onScroll = () => header.classList.toggle('scrolled', window.scrollY > 8);
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  // ── Mobile menu ──
  const burger = document.getElementById('burger');
  const mnav = document.getElementById('mobileNav');
  if (burger && mnav) {
    const setOpen = (open) => {
      mnav.classList.toggle('open', open);
      mnav.setAttribute('aria-hidden', String(!open));
      burger.setAttribute('aria-expanded', String(open));
      burger.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
      document.body.style.overflow = open ? 'hidden' : '';
    };
    burger.addEventListener('click', () => setOpen(burger.getAttribute('aria-expanded') !== 'true'));
    mnav.querySelectorAll('a').forEach(a => a.addEventListener('click', () => setOpen(false)));
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && mnav.classList.contains('open')) { setOpen(false); burger.focus(); } });
  }

  // ── Scroll reveal ──
  const reveals = document.querySelectorAll('.reveal');
  if ('IntersectionObserver' in window && !reduceMotion) {
    const io = new IntersectionObserver((entries) => {
      entries.forEach(en => { if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); } });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    reveals.forEach((el, i) => { el.style.transitionDelay = (i % 4) * 60 + 'ms'; io.observe(el); });
  } else {
    reveals.forEach(el => el.classList.add('in'));
  }

  // ── Hero video: respect reduced motion, allow pausing ──
  const hv = document.getElementById('heroVideo');
  const hp = document.getElementById('heroPause');
  if (hv) {
    const pauseSvg = hp ? hp.innerHTML : '';
    const playSvg = '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 4.5v15a1 1 0 0 0 1.5.86l12-7.5a1 1 0 0 0 0-1.72l-12-7.5A1 1 0 0 0 7 4.5z"/></svg>';
    const sync = () => {
      if (!hp) return;
      hp.innerHTML = hv.paused ? playSvg : pauseSvg;
      hp.setAttribute('aria-label', hv.paused ? 'Play background video' : 'Pause background video');
    };
    if (reduceMotion) { hv.removeAttribute('autoplay'); hv.pause(); }
    hv.addEventListener('play', sync); hv.addEventListener('pause', sync);
    if (hp) hp.addEventListener('click', () => { hv.paused ? hv.play() : hv.pause(); });
    sync();
  }

  // ── Media modal (videos + certificates) ──
  const modal = document.getElementById('mediaModal');
  const body = document.getElementById('modalBody');
  const caption = document.getElementById('modalCaption');
  const closeBtn = document.getElementById('modalClose');
  let lastFocus = null;
  const openModal = (html, text) => {
    lastFocus = document.activeElement;
    body.innerHTML = html;
    caption.textContent = text || '';
    modal.hidden = false;
    modal.classList.add('open');
    document.body.style.overflow = 'hidden';
    closeBtn.focus();
  };
  const closeModal = () => {
    const v = body.querySelector('video');
    if (v) v.pause();
    body.innerHTML = '';
    modal.classList.remove('open');
    modal.hidden = true;
    document.body.style.overflow = '';
    if (lastFocus) lastFocus.focus();
  };
  if (modal) {
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    document.addEventListener('click', (e) => {
      const vt = e.target.closest('[data-video]');
      if (vt) {
        e.preventDefault();
        openModal('<video src="' + esc(vt.dataset.video) + '" poster="' + esc(vt.dataset.poster || '') + '" controls autoplay playsinline></video>', vt.dataset.caption);
        return;
      }
      const it = e.target.closest('[data-image]');
      if (it) {
        e.preventDefault();
        openModal('<img src="' + esc(it.dataset.image) + '" alt="' + esc(it.dataset.caption || '') + '">', it.dataset.caption);
      }
    });
    closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', e => {
      if (!modal.classList.contains('open')) return;
      if (e.key === 'Escape') closeModal();
      if (e.key === 'Tab') { e.preventDefault(); closeBtn.focus(); }
    });
  }

  // ── Gallery filters ──
  document.querySelectorAll('[data-filter-group]').forEach(group => {
    const target = document.querySelector(group.dataset.filterGroup);
    if (!target) return;
    group.querySelectorAll('.filter-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        group.querySelectorAll('.filter-btn').forEach(b => b.setAttribute('aria-pressed', 'false'));
        btn.setAttribute('aria-pressed', 'true');
        const f = btn.dataset.filter;
        target.querySelectorAll('[data-tag]').forEach(el => {
          el.classList.toggle('is-hidden', !(f === 'all' || el.dataset.tag === f));
          el.classList.add('in');
        });
      });
    });
  });

  // ── Booking form → TPA leads API ──
  // The leads API checks a signed token (from form-config.php) and a honeypot.
  let tokenPromise = null;
  const getToken = () => {
    if (!tokenPromise) {
      tokenPromise = fetch(window.bmaConfigUrl || '/tpaAG/api/form-config.php', { cache: 'no-store' })
        .then(r => r.ok ? r.json() : {}).then(j => (j && j.token) || '').catch(() => { tokenPromise = null; return ''; });
    }
    return tokenPromise;
  };
  const PHONE_RE = /^[+\d][\d\s\-().]{8,19}$/;
  const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

  document.querySelectorAll('.bma-form').forEach(form => {
    getToken();
    const status = form.querySelector('.form-status');
    const more = form.querySelector('[data-more]');
    if (more) more.addEventListener('click', () => {
      form.querySelectorAll('[data-more-field]').forEach(f => { f.hidden = false; });
      more.parentElement.hidden = true;
      const first = form.querySelector('[data-more-field] input');
      if (first) first.focus();
    });

    const setErr = (input, bad) => {
      const field = input.closest('.field');
      field.classList.toggle('has-error', bad);
      input.setAttribute('aria-invalid', bad ? 'true' : 'false');
      const msg = field.querySelector('.field-error');
      if (msg) { msg.id = msg.id || input.id + '-err'; if (bad) input.setAttribute('aria-describedby', msg.id); else input.removeAttribute('aria-describedby'); }
    };
    const validate = () => {
      let firstBad = null;
      const name = form.elements.name, phone = form.elements.phone, course = form.elements.instrument, email = form.elements.email;
      const checks = [
        [name, name.value.trim().length < 2],
        [phone, !PHONE_RE.test(phone.value.trim())],
        [course, !course.value],
        [email, email.value.trim() !== '' && !EMAIL_RE.test(email.value.trim())],
      ];
      checks.forEach(([el, bad]) => { setErr(el, bad); if (bad && !firstBad) firstBad = el; });
      if (firstBad) firstBad.focus();
      return !firstBad;
    };
    form.querySelectorAll('.input').forEach(i => i.addEventListener('input', () => { if (i.getAttribute('aria-invalid') === 'true') setErr(i, false); }));

    const show = (ok, html) => {
      status.className = 'form-status show ' + (ok ? 'ok' : 'err');
      status.innerHTML = html;
    };

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      if (!validate()) return;
      const btn = form.querySelector('[type="submit"]');
      const orig = btn.innerHTML;
      btn.disabled = true;
      btn.innerHTML = '<svg class="ico spin" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg> Sending…';
      const fd = new FormData(form);
      getToken().then(tk => fetch(window.bmaApiUrl || '/tpaAG/api/contact-form.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: fd.get('name') || '',
          phone: fd.get('phone') || '',
          email: fd.get('email') || '',
          year_group: fd.get('year_group') || '',
          subject: fd.get('instrument') || '',
          notes: fd.get('message') || '',
          source: fd.get('source') || 'Website - Box Music Academy',
          company_website: fd.get('company_website') || '',
          _tk: tk,
        }),
      }))
        .then(r => r.json().catch(() => ({})).then(j => ({ ok: r.ok, j })))
        .then(({ ok, j }) => {
          if (!ok || j.success === false) throw new Error(j.error || 'Something went wrong');
          const first = String(fd.get('name') || '').trim().split(' ')[0];
          show(true, '<strong>Thank you' + (first ? ', ' + first.replace(/[<>&"]/g, '') : '') + '!</strong>&nbsp;We\'ve received your request and will be in touch within 24 hours to arrange your free trial.');
          form.reset();
          btn.innerHTML = 'Request sent';
          setTimeout(() => { btn.innerHTML = orig; btn.disabled = false; }, 6000);
        })
        .catch(err => {
          show(false, String(err.message || 'Sorry, something went wrong.').replace(/[<>&]/g, '') + ' You can also call us or message us on WhatsApp.');
          btn.innerHTML = orig;
          btn.disabled = false;
        });
    });
  });
})();
