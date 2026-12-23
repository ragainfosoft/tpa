<?php
// Old "Lessons & Fees" page: moved to courses.php.
require_once __DIR__ . '/includes/config.php';
header('Location: ' . SITE_URL . '/courses.php#fees', true, 301);
exit;
