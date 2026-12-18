<?php
class User {
    private $db;

    public function __construct($db){
        $this->db = $db;
    }

    /**
     * Authenticates a user by phone number and PIN (P251).
     *
     * The PIN is checked against its hash with password_verify. A PIN still kept
     * in plain text from before (pin_hash holding the PIN itself) is compared in
     * constant time, and on a match it is replaced by its hash at once, so plain
     * PINs disappear as their owners sign in. Never logs the PIN.
     */
    public function login($phone_number, $pin){
        $pin = (string)$pin;
        $stmt = $this->db->prepare("SELECT * FROM users WHERE phone_number = ?");
        $stmt->execute([$phone_number]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || $pin === '') {
            return false;
        }
        $stored = (string)($user['pin_hash'] ?? '');
        if ($stored === '') {
            return false;
        }
        $info = password_get_info($stored);
        if (($info['algo'] ?? null) !== null && ($info['algo'] ?? 0) !== 0) {
            return password_verify($pin, $stored) ? $user : false;
        }
        // A PIN kept in plain text: compare in constant time, then keep only its hash.
        if (!hash_equals($stored, $pin)) {
            return false;
        }
        $this->db->prepare("UPDATE users SET pin_hash = ? WHERE id = ?")->execute([password_hash($pin, PASSWORD_DEFAULT), $user['id']]);
        return $user;
    }
}
