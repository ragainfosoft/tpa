<?php
$meta_description = 'Box Music Academy: piano, guitar, violin, singing and music theory lessons in Essex for every age and level. Expert teachers, exam success, student showcases and a free trial lesson.';
$extra_head = '<link rel="preload" as="image" href="/boxmusic/images/posters/hero-reel.webp">';
require_once 'includes/header.php';
?>

<!-- 1. Hero -->
<section class="hero" aria-labelledby="hero-title">
  <div class="container hero-grid">
    <div class="hero-anim">
      <p class="eyebrow"><?= bma_icon('sparkles', '', 16) ?> Discover the music in you</p>
      <h1 id="hero-title">Find your rhythm.<br><span class="text-gradient">Create your sound.</span></h1>
      <p class="lead">Professional music lessons for every age and skill level, with friendly expert teachers, real performances and exam success.</p>
      <div class="btn-row">
        <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book a Free Trial <?= bma_icon('arrow-right', '', 18) ?></a>
        <a href="<?= SITE_URL ?>/courses.php" class="btn btn-ghost-light">Explore Courses</a>
      </div>
      <ul class="hero-points">
        <li><?= bma_icon('circle-check', '', 18) ?> Expert teachers</li>
        <li><?= bma_icon('circle-check', '', 18) ?> All ages, 4 to adult</li>
        <li><?= bma_icon('circle-check', '', 18) ?> First lesson free</li>
      </ul>
    </div>

    <div class="hero-media">
      <div class="hero-frame">
        <video id="heroVideo" autoplay muted loop playsinline preload="metadata" poster="<?= SITE_URL ?>/images/posters/hero-reel.webp" aria-label="Highlights from our student showcase">
          <source src="<?= SITE_URL ?>/media/videos/hero-reel.mp4" type="video/mp4">
        </video>
        <span class="hero-frame-label"><span class="live-dot"></span> Real students · Winter showcase</span>
        <button class="hero-pause" id="heroPause" aria-label="Pause background video"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="4" width="4" height="16" rx="1"/><rect x="14" y="4" width="4" height="16" rx="1"/></svg></button>
      </div>
      <div class="float-card fc-1">
        <span class="ico-badge gradient"><?= bma_icon('trophy', '', 20) ?></span>
        <div><strong>Merits &amp; Distinctions</strong><span>ABRSM · LCM · MTB</span></div>
      </div>
      <div class="float-card fc-2">
        <span class="ico-badge"><?= bma_icon('gift', '', 20) ?></span>
        <div><strong>First lesson free</strong><span>No commitment</span></div>
      </div>
    </div>
  </div>
</section>

<!-- 2. Trust indicators -->
<section class="trust" aria-label="Why families trust us">
  <div class="container trust-grid">
    <div class="trust-item"><span class="ico-badge"><?= bma_icon('award', '', 22) ?></span><div><strong>5 exam boards</strong><span>ABRSM, Trinity, RSL, LCM, MTB</span></div></div>
    <div class="trust-item"><span class="ico-badge"><?= bma_icon('graduation-cap', '', 22) ?></span><div><strong>Degree-qualified</strong><span>Experienced, friendly teachers</span></div></div>
    <div class="trust-item"><span class="ico-badge"><?= bma_icon('users', '', 22) ?></span><div><strong>Ages 4 to adult</strong><span>Beginner to Grade 8</span></div></div>
    <div class="trust-item"><span class="ico-badge"><?= bma_icon('star', '', 22) ?></span><div><strong>From £<?= BMA_PRICE_30 ?></strong><span>Per 30-minute lesson</span></div></div>
  </div>
</section>

<!-- 3. Courses -->
<section class="section" aria-labelledby="courses-title">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow">Explore your passion</p>
      <h2 id="courses-title">Find your instrument</h2>
      <p>One-to-one lessons tailored to your goals, whether that's your first song, your next grade or your first time on stage.</p>
    </div>
    <div class="grid courses-grid">
      <?php foreach ($BMA_COURSES as $slug => $c) bma_course_card($slug, $c); ?>
      <a class="card card-hover course-card reveal" href="<?= SITE_URL ?>/contact.php#book" style="background:var(--bg-accent);border-color:#FED7AA;">
        <div class="course-body" style="justify-content:center;padding:32px;">
          <span class="ico-badge gradient" style="margin-bottom:20px;"><?= bma_icon('headphones', '', 24) ?></span>
          <h3>Not sure where to start?</h3>
          <p>Tell us what music you love and we'll suggest the right instrument and teacher for you or your child.</p>
          <span class="link-arrow">Ask for advice <?= bma_icon('arrow-right', '', 18) ?></span>
        </div>
      </a>
    </div>
  </div>
