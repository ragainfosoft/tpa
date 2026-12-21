<?php
// =====================================================
// TPA IMS — Central masters (Settings → Masters)
//
// Courses (programmes table), lead statuses and lead sources are kept in one
// place and read everywhere: admin forms, the public website forms, Facebook /
// Instagram lead ads and the student record. Each reader falls back to a
// built-in list if the table is missing (migration 011 not run yet).
// =====================================================

/** Every course, including switched-off ones (for showing old records). */
function allProgrammes(): array {
    static $cache = null;
    if ($cache === null) {
        try {
            $cache = getDB()->query('SELECT id, name, short_code, year_range, sort_order, is_active FROM programmes ORDER BY sort_order, name')
                            ->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $cache = [];
        }
    }
    return $cache;
}

/** Course name for a programme id ('' if none). */
function programmeName(?int $id): string {
    if (!$id) return '';
    foreach (allProgrammes() as $p) if ((int) $p['id'] === $id) return $p['name'];
    return '';
}

/**
 * Best course match for free text from a form, a Facebook answer or an old
 * lead ("11+", "gcse maths", "Year 6 SATs" …). Returns a programme id or null.
 */
function programmeFromText(?string $text): ?int {
    $t = strtolower(trim((string) $text));
    if ($t === '') return null;
    $progs = allProgrammes();
    if (!$progs) return null;

    // 1. Exact name / code
    foreach ($progs as $p) {
        if ($t === strtolower($p['name']) || ($p['short_code'] !== '' && $t === strtolower($p['short_code']))) return (int) $p['id'];
    }
    // 2. Name contained in the text (longest name first, so "SATs (Year 6)" beats "SATs")
    usort($progs, fn($a, $b) => strlen($b['name']) <=> strlen($a['name']));
    foreach ($progs as $p) {
        if (strlen($p['name']) >= 4 && strpos($t, strtolower($p['name'])) !== false) return (int) $p['id'];
    }
    // 3. Keywords → short code
    $flat = preg_replace('/[^a-z0-9+]+/', ' ', $t);
    $rules = [
        '11plus'      => '/\b11\s*(\+|plus)|eleven plus|grammar/',
        'sats_y2'     => '/sats?\b.*\b(y|year)\s*2\b|\b(y|year)\s*2\b.*sats?\b/',
        'sats_y6'     => '/\bsats?\b/',
        'alevel'      => '/\ba\s*level|alevel\b/',
        'gcse'        => '/\bgcse|\b(y|year)\s*1[01]\b/',
        'ks3'         => '/\bks\s*3|key stage 3|\b(y|year)\s*[789]\b/',
        'ks2'         => '/\bks\s*2|key stage 2|\b(y|year)\s*[3-6]\b/',
        'ks1'         => '/\bks\s*1|key stage 1|\b(y|year)\s*[12]\b|reception/',
        'adult'       => '/adult|functional skills/',
        'summer_camp' => '/summer/',
        'easter_camp' => '/easter/',
        'not_sure'    => '/not sure|unsure|don.?t know/',
    ];
    foreach ($rules as $code => $re) {
        if (!preg_match($re, $flat)) continue;
        foreach ($progs as $p) if ($p['short_code'] === $code) return (int) $p['id'];
    }
    return null;
}

/** Course <option>s from the master; keeps a switched-off current value visible. */
function programmeOptions(?int $selectedId, string $placeholder = 'Select course…'): string {
    $html = '<option value="">' . h($placeholder) . '</option>';
    foreach (allProgrammes() as $p) {
        $id = (int) $p['id'];
        if (!$p['is_active'] && $id !== $selectedId) continue;
        $html .= '<option value="' . $id . '"' . ($id === $selectedId ? ' selected' : '') . '>' . h($p['name'])
               . ($p['year_range'] ? ' (' . h($p['year_range']) . ')' : '') . (!$p['is_active'] ? ' — inactive' : '') . '</option>';
    }
    return $html;
}

/**
 * Lead statuses from the master, in order: key => [label, color, show_on_board, is_closed, is_active, is_system].
 */
function leadStatuses(bool $activeOnly = false): array {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (getDB()->query('SELECT * FROM lead_statuses ORDER BY sort_order, id') as $r) {
                $cache[$r['status_key']] = ['label' => $r['label'], 'color' => $r['color'], 'board' => (bool) $r['show_on_board'],
                                            'closed' => (bool) $r['is_closed'], 'active' => (bool) $r['is_active'], 'system' => (bool) $r['is_system']];
            }
        } catch (Throwable $e) { /* table not there yet */ }
        if (!$cache) {
            foreach ([['new', 'New', '#17a2b8', 1, 0], ['contacted', 'Contacted', '#0d6efd', 1, 0], ['follow_up', 'Follow-Up', '#ffc107', 1, 0],
                      ['assessment_booked', 'Assessment Booked', '#7c3aed', 1, 0], ['enrolled', 'Enrolled', '#198754', 1, 1],
                      ['lost', 'Lost', '#6c757d', 1, 1], ['spam', 'Spam', '#343a40', 0, 1]] as [$k, $l, $c, $b, $cl]) {
                $cache[$k] = ['label' => $l, 'color' => $c, 'board' => (bool) $b, 'closed' => (bool) $cl, 'active' => true, 'system' => true];
            }
        }
    }
    return $activeOnly ? array_filter($cache, fn($s) => $s['active']) : $cache;
}

