<?php
declare(strict_types=1);

/**
 * GET /camara/number-verification/v1/device-phone-number (VouchMorph P312): the number the phone is
 * on, as CAMARA Number Verification v1 and Orange's Network APIs give it. With the access token from
 * the phone's sign-in (scope number-verification:device-phone-number:read):
 *   -> {"devicePhoneNumber": "+26770000012"}
 */
require_once __DIR__ . '/../../../../../lib/camara.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    CamaraStandIn::fail(405, 'METHOD_NOT_ALLOWED', 'use GET');
}
$token = CamaraStandIn::open(CamaraStandIn::bearer(), 'access');
if ($token === null) {
    CamaraStandIn::fail(401, 'UNAUTHENTICATED', 'the access token is missing, wrong or expired');
}
if (!is_string($token['d'] ?? null) || !CamaraStandIn::covers($token, 'number-verification:device-phone-number:read')) {
    CamaraStandIn::fail(403, 'PERMISSION_DENIED', 'the access token is not from a phone sign-in with the scope number-verification:device-phone-number:read');
}
CamaraStandIn::json(200, ['devicePhoneNumber' => $token['d']]);
