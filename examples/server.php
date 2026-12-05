<?php

/**
 * Minimal x402-protected API — runs on PHP's built-in server.
 *
 *   X402_PAYTO=0xYourBaseWallet php -S localhost:4021 examples/server.php
 *   curl -i http://localhost:4021/weather          -> 402 + PAYMENT-REQUIRED
 *
 * Testnet defaults: Base Sepolia + the public x402.org facilitator.
 * See README.md for mainnet (Base eip155:8453 + production facilitator).
 */

require __DIR__ . '/../src/HeaderCodec.php';
require __DIR__ . '/../src/RouteConfig.php';
require __DIR__ . '/../src/FacilitatorClient.php';
require __DIR__ . '/../src/Middleware.php';

use X402Php\FacilitatorClient;
use X402Php\Middleware;
use X402Php\RouteConfig;

$payTo = getenv('X402_PAYTO') ?: '0x000000000000000000000000000000000000dEaD';

$middleware = new Middleware(new FacilitatorClient(FacilitatorClient::DEFAULT_TESTNET_URL));
$middleware->protect(new RouteConfig(array(
    'method' => 'GET',
    'path' => '/weather',
    'network' => 'eip155:84532',                       // Base Sepolia
    'asset' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e', // USDC (Base Sepolia)
    'payTo' => $payTo,
    'price' => '$0.001',                               // 1000 atomic units
    'description' => 'Weather data',
    'resourceUrl' => 'http://localhost:4021/weather',
)));

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

$headers = array();
foreach ($_SERVER as $name => $value) {
    if (strpos($name, 'HTTP_') === 0) {
        $headers[str_replace('_', '-', substr($name, 5))] = $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
}

$handler = function (array $paymentPayload): array {
    return array(
        'status' => 200,
        'headers' => array('Content-Type' => 'application/json'),
        'body' => json_encode(array(
            'report' => array('weather' => 'sunny', 'temperature' => 70),
            'paidBy' => $paymentPayload['payload']['authorization']['from'] ?? null,
        )),
    );
};

$result = $middleware->handle($method, $uri, $headers, $handler);

if ($result === null) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(array('error' => 'not found'));
    return;
}

http_response_code($result['status']);
foreach ($result['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $result['body'];
