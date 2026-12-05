<?php

namespace X402Php;

/**
 * Encode/decode the three x402 v2 HTTP headers.
 *
 * PAYMENT-REQUIRED  : base64 PaymentRequired   (server -> client)
 * PAYMENT-SIGNATURE : base64 PaymentPayload    (client -> server)
 * PAYMENT-RESPONSE  : base64 SettlementResponse (server -> client)
 *
 * Spec: https://github.com/x402-foundation/x402/blob/main/specs/transports-v2/http.md
 */
final class HeaderCodec
{
    /** @param array<string, mixed> $object */
    public static function encode(array $object): string
    {
        $json = json_encode($object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('failed to JSON-encode header payload: ' . json_last_error_msg());
        }

        return base64_encode($json);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $header): array
    {
        $header = trim($header);
        // Tolerate URL-safe base64 seen in the wild (@x402/core accepts both).
        $header = strtr($header, '-_', '+/');
        $pad = strlen($header) % 4;
        if ($pad > 0) {
            $header .= str_repeat('=', 4 - $pad);
        }

        $json = base64_decode($header, true);
        if ($json === false) {
            throw new \InvalidArgumentException('x402 header is not valid base64');
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('x402 header does not decode to a JSON object');
        }

        return $data;
    }
}
