<?php
declare(strict_types=1);

require_once __DIR__ . '/camara.php';

/**
 * CazaCom answering in MTN's own shape (MTN MADAPI, developers.mtn.com), for VouchMorph P312.
 * MTN's APIs are not CAMARA-shaped, so a partner who knows MTN tests against what MTN sends:
 *
 *   POST /v1/oauth/access_token?grant_type=client_credentials   client_id and client_secret in the form
 *        (or HTTP Basic) -> Apigee's token answer: token_type "BearerToken", expires_in "3599" as text
 *   GET  /v1/mobile/phoneNumbers/{phoneNumber}/simswap-date     header transactionId (required)
 *        -> {"statusCode": "0000", "statusMessage": "Successful", "customerId", "transactionId",
 *            "data": {"lastSimSwapDate": "2026-12-28T10:00:00Z"}}
 *        statusCode "0000": the SIM was swapped (the date is given); "1022": never swapped ("").
 *
 * Errors: {statusCode, statusMessage, supportMessage, transactionId}. The same test numbers as
 * CAMARA: ending 99 swapped two days ago, ending 98 not on CazaCom (404).
 */
final class MtnStandIn
{
    public const TOKEN_SECONDS = 3599;

    /** An MTN-shaped error. */
    public static function fail(int $status, string $message, string $support): never
    {
        CamaraStandIn::json($status, ['statusCode' => (string)$status, 'statusMessage' => $message, 'supportMessage' => $support,
            'transactionId' => self::transactionId() ?? '']);
    }

    /** The caller's transactionId header, or null. */
    public static function transactionId(): ?string
    {
        $id = $_SERVER['HTTP_TRANSACTIONID'] ?? null;
        return is_string($id) && $id !== '' && strlen($id) <= 64 ? $id : null;
    }

    /** A token from /v1/oauth/access_token, else CazaCom's key in X-API-Key; else 401. */
    public static function caller(): void
    {
        $bearer = CamaraStandIn::bearer();
        if ($bearer !== null) {
            if (CamaraStandIn::open($bearer, 'mtn') === null) {
                self::fail(401, 'Unauthorized', 'The access token is invalid or has expired');
            }
            return;
        }
        if (!CamaraStandIn::keyAllowed(CamaraStandIn::headerKey())) {
            self::fail(401, 'Unauthorized', 'Send Authorization: Bearer <access_token> from /v1/oauth/access_token');
        }
    }

    /** MTN's simswap-date answer for $msisdn (+267...), as given in the path ($asked). */
    public static function simSwapDate(string $msisdn, string $asked): array
    {
        $swapped = CamaraStandIn::swapped($msisdn);
        return [
            'statusCode' => $swapped ? '0000' : '1022',
            'statusMessage' => 'Successful',
            'transactionId' => (string)self::transactionId(),
            'customerId' => $asked,
            'data' => ['lastSimSwapDate' => $swapped ? gmdate('Y-m-d\TH:i:s\Z', (int)strtotime(CamaraStandIn::latestSimChange($msisdn))) : ''],
        ];
    }
}
