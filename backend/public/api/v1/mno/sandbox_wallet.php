<?php
// POST /api/v1/mno/sandbox_wallet.php
//
// SANDBOX ONLY (VouchMorph P249): opens a made-up subscriber and their mobile money wallet for a
// VouchMorph partner sandbox dummy account (backend/helpers/sandbox_wallets.php).
//
// It exists only where SANDBOX_TEST_ACCOUNTS_KEY is set (32 characters or more): this operator's
// sandbox copy. Anywhere else it answers 404, as if it were not here. The caller sends the same value
// as X-Sandbox-Key; VouchMorph's sandbox keeps it as CAZACOM_TEST_ACCOUNTS_KEY. None of the API keys
// that move money opens a wallet here.
//
//   {"reference": "<dummy account e-mail>", "name": "...", "phone": "+267...", "opening_balance": "1000.00"}
//   201 opened, 200 already there (the same wallet), 400 bad request, 401 wrong key, 409 phone taken

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$key = getenv('SANDBOX_TEST_ACCOUNTS_KEY');
if (!is_string($key) || strlen($key) < 32) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Not found']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'message' => 'POST only']);
    exit;
}
$given = $_SERVER['HTTP_X_SANDBOX_KEY'] ?? '';
if (!is_string($given) || !hash_equals($key, $given)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'unauthorized', 'message' => 'Send the sandbox key as X-Sandbox-Key.']);
    exit;
}

require_once __DIR__ . '/../../../../helpers/sandbox_wallets.php';

$input = json_decode((string)file_get_contents('php://input'), true);
$request = sandbox_wallet_request(is_array($input) ? $input : []);
if (!$request['ok']) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'bad_request', 'message' => $request['message']]);
    exit;
}

require_once __DIR__ . '/../../../../config/db.php';
$db = (new Database())->getConnection();
if (!$db) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'The database cannot be reached. Try again.']);
    exit;
}

$answer = sandbox_open_wallet($db, $request);
http_response_code($answer['status']);
echo json_encode($answer['body']);
