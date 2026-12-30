<?php
declare(strict_types=1);

/**
 * GET /camara/oauth/authorize(.php) (VouchMorph P285): the phone's sign-in for CAMARA Number
 * Verification. A real network sees the SIM card over mobile data and sends the phone straight
 * back; this stand-in takes the number from login_hint (tel:+267...). Without one it answers as a
 * network does on Wi-Fi: access_denied.
 */
require_once __DIR__ . '/../../../lib/camara.php';

$q = static fn (string $k): string => is_string($_GET[$k] ?? null) ? (string)$_GET[$k] : '';
$redirect = $q('redirect_uri');
if (!CamaraStandIn::redirectAllowed($redirect)) {
    // Never send anyone to an address we do not know.
    CamaraStandIn::fail(400, 'INVALID_ARGUMENT', 'redirect_uri is not one registered for this client');
}
$back = static function (array $fields) use ($redirect): never {
    header('Cache-Control: no-store');
    header('Location: ' . $redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($fields, '', '&', PHP_QUERY_RFC3986), true, 302);
    exit;
};
$state = substr($q('state'), 0, 512);
if ($q('response_type') !== 'code' || !CamaraStandIn::clientIdAllowed($q('client_id'))) {
    $back(['error' => 'unauthorized_client', 'state' => $state]);
}
// P312: the scopes asked for that the phone may give (Number Verification's, or SIM Swap's for a 3-legged check).
$scope = CamaraStandIn::grant($q('scope'), CamaraStandIn::DEVICE_SCOPES);
if ($scope === '') {
    $back(['error' => 'invalid_scope', 'state' => $state]);
}
$phone = CamaraStandIn::msisdn($q('login_hint'));
if ($phone === null) {
    $back(['error' => 'access_denied', 'error_description' => 'the network could not see the phone (not on mobile data)', 'state' => $state]);
}
$code = CamaraStandIn::sign(['t' => 'code', 'c' => $q('client_id'), 'r' => $redirect, 'd' => CamaraStandIn::deviceNumber($phone), 's' => $scope,
    'exp' => time() + CamaraStandIn::CODE_SECONDS, 'n' => bin2hex(random_bytes(8))]);
if ($code === null) {
    $back(['error' => 'temporarily_unavailable', 'state' => $state]);
}
$back(['code' => $code, 'state' => $state]);
