<?php
declare(strict_types=1);

/**
 * EroCloud Admin- & Creator-Video-Vorschau ohne Kauf-/View-Tracking (`movies_admin_previews`).
 *
 * Stellt sicher, dass eingeloggte Admins/Creator ihre eigenen Filme im EroCMS still prüfen können,
 * ohne `movies_access` (Statistiken & 5-Regel-Löschroutine) zu verfälschen, und blockiert
 * unberechtigte Zugriffe über fremde Admin-Bereiche (4-Stufen-Eigentümerprüfung + Audit-Log).
 *
 * Kompatibel mit PHP 8.0.30 & PHP 8.4.28+.
 */

if (!defined('SAFE_INC')) {
    die('Hacking attempt...');
}

/**
 * Legt die Protokoll-Tabelle `movies_admin_previews` einmalig an (lesender Vorab-Check).
 */
function ec_admin_preview_ensure_schema(): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $rsTable = p4c_query("SHOW TABLES LIKE 'movies_admin_previews';", __FILE__, __LINE__);
    if ($rsTable && p4c_num_rows($rsTable) > 0) {
        $ensured = true;
        return;
    }

    p4c_query(
        "CREATE TABLE IF NOT EXISTS `movies_admin_previews` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `token` CHAR(64) NOT NULL,
            `movie_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `file_id` VARCHAR(64) NOT NULL DEFAULT '',
            `movie_merchant_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `actor_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `request_merchant_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `shop_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `domain` VARCHAR(190) NOT NULL DEFAULT '',
            `play_context` VARCHAR(32) NOT NULL DEFAULT 'frontend_desktop',
            `viewer_role` VARCHAR(20) NOT NULL DEFAULT 'admin',
            `status` VARCHAR(24) NOT NULL DEFAULT 'issued',
            `deny_reason` VARCHAR(64) NOT NULL DEFAULT '',
            `requested_by_ip` VARCHAR(45) NOT NULL DEFAULT '',
            `viewer_ip` VARCHAR(45) NOT NULL DEFAULT '',
            `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
            `range_hits` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `expires_at` DATETIME NOT NULL,
            `first_stream_at` DATETIME NULL DEFAULT NULL,
            `last_stream_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_token` (`token`),
            KEY `idx_file_created` (`file_id`, `created_at`),
            KEY `idx_merchant_created` (`movie_merchant_id`, `created_at`),
            KEY `idx_status_created` (`status`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
        __FILE__,
        __LINE__
    );

    $ensured = true;
}

/**
 * Normalisiert Domain-Strings für den Site-Abgleich (`sites.domain` vs. API-Parameter `domain`).
 */
function ec_admin_preview_normalize_domain(string $domain): string
{
    $norm = strtolower(trim($domain));
    $norm = preg_replace('#^https?://#', '', $norm) ?? $norm;
    $norm = explode('/', $norm, 2)[0];
    $norm = explode(':', $norm, 2)[0];
    $norm = preg_replace('/^www\./', '', trim($norm)) ?? trim($norm);
    return substr($norm, 0, 190);
}

/**
 * Prüft IP-Bindung (IPv4 exakt; IPv6 über /64-Präfix gegen iOS-Safari Privacy-Rotation).
 */
function ec_admin_preview_ip_matches(string $lockedIp, string $currentIp): bool
{
    $a = trim($lockedIp);
    $b = trim($currentIp);
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }

    if (strpos($a, ':') !== false && strpos($b, ':') !== false) {
        $binA = @inet_pton($a);
        $binB = @inet_pton($b);
        if (is_string($binA) && is_string($binB) && strlen($binA) === 16 && strlen($binB) === 16) {
            return substr($binA, 0, 8) === substr($binB, 0, 8);
        }
    }

    return false;
}

/**
 * Protokolliert ein ausgegebenes oder abgelehntes Admin-Preview-Token in `movies_admin_previews`.
 *
 * @param array<string, mixed> $row
 */
