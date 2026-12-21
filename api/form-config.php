<?php
// =====================================================
// TPA — Website form config
// GET → { courses: [{name, years}], token: "<issued>.<sig>" }
// The website's forms fill their course dropdown from the central course
// master (Admin → Masters → Courses) and send the token back with each
// enquiry; api/contact-form.php uses it to spot bots (see formBotCheck()).
// =====================================================

header('Content-Type: application/json');
header('Cache-Control: no-store');

require_once __DIR__ . '/../admin/includes/config.php';
require_once __DIR__ . '/../admin/includes/db.php';
require_once __DIR__ . '/../admin/includes/functions.php';
require_once __DIR__ . '/../admin/includes/form-guard.php';

$courses = [];
foreach (allProgrammes() as $p) {
    if (!$p['is_active']) continue;
    $courses[] = ['name' => $p['name'], 'years' => $p['year_range']];
}

echo json_encode(['courses' => $courses, 'token' => formBotToken()]);
