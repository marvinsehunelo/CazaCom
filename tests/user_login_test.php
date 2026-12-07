<?php
// tests/user_login_test.php
//
// A subscriber's sign-in PIN (P251): backend/models/User.php checks it against its hash, and a
// PIN still kept in plain text is replaced by its hash on the first right sign-in. Command line
// only, no database needed (SQLite in memory):
//     php tests/user_login_test.php
// Every subscriber below is made up.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../backend/models/User.php';

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, phone_number TEXT, pin_hash TEXT)');
$db->prepare('INSERT INTO users VALUES (1, ?, ?), (2, ?, ?)')->execute(['26772000901', password_hash('1234', PASSWORD_DEFAULT), '26772000902', '5678']);
$user = new User($db);

$failed = 0;
$check = static function (bool $ok, string $what) use (&$failed): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
};
$check($user->login('26772000901', '1234') !== false, 'a hashed PIN is accepted');
$check($user->login('26772000901', '0000') === false, 'a wrong PIN is refused');
$check($user->login('26772000902', '0000') === false, 'a plain-text PIN: a wrong one is refused');
$check($user->login('26772000902', '5678') !== false, 'a plain-text PIN: the right one is accepted');
$stored = (string)$db->query('SELECT pin_hash FROM users WHERE id = 2')->fetchColumn();
$check($stored !== '5678' && password_verify('5678', $stored), 'and it is replaced by its hash');
$check($user->login('26772000902', $stored) === false, 'the hash itself is not a PIN');
$check($user->login('26772000902', '5678') !== false, 'the PIN still works after');
$check($user->login('26700000000', '5678') === false, 'an unknown number is refused');
$check($user->login('26772000901', '') === false, 'an empty PIN is refused');

echo $failed === 0 ? "PASS\n" : "{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
