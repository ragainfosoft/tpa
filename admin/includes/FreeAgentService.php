<?php
// =====================================================
// TPA IMS — FreeAgent Bank Feed Service
// https://dev.freeagent.com
//
// Parents pay by direct bank transfer. FreeAgent reads the real bank
// feed, so this service pulls bank_transactions via OAuth2 instead of
// relying on parents self-reporting a BACS payment.
// =====================================================

require_once __DIR__ . '/functions.php';

class FreeAgentService {

    // FreeAgent rejects requests with no User-Agent header (HTTP 400:
    // "User agent http header not set") — identify the app per their convention.
    private const USER_AGENT = 'Talent Pool Academy IMS (enquiry@talentpoolacademy.com)';

    /** @return string e.g. https://api.freeagent.com/v2 or the sandbox host */
    private static function apiBase(): string {
        return getSetting('freeagent_environment') === 'sandbox'
            ? 'https://api.sandbox.freeagent.com/v2'
            : 'https://api.freeagent.com/v2';
    }

    public static function isConnected(): bool {
        return getSetting('freeagent_access_token') !== '' && getSetting('freeagent_refresh_token') !== '';
    }

    public static function isConfigured(): bool {
        return getSetting('freeagent_client_id') !== '' && getSetting('freeagent_client_secret') !== '';
    }

    /**
     * Step 1 of OAuth: send the admin's browser here to approve the app.
     */
    public static function getAuthorizeUrl(string $redirectUri, string $state): string {
        $params = [
            'client_id'     => getSetting('freeagent_client_id'),
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'state'         => $state,
        ];
        return self::apiBase() . '/approve_app?' . http_build_query($params);
    }

    /**
     * Step 2: exchange the ?code=... FreeAgent redirected back with for tokens.
     */
    public static function exchangeCode(string $code, string $redirectUri): bool {
        $resp = self::tokenRequest([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $redirectUri,
        ]);
        if (!$resp || empty($resp['access_token'])) return false;
        self::persistTokens($resp);
        return true;
    }

