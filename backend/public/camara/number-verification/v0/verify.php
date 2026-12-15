<?php
declare(strict_types=1);

/**
 * POST /camara/number-verification/v0/verify.php (VouchMorph P285): GSMA CAMARA Number
 * Verification, as CazaCom answers it. With the access token from the sign-in:
 *   {"phoneNumber": "+26770000012"} -> {"devicePhoneNumberVerified": true}
 */
require_once __DIR__ . '/../../../../lib/camara.php';

$body = CamaraStandIn::body();
$token = CamaraStandIn::open(CamaraStandIn::bearer(), 'access');
if ($token === null) {
    CamaraStandIn::fail(401, 'UNAUTHENTICATED', 'the access token is missing, wrong or expired');
}
$msisdn = CamaraStandIn::msisdn(is_string($body['phoneNumber'] ?? null) ? $body['phoneNumber'] : null);
if ($msisdn === null || !str_starts_with((string)$body['phoneNumber'], '+')) {
    CamaraStandIn::fail(400, 'INVALID_ARGUMENT', 'phoneNumber must be E.164, e.g. +26770000012');
}
CamaraStandIn::json(200, ['devicePhoneNumberVerified' => hash_equals((string)$token['d'], $msisdn)]);
