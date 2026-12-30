<?php
declare(strict_types=1);

/**
 * POST /camara/number-verification/v1/verify (VouchMorph P312): GSMA CAMARA Number Verification v1,
 * as Orange's Network APIs answer it. With the access token from the phone's sign-in (scope
 * number-verification:verify), one of:
 *   {"phoneNumber": "+26770000012"}                  -> {"devicePhoneNumberVerified": true}
 *   {"hashedPhoneNumber": "<SHA-256 hex of +267...>"} -> {"devicePhoneNumberVerified": true}
 * A back-end (2-legged) token cannot see a phone: 403.
 */
require_once __DIR__ . '/../../../../../lib/camara.php';

CamaraStandIn::post();
$token = CamaraStandIn::open(CamaraStandIn::bearer(), 'access');
if ($token === null) {
    CamaraStandIn::fail(401, 'UNAUTHENTICATED', 'the access token is missing, wrong or expired');
}
if (!is_string($token['d'] ?? null) || !CamaraStandIn::covers($token, 'number-verification:verify')) {
    CamaraStandIn::fail(403, 'PERMISSION_DENIED', 'the access token is not from a phone sign-in with the scope number-verification:verify');
}
$body = CamaraStandIn::body();
$plain = array_key_exists('phoneNumber', $body);
$hashed = array_key_exists('hashedPhoneNumber', $body);
if ($plain === $hashed) {
    CamaraStandIn::fail(400, 'INVALID_ARGUMENT', 'send one of phoneNumber or hashedPhoneNumber');
}
if ($plain) {
    CamaraStandIn::json(200, ['devicePhoneNumberVerified' => hash_equals($token['d'], CamaraStandIn::phoneOf($body))]);
}
$hash = is_string($body['hashedPhoneNumber']) ? strtolower($body['hashedPhoneNumber']) : '';
if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
    CamaraStandIn::fail(400, 'INVALID_ARGUMENT', 'hashedPhoneNumber is the SHA-256 hex of the E.164 number, e.g. of +26770000012');
}
CamaraStandIn::json(200, ['devicePhoneNumberVerified' => hash_equals(hash('sha256', $token['d']), $hash)]);
