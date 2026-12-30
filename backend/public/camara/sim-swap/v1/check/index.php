<?php
declare(strict_types=1);

/**
 * POST /camara/sim-swap/v1/check (VouchMorph P312): GSMA CAMARA SIM Swap v1, as Orange's Network
 * APIs answer it. A Bearer token from /camara/oauth/token with scope sim-swap:check (CazaCom's key
 * in X-API-Key still works).
 *   {"phoneNumber": "+26770000099", "maxAge": 240} -> {"swapped": true}
 * maxAge is 1 to 2400 hours, 240 when not sent. A token from the phone's own sign-in already names
 * the number, so phoneNumber is then left out. Test numbers: ending 99 changed SIM two days ago;
 * ending 98 are not on CazaCom (404).
 */
require_once __DIR__ . '/../../../../../lib/camara.php';

CamaraStandIn::post();
$token = CamaraStandIn::simSwapCaller('sim-swap:check');
$body = CamaraStandIn::body();
$maxAge = CamaraStandIn::maxAge($body);
$msisdn = CamaraStandIn::subject($body, $token);
CamaraStandIn::json(200, ['swapped' => CamaraStandIn::swappedWithin($msisdn, $maxAge)]);
