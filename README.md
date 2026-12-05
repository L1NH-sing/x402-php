# x402-php

Seller-side **x402** payment middleware for PHP — accept USDC (and other
x402-supported assets) for your API with a `402 Payment Required` flow, no
accounts and no API keys for your callers.

> Unofficial community package. x402 is an open standard of the
> [x402 Foundation](https://x402.org/) under the Linux Foundation —
> see [docs.x402.org](https://docs.x402.org/). Not affiliated with the Foundation.

## What it does

| Step | Wire behaviour |
| - | - |
| 1 | Request arrives without payment → **402** + `PAYMENT-REQUIRED` (base64 `PaymentRequired` v2) |
| 2 | Client retries with `PAYMENT-SIGNATURE` (base64 `PaymentPayload` v2) |
| 3 | Server calls facilitator `POST /verify _|
| 4 | Your handler does the work |
| 5 | Server calls facilitator `POST /settle`, returns **200** + `PAYMENT-RESPONSE` (settlement evidence) or **402** on settlement failure |

Scope of this release: **`exact` scheme, seller side only** (no buyer-side
signing — use the official TS/Go/Python clients for that). PHP >= 7.4, needs
`ext-curl` + `ext-json`. Zero runtime dependencies.

## Install

```bash
composer require l1nh-sing/x402-php
```

## Usage (any PHP framework, or none)

```php
use X402Php\FacilitatorClient;
use X402Php\Middleware;
use X402Php\RouteConfig;

$middleware = new Middleware(new FacilitatorClient(FacilitatorClient::DEFAULT_TESTNET_URL));
$middleware->protect(new RouteConfig([
    'method'      => 'GET',
    'path'        => '/weather',
    'network'     => 'eip155:84532',                              // Base Sepolia (testnet)
    'asset'       => '0x036CbD53842c5426634e7929541eC2318f3dCF7e', // USDC on Base Sepolia
    'payTo'       => '0xYourWalletAddress',
    'price'       => '$0.001',                                    // or 'amount' => '1000' atomic units
    'description' => 'Weather data',
    'resourceUrl' => 'https://api.example.com/weather',
]));

$result = $middleware->handle(
    $_SERVER['REQUEST_METHOD'],
    parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    getallheaders(),
    fn (array $paymentPayload) => [
        'status'  => 200,
        'headers' => ['Content-Type' => 'application/json'],
        'body'    => json_encode(['report' => 'sunny']),
    ]
);
if ($result !== null) {            // null = route not protected, fall through
    http_response_code($result['status']);
    foreach ($result['headers'] as $n => $v) header("$n: $v");
    echo $result['body'];
    return;
}
```

`getallheaders()` exists on the built-in server and Apache; on nginx-FPM map
`HTTP_*` variables yourself (see `examples/server.php`).

## Going live (mainnet)

Testnet uses the public `https://x402.org/facilitator` **for development only**.
For production:

```php
new FacilitatorClient('https://api.cdp.coinbase.com/platform/v2/x402') // Coinbase CDP
// or another production facilitator: https://docs.x402.org/dev-tools/facilitators
```

```php
'network' => 'eip155:8453',                                // Base mainnet
'asset'   => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', // USDC on Base
```

Start with small amounts and verify funds arrive in your wallet.

## Facilitator auth

Some facilitators require API-key headers:

```php
new FacilitatorClient($url, 30, ['X-API-Key' => getenv('FACILITATOR_KEY')]);
```

## Examples & tests

```bash
X402_PAYTO=0xYourWallet php -S localhost:4021 examples/server.php
curl -i http://localhost:4021/weather          # -> 402, inspect PAYMENT-REQUIRED

php tests/smoke.php                            # offline tests
php tests/smoke.php --live                     # + real /verify against testnet facilitator
```

## Not included yet (contributions welcome)

- Buyer-side signing (EIP-3009 / Permit2 / Solana) — use official clients.
- `upto` and `batch-settlement` schemes.
- Bazaar discovery extension helpers (route config accepts a raw
  `extensions` array if you want to hand-roll it).
- Laravel/Symfony service-provider wrappers.

## References

- [Quickstart for sellers](https://docs.x402.org/getting-started/quickstart-for-sellers)
- [HTTP transport spec](https://github.com/x402-foundation/x402/blob/main/specs/transports-v2/http.md)
- [Facilitator concept](https://docs.x402.org/core-concepts/facilitator)
- Official implementations: [github.com/x402-foundation/x402](https://github.com/x402-foundation/x402)

## License

MIT
# x402-php

Seller-side x402 payment middleware for PHP.
