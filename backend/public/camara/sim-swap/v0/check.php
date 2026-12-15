<?php
declare(strict_types=1);

/**
 * POST /camara/sim-swap/v0/check.php (VouchMorph P285): GSMA CAMARA SIM Swap, as CazaCom answers it.
 *   {"phoneNumber": "+26770000012", "maxAge": 72} -> {"swapped": false}
 * Test numbers ending 99 had their SIM changed. CazaCom's key in X-API-Key.
 */
require_once __DIR__ . '/../../../../lib/camara.php';

$body = CamaraStandIn::body();
if (!CamaraStandIn::keyAllowed(CamaraStandIn::headerKey())) {
    CamaraStandIn::fail(401, 'UNAUTHENTICATED', 'send CazaCom\'s key in X-API-Key');
}
$msisdn = CamaraStandIn::msisdn(is_string($body['phoneNumber'] ?? null) ? $body['phoneNumber'] : null);
if ($msisdn === null || !str_starts_with((string)$body['phoneNumber'], '+')) {
    CamaraStandIn::fail(400, 'INVALID_ARGUMENT', 'phoneNumber must be E.164, e.g. +26770000012');
}
$maxAge = $body['maxAge'] ?? 240;
if (!is_int($maxAge) || $maxAge < 1 || $maxAge > 2400) {
    CamaraStandIn::fail(400, 'OUT_OF_RANGE', 'maxAge is 1 to 2400 hours');
}
CamaraStandIn::json(200, ['swapped' => CamaraStandIn::swapped($msisdn)]);