</section>

<!-- 4. About -->
<section class="section section-alt" aria-labelledby="about-title">
  <div class="container split">
    <div class="media-stack reveal">
      <div class="m-main"><img src="<?= SITE_URL ?>/images/courses/young-pianist.webp" alt="A young student practising piano" loading="lazy"></div>
      <div class="m-sub"><img src="<?= SITE_URL ?>/images/posters/singing-recital.webp" alt="A student singing at our winter showcase" loading="lazy"></div>
    </div>
    <div class="reveal">
      <p class="eyebrow">About Box Music Academy</p>
      <h2 id="about-title">More than music lessons.</h2>
      <p class="lead">We build creativity, confidence and a lifelong love of music.</p>
      <p>Every student is different, so every lesson is too. Our teachers combine solid technique with the music students actually want to play, and celebrate every milestone along the way, from a first song to a Distinction.</p>
      <ul class="check-list">
        <li><?= bma_icon('circle-check', '', 20) ?> Personal one-to-one lessons at your pace</li>
        <li><?= bma_icon('circle-check', '', 20) ?> Exams when you're ready, never pressure</li>
        <li><?= bma_icon('circle-check', '', 20) ?> Showcases where every student gets to perform</li>
      </ul>
      <a href="<?= SITE_URL ?>/about.php" class="btn btn-secondary">Discover our story <?= bma_icon('arrow-right', '', 18) ?></a>
    </div>
  </div>
</section>

<!-- 5. Why choose us -->
<section class="section section-dark" aria-labelledby="why-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow">Why families choose us</p>
      <h2 id="why-title">Learning that feels like progress.</h2>
      <p>We teach the skills that last and keep lessons enjoyable, so students stay motivated week after week.</p>
    </div>
    <div class="grid grid-4">
      <?php foreach ([
        ['graduation-cap', 'Qualified teachers', 'Degree-level musicians with years of teaching experience, from 4-year-olds to adults.'],
        ['trophy', 'Proven exam results', 'Students regularly earn Merits and Distinctions with ABRSM, LCM, MTB, Trinity and RSL.'],
        ['mic-vocal', 'Real performances', 'Showcases give every student the chance to perform and grow in confidence.'],
        ['heart', 'Fun and encouraging', 'A warm, patient approach so learning music stays something to look forward to.'],
      ] as $f): ?>
        <div class="feature reveal">
          <span class="ico-badge"><?= bma_icon($f[0], '', 24) ?></span>
          <h3><?= $f[1] ?></h3>
          <p><?= $f[2] ?></p>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- 6. Teachers -->
<section class="section" aria-labelledby="teachers-title">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow">Our teachers</p>
      <h2 id="teachers-title">Meet your music mentors</h2>
      <p>Experienced, qualified and genuinely passionate about helping students succeed.</p>
    </div>
    <div class="grid grid-3">
      <?php foreach ($BMA_TEACHERS as $t): ?>
        <article class="card teacher-card reveal">
          <div class="teacher-photo" style="aspect-ratio:16/10;">
            <?= bma_icon($t['icon'], 'avatar-ico', 64) ?>
            <span class="avatar-initial" aria-hidden="true"><?= e(substr(explode(' ', $t['name'])[1], 0, 1)) ?></span>
          </div>
          <div class="teacher-body">
            <h3><?= e($t['name']) ?></h3>
            <p class="teacher-role"><?= e($t['role']) ?></p>
            <div class="teacher-creds">
              <?php foreach ($t['creds'] as $cr): ?><span class="chip"><?= e($cr) ?></span><?php endforeach; ?>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <div class="center mt-8"><a href="<?= SITE_URL ?>/teachers.php" class="link-arrow">Meet all our teachers <?= bma_icon('arrow-right', '', 18) ?></a></div>
  </div>
</section>

<!-- 7. Student performances -->
<section class="section section-dark" aria-labelledby="perf-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow">Student performances</p>
      <h2 id="perf-title">See our students shine.</h2>
      <p>Real performances from our winter showcase. Nothing shows progress like a live performance.</p>
    </div>
    <div class="video-grid">
      <?php foreach (array_slice($BMA_VIDEOS, 0, 4) as $v) bma_video_card($v); ?>
    </div>
    <div class="mt-8"><a href="<?= SITE_URL ?>/gallery.php" class="btn btn-ghost-light">Watch more performances <?= bma_icon('arrow-right', '', 18) ?></a></div>
  </div>
</section>

