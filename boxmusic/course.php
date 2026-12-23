<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/data.php';
$slug = strtolower(preg_replace('/[^a-z]/i', '', $_GET['c'] ?? ''));
if (!isset($BMA_COURSES[$slug])) { header('Location: ' . SITE_URL . '/courses.php', true, 302); exit; }
$c = $BMA_COURSES[$slug];
$page_title       = $c['title'] . ' in Essex';
$meta_description = $c['title'] . ' at Box Music Academy, Essex. ' . $c['tagline'] . ' ' . $c['age'] . ', ' . $c['level'] . '. From £' . BMA_PRICE_30 . ' per lesson, first lesson free.';
$extra_head = '<script type="application/ld+json">' . json_encode([
  '@context' => 'https://schema.org', '@type' => 'Course', 'name' => $c['title'],
  'description' => $c['intro'], 'provider' => ['@type' => 'MusicSchool', 'name' => 'Box Music Academy'],
  'offers' => ['@type' => 'Offer', 'price' => BMA_PRICE_30, 'priceCurrency' => 'GBP', 'category' => '30-minute lesson'],
], JSON_UNESCAPED_SLASHES) . '</script>';
require_once 'includes/header.php';
$video = null;
foreach ($BMA_VIDEOS as $v) if ($v['id'] === $c['video']) $video = $v;
?>

<section class="page-hero" style="padding-bottom:clamp(88px,9vw,120px);">
  <div class="container split split-wide">
    <div>
      <ol class="crumbs" aria-label="Breadcrumb"><li><a href="<?= SITE_URL ?>/index.php">Home</a></li><li><a href="<?= SITE_URL ?>/courses.php">Courses</a></li><li aria-current="page"><?= e($c['name']) ?></li></ol>
      <p class="eyebrow"><?= bma_icon($c['icon'], '', 16) ?> <?= e($c['category']) ?></p>
      <h1><?= e($c['title']) ?></h1>
      <p class="lead"><?= e($c['tagline']) ?></p>
      <div class="btn-row">
        <a href="<?= SITE_URL ?>/contact.php?course=<?= $slug ?>#book" class="btn btn-primary">Book a Free <?= e($c['name']) ?> Trial <?= bma_icon('arrow-right', '', 18) ?></a>
        <a href="tel:<?= str_replace(' ', '', PHONE) ?>" class="btn btn-ghost-light"><?= bma_icon('phone', '', 18) ?> <?= PHONE ?></a>
      </div>
    </div>
    <div class="course-hero-img"><img src="<?= bma_img($c['photo']) ?>" alt="<?= e($c['title']) ?>" width="1200" height="900"></div>
  </div>
</section>

<div class="container">
  <div class="facts">
    <div class="fact"><span class="ico-badge"><?= bma_icon('users', '', 22) ?></span><div><span>Age</span><strong><?= e($c['age']) ?></strong></div></div>
    <div class="fact"><span class="ico-badge"><?= bma_icon('target', '', 22) ?></span><div><span>Level</span><strong><?= e($c['level']) ?></strong></div></div>
    <div class="fact"><span class="ico-badge"><?= bma_icon('user', '', 22) ?></span><div><span>Format</span><strong><?= e($c['format']) ?></strong></div></div>
    <div class="fact"><span class="ico-badge"><?= bma_icon('clock', '', 22) ?></span><div><span>Duration</span><strong><?= e($c['duration']) ?></strong></div></div>
  </div>
</div>

<section class="section">
  <div class="container split split-wide" style="align-items:start;">
    <div>
      <h2>About our <?= e(strtolower($c['name'])) ?> lessons</h2>
      <p class="lead"><?= e($c['intro']) ?></p>
      <h3 class="mt-8">What you'll learn</h3>
      <ul class="check-list">
        <?php foreach ($c['learn'] as $l): ?><li><?= bma_icon('circle-check', '', 20) ?> <?= e($l) ?></li><?php endforeach; ?>
      </ul>
      <h3>Exam boards</h3>
      <div class="course-meta">
        <?php foreach ($c['exams'] as $x): ?><span class="chip chip-accent"><?= bma_icon('award', '', 14) ?><?= e($x) ?></span><?php endforeach; ?>
      </div>
      <p style="color:var(--text-muted);font-size:15px;">Exams are always optional. Many students simply learn for the joy of playing.</p>

      <?php if ($video): ?>
        <h3 class="mt-12">See a student perform</h3>
        <div style="max-width:300px;"><?php bma_video_card($video); ?></div>
      <?php endif; ?>
    </div>

    <aside class="sticky-card">
      <div class="card form-card">
        <p class="eyebrow mb-0">Free trial lesson</p>
        <h3 style="margin-top:8px;">Try <?= e(strtolower($c['name'])) ?> for free</h3>
        <p style="color:var(--text-muted);font-size:15px;">Then £<?= BMA_PRICE_30 ?> per 30 minutes or £<?= BMA_PRICE_60 ?> per hour.</p>
        <?php bma_booking_form($slug, 'Website - Box Music Academy ' . $c['name']); ?>
      </div>
    </aside>
  </div>
</section>

<section class="section section-alt">
  <div class="container">
    <div class="section-head"><p class="eyebrow">Explore more</p><h2>Other courses</h2></div>
    <div class="grid grid-4">
      <?php foreach ($BMA_COURSES as $s => $oc) { if ($s !== $slug) bma_course_card($s, $oc); } ?>
    </div>
  </div>
</section>

<?php bma_cta_band(); ?>
<?php require_once 'includes/footer.php'; ?>
