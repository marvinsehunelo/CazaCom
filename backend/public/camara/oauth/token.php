<?php
declare(strict_types=1);

/**
 * POST /camara/oauth/token(.php): CazaCom's OAuth 2.0 token endpoint, as CAMARA networks run it
 * (Orange's is OpenID Connect's /token). The client id and CazaCom's key as HTTP Basic.
 *
 *   grant_type=authorization_code  (P285) the phone's sign-in code (RFC 6749 4.1.3), for Number
 *                                  Verification: the token names the phone's own number.
 *   grant_type=client_credentials  (P312) a back-end token (2-legged, RFC 6749 4.4) for SIM Swap,
 *                                  with scope "sim-swap:check" and/or "sim-swap:retrieve-date".
 *
 * -> {"access_token", "token_type": "Bearer", "expires_in", "scope"}
 */
require_once __DIR__ . '/../../../lib/camara.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    CamaraStandIn::json(405, ['error' => 'invalid_request', 'error_description' => 'use POST']);
}
[$clientId, $secret] = CamaraStandIn::client();
if (!CamaraStandIn::clientIdAllowed($clientId) || !CamaraStandIn::keyAllowed($secret)) {
    header('WWW-Authenticate: Basic realm="cazacom"');
    CamaraStandIn::json(401, ['error' => 'invalid_client']);
}
$grant = (string)($_POST['grant_type'] ?? '');
if ($grant === 'client_credentials') {
    $scope = CamaraStandIn::grant(is_string($_POST['scope'] ?? null) ? $_POST['scope'] : '', CamaraStandIn::CLIENT_SCOPES);
    if ($scope === '') {
        CamaraStandIn::json(400, ['error' => 'invalid_scope', 'error_description' => 'ask for sim-swap:check and/or sim-swap:retrieve-date']);
    }
    $token = CamaraStandIn::sign(['t' => 'access', 'c' => $clientId, 'scope' => $scope, 'exp' => time() + CamaraStandIn::CLIENT_TOKEN_SECONDS,
        'n' => bin2hex(random_bytes(8))]);
    if ($token === null) {
        CamaraStandIn::json(503, ['error' => 'temporarily_unavailable']);
    }
    CamaraStandIn::json(200, ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => CamaraStandIn::CLIENT_TOKEN_SECONDS, 'scope' => $scope]);
}
if ($grant !== 'authorization_code') {
    CamaraStandIn::json(400, ['error' => 'unsupported_grant_type']);
}
$code = CamaraStandIn::open(is_string($_POST['code'] ?? null) ? $_POST['code'] : null, 'code');
if ($code === null || !hash_equals((string)$code['c'], $clientId) || ($_POST['redirect_uri'] ?? null) !== $code['r']) {
    CamaraStandIn::json(400, ['error' => 'invalid_grant', 'error_description' => 'the code is wrong, used elsewhere or too old']);
}
// P312: the scope the phone signed in for (codes from before carry none: Number Verification's).
$scope = is_string($code['s'] ?? null) && $code['s'] !== '' ? $code['s'] : 'number-verification:verify';
$token = CamaraStandIn::sign(['t' => 'access', 'c' => $clientId, 'd' => $code['d'], 'scope' => $scope, 'exp' => time() + CamaraStandIn::TOKEN_SECONDS]);
if ($token === null) {
    CamaraStandIn::json(503, ['error' => 'temporarily_unavailable']);
}
CamaraStandIn::json(200, ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => CamaraStandIn::TOKEN_SECONDS, 'scope' => $scope]);
