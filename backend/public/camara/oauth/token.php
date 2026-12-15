<?php
declare(strict_types=1);

/**
 * POST /camara/oauth/token.php (VouchMorph P285): the sign-in's code for an access token
 * (OAuth 2.0 authorization code, RFC 6749 4.1.3). The client id and CazaCom's key as HTTP Basic.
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
if (($_POST['grant_type'] ?? '') !== 'authorization_code') {
    CamaraStandIn::json(400, ['error' => 'unsupported_grant_type']);
}
$code = CamaraStandIn::open(is_string($_POST['code'] ?? null) ? $_POST['code'] : null, 'code');
if ($code === null || !hash_equals((string)$code['c'], $clientId) || ($_POST['redirect_uri'] ?? null) !== $code['r']) {
    CamaraStandIn::json(400, ['error' => 'invalid_grant', 'error_description' => 'the code is wrong, used elsewhere or too old']);
}
$token = CamaraStandIn::sign(['t' => 'access', 'c' => $clientId, 'd' => $code['d'], 'scope' => 'number-verification:verify', 'exp' => time() + CamaraStandIn::TOKEN_SECONDS]);
if ($token === null) {
    CamaraStandIn::json(503, ['error' => 'temporarily_unavailable']);
}
CamaraStandIn::json(200, ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => CamaraStandIn::TOKEN_SECONDS, 'scope' => 'number-verification:verify']);
