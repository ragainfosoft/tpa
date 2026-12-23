<?php
// Reusable components. Each returns/echoes markup built from includes/data.php.

function bma_course_card(string $slug, array $c): void { ?>
  <a class="card card-hover course-card reveal" href="<?= bma_course_url($slug) ?>">
    <div class="course-media">
      <img src="<?= bma_img($c['photo']) ?>" alt="" loading="lazy" width="600" height="375">
    </div>
    <div class="course-body">
      <span class="ico-badge gradient"><?= bma_icon($c['icon'], '', 24) ?></span>
      <div class="course-cat"><?= e($c['category']) ?></div>
      <h3><?= e($c['title']) ?></h3>
      <p><?= e($c['tagline']) ?></p>
      <div class="course-meta">
        <span class="chip"><?= bma_icon('users', '', 14) ?><?= e($c['age']) ?></span>
        <span class="chip"><?= bma_icon('target', '', 14) ?><?= e($c['level']) ?></span>
      </div>
      <span class="link-arrow">Explore course <?= bma_icon('arrow-right', '', 18) ?></span>
    </div>
  </a>
<?php }

function bma_video_card(array $v): void { ?>
  <button type="button" class="video-card reveal" data-video="<?= bma_video($v['id']) ?>" data-poster="<?= bma_poster($v['id']) ?>" data-caption="<?= e($v['title']) ?>" data-tag="<?= e($v['tag']) ?>" aria-label="Play video: <?= e($v['title']) ?>">
    <img src="<?= bma_poster($v['id']) ?>" alt="" loading="lazy" width="540" height="960">
    <span class="vc-len"><?= e($v['len']) ?></span>
    <span class="play"><?= bma_icon('play', '', 24) ?></span>
    <span class="vc-meta"><strong><?= e($v['title']) ?></strong><span>Student showcase</span></span>
  </button>
<?php }

function bma_cert_card(array $a): void {
  $cap = trim(($a['student'] ? $a['student'] . ' · ' : '') . $a['board'] . ' ' . $a['title'] . ' · ' . $a['result'] . ($a['year'] ? ' (' . $a['year'] . ')' : '')); ?>
  <button type="button" class="cert-card reveal" data-image="<?= bma_img('achievements/' . $a['img']) ?>" data-caption="<?= e($cap) ?>" aria-label="View certificate: <?= e($cap) ?>">
    <div class="cert-img"><img src="<?= bma_img('achievements/' . $a['img']) ?>" alt="<?= e($cap) ?>" loading="lazy"></div>
    <div class="cert-body">
      <span class="result-badge result-<?= e($a['result']) ?>"><?= bma_icon($a['result'] === 'Distinction' ? 'trophy' : 'award', '', 14) ?><?= e($a['result']) ?></span>
      <strong><?= e($a['board'] . ' ' . $a['title']) ?></strong>
      <span><?= e(trim($a['student'] . ($a['year'] ? ' · ' . $a['year'] : ''), ' ·')) ?: 'Box Music Academy student' ?></span>
    </div>
  </button>
<?php }

function bma_cta_band(string $title = 'Your stage awaits.', string $text = 'Start your musical journey today with a free trial lesson.'): void { ?>
  <section class="section">
    <div class="container">
      <div class="cta-band reveal">
        <div>
          <h2><?= e($title) ?></h2>
          <p><?= e($text) ?></p>
        </div>
        <div class="btn-row">
          <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book Your Trial Class <?= bma_icon('arrow-right', '', 18) ?></a>
          <a href="https://wa.me/<?= WHATSAPP ?>?text=<?= rawurlencode("Hi Box Music Academy, I'd like to book a free trial lesson") ?>" class="btn btn-ghost-light" target="_blank" rel="noopener"><?= bma_icon('brand-whatsapp', '', 18) ?> WhatsApp us</a>
        </div>
      </div>
    </div>
  </section>
<?php }

function bma_booking_form(string $preselect = '', string $source = 'Website - Box Music Academy'): void {
  global $BMA_COURSES; ?>
  <form class="bma-form" novalidate>
    <input type="hidden" name="source" value="<?= e($source) ?>">
    <div class="hp-field" aria-hidden="true"><label>Company website <input type="text" name="company_website" tabindex="-1" autocomplete="off"></label></div>
    <div class="form-grid">
      <div class="field full">
        <label for="f-name">Your name</label>
        <input class="input" id="f-name" name="name" type="text" autocomplete="name" required>
        <p class="field-error">Please tell us your name.</p>
      </div>
      <div class="field">
        <label for="f-phone">Phone number</label>
        <input class="input" id="f-phone" name="phone" type="tel" autocomplete="tel" inputmode="tel" required>
        <p class="field-error">Please enter a valid phone number.</p>
      </div>
      <div class="field">
        <label for="f-course">Interested in</label>
        <select class="input" id="f-course" name="instrument" required>
          <option value="">Select a course</option>
          <?php foreach ($BMA_COURSES as $slug => $c): ?>
            <option value="<?= e($c['name']) ?>"<?= $preselect === $slug ? ' selected' : '' ?>><?= e($c['name']) ?></option>
          <?php endforeach; ?>
          <option value="Not sure – please advise">Not sure yet</option>
        </select>
        <p class="field-error">Please choose a course.</p>
      </div>
      <div class="field full">
        <button type="button" class="more-toggle" aria-expanded="false" data-more><?= bma_icon('plus', '', 16) ?> Add email, student age or a message <span class="opt">(optional)</span></button>
      </div>
      <div class="field" data-more-field hidden>
        <label for="f-email">Email <span class="opt">(optional)</span></label>
        <input class="input" id="f-email" name="email" type="email" autocomplete="email">
        <p class="field-error">Please check the email address.</p>
      </div>
      <div class="field" data-more-field hidden>
        <label for="f-age">Student's age <span class="opt">(optional)</span></label>
        <input class="input" id="f-age" name="year_group" type="text" placeholder="e.g. 8, or adult">
      </div>
      <div class="field full" data-more-field hidden>
        <label for="f-msg">Message <span class="opt">(optional)</span></label>
        <textarea class="input" id="f-msg" name="message" rows="3" placeholder="Experience level, preferred days or anything else"></textarea>
      </div>
      <div class="field full">
        <button type="submit" class="btn btn-primary btn-block">Request a Trial Class</button>
        <p class="form-note"><?= bma_icon('shield-check', '', 16) ?> We'll reply within 24 hours. Your details are only used for your enquiry.</p>
      </div>
    </div>
    <div class="form-status" role="status" aria-live="polite"></div>
  </form>
<?php }