    private static function refreshAccessToken(): bool {
        $refreshToken = getSetting('freeagent_refresh_token');
        if ($refreshToken === '') return false;

        $resp = self::tokenRequest([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
        if (!$resp || empty($resp['access_token'])) return false;
        self::persistTokens($resp);
        return true;
    }

    private static function tokenRequest(array $params): ?array {
        $ch = curl_init(self::apiBase() . '/token_endpoint');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_USERPWD        => getSetting('freeagent_client_id') . ':' . getSetting('freeagent_client_secret'),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_USERAGENT      => self::USER_AGENT,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $code >= 300) {
            error_log("FreeAgent token request failed (HTTP $code): " . ($raw ?: curl_error($ch)));
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    private static function persistTokens(array $tok): void {
        $db = getDB();
        // INSERT..ON DUPLICATE rather than a plain UPDATE: if migrations/005 hasn't
        // been run yet on this database, these setting rows don't exist and an
        // UPDATE would silently affect 0 rows — tokens would look "saved" but
        // vanish on the next page load. This way the row is created either way.
        $stmt = $db->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?)
                              ON DUPLICATE KEY UPDATE value = VALUES(value)');
        $stmt->execute(['freeagent_access_token', $tok['access_token']]);
        if (!empty($tok['refresh_token'])) {
            $stmt->execute(['freeagent_refresh_token', $tok['refresh_token']]);
        }
        $expiresAt = time() + (int)($tok['expires_in'] ?? 3600) - 60; // 60s safety margin
        $stmt->execute(['freeagent_token_expires_at', $expiresAt]);
    }

    /**
     * Returns a valid bearer token, refreshing first if it's expired or about to be.
     */
    private static function getAccessToken(): ?string {
        $expiresAt = (int) getSetting('freeagent_token_expires_at');
        if ($expiresAt > 0 && time() >= $expiresAt) {
            if (!self::refreshAccessToken()) return null;
        }
        $token = getSetting('freeagent_access_token');
        return $token !== '' ? $token : null;
    }

    /**
     * Generic authenticated GET against the FreeAgent API.
     * Retries once after a forced refresh if the first call comes back 401.
     * Returns ['ok'=>bool, 'http_code'=>int, 'data'=>array|null, 'error'=>string|null]
     * so callers can tell "API call failed" apart from "API call succeeded, zero results".
     */
    private static function getRaw(string $path, array $query = [], bool $isRetry = false): array {
        $token = self::getAccessToken();
        if (!$token) return ['ok' => false, 'http_code' => 0, 'data' => null, 'error' => 'Not connected — no valid access token.'];

        $url = (strpos($path, 'http') === 0 ? $path : self::apiBase() . $path);
        if ($query) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Accept: application/json',
            ],
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_TIMEOUT   => 20,
        ]);
        $raw      = curl_exec($ch);
        $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($code === 401 && !$isRetry && self::refreshAccessToken()) {
            return self::getRaw($path, $query, true);
        }
        if ($raw === false) {
            return ['ok' => false, 'http_code' => $code, 'data' => null, 'error' => 'cURL: ' . $curlErr];
        }
        $data = json_decode($raw, true);
        if ($code >= 300 || !is_array($data)) {
            $msg = is_array($data) ? ($data['error'] ?? $data['message'] ?? json_encode($data)) : substr($raw, 0, 300);
            error_log("FreeAgent API error (HTTP $code) on $path: " . $raw);
            return ['ok' => false, 'http_code' => $code, 'data' => null, 'error' => "HTTP $code: $msg"];
        }
        return ['ok' => true, 'http_code' => $code, 'data' => $data, 'error' => null];
    }

    /** Thin wrapper over getRaw() for callers that only need the payload (or null on failure). */
    private static function get(string $path, array $query = []): ?array {
        $resp = self::getRaw($path, $query);
        return $resp['ok'] ? $resp['data'] : null;
    }

    /** @return array[] each with url, name, bank_name, current_balance, ... */
    public static function listBankAccounts(): array {
        $data = self::get('/bank_accounts');
        return $data['bank_accounts'] ?? [];
    }

    /**
     * Same call as listBankAccounts() but with full diagnostics, for the
     * Settings screen's "List bank accounts" button — so a real API error
     * (wrong scope, expired token, sandbox/production mismatch, ...) is
     * visible instead of looking identical to "this company has none".
     * @return array{ok:bool, accounts:array, error:?string}
     */
    public static function testListBankAccounts(): array {
        $resp = self::getRaw('/bank_accounts');
        return [
            'ok'       => $resp['ok'],
            'accounts' => $resp['data']['bank_accounts'] ?? [],
            'error'    => $resp['error'],
        ];
    }

    /**
     * @param string      $bankAccountUrl full https://api.freeagent.com/v2/bank_accounts/:id URL
     * @param string|null $updatedSince   ISO 8601 — only transactions touched since this
     * @param string|null $fromDate       YYYY-MM-DD — used instead of $updatedSince on first sync
     * @return array[] raw FreeAgent bank_transaction rows
     */
    public static function listBankTransactions(string $bankAccountUrl, ?string $updatedSince = null, ?string $fromDate = null): array {
        $query = ['bank_account' => $bankAccountUrl, 'view' => 'all'];
        if ($updatedSince) $query['updated_since'] = $updatedSince;
        elseif ($fromDate)  $query['from_date']     = $fromDate;

        $all  = [];
        $page = 1;
        // FreeAgent's pagination isn't documented for this endpoint; page defensively
        // and stop once a page comes back short of a full page or empty.
        $perPage = 100;
        while ($page <= 50) {
            $data = self::get('/bank_transactions', $query + ['page' => $page, 'per_page' => $perPage]);
            $batch = $data['bank_transactions'] ?? [];
            if (!$batch) break;
            $all = array_merge($all, $batch);
            if (count($batch) < $perPage) break;
            $page++;
        }
        return $all;
    }
}
