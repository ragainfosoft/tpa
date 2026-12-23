<?php
$page_title       = 'Music Courses & Lesson Fees';
$meta_description = 'Piano, guitar, violin, singing and music theory lessons in Essex. One-to-one lessons from £17 for 30 minutes, ages 4 to adult, with a free first lesson.';
require_once 'includes/header.php';
?>

<section class="page-hero">
  <div class="container">
    <ol class="crumbs" aria-label="Breadcrumb"><li><a href="<?= SITE_URL ?>/index.php">Home</a></li><li aria-current="page">Courses</li></ol>
    <p class="eyebrow">Our courses</p>
    <h1>Your musical journey starts here.</h1>
    <p class="lead">One-to-one lessons in five disciplines, tailored to every age and level. Learn the music you love, build real skills and take exams when you're ready.</p>
    <div class="btn-row">
      <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book a Free Trial <?= bma_icon('arrow-right', '', 18) ?></a>
      <a href="#fees" class="btn btn-ghost-light">See lesson fees</a>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <div class="grid courses-grid">
      <?php foreach ($BMA_COURSES as $slug => $c) bma_course_card($slug, $c); ?>
      <div class="card card-pad reveal" style="background:var(--bg-accent);border-color:#FED7AA;display:flex;flex-direction:column;justify-content:center;">
        <span class="ico-badge gradient" style="margin-bottom:20px;"><?= bma_icon('award', '', 24) ?></span>
        <h3>Exam preparation</h3>
        <p style="color:var(--text-muted);">Every course can include structured preparation for graded exams with these boards:</p>
        <div class="course-meta mb-0">
          <?php foreach ($BMA_EXAM_BOARDS as $b): ?><span class="chip chip-accent"><?= e($b['abbr']) ?></span><?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt" id="fees" aria-labelledby="fees-title">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow">Lesson fees</p>
      <h2 id="fees-title">Simple, transparent pricing</h2>
      <p>The same fair price for every instrument. No registration fees, no hidden charges.</p>
    </div>
    <div class="price-cards">
      <div class="card price-card reveal">
        <h3>Free trial</h3>
        <div class="price">£0</div>
        <p>Your first lesson, with no obligation.</p>
        <ul class="check-list">
          <li><?= bma_icon('check', '', 18) ?> Meet your teacher</li>
          <li><?= bma_icon('check', '', 18) ?> Try the instrument</li>
          <li><?= bma_icon('check', '', 18) ?> Get a learning plan</li>
        </ul>
        <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-secondary btn-block">Book a Free Trial</a>
      </div>
      <div class="card price-card highlight reveal">
        <span class="badge-top">Most popular</span>
        <h3>30-minute lesson</h3>
        <div class="price">£<?= BMA_PRICE_30 ?> <small>/ lesson</small></div>
        <p>Ideal for beginners and younger students.</p>
        <ul class="check-list">
          <li><?= bma_icon('check', '', 18) ?> One-to-one with your teacher</li>
          <li><?= bma_icon('check', '', 18) ?> Weekly progress</li>
          <li><?= bma_icon('check', '', 18) ?> Exam preparation available</li>
        </ul>
        <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary btn-block">Get started</a>
      </div>
      <div class="card price-card reveal">
        <h3>60-minute lesson</h3>
        <div class="price">£<?= BMA_PRICE_60 ?> <small>/ lesson</small></div>
        <p>For higher grades, adults and fast progress.</p>
        <ul class="check-list">
          <li><?= bma_icon('check', '', 18) ?> Deeper repertoire work</li>
          <li><?= bma_icon('check', '', 18) ?> Theory and aural built in</li>
          <li><?= bma_icon('check', '', 18) ?> Ideal for Grade 5 and above</li>
        </ul>
        <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-secondary btn-block">Get started</a>
      </div>
    </div>
    <p class="center mt-8" style="color:var(--text-muted);font-size:14px;">Exam entry fees are paid directly to the exam board. Books and materials may vary by course.</p>
  </div>
</section>

<section class="section" aria-labelledby="faq-title">
  <div class="container">
    <div class="section-head center"><p class="eyebrow">FAQs</p><h2 id="faq-title">Good to know</h2></div>
    <div class="faq">
      <?php foreach ($BMA_FAQS as $f): ?>
        <details><summary><?= e($f['q']) ?> <?= bma_icon('plus', '', 22) ?></summary><p><?= e($f['a']) ?></p></details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php bma_cta_band('Learn. Play. Perform.', 'Book your free trial lesson in any instrument today.'); ?>
<?php require_once 'includes/footer.php'; ?>
