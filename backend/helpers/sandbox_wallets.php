<?php
// backend/helpers/sandbox_wallets.php
//
// SANDBOX ONLY (VouchMorph P249). Opens a made-up subscriber and their mobile money wallet, for a
// VouchMorph partner sandbox dummy account, so the partner desk does not have to make them by hand.
// Used by public/api/v1/mno/sandbox_wallet.php, which exists only where SANDBOX_TEST_ACCOUNTS_KEY is
// set: this operator's sandbox copy. Production never sets it, so there the address answers 404.
//
// The wallet is the phone number, as for every CAZACOM wallet. Asking again for the same phone and
// reference gives the same wallet back and opens nothing new; a phone number that is another
// subscriber's is refused. No wallet PIN is set, so a payment from it is not asked for one (as
// verify_wallet.php already does for a wallet with no PIN). The opening balance is test money (at
// most P100,000), written as a credit.

// Included only: opened as a page of its own, it is not here.
if (PHP_SAPI !== 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

/** The settings of a request, checked; or the reason it is refused. */
function sandbox_wallet_request(array $in): array
{
    $text = static fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string)$in[$k]) : '';
    $reference = strtolower($text('reference'));
    $name = preg_replace('/\s+/u', ' ', $text('name'));
    $phone = preg_replace('/[\s-]/', '', $text('phone'));
    $balance = $text('opening_balance') === '' ? '0.00' : $text('opening_balance');

    if (strlen($reference) > 255 || filter_var($reference, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'message' => 'reference is the dummy account\'s e-mail address'];
    }
    if (mb_strlen($name) < 2 || mb_strlen($name) > 255 || preg_match('/[<>\x00-\x1F]/', $name) === 1) {
        return ['ok' => false, 'message' => 'name is 2 to 255 characters, with no < or >'];
    }
    if (preg_match('/^\+?[0-9]{7,15}$/', $phone) !== 1) {
        return ['ok' => false, 'message' => 'phone is 7 to 15 digits, with an optional +'];
    }
    if (preg_match('/^[0-9]{1,6}(\.[0-9]{1,2})?$/', $balance) !== 1 || (float)$balance > 100000) {
        return ['ok' => false, 'message' => 'opening_balance is test money from 0 to 100000.00'];
    }
    return ['ok' => true, 'reference' => $reference, 'name' => $name, 'phone' => $phone, 'balance' => number_format((float)$balance, 2, '.', '')];
}

/**
 * Opens (or finds) the subscriber and their wallet.
 *
 * @return array{status: int, body: array}
 */
function sandbox_open_wallet(PDO $db, array $request): array
{
    // A copy of the database loaded from a dump can have its id sequences behind its rows: an insert
    // then meets an id already taken. Each try moves the sequence on, so a few tries get past it.
    for ($try = 1; ; $try++) {
        $answer = sandbox_open_wallet_once($db, $request);
        if (empty($answer['again']) || $try >= 5) {
            unset($answer['again']);
            return $answer;
        }
    }
}

/** @return array{status: int, body: array, again?: bool} */
function sandbox_open_wallet_once(PDO $db, array $request): array
{
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT id, name, email FROM users WHERE phone_number = :phone FOR UPDATE');
        $find->execute(['phone' => $request['phone']]);
        $user = $find->fetch(PDO::FETCH_ASSOC);
        $created = false;

        if ($user !== false && strtolower((string)($user['email'] ?? '')) !== $request['reference']) {
            $db->rollBack();
            return ['status' => 409, 'body' => ['success' => false, 'error' => 'phone_taken', 'message' => 'Another subscriber has this phone number.']];
        }
        if ($user === false) {
            // The columns differ between copies of this database (pin or pin_hash), so the ones a new
            // subscriber needs are read from the table itself. Nobody signs in as a test subscriber:
            // the password is random and never kept anywhere.
            $columns = sandbox_wallet_columns($db);
            $values = ['name' => $request['name'], 'phone_number' => $request['phone'], 'email' => $request['reference'],
                'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT)];
            if (isset($columns['pin']) && !$columns['pin']) {
                $values['pin'] = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            }
            if (isset($columns['pin_hash']) && !$columns['pin_hash']) {
                $values['pin_hash'] = password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT);
            }
            $names = array_keys($values);
            $add = $db->prepare('INSERT INTO users (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ') RETURNING id');
            $add->execute($values);
            $user = ['id' => (int)$add->fetchColumn(), 'name' => $request['name']];
            $created = true;
        }

        $acc = $db->prepare('SELECT balance FROM mobile_money_accounts WHERE user_id = :id');
        $acc->execute(['id' => $user['id']]);
        $balance = $acc->fetchColumn();
        if ($balance === false) {
            $db->prepare('INSERT INTO mobile_money_accounts (user_id, balance) VALUES (:id, :b)')->execute(['id' => $user['id'], 'b' => $request['balance']]);
            if ((float)$request['balance'] > 0) {
                $db->prepare("INSERT INTO mobile_money_transactions (user_id, type, amount, reference, recipient_phone, status, completed_at)
                              VALUES (:id, 'credit', :b, :ref, :phone, 'completed', NOW())")
                    ->execute(['id' => $user['id'], 'b' => $request['balance'], 'ref' => 'SBX-OPEN-' . $request['phone'], 'phone' => $request['phone']]);
            }
            $balance = $request['balance'];
            $created = true;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($e instanceof PDOException && $e->getCode() === '23505' && str_contains($e->getMessage(), '_pkey')) {
            return ['status' => 500, 'body' => [], 'again' => true];
        }
        error_log('[sandbox wallet] ' . get_class($e) . ': ' . $e->getMessage());
        return ['status' => 500, 'body' => ['success' => false, 'error' => 'internal_error', 'message' => 'The wallet could not be opened. Nothing was kept.']];
    }

    return ['status' => $created ? 201 : 200, 'body' => [
        'success' => true,
        'created' => $created,
        'institution' => 'CAZACOM',
        'asset_type' => 'WALLET',
        'identifier' => $request['phone'],
        'identifier_type' => 'phone',
        'account_name' => (string)$user['name'],
        'currency' => 'BWP',
        'balance' => number_format((float)$balance, 2, '.', ''),
    ]];
}

/** @return array<string, bool> users column => whether it may be left empty (nullable or with a default) */
function sandbox_wallet_columns(PDO $db): array
{
    $q = $db->query("SELECT column_name, is_nullable, column_default FROM information_schema.columns
                     WHERE table_schema = current_schema() AND table_name = 'users'");
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $out[(string)$c['column_name']] = $c['is_nullable'] === 'YES' || $c['column_default'] !== null;
    }
    return $out;
}