function ec_admin_preview_insert_log(array $row): string
{
    ec_admin_preview_ensure_schema();
    $token = trim((string)($row['token'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        $token = bin2hex(random_bytes(32));
    }

    $createdAt = trim((string)($row['created_at'] ?? date('Y-m-d H:i:s')));
    $expiresAt = trim((string)($row['expires_at'] ?? $createdAt));

    p4c_query(
        "INSERT INTO `movies_admin_previews` SET
            `token`               = '" . p4c_escape_string($token) . "',
            `movie_id`            = '" . abs((int)($row['movie_id'] ?? 0)) . "',
            `file_id`             = '" . p4c_escape_string(substr((string)($row['file_id'] ?? ''), 0, 64)) . "',
            `movie_merchant_id`   = '" . abs((int)($row['movie_merchant_id'] ?? 0)) . "',
            `actor_id`            = '" . abs((int)($row['actor_id'] ?? 0)) . "',
            `request_merchant_id` = '" . abs((int)($row['request_merchant_id'] ?? 0)) . "',
            `shop_id`             = '" . abs((int)($row['shop_id'] ?? 0)) . "',
            `domain`              = '" . p4c_escape_string(substr((string)($row['domain'] ?? ''), 0, 190)) . "',
            `play_context`        = '" . p4c_escape_string(substr((string)($row['play_context'] ?? 'frontend_desktop'), 0, 32)) . "',
            `viewer_role`         = '" . p4c_escape_string(substr((string)($row['viewer_role'] ?? 'admin'), 0, 20)) . "',
            `status`              = '" . p4c_escape_string(substr((string)($row['status'] ?? 'issued'), 0, 24)) . "',
            `deny_reason`         = '" . p4c_escape_string(substr((string)($row['deny_reason'] ?? ''), 0, 64)) . "',
            `requested_by_ip`     = '" . p4c_escape_string(substr((string)($row['requested_by_ip'] ?? ''), 0, 45)) . "',
            `viewer_ip`           = '',
            `user_agent`          = '',
            `range_hits`          = 0,
            `created_at`          = '" . p4c_escape_string($createdAt) . "',
            `expires_at`          = '" . p4c_escape_string($expiresAt) . "',
            `first_stream_at`     = NULL,
            `last_stream_at`      = NULL;",
        __FILE__,
        __LINE__
    );

    return $token;
}

/**
 * 4-Stufen-Prüfung & Ausgabe eines 15-Minuten-Vorschau-Tokens für den rechtmäßigen Film-Inhaber.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function ec_admin_preview_issue_token(array $params): array
{
    $serverIp = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (
        $serverIp === ''
        || (!in_array($serverIp, ['127.0.0.1', '::1'], true) && function_exists('check_ip_whitelist') && !check_ip_whitelist($serverIp))
    ) {
        return ['error' => 'access denid ip (' . $serverIp . ') not listet'];
    }

    $apiKey = trim((string)($params['api_key'] ?? ''));
    if ($apiKey === '') {
        return ['error' => 'api_key false'];
    }

    // Gate 2: API-Key immer frisch gegen merchants entschlüsseln (unabhängig von $_SESSION['api_key'])
    $rsMerchant = p4c_query(
        "SELECT `id`, `partner_id` FROM `merchants` WHERE AES_DECRYPT(`api_key`, '" . AES_KEY . "') = '" . p4c_escape_string($apiKey) . "' LIMIT 1;",
        __FILE__,
        __LINE__
    );
    if (!$rsMerchant || p4c_num_rows($rsMerchant) === 0) {
        return ['error' => 'api_key false'];
    }
    $merchantObj = p4c_fetch_object($rsMerchant);
    if (!$merchantObj) {
        return ['error' => 'api_key false'];
    }

    $reqMerchantId = abs((int)($merchantObj->id ?? 0));
    $reqPartnerId  = trim((string)($merchantObj->partner_id ?? ''));

    $fileId = preg_replace('/[^a-zA-Z0-9]/', '', is_scalar($params['movie_id'] ?? null) ? (string)$params['movie_id'] : '');
    if ($fileId === '') {
        return ['error' => 'no movie_id received'];
    }

    $shopId         = abs((int)($params['shop_id'] ?? 0));
    $normDomain     = ec_admin_preview_normalize_domain((string)($params['domain'] ?? ''));
    $requestedByIp  = substr(trim((string)($params['client_ip'] ?? '')), 0, 45);
    $playContextRaw = trim((string)($params['play_context'] ?? 'frontend_desktop'));
    $playContext    = in_array($playContextRaw, ['admin_modal', 'admin_editor', 'frontend_desktop', 'frontend_mobile'], true)
        ? $playContextRaw
        : 'frontend_desktop';
    $viewerRoleRaw  = trim((string)($params['viewer_role'] ?? 'admin'));
    $viewerRole     = in_array($viewerRoleRaw, ['admin', 'amateur'], true) ? $viewerRoleRaw : 'admin';

    $rsMovie = p4c_query(
        "SELECT `id`, `merchant_id`, `actor_id`, `file_id`, `filename`, `storage_location`, `resolution`, `status`
         FROM `movies`
         WHERE `file_id` = '" . p4c_escape_string($fileId) . "'
         LIMIT 1;",
        __FILE__,
        __LINE__
    );
    if (!$rsMovie || p4c_num_rows($rsMovie) === 0) {
        return ['error' => 'movie_id not exists'];
    }
    $movieObj = p4c_fetch_object($rsMovie);
    if (!$movieObj) {
        return ['error' => 'movie_id not exists'];
    }

    $movieId         = abs((int)($movieObj->id ?? 0));
    $movieMerchantId = abs((int)($movieObj->merchant_id ?? 0));
    $actorId         = abs((int)($movieObj->actor_id ?? 0));
    $nowStr          = date('Y-m-d H:i:s');

    // Gate 3: Harte Eigentümer-Prüfung (movies.merchant_id === anfragende merchant_id)
    if ($movieMerchantId <= 0 || $movieMerchantId !== $reqMerchantId) {
        ec_admin_preview_insert_log([
            'movie_id'            => $movieId,
            'file_id'             => $fileId,
            'movie_merchant_id'   => $movieMerchantId,
            'actor_id'            => $actorId,
            'request_merchant_id' => $reqMerchantId,
            'shop_id'             => $shopId,
            'domain'              => $normDomain,
            'play_context'        => $playContext,
            'viewer_role'         => $viewerRole,
            'status'              => 'denied_not_owner',
            'deny_reason'         => 'movie_merchant_mismatch',
            'requested_by_ip'     => $requestedByIp,
            'created_at'          => $nowStr,
            'expires_at'          => $nowStr,
        ]);
        return ['error' => 'not_movie_owner'];
    }

    // Gate 4: Site- & Partner-Gegenprüfung über `sites`
    if ($shopId > 0) {
        $rsSite = p4c_query(
            "SELECT `partner_id`, `domain` FROM `sites` WHERE `p4c_shop_id` = '" . $shopId . "' LIMIT 1;",
            __FILE__,
            __LINE__
        );
        if ($rsSite && p4c_num_rows($rsSite) > 0) {
            $siteObj       = p4c_fetch_object($rsSite);
            $sitePartnerId = trim((string)($siteObj->partner_id ?? ''));
            $siteDomain    = ec_admin_preview_normalize_domain((string)($siteObj->domain ?? ''));
            $partnerMismatch = ($sitePartnerId !== '' && $reqPartnerId !== '' && $sitePartnerId !== $reqPartnerId);
            $domainMismatch  = ($siteDomain !== '' && $normDomain !== '' && $siteDomain !== $normDomain);
            if ($partnerMismatch || $domainMismatch) {
                ec_admin_preview_insert_log([
                    'movie_id'            => $movieId,
                    'file_id'             => $fileId,
                    'movie_merchant_id'   => $movieMerchantId,
                    'actor_id'            => $actorId,
                    'request_merchant_id' => $reqMerchantId,
                    'shop_id'             => $shopId,
                    'domain'              => $normDomain,
                    'play_context'        => $playContext,
                    'viewer_role'         => $viewerRole,
                    'status'              => 'denied_site_mismatch',
                    'deny_reason'         => $partnerMismatch ? 'site_partner_mismatch' : 'site_domain_mismatch',
                    'requested_by_ip'     => $requestedByIp,
                    'created_at'          => $nowStr,
                    'expires_at'          => $nowStr,
                ]);
                return ['error' => 'site_mismatch'];
            }
        }
    }

    $expiresAt = date('Y-m-d H:i:s', time() + 900);
    $token = ec_admin_preview_insert_log([
        'movie_id'            => $movieId,
        'file_id'             => $fileId,
        'movie_merchant_id'   => $movieMerchantId,
        'actor_id'            => $actorId,
        'request_merchant_id' => $reqMerchantId,
        'shop_id'             => $shopId,
        'domain'              => $normDomain,
        'play_context'        => $playContext,
        'viewer_role'         => $viewerRole,
        'status'              => 'issued',
        'deny_reason'         => '',
        'requested_by_ip'     => $requestedByIp,
        'created_at'          => $nowStr,
        'expires_at'          => $expiresAt,
    ]);

    $resolution = explode('x', (string)($movieObj->resolution ?? ''));
    $baseApiUrl = rtrim((string)API_URL, '/');

    return [
        'movie_url'           => $baseApiUrl . '/Player/admin_preview/' . $fileId . '/' . $token,
        'movie_url_mobil_mp4' => $baseApiUrl . '/Player/admin_preview/' . $fileId . '/' . $token,
        'poster_url_fsk16'    => $baseApiUrl . '/PlayerPoster/FSK16/' . $fileId,
        'poster_url_fsk18'    => $baseApiUrl . '/PlayerPoster/FSK18/' . $fileId,
        'width'               => $resolution[0] ?? '',
        'height'              => $resolution[1] ?? '',
        'expires_in'          => 900,
        'admin_preview'       => 1,
    ];
}

/**
 * Validiert ein Admin-Vorschau-Stream-Token beim HTTP-(Range)-Abruf.
 *
 * @return object|null Enthält `preview_id`, `is_first_stream`, `movie` oder null bei Ablehnung.
 */
function ec_admin_preview_authorize_stream(string $fileIdRaw, string $tokenRaw, string $clientIp): ?object
{
    $fileId = preg_replace('/[^a-zA-Z0-9]/', '', trim($fileIdRaw));
    $token  = strtolower(trim($tokenRaw));
    if ($fileId === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }

    ec_admin_preview_ensure_schema();

    $rs = p4c_query(
        "SELECT * FROM `movies_admin_previews` WHERE `token` = '" . p4c_escape_string($token) . "' LIMIT 1;",
        __FILE__,
        __LINE__
    );
    if (!$rs || p4c_num_rows($rs) === 0) {
        return null;
    }
    $row = p4c_fetch_object($rs);
    if (!$row) {
        return null;
    }

    if ((string)($row->file_id ?? '') !== $fileId) {
        return null;
    }
    if (!in_array((string)($row->status ?? ''), ['issued', 'streamed'], true)) {
        return null;
    }
    if ((string)($row->expires_at ?? '') < date('Y-m-d H:i:s')) {
        return null;
    }

    $lockedIp = trim((string)($row->viewer_ip ?? ''));
    if ($lockedIp !== '' && !ec_admin_preview_ip_matches($lockedIp, $clientIp)) {
        return null;
    }

    $rsMovie = p4c_query(
        "SELECT * FROM `movies` WHERE `file_id` = '" . p4c_escape_string($fileId) . "' LIMIT 1;",
        __FILE__,
        __LINE__
    );
    if (!$rsMovie || p4c_num_rows($rsMovie) === 0) {
        return null;
    }
    $movieObj = p4c_fetch_object($rsMovie);
    if (!$movieObj) {
        return null;
    }

    return (object)[
        'preview_id'      => abs((int)$row->id),
        'is_first_stream' => empty($row->first_stream_at),
        'movie'           => $movieObj,
    ];
}

/**
 * Protokolliert den Stream-Zugriff in `movies_admin_previews` (nach session_write_close, vor DB-Close).
 */
function ec_admin_preview_record_stream_hit(int $previewId, string $clientIp, string $userAgent, string $rangeHeader, bool $isFirstStream): void
{
    if ($previewId <= 0) {
        return;
    }

    $ipEsc  = p4c_escape_string(substr(trim($clientIp), 0, 45));
    $uaEsc  = p4c_escape_string(substr(trim($userAgent), 0, 255));
    $nowEsc = p4c_escape_string(date('Y-m-d H:i:s'));
    $incHit = ($isFirstStream || $rangeHeader !== 'bytes=0-1') ? 1 : 0;

    p4c_query(
        "UPDATE `movies_admin_previews` SET
            `status`          = 'streamed',
            `viewer_ip`       = CASE WHEN `viewer_ip` = '' THEN '" . $ipEsc . "' ELSE `viewer_ip` END,
            `user_agent`      = CASE WHEN `user_agent` = '' THEN '" . $uaEsc . "' ELSE `user_agent` END,
            `first_stream_at` = COALESCE(`first_stream_at`, '" . $nowEsc . "'),
            `last_stream_at`  = '" . $nowEsc . "',
            `range_hits`      = `range_hits` + " . $incHit . "
         WHERE `id` = '" . abs($previewId) . "'
         LIMIT 1;",
        __FILE__,
        __LINE__
    );
}
