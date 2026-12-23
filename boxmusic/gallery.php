<?php
$page_title       = 'Performances, Gallery & Exam Results';
$meta_description = 'Watch Box Music Academy students perform at our winter showcase and see their ABRSM, LCM and MTB exam certificates, including Merits and Distinctions.';
require_once 'includes/header.php';
$tags = ['all' => 'All', 'piano' => 'Piano & keyboard', 'singing' => 'Singing', 'guitar' => 'Guitar', 'other' => 'More'];
?>

<section class="page-hero">
  <div class="container">
    <ol class="crumbs" aria-label="Breadcrumb"><li><a href="<?= SITE_URL ?>/index.php">Home</a></li><li aria-current="page">Gallery</li></ol>
    <p class="eyebrow">Gallery</p>
    <h1>Performances &amp; proud moments.</h1>
    <p class="lead">Real students, real performances, real results. Take a look inside life at Box Music Academy.</p>
    <div class="btn-row">
      <a href="#performances" class="btn btn-ghost-light"><?= bma_icon('video', '', 18) ?> Performances</a>
      <a href="#achievements" class="btn btn-ghost-light"><?= bma_icon('award', '', 18) ?> Exam results</a>
    </div>
  </div>
</section>

<section class="section" id="performances" aria-labelledby="perf-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow">Student showcase</p>
      <h2 id="perf-title">Watch our students perform</h2>
      <p>Clips from our winter showcase, plus a peek inside a lesson. Tap any video to play with sound.</p>
    </div>
    <div class="filter-bar" data-filter-group="#videoGrid" role="group" aria-label="Filter videos">
      <?php foreach ($tags as $k => $label): ?>
        <button type="button" class="filter-btn" data-filter="<?= $k ?>" aria-pressed="<?= $k === 'all' ? 'true' : 'false' ?>"><?= $label ?></button>
      <?php endforeach; ?>
    </div>
    <div class="video-grid" id="videoGrid">
      <?php foreach ($BMA_VIDEOS as $v) bma_video_card($v); ?>
    </div>
  </div>
</section>

<section class="section section-dark" id="achievements" aria-labelledby="ach-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow"><?= bma_icon('medal', '', 16) ?> Hall of achievements</p>
      <h2 id="ach-title">Exam results we're proud of</h2>
      <p>Certificates and mark sheets earned by our students. Tap any certificate to see it in full.</p>
    </div>
    <div class="stats-row">
      <div class="stat reveal"><strong class="text-gradient">5</strong><span>Exam boards: ABRSM, Trinity, RSL, LCM, MTB</span></div>
      <div class="stat reveal"><strong class="text-gradient">Grade 1–5</strong><span>Results across piano and guitar</span></div>
      <div class="stat reveal"><strong class="text-gradient">Merit+</strong><span>Merits and Distinctions year after year</span></div>
    </div>
    <div class="cert-grid">
      <?php foreach ($BMA_ACHIEVEMENTS as $a) bma_cert_card($a); ?>
    </div>
  </div>
</section>

<section class="section section-cream" aria-labelledby="awards-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow">Academy awards</p>
      <h2 id="awards-title">Piano Performance Awards</h2>
      <p>Our own awards for students who passed their ABRSM piano grades, celebrating great practice and perseverance.</p>
    </div>
    <div class="award-grid">
      <?php foreach ($BMA_AWARDS as $w):
        $cap = $w['student'] . ' · ' . $w['grade'] . ($w['note'] ? ' (' . $w['note'] . ')' : ''); ?>
        <button type="button" class="award-card reveal" data-image="<?= bma_img('achievements/' . $w['img']) ?>" data-caption="<?= e($cap) ?>" aria-label="View award: <?= e($cap) ?>">
          <img src="<?= bma_img('achievements/' . $w['img']) ?>" alt="Piano Performance Award: <?= e($cap) ?>" loading="lazy" width="350" height="263">
          <div><strong><?= e($w['student']) ?></strong><?= e($w['grade']) ?><?= $w['note'] ? ' · ' . e($w['note']) : '' ?></div>
        </button>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section">
  <div class="container">
    <div class="card card-pad center reveal" style="max-width:760px;margin:0 auto;">
      <span class="ico-badge gradient mx-auto" style="margin-bottom:16px;"><?= bma_icon('image', '', 24) ?></span>
      <h2>Are you one of our students?</h2>
      <p class="lead">We'd love to feature your performance or exam result. Send it to us on WhatsApp or email and we'll add it here (with your permission).</p>
      <div class="btn-row" style="justify-content:center;">
        <a href="https://wa.me/<?= WHATSAPP ?>" class="btn btn-whatsapp" target="_blank" rel="noopener"><?= bma_icon('brand-whatsapp', '', 18) ?> Share on WhatsApp</a>
        <a href="mailto:<?= EMAIL ?>" class="btn btn-secondary"><?= bma_icon('mail', '', 18) ?> Email us</a>
      </div>
    </div>
  </div>
</section>

<?php bma_cta_band(); ?>
<?php require_once 'includes/footer.php'; ?>
