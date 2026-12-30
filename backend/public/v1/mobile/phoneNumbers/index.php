<?php
declare(strict_types=1);

/**
 * GET /v1/mobile/phoneNumbers/{phoneNumber}/simswap-date (VouchMorph P312): MTN's SIM Swap
 * Verification V1, as CazaCom answers it (shape in lib/mtn.php). The number with its country code,
 * with or without "+": 26770000099. Header transactionId is required.
 *
 * The web server has no router: a path under /v1/mobile/phoneNumbers/ that is not a file comes here.
 */
require_once __DIR__ . '/../../../../lib/mtn.php';

$path = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
if (preg_match('#^/v1/mobile/phoneNumbers/([^/]{1,20})/simswap-date/?$#', $path, $m) !== 1) {
    MtnStandIn::fail(404, 'Not Found', 'Use GET /v1/mobile/phoneNumbers/{phoneNumber}/simswap-date');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    MtnStandIn::fail(405, 'Method Not Allowed', 'Use GET');
}
MtnStandIn::caller();
if (MtnStandIn::transactionId() === null) {
    MtnStandIn::fail(400, 'Bad Request', 'The transactionId header is required');
}
$asked = $m[1];
$msisdn = preg_match('/^\+?[0-9]{8,15}$/', $asked) === 1 ? CamaraStandIn::msisdn($asked) : null;
if ($msisdn === null) {
    MtnStandIn::fail(400, 'Bad Request', 'phoneNumber is the number with its country code, e.g. 26770000012');
}
if (!CamaraStandIn::known($msisdn)) {
    MtnStandIn::fail(404, 'Not Found', 'The subscriber was not found');
}
CamaraStandIn::json(200, MtnStandIn::simSwapDate($msisdn, $asked));
