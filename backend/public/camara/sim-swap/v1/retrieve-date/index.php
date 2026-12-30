<?php
declare(strict_types=1);

/**
 * POST /camara/sim-swap/v1/retrieve-date (VouchMorph P312): when the number's SIM card last changed,
 * as CAMARA SIM Swap v1 and Orange's Network APIs answer it. A Bearer token with scope
 * sim-swap:retrieve-date (or CazaCom's key in X-API-Key).
 *   {"phoneNumber": "+26770000099"} -> {"latestSimChange": "2026-12-28T10:00:00.000Z"}
 * A SIM card never changed gives its activation date, as CAMARA asks.
 */
require_once __DIR__ . '/../../../../../lib/camara.php';

CamaraStandIn::post();
$token = CamaraStandIn::simSwapCaller('sim-swap:retrieve-date');
$msisdn = CamaraStandIn::subject(CamaraStandIn::body(), $token);
CamaraStandIn::json(200, ['latestSimChange' => CamaraStandIn::latestSimChange($msisdn)]);
