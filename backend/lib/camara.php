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
 * P312, the same as CAMARA v1 and as Orange's Network APIs answer them (no ".php", a Bearer token):
 *   POST /camara/oauth/token                          client_credentials (scope sim-swap:check sim-swap:retrieve-date)
 *                                                     or authorization_code -> {access_token, token_type, expires_in, scope}
 *   POST /camara/sim-swap/v1/check                    {phoneNumber, maxAge 1-2400 hours, default 240} -> {swapped}
 *   POST /camara/sim-swap/v1/retrieve-date            {phoneNumber} -> {latestSimChange}
 *   POST /camara/number-verification/v1/verify        {phoneNumber} or {hashedPhoneNumber} -> {devicePhoneNumberVerified}
 *   GET  /camara/number-verification/v1/device-phone-number -> {devicePhoneNumber}
 * MTN's own shape (MADAPI) is in lib/mtn.php.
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
    /** P312: a back-end (2-legged) token lasts an hour, as Orange's. */
    public const CLIENT_TOKEN_SECONDS = 3600;
    /** P312: what a back-end token may be asked for (client credentials), and the sign-in's (authorization code). */
    public const CLIENT_SCOPES = ['sim-swap', 'sim-swap:check', 'sim-swap:retrieve-date'];
    public const DEVICE_SCOPES = ['number-verification', 'number-verification:verify', 'number-verification:device-phone-number:read', ...self::CLIENT_SCOPES];
    /** P312: the test SIM cards' activation date, given when a SIM card was never changed. */
    public const LONG_AGO = '2025-01-15T08:00:00.000Z';
    public const CLIENT_ID = 'vouchmorph';
    /** Where the phone may be sent back: VouchMorph's own sites. More with CAZACOM_NV_REDIRECT_HOSTS (comma separated). */
    public const REDIRECT_HOSTS = ['vouchmorphdeveloper.com', 'www.vouchmorphdeveloper.com', 'vouchmorphn-sandbox.up.railway.app'];

    /**
     * P312: these checks are the sandbox's. Their test numbers (99 swapped, 00 on another number, 98
     * not ours) are made up, so CazaCom's production answers 404, as if they were not there, and a
     * real network's own checks take their place there. On only where the sandbox says it is one:
     * APP_ENV=sandbox, or Railway's environment named sandbox.
     */
    public static function sandboxOnly(): void
    {
        $app = strtolower(trim((string)getenv('APP_ENV')));
        $railway = strtolower(trim((string)getenv('RAILWAY_ENVIRONMENT_NAME')));
        if ($app !== 'sandbox' && $railway !== 'sandbox') {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo '{"status":404,"code":"NOT_FOUND","message":"Not found"}';
            exit;
        }
    }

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

    /**
     * P312: the scopes asked for that this stand-in grants, as a space-separated string; '' when none.
     * openid and the data-privacy purpose (dpv:...) are kept as asked.
     */
    public static function grant(string $asked, array $allowed): string
    {
        $out = [];
        foreach (preg_split('/\s+/', trim($asked)) ?: [] as $scope) {
            if ($scope === 'openid' || str_starts_with($scope, 'dpv:') || in_array($scope, $allowed, true)) {
                $out[] = $scope;
            }
        }
        return array_filter($out, static fn (string $s): bool => in_array($s, $allowed, true)) === [] ? '' : implode(' ', array_unique($out));
    }

    /** P312: whether a token's scope covers $scope (the whole family, e.g. "sim-swap", covers its parts). */
    public static function covers(array $token, string $scope): bool
    {
        $have = preg_split('/\s+/', (string)($token['scope'] ?? '')) ?: [];
        return in_array($scope, $have, true) || in_array(strstr($scope, ':', true) ?: $scope, $have, true);
    }

    /**
     * P312: who may ask a SIM swap question: a bearer token with the operation's scope (CAMARA v1, as
     * Orange), else CazaCom's key in X-API-Key (v0, kept for VouchMorph's old calls). The token's
     * claims, or null for a key.
     */
    public static function simSwapCaller(string $scope): ?array
    {
        $bearer = self::bearer();
        if ($bearer !== null) {
            $token = self::open($bearer, 'access');
            if ($token === null) {
                self::fail(401, 'UNAUTHENTICATED', 'the access token is missing, wrong or expired');
            }
            if (!self::covers($token, $scope)) {
                self::fail(403, 'PERMISSION_DENIED', 'the access token does not have the scope ' . $scope);
            }
            return $token;
        }
        if (!self::keyAllowed(self::headerKey())) {
            self::fail(401, 'UNAUTHENTICATED', 'send a Bearer token, or CazaCom\'s key in X-API-Key');
        }
        return null;
    }

    /**
     * P312: the number a SIM swap question is about. A token from the phone's own sign-in (3-legged)
     * already names it, so phoneNumber must not be sent too; a back-end token (2-legged) or a key
     * names none, so phoneNumber is needed (CAMARA Commonalities: 422 UNNECESSARY_IDENTIFIER and
     * MISSING_IDENTIFIER). A number not on CazaCom is 404 IDENTIFIER_NOT_FOUND.
     */
    public static function subject(array $body, ?array $token): string
    {
        $device = is_string($token['d'] ?? null) ? $token['d'] : null;
        $sent = array_key_exists('phoneNumber', $body);
        if ($device !== null && $sent) {
            self::fail(422, 'UNNECESSARY_IDENTIFIER', 'the phone is already identified by the access token');
        }
        if ($device === null && !$sent) {
            self::fail(422, 'MISSING_IDENTIFIER', 'the phone cannot be identified from the access token, so send phoneNumber');
        }
        $msisdn = $device ?? self::phoneOf($body);
        if (!self::known($msisdn)) {
            self::fail(404, 'IDENTIFIER_NOT_FOUND', 'this number is not on CazaCom');
        }
        return $msisdn;
    }

    /** P312: the E.164 number in a body's phoneNumber (with its "+"), or a 400. */
    public static function phoneOf(array $body): string
    {
        $raw = is_string($body['phoneNumber'] ?? null) ? $body['phoneNumber'] : '';
        $msisdn = self::msisdn($raw);
        if ($msisdn === null || !str_starts_with($raw, '+')) {
            self::fail(400, 'INVALID_ARGUMENT', 'phoneNumber must be E.164, e.g. +26770000012');
        }
        return $msisdn;
    }

    /** P312: whether the number is on CazaCom: the test numbers ending 98 are not. */
    public static function known(string $msisdn): bool
    {
        return !str_ends_with($msisdn, '98');
    }

    /**
     * P312: when this number's SIM card last changed (RFC 3339, UTC): the test numbers ending 99 two
     * days ago; any other, never, so the SIM's activation date is given, as CAMARA asks.
     */
    public static function latestSimChange(string $msisdn): string
    {
        return self::swapped($msisdn) ? gmdate('Y-m-d\TH:i:s.000\Z', time() - 2 * 86400) : self::LONG_AGO;
    }

    /** P312: whether the SIM card changed in the last $hours hours. */
    public static function swappedWithin(string $msisdn, int $hours): bool
    {
        return self::swapped($msisdn) && strtotime(self::latestSimChange($msisdn)) >= time() - $hours * 3600;
    }

    /** P312: maxAge in hours, 1 to 2400, 240 when not sent; else a 400. */
    public static function maxAge(array $body): int
    {
        $maxAge = $body['maxAge'] ?? 240;
        if (!is_int($maxAge) || $maxAge < 1 || $maxAge > 2400) {
            self::fail(400, 'OUT_OF_RANGE', 'maxAge is 1 to 2400 hours');
        }
        return $maxAge;
    }

    /** P312: a POST, else 405. */
    public static function post(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::fail(405, 'METHOD_NOT_ALLOWED', 'use POST');
        }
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

// P312: every endpoint that loads this answers in the sandbox only.
CamaraStandIn::sandboxOnly();
