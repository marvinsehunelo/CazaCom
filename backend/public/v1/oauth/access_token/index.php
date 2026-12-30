<?php
declare(strict_types=1);

/**
 * POST /v1/oauth/access_token?grant_type=client_credentials (VouchMorph P312): a token as MTN's
 * OAuth V1 (Apigee) gives one. client_id and client_secret (CazaCom's key) in the form, as MTN asks,
 * or as HTTP Basic.
 */
require_once __DIR__ . '/../../../../lib/mtn.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    CamaraStandIn::json(405, ['ErrorCode' => 'invalid_request', 'Error' => 'Use POST']);
}
$grant = (string)($_GET['grant_type'] ?? $_POST['grant_type'] ?? '');
if ($grant !== 'client_credentials') {
    CamaraStandIn::json(400, ['ErrorCode' => 'invalid_request', 'Error' => 'Unsupported grant type : ' . substr($grant, 0, 40)]);
}
[$clientId, $secret] = CamaraStandIn::client();
if ($clientId === '') {
    CamaraStandIn::json(401, ['ErrorCode' => 'invalid_client', 'Error' => 'Client identifier is required']);
}
if (!CamaraStandIn::clientIdAllowed($clientId) || !CamaraStandIn::keyAllowed($secret)) {
    CamaraStandIn::json(401, ['ErrorCode' => 'invalid_client', 'Error' => 'ClientId is Invalid']);
}
$token = CamaraStandIn::sign(['t' => 'mtn', 'c' => $clientId, 'exp' => time() + MtnStandIn::TOKEN_SECONDS, 'n' => bin2hex(random_bytes(8))]);
if ($token === null) {
    CamaraStandIn::json(503, ['ErrorCode' => 'temporarily_unavailable', 'Error' => 'Try again later']);
}
CamaraStandIn::json(200, [
    'refresh_token_expires_in' => '0',
    'api_product_list' => '[SIM Swap Verification V1]',
    'api_product_list_json' => ['SIM Swap Verification V1'],
    'organization_name' => 'cazacom',
    'token_type' => 'BearerToken',
    'issued_at' => (string)(int)(microtime(true) * 1000),
    'client_id' => $clientId,
    'access_token' => $token,
    'application_name' => $clientId,
    'scope' => '',
    'expires_in' => (string)MtnStandIn::TOKEN_SECONDS,
    'refresh_count' => '0',
    'status' => 'approved',
]);
