<?php
declare(strict_types=1);

/**
 * API-Endpunkt: Erzeugt ein eigentümergeschütztes 15-Minuten-Vorschau-Token für Admins/Creator im EroCMS.
 */

if (!defined('SAFE_INC')) {
    die('Hacking attempt...');
}

require_once SOURCEDIR . '/includes/admin_movie_preview.inc.php';

$result = ec_admin_preview_issue_token([
    'api_key'      => $api_key ?? '',
    'domain'       => $domain ?? '',
    'shop_id'      => $p4c_shop_id ?? 0,
    'movie_id'     => $_GET['movie_id'] ?? '',
    'play_context' => $_GET['play_context'] ?? 'frontend_desktop',
    'viewer_role'  => $_GET['viewer_role'] ?? 'admin',
    'client_ip'    => $_GET['client_ip'] ?? '',
]);

foreach ($result as $k => $v) {
    $api[$k] = $v;
}
