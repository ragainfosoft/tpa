<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/data.php';
require_once __DIR__ . '/partials.php';

$current = basename($_SERVER['PHP_SELF'], '.php');
if ($current === 'course') $current = 'courses';
$nav = [
  'index'    => 'Home',
  'courses'  => 'Courses',
  'about'    => 'About Us',
  'teachers' => 'Our Teachers',
  'gallery'  => 'Gallery',
  'contact'  => 'Contact',
];
$page_title_full  = isset($page_title) ? $page_title . ' | Box Music Academy' : 'Box Music Academy | Music Lessons in Essex';
$meta_description = $meta_description ?? 'Piano, guitar, violin, singing and music theory lessons in Essex for all ages. Expert teachers, exam success and a free trial lesson. Unlock your musical potential.';
$wa_text = rawurlencode("Hi Box Music Academy, I'd like to book a free trial lesson");
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($page_title_full) ?></title>
  <meta name="description" content="<?= e($meta_description) ?>">
  <meta name="theme-color" content="#171717">
  <meta property="og:type" content="website">
  <meta property="og:title" content="<?= e($page_title_full) ?>">
  <meta property="og:description" content="<?= e($meta_description) ?>">
  <meta property="og:image" content="<?= SITE_URL ?>/images/brand/og-image.jpg">
  <link rel="icon" type="image/png" sizes="32x32" href="<?= SITE_URL ?>/images/brand/favicon-32.png">
  <link rel="apple-touch-icon" href="<?= SITE_URL ?>/images/brand/apple-touch-icon.png">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= SITE_URL ?>/css/style.css?v=<?= BMA_ASSET_V ?>">

  <script type="application/ld+json">
  <?= json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'MusicSchool',
    'name' => SITE_NAME,
    'slogan' => 'Unlock Your Musical Potential',
    'telephone' => '+44 ' . ltrim(PHONE, '0'),
    'email' => EMAIL,
    'location' => array_map(fn($ct) => ['@type' => 'Place', 'name' => 'Box Music Academy ' . $ct['name'], 'address' => ['@type' => 'PostalAddress', 'streetAddress' => $ct['street'], 'addressLocality' => $ct['town'], 'postalCode' => $ct['postcode'], 'addressRegion' => 'Essex', 'addressCountry' => 'GB']], $BMA_CENTRES),
    'sameAs' => ['https://www.facebook.com/profile.php?id=100065087106248'],
    'url' => 'https://boxmusicacademy.com/',
    'logo' => 'https://boxmusicacademy.com' . SITE_URL . '/images/brand/logo-240.png',
  ], JSON_UNESCAPED_SLASHES) ?>
  </script>
  <script>window.bmaApiUrl = '<?= TPA_API_URL ?>'; window.bmaConfigUrl = '<?= TPA_SITE_URL ?>/api/form-config.php';</script>
  <?= $extra_head ?? '' ?>
</head>
<body>
  <a class="skip-link" href="#main">Skip to content</a>

  <header class="site-header" id="siteHeader">
    <div class="container header-inner">
      <a href="<?= SITE_URL ?>/index.php" class="brand" aria-label="Box Music Academy home">
        <img src="<?= SITE_URL ?>/images/brand/logo-104.webp?v=<?= BMA_ASSET_V ?>" srcset="<?= SITE_URL ?>/images/brand/logo-208.webp?v=<?= BMA_ASSET_V ?> 2x, <?= SITE_URL ?>/images/brand/logo-312.webp?v=<?= BMA_ASSET_V ?> 3x" width="124" height="104" alt="Box Music Academy">
      </a>

      <nav aria-label="Main">
        <ul class="nav">
          <?php foreach ($nav as $slug => $label): ?>
            <li><a href="<?= SITE_URL ?>/<?= $slug ?>.php"<?= $current === $slug ? ' aria-current="page"' : '' ?>><?= $label ?></a></li>
          <?php endforeach; ?>
        </ul>
      </nav>

      <div class="header-actions">
        <a class="header-phone" href="tel:<?= str_replace(' ', '', PHONE) ?>"><?= bma_icon('phone', '', 18) ?><?= PHONE ?></a>
        <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book a Free Trial</a>
        <button class="burger" id="burger" aria-label="Open menu" aria-expanded="false" aria-controls="mobileNav"><?= bma_icon('menu', 'i-open', 24) ?><?= bma_icon('x', 'i-close', 24) ?></button>
      </div>
    </div>
  </header>

  <div class="mobile-nav" id="mobileNav" aria-hidden="true">
    <ul>
      <?php foreach ($nav as $slug => $label): ?>
        <li><a href="<?= SITE_URL ?>/<?= $slug ?>.php"<?= $current === $slug ? ' aria-current="page"' : '' ?>><?= $label ?></a></li>
      <?php endforeach; ?>
    </ul>
    <div class="btn-row">
      <a href="<?= SITE_URL ?>/contact.php#book" class="btn btn-primary">Book a Free Trial</a>
      <a href="tel:<?= str_replace(' ', '', PHONE) ?>" class="btn btn-secondary"><?= bma_icon('phone', '', 18) ?> Call <?= PHONE ?></a>
    </div>
  </div>

  <main id="main">
