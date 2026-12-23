  </main>

  <?php
  // Social profiles: add the real URLs to show the icons.
  $socials = [
    'brand-facebook'  => 'https://www.facebook.com/profile.php?id=100065087106248',
    'brand-youtube'   => 'https://www.youtube.com/watch?v=H8dNab7iqD8',
    'brand-instagram' => '',
    'brand-tiktok'    => '',
  ];
  $wa_text = $wa_text ?? rawurlencode("Hi Box Music Academy, I'd like to book a free trial lesson");
  ?>
  <footer class="site-footer">
    <div class="container">
      <div class="footer-grid">
        <div>
          <a href="<?= SITE_URL ?>/index.php" class="brand" aria-label="Box Music Academy home">
            <img src="<?= SITE_URL ?>/images/brand/emblem-96.png" width="48" height="48" alt="" loading="lazy">
            <span class="brand-text"><span class="brand-main">Box Music</span><span class="brand-sub">Academy</span></span>
          </a>
          <p>Unlock your musical potential. Piano, guitar, violin, singing and music theory lessons for every age and ability across Essex.</p>
          <div class="socials">
            <a href="https://wa.me/<?= WHATSAPP ?>?text=<?= $wa_text ?>" aria-label="WhatsApp" target="_blank" rel="noopener"><?= bma_icon('brand-whatsapp', '', 18) ?></a>
            <?php foreach ($socials as $ico => $url): if (!$url) continue; ?>
              <a href="<?= e($url) ?>" aria-label="<?= ucfirst(substr($ico, 6)) ?>" target="_blank" rel="noopener"><?= bma_icon($ico, '', 18) ?></a>
            <?php endforeach; ?>
          </div>
        </div>

        <div>
          <h4>Courses</h4>
          <ul>
            <?php foreach ($BMA_COURSES as $slug => $c): ?>
              <li><a href="<?= bma_course_url($slug) ?>"><?= e($c['title']) ?></a></li>
            <?php endforeach; ?>
          </ul>
        </div>

        <div>
          <h4>Academy</h4>
          <ul>
            <li><a href="<?= SITE_URL ?>/about.php">About Us</a></li>
            <li><a href="<?= SITE_URL ?>/teachers.php">Our Teachers</a></li>
            <li><a href="<?= SITE_URL ?>/gallery.php">Performances &amp; Gallery</a></li>
            <li><a href="<?= SITE_URL ?>/gallery.php#achievements">Exam Results</a></li>
            <li><a href="<?= SITE_URL ?>/courses.php#fees">Lesson Fees</a></li>
            <li><a href="<?= SITE_URL ?>/contact.php#book">Book a Free Trial</a></li>
          </ul>
        </div>

        <div>
          <h4>Get in touch</h4>
          <ul class="footer-contact">
            <li><?= bma_icon('phone', '', 18) ?><a href="tel:<?= str_replace(' ', '', PHONE) ?>"><?= PHONE ?></a></li>
            <li><?= bma_icon('mail', '', 18) ?><a href="mailto:<?= EMAIL ?>"><?= EMAIL ?></a></li>
            <?php foreach ($BMA_CENTRES as $ct): ?>
              <li><?= bma_icon('map-pin', '', 18) ?><a href="<?= bma_map_url($ct) ?>" target="_blank" rel="noopener"><?= e($ct['street'] . ', ' . $ct['town'] . ' ' . $ct['postcode']) ?></a></li>
            <?php endforeach; ?>
            <li><?= bma_icon('clock', '', 18) ?><span>Mon–Sat, 9am – 8pm</span></li>
          </ul>
        </div>
      </div>

      <div class="partner">
        <span>Partner academy for 11 Plus, SATs and academic tuition</span>
        <a href="<?= TPA_SITE_URL ?>/index.php" target="_blank" rel="noopener">Talent Pool Academy <?= bma_icon('external-link', '', 14) ?></a>
      </div>

      <div class="footer-bottom">
        <span>© <?= date('Y') ?> Box Music Academy. All rights reserved.</span>
        <nav aria-label="Legal"><a href="#">Privacy Policy</a><a href="#">Terms &amp; Conditions</a></nav>
      </div>
    </div>
  </footer>

  <div class="mobile-bar" aria-label="Quick actions">
    <a class="mb-call" href="tel:<?= str_replace(' ', '', PHONE) ?>"><?= bma_icon('phone', '', 18) ?> Call</a>
    <a class="mb-wa" href="https://wa.me/<?= WHATSAPP ?>?text=<?= $wa_text ?>" target="_blank" rel="noopener"><?= bma_icon('brand-whatsapp', '', 18) ?> WhatsApp</a>
    <a class="mb-trial" href="<?= SITE_URL ?>/contact.php#book">Free Trial</a>
  </div>

  <div class="modal" id="mediaModal" role="dialog" aria-modal="true" aria-label="Media viewer" hidden>
    <div class="modal-inner">
      <button class="modal-close" id="modalClose" aria-label="Close"><?= bma_icon('x', '', 22) ?></button>
      <div id="modalBody"></div>
      <p class="modal-caption" id="modalCaption"></p>
    </div>
  </div>

  <script src="<?= SITE_URL ?>/js/main.js?v=2" defer></script>
  <?= $extra_js ?? '' ?>
</body>
</html>
