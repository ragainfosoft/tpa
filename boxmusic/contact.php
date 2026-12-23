<?php
$page_title       = 'Book a Free Trial Lesson';
$meta_description = 'Book a free trial music lesson at Box Music Academy in Essex: piano, guitar, violin, singing or music theory. Centres in Chadwell Heath and Chelmsford. Call 07772 922943, WhatsApp us or send the short form.';
require_once 'includes/header.php';
$preselect = strtolower(preg_replace('/[^a-z]/i', '', $_GET['course'] ?? $_GET['instrument'] ?? ''));
?>

<section class="page-hero">
  <div class="container">
    <ol class="crumbs" aria-label="Breadcrumb"><li><a href="<?= SITE_URL ?>/index.php">Home</a></li><li aria-current="page">Contact</li></ol>
    <p class="eyebrow">Book a free trial</p>
    <h1>Your stage awaits.</h1>
    <p class="lead">Send the short form and we'll call or WhatsApp you within 24 hours to arrange your free first lesson. No commitment needed.</p>
  </div>
</section>

<section class="section" id="book">
  <div class="container split" style="align-items:start;">
    <div class="card form-card">
      <h2 style="font-size:28px;">Request a trial class</h2>
      <p style="color:var(--text-muted);">It takes under a minute.</p>
      <?php bma_booking_form($preselect, 'Website - Box Music Academy Contact'); ?>
    </div>

    <div>
      <h2 style="font-size:28px;">Prefer to talk?</h2>
      <p style="color:var(--text-muted);">We're happy to answer any questions about lessons, teachers or exams.</p>
      <ul class="contact-list">
        <li><a class="contact-item" href="tel:<?= str_replace(' ', '', PHONE) ?>"><span class="ico-badge"><?= bma_icon('phone', '', 22) ?></span><div><span>Call us</span><strong><?= PHONE ?></strong></div></a></li>
        <li><a class="contact-item" href="https://wa.me/<?= WHATSAPP ?>?text=<?= $wa_text ?>" target="_blank" rel="noopener"><span class="ico-badge" style="background:#E8F7EE;color:#128C4B;"><?= bma_icon('brand-whatsapp', '', 22) ?></span><div><span>WhatsApp</span><strong>Message us now</strong></div></a></li>
        <li><a class="contact-item" href="mailto:<?= EMAIL ?>"><span class="ico-badge"><?= bma_icon('mail', '', 22) ?></span><div><span>Email</span><strong><?= EMAIL ?></strong></div></a></li>
        <li><div class="contact-item"><span class="ico-badge"><?= bma_icon('clock', '', 22) ?></span><div><span>Opening hours</span><strong>Mon–Sat, 9am – 8pm</strong></div></div></li>
        <?php foreach ($BMA_CENTRES as $ct): ?>
          <li><a class="contact-item" href="<?= bma_map_url($ct) ?>" target="_blank" rel="noopener"><span class="ico-badge"><?= bma_icon('map-pin', '', 22) ?></span><div><span><?= e($ct['name']) ?> centre · Get directions</span><strong><?= e($ct['street'] . ', ' . $ct['town'] . ' ' . $ct['postcode']) ?></strong></div></a></li>
        <?php endforeach; ?>
      </ul>

      <div class="card card-pad mt-8" style="background:var(--bg-accent);border-color:#FED7AA;">
        <h3 style="font-size:20px;">What happens next?</h3>
        <ol class="check-list" style="margin:16px 0 0;list-style:none;">
          <li><span class="step-num text-gradient" style="font-size:20px;margin:0;">1</span> We contact you within 24 hours</li>
          <li><span class="step-num text-gradient" style="font-size:20px;margin:0;">2</span> We match you with the right teacher</li>
          <li><span class="step-num text-gradient" style="font-size:20px;margin:0;">3</span> You enjoy your free first lesson</li>
        </ol>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="container">
    <div class="section-head center"><p class="eyebrow">FAQs</p><h2>Before you book</h2></div>
    <div class="faq">
      <?php foreach ($BMA_FAQS as $f): ?>
        <details><summary><?= e($f['q']) ?> <?= bma_icon('plus', '', 22) ?></summary><p><?= e($f['a']) ?></p></details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>