<!-- 8. Achievements -->
<section class="section section-cream" aria-labelledby="ach-title">
  <div class="container">
    <div class="section-head">
      <p class="eyebrow"><?= bma_icon('medal', '', 16) ?> Hall of achievements</p>
      <h2 id="ach-title">Exam success, earned with joy.</h2>
      <p>A few of the certificates our students have proudly brought home.</p>
    </div>
    <div class="cert-grid">
      <?php foreach (array_slice($BMA_ACHIEVEMENTS, 0, 4) as $a) bma_cert_card($a); ?>
    </div>
    <div class="mt-8"><a href="<?= SITE_URL ?>/gallery.php#achievements" class="link-arrow">See all results <?= bma_icon('arrow-right', '', 18) ?></a></div>
  </div>
</section>

<!-- 9. How to get started -->
<section class="section" aria-labelledby="steps-title">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow">How to get started</p>
      <h2 id="steps-title">Three simple steps to your first lesson</h2>
    </div>
    <div class="steps">
      <?php foreach ([
        ['Book your free trial', 'Fill in our short form or message us on WhatsApp. It takes under a minute.'],
        ['Meet your teacher', 'Try the instrument, talk about your goals and see how lessons feel. No obligation.'],
        ['Start your journey', 'Pick a weekly slot that suits you and start making music with confidence.'],
      ] as $i => $s): ?>
        <div class="step reveal">
          <div class="step-num text-gradient">0<?= $i + 1 ?></div>
          <h3><?= $s[0] ?></h3>
          <p><?= $s[1] ?></p>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="center mt-8"><a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book a Free Trial <?= bma_icon('arrow-right', '', 18) ?></a></div>
  </div>
</section>

<!-- 10. Testimonials: genuine examiner feedback -->
<section class="section section-alt" aria-labelledby="quotes-title">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow">In the examiner's words</p>
      <h2 id="quotes-title">What the experts say</h2>
      <p>Real feedback from our students' exam mark sheets.</p>
    </div>
    <div class="grid grid-3">
      <?php foreach ($BMA_QUOTES as $q): ?>
        <figure class="card quote-card reveal">
          <?= bma_icon('quote', '', 32) ?>
          <blockquote>“<?= e($q['text']) ?>”</blockquote>
          <figcaption><strong><?= e($q['who']) ?></strong><?= e($q['what']) ?></figcaption>
        </figure>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- 11. Gallery -->
<section class="section" aria-labelledby="gal-title">
  <div class="container">
    <div class="section-head" style="display:flex;justify-content:space-between;align-items:flex-end;max-width:none;gap:24px;flex-wrap:wrap;">
      <div style="max-width:620px;">
        <p class="eyebrow">Gallery</p>
        <h2 id="gal-title" class="mb-0">Life at Box Music</h2>
      </div>
      <a href="<?= SITE_URL ?>/gallery.php" class="link-arrow">View the gallery <?= bma_icon('arrow-right', '', 18) ?></a>
    </div>
    <div class="photo-strip reveal">
      <button type="button" class="video-card" style="aspect-ratio:auto;" data-video="<?= bma_video('vocal-guitar-duet') ?>" data-caption="Vocal &amp; guitar duet" aria-label="Play video: Vocal and guitar duet">
        <img src="<?= bma_poster('vocal-guitar-duet') ?>" alt="" loading="lazy"><span class="play"><?= bma_icon('play', '', 24) ?></span>
      </button>
      <div><img src="<?= SITE_URL ?>/images/posters/singing-recital.webp" alt="Student singing at our winter showcase" loading="lazy"></div>
      <div><img src="<?= SITE_URL ?>/images/posters/brass-recital.webp" alt="Student performing on brass" loading="lazy"></div>
      <div><img src="<?= SITE_URL ?>/images/posters/keyboard-recital-5.webp" alt="Young pianist performing" loading="lazy"></div>
      <div><img src="<?= SITE_URL ?>/images/posters/piano-practice-session.webp" alt="Student practising piano from sheet music" loading="lazy"></div>
    </div>
  </div>
</section>

<!-- 12. FAQs -->
<section class="section section-alt" aria-labelledby="faq-title">
  <div class="container">
    <div class="section-head center">
      <p class="eyebrow">FAQs</p>
      <h2 id="faq-title">Questions parents ask us</h2>
    </div>
    <div class="faq">
      <?php foreach ($BMA_FAQS as $f): ?>
        <details>
          <summary><?= e($f['q']) ?> <?= bma_icon('plus', '', 22) ?></summary>
          <p><?= e($f['a']) ?></p>
        </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- 13. Final CTA -->
<?php bma_cta_band(); ?>

<?php require_once 'includes/footer.php'; ?>
