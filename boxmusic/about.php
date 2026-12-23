<?php
$page_title       = 'About Us';
$meta_description = 'Box Music Academy makes learning music accessible and enjoyable for children, teenagers and adults across Essex, with qualified teachers, exam success and student showcases.';
require_once 'includes/header.php';
?>

<section class="page-hero">
  <div class="container split" style="gap:32px;">
    <div>
      <ol class="crumbs" aria-label="Breadcrumb"><li><a href="<?= SITE_URL ?>/index.php">Home</a></li><li aria-current="page">About Us</li></ol>
      <p class="eyebrow">About Box Music Academy</p>
      <h1>Unlock your musical potential.</h1>
      <p class="lead">We exist to make learning music accessible and enjoyable, and to help every student discover the confidence that comes from playing.</p>
    </div>
    <img class="logo-full" src="<?= SITE_URL ?>/images/brand/logo-480.webp?v=<?= BMA_ASSET_V ?>" srcset="<?= SITE_URL ?>/images/brand/logo-960.webp?v=<?= BMA_ASSET_V ?> 2x" width="574" height="480" alt="Box Music Academy logo">
  </div>
</section>

<section class="section">
  <div class="container split">
    <div class="reveal">
      <p class="eyebrow">Our story</p>
      <h2>A music academy built around the student.</h2>
      <p>Box Music Academy started with a simple idea: music lessons should feel exciting, not like homework. A box full of instruments, ready to be opened, is exactly how we want new students to feel about music.</p>
      <p>Today we teach piano, guitar, violin, singing and music theory to students from age 4 to adult. Some come to us for a first song, some for Grade 8, and some simply to rediscover an instrument they loved years ago. Every one of them gets a teacher who listens, adapts and celebrates their progress.</p>
      <p>Our students perform at showcases, sit graded exams with ABRSM, Trinity, Rockschool, LCM and MTB, and regularly come home with Merits and Distinctions.</p>
    </div>
    <div class="media-stack reveal">
      <div class="m-main"><img src="<?= SITE_URL ?>/images/courses/guitar-book.webp" alt="Acoustic guitar resting on a music book" loading="lazy"></div>
      <div class="m-sub"><img src="<?= SITE_URL ?>/images/posters/keyboard-recital-2.webp" alt="Student performing on keyboard at our showcase" loading="lazy"></div>
    </div>
  </div>
</section>

<section class="section section-dark">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow">What we believe</p>
      <h2>Sell the experience of becoming a musician.</h2>
      <p>Not just lessons, but the confidence, creativity and pride that come with them.</p>
    </div>
    <div class="grid grid-4">
      <?php foreach ([
        ['smile', 'Joy first', 'Students who enjoy lessons practise more, progress faster and keep playing for life.'],
        ['target', 'Real progress', 'Clear goals every term, solid technique and honest feedback at every step.'],
        ['mic-vocal', 'Confidence on stage', 'Showcases let every student experience performing in front of an audience.'],
        ['users', 'For everyone', 'Children, teenagers and adults, complete beginners and advanced players alike.'],
      ] as $f): ?>
        <div class="feature reveal"><span class="ico-badge"><?= bma_icon($f[0], '', 24) ?></span><h3><?= $f[1] ?></h3><p><?= $f[2] ?></p></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section">
  <div class="container split">
    <div class="reveal">
      <p class="eyebrow">Exams &amp; qualifications</p>
      <h2>Recognised qualifications, when you're ready.</h2>
      <p>We prepare students for graded exams with the UK's leading music boards. Many of these are Ofqual-regulated, and higher grades can even earn UCAS points.</p>
      <div class="boards mt-8">
        <?php foreach ($BMA_EXAM_BOARDS as $b): ?>
          <div class="board"><strong><?= e($b['abbr']) ?></strong><span><?= e($b['name']) ?></span></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="reveal">
      <div class="cert-grid" style="grid-template-columns:1fr 1fr;">
        <?php foreach (array_slice($BMA_ACHIEVEMENTS, 0, 2) as $a) bma_cert_card($a); ?>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="container split">
    <div class="reveal">
      <p class="eyebrow">Partner academy</p>
      <h2>Also looking for academic tuition?</h2>
      <p>Box Music Academy is partnered with <strong>Talent Pool Academy</strong>, the Essex tuition centre for 11 Plus, SATs, KS1 to GCSE and academic subjects. Many families enjoy both.</p>
      <a href="<?= TPA_SITE_URL ?>/index.php" class="btn btn-secondary" target="_blank" rel="noopener">Visit Talent Pool Academy <?= bma_icon('external-link', '', 16) ?></a>
    </div>
    <div class="reveal">
      <button type="button" class="video-card" style="aspect-ratio:16/11;" data-video="<?= bma_video('vocal-guitar-duet') ?>" data-caption="Vocal &amp; guitar duet" aria-label="Play video: Vocal and guitar duet">
        <img src="<?= bma_poster('vocal-guitar-duet') ?>" alt="" loading="lazy">
        <span class="play"><?= bma_icon('play', '', 24) ?></span>
        <span class="vc-meta"><strong>Our winter showcase</strong><span>Families and friends cheering on our students</span></span>
      </button>
    </div>
  </div>
</section>

<?php bma_cta_band('Your musical journey starts here.', 'Book a free trial lesson and see what Box Music is all about.'); ?>
<?php require_once 'includes/footer.php'; ?>
