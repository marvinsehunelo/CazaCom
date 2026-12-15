<?php
declare(strict_types=1);

/**
 * CazaCom's GSMA CAMARA phone number checks, as a stand-in network answers them (VouchMorph P285).
 *
 *   POST /camara/sim-swap/v0/check.php               {phoneNumber, maxAge} -> {swapped}
 *   GET  /camara/oauth/authorize.php                 the phone's sign-in -> back to redirect_uri with a code
 *   POST /camara/oauth/token.php                     the code -> an access token
 *   POST /camara/number-verification/v0/verify.php   {phoneNumber} -> {devicePhoneNumberVerified}
 *
 * A real network sees which SIM card asks over mobile data. This stand-in cannot, so it takes the
 * phone's number from login_hint (tel:+267...). Its test numbers:
 *
 *   ending 99   the SIM card changed in the last days (sim swap answers true)
 *   ending 00   the phone is on another number (verify answers false)
 *   no login_hint: the network cannot see the phone (as on Wi-Fi): the sign-in answers access_denied
 *
 * Codes and tokens are signed (HMAC-SHA256 under CAZACOM_CAMARA_SECRET, else CAZACOM_API_KEY) and
 * short-lived, so nothing is kept. A caller signs in with CazaCom's key (CAZACOM_API_KEY, or one the
 * key vault accepts): in the X-API-Key header, or as the client secret over HTTP Basic.
 */
final class CamaraStandIn
{
    public const CODE_SECONDS = 120;
    public const TOKEN_SECONDS = 300;
    public const CLIENT_ID = 'vouchmorph';
    /** Where the phone may be sent back: VouchMorph's own sites. More with CAZACOM_NV_REDIRECT_HOSTS (comma separated). */
    public const REDIRECT_HOSTS = ['vouchmorphdeveloper.com', 'www.vouchmorphdeveloper.com', 'vouchmorphn-sandbox.up.railway.app'];

    /** +267XXXXXXXX from "+267 71 234 567", "tel:+26771234567", "71234567"; null when it is not one. */
    public static function msisdn(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string)preg_replace('/^tel:/i', '', trim((string)$value))) ?? '';
        if (strlen($digits) === 8) {
            $digits = '267' . $digits;
        }
        return preg_match('/^267[0-9]{8}$/', $digits) === 1 ? '+' . $digits : null;
    }

    public static function swapped(string $msisdn): bool
    {
        return str_ends_with($msisdn, '99');
    }

    /** The number the phone is really on: its own, or another one for the test numbers ending 00. */
    public static function deviceNumber(string $msisdn): string
    {
        return str_ends_with($msisdn, '00') ? substr($msisdn, 0, -2) . '01' : $msisdn;
    }

    public static function redirectAllowed(string $uri): bool
    {
        $parts = parse_url($uri);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['fragment'])) {
            return false;
        }
        $extra = array_filter(array_map('trim', explode(',', (string)getenv('CAZACOM_NV_REDIRECT_HOSTS'))));
        return in_array(strtolower($parts['host']), array_map('strtolower', [...self::REDIRECT_HOSTS, ...$extra]), true);
    }

    public static function clientIdAllowed(string $clientId): bool
    {
        $own = trim((string)getenv('CAZACOM_NV_CLIENT_ID'));
        return hash_equals(self::CLIENT_ID, $clientId) || ($own !== '' && hash_equals($own, $clientId));
    }

    /** Whether $key is CazaCom's key for VouchMorph. */
    public static function keyAllowed(?string $key): bool
    {
        if (!is_string($key) || $key === '') {
            return false;
        }
        foreach (['CAZACOM_API_KEY', 'VOUCHMORPH_API_KEY'] as $name) {
            $expected = (string)getenv($name);
            if ($expected !== '' && hash_equals($expected, $key)) {
                return true;
            }
        }
        try {
            require_once __DIR__ . '/../security/ApiAuthenticator.php';
            return (new \Security\ApiAuthenticator())->authenticate('VOUCHMORPH', $key) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The X-API-Key header, else a Bearer that is not one of our tokens. */
    public static function headerKey(): ?string
    {
        $key = $_SERVER['HTTP_X_API_KEY'] ?? null;
        return is_string($key) && $key !== '' ? $key : null;
    }

    /** The client id and secret from HTTP Basic, else from the form. @return array{0: string, 1: string} */
    public static function client(): array
    {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (stripos($auth, 'Basic ') === 0) {
            $pair = base64_decode(substr($auth, 6), true);
            if (is_string($pair) && str_contains($pair, ':')) {
                [$id, $secret] = explode(':', $pair, 2);
                return [rawurldecode($id), rawurldecode($secret)];
            }
        }
        return [(string)($_POST['client_id'] ?? ''), (string)($_POST['client_secret'] ?? '')];
    }

    public static function bearer(): ?string
    {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        return stripos($auth, 'Bearer ') === 0 ? trim(substr($auth, 7)) : null;
    }

    /** A signed, short-lived value: base64url(json) . "." . base64url(hmac). */
    public static function sign(array $claims): ?string
    {
        $secret = self::secret();
        if ($secret === null) {
            return null;
        }
        $body = self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        return $body . '.' . self::b64(hash_hmac('sha256', $body, $secret, true));
    }

    /** The claims of a signed value of $kind still in time; null otherwise. */
    public static function open(?string $value, string $kind): ?array
    {
        $secret = self::secret();
        if ($secret === null || !is_string($value) || strlen($value) > 4096 || substr_count($value, '.') !== 1) {
            return null;
        }
        [$body, $mac] = explode('.', $value, 2);
        if (!hash_equals(self::b64(hash_hmac('sha256', $body, $secret, true)), $mac)) {
            return null;
        }
        $claims = json_decode((string)base64_decode(strtr($body, '-_', '+/'), true), true);
        if (!is_array($claims) || ($claims['t'] ?? null) !== $kind || (int)($claims['exp'] ?? 0) < time()) {
            return null;
        }
        return $claims;
    }

    /** A CAMARA error answer: {status, code, message}. */
    public static function fail(int $status, string $code, string $message): never
    {
        self::json($status, ['status' => $status, 'code' => $code, 'message' => $message]);
    }

    public static function json(int $status, array $body): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** The JSON body of a POST, or a 400. */
    public static function body(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::fail(405, 'METHOD_NOT_ALLOWED', 'use POST');
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 8193);
        $body = strlen($raw) > 8192 ? null : json_decode($raw, true);
        if (!is_array($body)) {
            self::fail(400, 'INVALID_ARGUMENT', 'the body must be a JSON object');
        }
        return $body;
    }

    private static function secret(): ?string
    {
        foreach (['CAZACOM_CAMARA_SECRET', 'CAZACOM_API_KEY'] as $name) {
            $value = (string)getenv($name);
            if (strlen($value) >= 16) {
                return $value;
            }
        }
        return null;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
