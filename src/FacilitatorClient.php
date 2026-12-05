<?php

namespace X402Php;

/**
 * Minimal HTTP client for an x402 facilitator.
 *
 * Wire format (matches @x402/core HTTPFacilitatorClient):
 *   POST {base}/verify  {x402Version, paymentPayload, paymentRequirements}
 *     -> 2xx {isValid: bool, invalidReason?, invalidMessage?, payer?}
 *   POST {base}/settle  {x402Version, paymentPayload, paymentRequirements}
 *     -> 2xx {success: bool, errorReason?, transaction, network, payer?, amount?}
 *   GET  {base}/supported -> {kinds: [...], extensions: [...]}
 *
 * Non-2xx responses that still carry isValid/success are surfaced as
 * RuntimeException with the decoded body in getMessage().
 */
class FacilitatorClient
{
    public const DEFAULT_TESTNET_URL = 'https://x402.org/facilitator';

    /** @var string */
    private $baseUrl;

    /** @var int seconds per request */
    private $timeout;

    /** @var array<string, string> extra headers (e.g. facilitator auth) */
    private $headers;

    /**
     * @param string $baseUrl facilitator base URL, no trailing slash
     * @param int $timeout per-request timeout in seconds
     * @param array<string, string> $headers extra request headers
     */
    public function __construct(string $baseUrl = self::DEFAULT_TESTNET_URL, int $timeout = 30, array $headers = array())
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->headers = $headers;
    }

    /**
     * @param array<string, mixed> $paymentPayload decoded PAYMENT-SIGNATURE header
     * @param array<string, mixed> $paymentRequirements one entry of PaymentRequired.accepts
     * @return array<string, mixed> verification response
     */
    public function verify(array $paymentPayload, array $paymentRequirements): array
    {
        return $this->post('verify', $paymentPayload, $paymentRequirements);
    }

    /**
     * @param array<string, mixed> $paymentPayload decoded PAYMENT-SIGNATURE header
     * @param array<string, mixed> $paymentRequirements one entry of PaymentRequired.accepts
     * @return array<string, mixed> settlement response
     */
    public function settle(array $paymentPayload, array $paymentRequirements): array
    {
        return $this->post('settle', $paymentPayload, $paymentRequirements);
    }

    /**
     * @return array<string, mixed> {kinds: [...], extensions: [...]}
     */
    public function supported(): array
    {
        $ch = curl_init($this->baseUrl . '/supported');
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $this->mergeHeaders(array('Accept: application/json')),
        ));
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new \RuntimeException('facilitator unreachable: ' . $error);
        }
        $decoded = json_decode((string) $body, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            throw new \RuntimeException(sprintf('facilitator /supported failed (%d): %s', $status, $this->excerpt((string) $body)));
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $paymentPayload
     * @param array<string, mixed> $paymentRequirements
     * @return array<string, mixed>
     */
    private function post(string $endpoint, array $paymentPayload, array $paymentRequirements): array
    {
        $body = json_encode(array(
            'x402Version' => isset($paymentPayload['x402Version']) ? $paymentPayload['x402Version'] : 2,
            'paymentPayload' => $paymentPayload,
            'paymentRequirements' => $paymentRequirements,
        ), JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new \RuntimeException('failed to encode facilitator request: ' . json_last_error_msg());
        }

        $ch = curl_init($this->baseUrl . '/' . $endpoint);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $this->mergeHeaders(array(
                'Content-Type: application/json',
                'Accept: application/json',
            )),
        ));
        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false) {
            throw new \RuntimeException(sprintf('facilitator %s unreachable: %s', $endpoint, $error));
        }

        $decoded = json_decode((string) $responseBody, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(sprintf(
                'facilitator %s returned non-JSON (%d): %s',
                $endpoint,
                $status,
                $this->excerpt((string) $responseBody)
            ));
        }

        if ($status < 200 || $status >= 300) {
            $verdict = $endpoint === 'verify'
                ? (isset($decoded['isValid']) ? $decoded['isValid'] : null)
                : (isset($decoded['success']) ? $decoded['success'] : null);
            if ($verdict !== null) {
                // Facilitator answered with a structured failure: return it,
                // callers decide (isValid=false / success=false are not errors).
                return $decoded;
            }
            throw new \RuntimeException(sprintf(
                'facilitator %s failed (%d): %s',
                $endpoint,
                $status,
                $this->excerpt((string) $responseBody)
            ));
        }

        return $decoded;
    }

    /** @param list<string> $headers @return list<string> */
    private function mergeHeaders(array $headers): array
    {
        foreach ($this->headers as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        return $headers;
    }

    private function excerpt(string $body): string
    {
        return strlen($body) > 300 ? substr($body, 0, 300) . '…' : $body;
    }
}
