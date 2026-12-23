<?php
// =====================================================
// Box Music Academy — Site Configuration
// =====================================================

define('SITE_URL',    '/boxmusic');
define('SITE_NAME',   'Box Music Academy');
define('PHONE',       '07772 922943');
define('WHATSAPP',    '447772922943');
define('EMAIL',       'enquiry@boxmusicacademy.com');
define('ADDRESS',     '60 High Road, Chadwell Heath, Romford RM6 6PP · 4B Corporation Road, Chelmsford CM1 2AR');

// TPA Integration — leads API
// Local (XAMPP) TPA lives under /tpaAG; on the live server TPA is at the web root.
$__host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? 'localhost')[0]);
define('TPA_SITE_URL', in_array($__host, ['localhost', '127.0.0.1'], true) ? '/tpaAG' : '');
define('TPA_API_URL',  TPA_SITE_URL . '/api/contact-form.php');
define('TPA_ADMIN_URL', TPA_SITE_URL . '/admin');
