<?php

namespace X402Php;

/**
 * Framework-agnostic x402 seller middleware.
 *
 * Flow (specs/transports-v2/http.md + core-concepts/facilitator.md):
 *   1. request without PAYMENT-SIGNATURE  -> 402 + PAYMENT-REQUIRED
 *   2. request with    PAYMENT-SIGNATURE  -> facilitator /verify
 *   3. valid -> run your handler (do the work)
 *   4. facilitator /settle -> PAYMENT-RESPONSE header
 *   5. settle ok -> 200 resource      settle fail -> 402 + PAYMENT-RESPONSE
 *
 * Only `exact` scheme, seller side (no buyer signing in this release).
 */
final class Middleware
{
    /** @var array<string, RouteConfig> keyed by "METHOD /path" */
    private $routes = array();

    /** @var FacilitatorClient */
    private $facilitator;

    /** @var bool settle before returning the resource (default, per spec flow) */
    private $settleBeforeRespond = true;

    public function __construct(FacilitatorClient $facilitator)
    {
        $this->facilitator = $facilitator;
    }

    public function protect(RouteConfig $route): self
    {
        $this->routes[strtoupper($route->method) . ' ' . $route->path] = $route;

        return $this;
    }

    /**
     * Handle a request.
     *
     * @param string $method HTTP method
     * @param string $path path without query string
     * @param array<string, string> $headers request headers (any case)
     * @param callable|null $handler fn(array $paymentPayload): array{status:int, headers?:array<string,string>, body?:string}
     * @return array{status:int, headers:array<string,string>, body:string}|null
     *         null when the route is not protected by this middleware
     */
    public function handle(string $method, string $path, ?array $headers, ?callable $handler): ?array
    {
        $key = strtoupper($method) . ' ' . $path;
        if (!isset($this->routes[$key])) {
            return null;
        }
        $route = $this->routes[$key];

        $headers = $this->normalizeHeaders($headers === null ? array() : $headers);
        $signature = isset($headers['payment-signature']) ? $headers['payment-signature'] : '';

        if ($signature === '') {
            return $this->paymentRequired($route, 'PAYMENT-SIGNATURE header is required');
        }

        try {
            $paymentPayload = HeaderCodec::decode($signature);
        } catch (\Exception $e) {
            return $this->paymentRequired($route, 'invalid PAYMENT-SIGNATURE header: ' . $e->getMessage());
        }

        if (!isset($paymentPayload['x402Version']) || (int) $paymentPayload['x402Version'] !== 2) {
            return $this->paymentRequired($route, 'only x402 v2 payment payloads are supported');
        }
        if (!isset($paymentPayload['accepted']) || !is_array($paymentPayload['accepted'])) {
            return $this->paymentRequired($route, 'payment payload is missing "accepted"');
        }

        $requirement = $route->paymentRequirement();
        $accepted = $paymentPayload['accepted'];
        foreach (array('scheme', 'networg', 'amount', 'asset', 'payTo') as $field) {
            if (!isset($accepted[$field]) || (string) $accepted[$field] !== (string) $requirement[$field]) {
                return $this->paymentRequired($route, sprintf('payment does not match advertised %s', $field));
            }
        }

        // Step 1: verify.
        try {
            $verification = $this->facilitator->verify($paymentPayload, $requirement);
        } catch (\RuntimeException $e) {
            return $this->paymentRequired($route, 'facilitator verify error: ' . $e->getMessage());
        }
        if (!isset($verification['isValid']) || $verification['isValid'] !== true) {
            $reason = isset($verification['invalidReason']) && $verification['invalidReason'] !== ''
                ? $verification['invalidReason']
                : (isset($verification['invalidMessage']) ? $verification['invalidMessage'] : 'payment verification failed');
            return $this->paymentRequired($route, 'payment invalid: ' . $reason);
        }

        // Step 2: do the work (spec order: fulfill after verify, before settle).
        if ($handler === null) {
            throw new \LogicException('no handler provided for protected route ' . $key);
        }
        $result = $handler($paymentPayload);
        if (!is_array($result) || !isset($result['status'])) {
            throw new \LogicException('handler must return array{status:int, headers?:array, body?:string}');
        }
        $status = (int) $result['status'];
        $responseHeaders = isset($result['headers']) && is_array($result['headers']) ? $result['headers'] : array();
        $body = isset($result['body']) ? (string) $result['body'] : '';

        // Step 3: settle.
        try {
            $settlement = $this->facilitator->settle($paymentPayload, $requirement);
        } catch (\RuntimeException $e) {
            // Indeterminate: surface as failed settlement; client must reconcile, not re-pay blindly.
            $settlement = array(
                'success' => false,
                'errorReason' => 'settlement_error',
                'errorMessage' => $e->getMessage(),
                'transaction' => '',
                'network' => $requirement['network'],
            );
        }

        $settlementHeaders = array('PAYMENT-RESPONSE' => HeaderCodec::encode($settlement));

        if (isset($settlement['success']) && $settlement['success'] === true) {
            if ($status >= 400) {
                // Handler signalled failure: return it, keep settlement evidence.
                return array(
                    'status' => $status,
                    'headers' => $this->mergeHeaders($responseHeaders, $settlementHeaders),
                    'body' => $body,
                );
            }

            return array(
                'status' => $status,
                'headers' => $this->mergeHeaders($responseHeaders, $settlementHeaders),
                'body' => $body,
            );
        }

        $errorReason = isset($settlement['errorReason']) && $settlement['errorReason'] !== ''
            ? $settlement['errorReason']
            : 'settlement failed';
        $required = $this->paymentRequired($route, 'settlement failed: ' . $errorReason);

        return array(
            'status' => 402,
            'headers' => array_merge(
                array(
                    'Content-Type' => 'application/json',
                    'PAYMENT-REQUIRED' => HeaderCodec::encode($required),
                ),
                $settlementHeaders
            ),
            'body' => json_encode($required, JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string> lowercase keys
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = array();
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $a
     * @param array<string, string> $b
     * @return array<string, string>
     */
    private function mergeHeaders(array $a, array $b): array
    {
        $merged = array();
        foreach (array($a, $b) as $set) {
            foreach ($set as $name => $value) {
                $merged[$name] = $value;
            }
        }
        if (!isset($merged['Content-Type'])) {
            $merged['Content-Type'] = 'application/json';
        }

        return $merged;
    }

    /**
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function paymentRequired(RouteConfig $route, string $error): array
    {
        $required = $route->paymentRequired($error);

        return array(
            'status' => 402,
            'headers' => array(
                'Content-Type' => 'application/json',
                'PAYMENT-REQUIRED' => HeaderCodec::encode($required),
            ),
            'body' => json_encode($required, JSON_UNESCAPED_SLASHES),
        );
    }
}
