<?php
$page_title       = 'Our Teachers';
$meta_description = 'Meet the qualified, experienced music teachers at Box Music Academy: piano, singing and music theory specialists preparing students for ABRSM, Trinity, Rockschool and LCM exams.';
require_once 'includes/header.php';
?>

<section class="page-hero">
  <div class="container">
    <ol class="crumbs" aria-label="Breadcrumb"><li><a href="<?= SITE_URL ?>/index.php">Home</a></li><li aria-current="page">Our Teachers</li></ol>
    <p class="eyebrow">Our teachers</p>
    <h1>Meet your music mentors.</h1>
    <p class="lead">Qualified musicians who love teaching, from a child's very first lesson to an adult's Grade 8.</p>
  </div>
</section>

<section class="section">
  <div class="container">
    <div class="grid grid-3">
      <?php foreach ($BMA_TEACHERS as $t):
        $photo = __DIR__ . '/images/teachers/' . $t['slug'] . '.webp'; ?>
        <article class="card teacher-card reveal" id="<?= e($t['slug']) ?>">
          <div class="teacher-photo">
            <?php if (is_file($photo)): ?>
              <img src="<?= bma_img('teachers/' . $t['slug'] . '.webp') ?>" alt="<?= e($t['name']) ?>" loading="lazy">
            <?php else: ?>
              <?= bma_icon($t['icon'], 'avatar-ico', 72) ?>
              <span class="avatar-initial" aria-hidden="true"><?= e(substr(explode(' ', $t['name'])[1], 0, 1)) ?></span>
            <?php endif; ?>
          </div>
          <div class="teacher-body">
            <h2 style="font-size:24px;margin-bottom:4px;"><?= e($t['name']) ?></h2>
            <p class="teacher-role"><?= e($t['role']) ?></p>
            <p><?= e($t['bio']) ?></p>
            <div class="teacher-creds">
              <?php foreach ($t['creds'] as $cr): ?><span class="chip chip-accent"><?= e($cr) ?></span><?php endforeach; ?>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section section-dark">
  <div class="container split">
    <div class="reveal">
      <p class="eyebrow">How we teach</p>
      <h2>Patient, encouraging and focused on you.</h2>
      <ul class="check-list">
        <li><?= bma_icon('circle-check', '', 20) ?> We start with the music you love, then build technique around it</li>
        <li><?= bma_icon('circle-check', '', 20) ?> Clear goals each term, shared with parents</li>
        <li><?= bma_icon('circle-check', '', 20) ?> Exams when the student is ready, never before</li>
        <li><?= bma_icon('circle-check', '', 20) ?> Lots of praise, honest feedback and real performances</li>
      </ul>
      <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book a Free Trial <?= bma_icon('arrow-right', '', 18) ?></a>
    </div>
    <div class="reveal" style="max-width:340px;justify-self:center;width:100%;">
      <?php foreach ($BMA_VIDEOS as $v) if ($v['id'] === 'piano-practice-session') bma_video_card($v); ?>
    </div>
  </div>
</section>

<?php bma_cta_band('Find the right teacher for you.', "Tell us your goals and we'll match you with the perfect mentor."); ?>
<?php require_once 'includes/footer.php'; ?>
