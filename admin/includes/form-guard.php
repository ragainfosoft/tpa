<?php
// =====================================================
// TPA — Anti-spam checks for the public website forms
//
// Layers (no third-party captcha, nothing for parents to click):
//  1. Honeypot  — a hidden "company_website" field people never see; bots fill it.
//  2. Signed token from api/form-config.php — proves the form was loaded in a
//     browser, and how long ago (a form sent < 3 s after loading is a bot).
//  3. Rate limit — at most 5 enquiries per IP address per 10 minutes.
//  4. Content    — several links or link-only names are typical spam.
// Bots caught by 1 or 3 are dropped; anything only "suspicious" (2, 4) is still
// saved but with the Spam status, so a real enquiry is never lost.
// =====================================================

function formBotSecret(): string {
    $s = (string) getSetting('form_bot_secret', '');
    if (strlen($s) < 32) {
        $s = bin2hex(random_bytes(32));
        try {
            getDB()->prepare('INSERT INTO settings (`key`, value, description) VALUES ("form_bot_secret", ?, "Signing key for website form anti-spam tokens")
                              ON DUPLICATE KEY UPDATE value = IF(CHAR_LENGTH(value) >= 32, value, VALUES(value))')->execute([$s]);
            $s = (string) getDB()->query('SELECT value FROM settings WHERE `key` = "form_bot_secret"')->fetchColumn() ?: $s;
        } catch (Throwable $e) { /* use the in-memory secret for this request */ }
    }
    return $s;
}

function formBotToken(): string {
    $ts = (string) time();
    return $ts . '.' . substr(hash_hmac('sha256', $ts, formBotSecret()), 0, 32);
}

/** Client IP (Cloudflare / proxy aware, falls back to REMOTE_ADDR). */
function formClientIp(): string {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $k) {
        $ip = trim(explode(',', (string) ($_SERVER[$k] ?? ''))[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return '0.0.0.0';
}

/** TRUE if this IP has sent more than $max enquiries in $window seconds (records this one). */
function formRateLimited(int $max = 5, int $window = 600): bool {
    $file = rtrim(sys_get_temp_dir(), '/') . '/tpa_form_rl_' . md5(formClientIp() . '|' . formBotSecret());
    $now  = time();
    $hits = [];
    $fh = @fopen($file, 'c+');
    if (!$fh) return false;
    flock($fh, LOCK_EX);
    $raw  = stream_get_contents($fh);
    $hits = array_values(array_filter(json_decode($raw ?: '[]', true) ?: [], fn($t) => is_int($t) && $t > $now - $window));
    $limited = count($hits) >= $max;
    if (!$limited) $hits[] = $now;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($hits));
    flock($fh, LOCK_UN); fclose($fh);
    return $limited;
}

/**
 * Check one submission. Returns ['action' => 'ok'|'spam'|'drop'|'limit', 'reason' => string].
 *   drop  — certain bot: answer "success" but save nothing
 *   limit — too many from this IP: refuse (HTTP 429)
 *   spam  — suspicious: save with the Spam status for review
 */
function formBotCheck(array $input): array {
    // 1. Honeypot
    if (trim((string) ($input['company_website'] ?? $input['_hp'] ?? '')) !== '') return ['action' => 'drop', 'reason' => 'honeypot filled'];
    // 3. Rate limit
    if (formRateLimited()) return ['action' => 'limit', 'reason' => 'rate limit'];

    $reasons = [];
    // 2. Token
    $tk = (string) ($input['_tk'] ?? '');
    if (!preg_match('/^(\d{10})\.([a-f0-9]{32})$/', $tk, $m)) {
        $reasons[] = 'no form token (sent without loading the website form)';
    } elseif (!hash_equals(substr(hash_hmac('sha256', $m[1], formBotSecret()), 0, 32), $m[2])) {
        $reasons[] = 'invalid form token';
    } else {
        $age = time() - (int) $m[1];
        if ($age < 3)          $reasons[] = 'sent ' . $age . 's after the form loaded';
        elseif ($age > 172800) $reasons[] = 'form token older than 2 days';
    }
    // 4. Content
    $text = implode(' ', array_map(fn($v) => is_scalar($v) ? (string) $v : '', $input));
    if (preg_match_all('~https?://|www\.~i', $text) >= 2) $reasons[] = 'several links in the message';
    foreach (['name', 'parent_name', 'child_name'] as $f) {
        if (preg_match('~https?://|www\.|\.(ru|cn|xyz|top)\b~i', (string) ($input[$f] ?? ''))) { $reasons[] = 'link in the name'; break; }
    }
    if (preg_match('/[\x{0400}-\x{04FF}\x{4E00}-\x{9FFF}]{6,}/u', $text)) $reasons[] = 'foreign-script spam text';

    return $reasons ? ['action' => 'spam', 'reason' => implode('; ', $reasons)] : ['action' => 'ok', 'reason' => ''];
}
