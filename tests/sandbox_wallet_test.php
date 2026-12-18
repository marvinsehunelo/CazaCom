<?php
// tests/sandbox_wallet_test.php
//
// The sandbox-only "open a test wallet" call (VouchMorph P249): backend/helpers/sandbox_wallets.php
// and backend/public/api/v1/mno/sandbox_wallet.php. Command line only:
//     php tests/sandbox_wallet_test.php                         the request checks, no database
//     SANDBOX_TEST_DB_URL=postgresql://u:p@host/db php tests/sandbox_wallet_test.php
//                                                               also against a throwaway Postgres database,
//                                                               with both shapes of the users table
// Every subscriber below is made up.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../backend/helpers/sandbox_wallets.php';

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $name);
}

$good = ['reference' => 'Acme-Bank.Sender@example.com', 'name' => 'Acme Bank Sender Test', 'phone' => '+267 74 100 001', 'opening_balance' => '1000'];
$r = sandbox_wallet_request($good);
check('a good request is taken', $r['ok'] === true);
check('the phone is the wallet, spaces dropped', ($r['phone'] ?? '') === '+26774100001');
check('the balance is written with 2 decimals', ($r['balance'] ?? '') === '1000.00');
foreach ([
    'a reference that is no e-mail' => ['reference' => 'acme'],
    'a name with >' => ['name' => 'x>y'],
    'a phone with letters' => ['phone' => '+267abc'],
    'more than P100,000' => ['opening_balance' => '100000.01'],
    'a negative balance' => ['opening_balance' => '-1'],
] as $what => $bad) {
    check($what . ' is refused', sandbox_wallet_request($bad + $good)['ok'] === false);
}

$url = getenv('SANDBOX_TEST_DB_URL');
if (!$url) {
    echo "(set SANDBOX_TEST_DB_URL to a throwaway Postgres database to check the database part)\n";
    exit($failed === 0 ? 0 : 1);
}

$p = parse_url($url);
$db = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $p['host'] ?? 'localhost', $p['port'] ?? 5432, ltrim($p['path'] ?? '', '/')),
    urldecode($p['user'] ?? ''), urldecode($p['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$schema = 'sandbox_wallet_test';

// database/scema.sql has a 4-character pin on users; the live copy has pin_hash and the lock-out columns.
$shapes = [
    'pin' => 'pin CHAR(4) NOT NULL',
    'pin_hash' => 'pin_hash VARCHAR(255), pin_failed_attempts INT DEFAULT 0, pin_locked_until TIMESTAMP',
];
try {
    foreach ($shapes as $shape => $pinColumns) {
        $db->exec("DROP SCHEMA IF EXISTS {$schema} CASCADE; CREATE SCHEMA {$schema}; SET search_path TO {$schema}");
        $db->exec("CREATE TABLE users (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL, phone_number VARCHAR(255) NOT NULL UNIQUE, email VARCHAR(255),
            password_hash VARCHAR(255) NOT NULL, {$pinColumns}, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $db->exec('CREATE TABLE mobile_money_accounts (id SERIAL PRIMARY KEY, user_id INTEGER NOT NULL UNIQUE, balance NUMERIC(20,2) DEFAULT 0.00,
            credit_balance NUMERIC(20,2) DEFAULT 0.00, last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
        $db->exec("CREATE TABLE mobile_money_transactions (id SERIAL PRIMARY KEY, user_id INTEGER, type VARCHAR(20), amount NUMERIC(20,2), fee NUMERIC(20,2),
            reference VARCHAR(100), recipient_phone VARCHAR(30), network VARCHAR(30), status VARCHAR(20), wallet_type VARCHAR(30),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, completed_at TIMESTAMP)");
        // A copy loaded from a dump: a row with an id its sequence has not reached yet.
        $db->exec("INSERT INTO users (id, name, phone_number, email, password_hash" . ($shape === 'pin' ? ', pin' : '') . ") VALUES
            (1, 'Alice', '+26770000000', 'alice@example.com', 'x'" . ($shape === 'pin' ? ", '1234'" : '') . ')');

        $first = sandbox_open_wallet($db, sandbox_wallet_request($good));
        check("[{$shape}] a new wallet is opened: 201, past an id its sequence had not reached", $first['status'] === 201 && $first['body']['created'] === true);
        check("[{$shape}] the wallet is the phone number", $first['body']['identifier'] === '+26774100001' && $first['body']['identifier_type'] === 'phone');
        check("[{$shape}] P1,000.00 in it, written as a credit", (float)$db->query("SELECT balance FROM mobile_money_accounts m JOIN users u ON u.id = m.user_id WHERE u.phone_number = '+26774100001'")->fetchColumn() === 1000.0
            && (int)$db->query("SELECT COUNT(*) FROM mobile_money_transactions WHERE type = 'credit' AND amount = 1000 AND status = 'completed'")->fetchColumn() === 1);
        if ($shape === 'pin_hash') {
            check('[pin_hash] no wallet PIN is set, so a payment is not asked for one', $db->query("SELECT pin_hash FROM users WHERE phone_number = '+26774100001'")->fetchColumn() === null);
        }

        $again = sandbox_open_wallet($db, sandbox_wallet_request($good));
        check("[{$shape}] asking again gives the same wallet: 200, nothing new", $again['status'] === 200 && $again['body']['created'] === false
            && (int)$db->query('SELECT COUNT(*) FROM mobile_money_accounts')->fetchColumn() === 1);

        $taken = sandbox_open_wallet($db, sandbox_wallet_request(['phone' => '+26770000000'] + $good));
        check("[{$shape}] another subscriber's phone is refused: 409", $taken['status'] === 409 && $taken['body']['error'] === 'phone_taken');
    }
} finally {
    $db->exec("DROP SCHEMA IF EXISTS {$schema} CASCADE");
}

exit($failed === 0 ? 0 : 1);
