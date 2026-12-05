<?php

/**
 * Smoke tests — no payment, no framework.
 *
 *   php tests/smoke.php
 *
 * Covers: header round-trip, PaymentRequired shape, price conversion,
 * middleware 402 flow with a stubbed facilitator, and (optionally, with
 * --live) a real /verify call against the public testnet facilitator
 * expecting isValid=false for a fabricated payload.
 */

require __DIR__ . '/../src/HeaderCodec.php';
require __DIR__ . '/../src/RouteConfig.php';
require __DIR__ . '/../src/FacilitatorClient.php';
require __DIR__ . '/../src/Middleware.php';

use X402Php\FacilitatorClient;
use X402Php\HeaderCodec;
use X402Php\Middleware;
use X402Php\RouteConfig;

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . "  {$name}" . ($ok || $detail === '' ? '' : " — {$detail}") . "\n";
    if (!$ok) {
        $failures++;
    }
}

// 1. Header round-trip (standard + url-safe base64).
$obj = array('x402Version' => 2, 'resource' => array('url' => 'https://a.example/x', 'description' => 'd', 'mimeType' => 'application/json'), 'accepts' => array());
$encoded = HeaderCodec::encode($obj);
check('encode produces base64', preg_match('/^[A-Za-z0-9+\/=]+$/', $encoded) === 1);
check('decode round-trip', HeaderCodec::decode($encoded) === $obj);
check('decode url-safe base64', HeaderCodec::decode(strtr($encoded, '+/', '-_')) === $obj);

// 2. Price conversion.
check('price $0.001 -> 1000', RouteConfig::amountFromUsd('$0.001') === '1000');
check('price 0.05 -> 50000', RouteConfig::amountFromUsd('0.05') === '50000');

// 3. RouteConfig / PaymentRequired shape.
$route = new RouteConfig(array(
    'method' => 'get',
    'path' => '/weather',
    'network' => 'eip155:84532',
    'asset' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
    'payTo' => '0x209693Bc6afc0C5328bA36FaF03C514EF312287C',
    'price' => '$0.001',
    'description' => 'Weather data',
    'resourceUrl' => 'https://api.example.com/weather',
));
$pr = $route->paymentRequired('test error');
check('PaymentRequired x402Version=2', $pr['x402Version'] === 2);
check('accepts[0].amount=1000', $pr['accepts'][0]['amount'] === '1000');
check('error attached', ($pr['error'] ?? null) === 'test error');
check('resource.url absolute', $pr['resource']['url'] === 'https://api.example.com/weather');
$decoded = HeaderCodec::decode(HeaderCodec::encode($pr));
check('PaymentRequired survives header encoding', $decoded === $pr);

// 4. Middleware 402 flow with stubbed facilitator.
class StubFacilitator extends FacilitatorClient
{
    public function __construct() {}
    public function verify(array $paymentPayload, array $paymentRequirements): array
    {
        return array('isValid' => true, 'payer' => '0xstub');
    }
    public function settle(array $paymentPayload, array $paymentRequirements): array
    {
        return array('success' => true, 'transaction' => '0xdead', 'network' => 'eip155:84532', 'payer' => '0xstub');
    }
}

$mw = new Middleware(new StubFacilitator());
$mw->protect($route);

$noPay = $mw->handle('GET', '/weather', array(), null);
check('no signature -> 402', $noPay !== null && $noPay['status'] === 402);
check('402 carries PAYMENT-REQUIRED', $noPay !== null && isset($noPay['headers']['PAYMENT-REQUIRED']));
$round = $noPay !== null ? HeaderCodec::decode($noPay['headers']['PAYMENT-REQUIRED']) : array();
check('402 header decodes to PaymentRequired', ($round['x402Version'] ?? null) === 2);

$payload = array(
    'x402Version' => 2,
    'resource' => $pr['resource'],
    'accepted' => $pr['accepts'][0],
    'payload' => array('signature' => '0x00', 'authorization' => array('from' => '0xstub')),
);
$paid = $mw->handle('GET', '/weather', array('PAYMENT-SIGNATURE' => HeaderCodec::encode($payload)), function (array $p): array {
    return array('status' => 200, 'body' => json_encode(array('ok' => true, 'from' => $p['payload']['authorization']['from'])));
});
check('paid request -> 200', $paid !== null && $paid['status'] === 200, $paid === null ? 'null' : (string) $paid['status']);
check('200 carries PAYMENT-RESPONSE', $paid !== null && isset($paid['headers']['PAYMENT-RESPONSE']));
$settle = $paid !== null ? HeaderCodec::decode($paid['headers']['PAYMENT-RESPONSE']) : array();
check('PAYMENT-RESPONSE success=true', ($settle['success'] ?? null) === true);
check('handler body intact', $paid !== null && strpos($paid['body'], '"ok":true') !== false);

$tampered = $payload;
$tampered['accepted']['amount'] = '1';
$rejected = $mw->handle('GET', '/weather', array('Payment-Signature' => HeaderCodec::encode($tampered)), function (): array {
    return array('status' => 200, 'body' => 'should not run');
});
check('amount mismatch -> 402', $rejected !== null && $rejected['status'] === 402);

$other = $mw->handle('POST', '/other', array(), null);
check('unprotected route -> null', $other === null);

// 5. Optional live check: real facilitator must reject a fabricated payload.
if (in_array('--live', $argv, true)) {
    try {
        $client = new FacilitatorClient();
        $live = $client->verify($payload, $pr['accepts'][0]);
        check('live facilitator /verify answers isValid=false', isset($live['isValid']) && $live['isValid'] === false, json_encode($live));
    } catch (\RuntimeException $e) {
        check('live facilitator /verify reachable', false, $e->getMessage());
    }
}

echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