/** Status keys that count as finished (no follow-ups, not "open"). */
function leadClosedStatuses(): array {
    return array_keys(array_filter(leadStatuses(), fn($s) => $s['closed']));
}

/** SQL list of closed statuses, e.g. 'enrolled','lost','spam' (keys are safe: [a-z0-9_]). */
function leadClosedStatusesSql(): string {
    $keys = array_filter(leadClosedStatuses(), fn($k) => preg_match('/^[a-z0-9_]+$/', $k));
    return $keys ? "'" . implode("','", $keys) . "'" : "''";
}

/** Readable text colour (black/white) for a hex background. */
function contrastText(string $hex): string {
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    if (strlen($hex) !== 6) return '#fff';
    [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#212529' : '#fff';
}

/** Lead source names from the master (active only). */
function leadSourceNames(): array {
    static $cache = null;
    if ($cache === null) {
        try {
            $cache = getDB()->query('SELECT name FROM lead_sources WHERE is_active = 1 ORDER BY sort_order, name')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) { $cache = []; }
        if (!$cache) $cache = ['Google Search', 'Word of Mouth', 'Social Media', 'Facebook Ad', 'Instagram Ad', 'Flyer / Leaflet', 'Website', 'Referral', 'Other'];
    }
    return $cache;
}

/**
 * Fill missing courses from leads:
 *  - leads with no programme_id get one matched from their "course interest" text;
 *  - students with no course take it from the lead they came from (students.lead_id),
 *    or from a lead with the same parent email / phone.
 * $apply = false only counts. Returns ['leads' => n, 'students' => n, 'students_left' => n].
 */
function fillCoursesFromLeads(PDO $db, bool $apply): array {
    $out = ['leads' => 0, 'students' => 0, 'students_left' => 0];
    $leadCourse = [];   // lead id => programme id
    foreach ($db->query('SELECT id, programme_id, course_interest FROM leads') as $l) {
        $pid = $l['programme_id'] ? (int) $l['programme_id'] : programmeFromText($l['course_interest']);
        if ($pid) $leadCourse[(int) $l['id']] = $pid;
        if ($pid && !$l['programme_id']) {
            $out['leads']++;
            if ($apply) $db->prepare('UPDATE leads SET programme_id = ? WHERE id = ?')->execute([$pid, $l['id']]);
        }
    }
    // Lead contact → latest lead id that has a course
    $byContact = [];
    foreach ($db->query('SELECT id, email, phone, whatsapp FROM leads ORDER BY id') as $l) {
        if (!isset($leadCourse[(int) $l['id']])) continue;
        if ($e = strtolower(trim((string) $l['email']))) $byContact['e:' . $e] = (int) $l['id'];
        foreach (['phone', 'whatsapp'] as $f) {
            $d = preg_replace('/\D/', '', (string) $l[$f]);
            if (strlen($d) >= 9) $byContact['p:' . substr($d, -10)] = (int) $l['id'];
        }
    }
    $students = $db->query("SELECT s.id, s.lead_id,
                                   GROUP_CONCAT(CONCAT_WS('|', LOWER(TRIM(p.email)), p.phone, p.whatsapp) SEPARATOR '|') AS contacts
                            FROM students s LEFT JOIN student_parents p ON p.student_id = s.id
                            WHERE s.programme_id IS NULL GROUP BY s.id")->fetchAll();
    foreach ($students as $s) {
        $pid = null;
        if ($s['lead_id'] && isset($leadCourse[(int) $s['lead_id']])) $pid = $leadCourse[(int) $s['lead_id']];
        if (!$pid) {
            foreach (explode('|', (string) $s['contacts']) as $c) {
                $c = trim($c);
                if ($c === '') continue;
                $key = strpos($c, '@') !== false ? 'e:' . $c : (strlen($d = preg_replace('/\D/', '', $c)) >= 9 ? 'p:' . substr($d, -10) : null);
                if ($key && isset($byContact[$key])) { $pid = $leadCourse[$byContact[$key]]; break; }
            }
        }
        if ($pid) {
            $out['students']++;
            if ($apply) $db->prepare('UPDATE students SET programme_id = ? WHERE id = ?')->execute([$pid, $s['id']]);
        } else {
            $out['students_left']++;
        }
    }
    return $out;
}

/** Link a lead to its course in the master, from the course text it was saved with. */
function leadLinkProgramme(PDO $db, int $leadId, ?string $courseText): void {
    try {
        $db->prepare('UPDATE leads SET programme_id = ? WHERE id = ?')->execute([programmeFromText($courseText), $leadId]);
    } catch (Throwable $e) { /* programme_id column missing (migration 011 not run) */ }
}
