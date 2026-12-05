<?php

namespace X402Php;

/**
 * One protected route: which method/path, and the payment terms advertised
 * in the PAYMENT-REQUIRED header.
 */
final class RouteConfig
{
    /** @var string HTTP method, uppercase, e.g. "GET" */
    public $method;

    /** @var string path without query string, e.g. "/weather" */
    public $path;

    /** @var string payment scheme, currently "exact" */
    public $scheme = 'exact';

    /** @var string CAIP-2 network, e.g. "eip155:84532" (Base Sepolia) */
    public $network;

    /** @var string token contract address (asset) */
    public $asset;

    /** @var string seller wallet address receiving funds */
    public $payTo;

    /** @var string price in atomic base units (USDC: 6 decimals, "1000" = $0.001) */
    public $amount;

    /** @var int payment authorization timeout */
    public $maxTimeoutSeconds = 60;

    /** @var array<string, string> e.g. ["name" => "USDC", "version" => "2"] */
    public $extra = array('name' => 'USDC', 'version' => '2');

    /** @var string human readable description of the resource */
    public $description;

    /** @var string response mime type */
    public $mimeType = 'application/json';

    /** @var string absolute URL of this resource (required for v2 `resource.url`) */
    public $resourceUrl;

    /** @var array<string, mixed> optional extensions, e.g. bazaar discovery */
    public $extensions = array();

    /**
     * @param array<string, mixed> $config keys: method, path, network, asset, payTo,
     *        amount (atomic string) OR price (USD, e.g. "$0.001"), description,
     *        resourceUrl, mimeType, scheme, maxTimeoutSeconds, extra, extensions
     */
    public function __construct(array $config)
    {
        foreach (array('method', 'path', 'network', 'asset', 'payTo', 'description') as $key) {
            if (!isset($config[$key]) || !is_string($config[$key]) || $config[$key] === '') {
                throw new \InvalidArgumentException(sprintf('RouteConfig requires a non-empty "%s"', $key));
            }
        }

        $this->method = strtoupper($config['method']);
        $this->path = $config['path'];
        $this->network = $config['network'];
        $this->asset = $config['asset'];
        $this->payTo = $config['payTo'];
        $this->description = $config['description'];

        if (isset($config['price'])) {
            $this->amount = self::amountFromUsd($config['price']);
        } elseif (isset($config['amount'])) {
            $this->amount = (string) $config['amount'];
        } else {
            throw new \InvalidArgumentException('RouteConfig requires "amount" (atomic units) or "price" (USD)');
        }
        if (!preg_match('/^[1-9][0-9]*$/', $this->amount)) {
            throw new \InvalidArgumentException('amount must be a positive integer in atomic base units');
        }

        foreach (array('scheme', 'mimeType', 'resourceUrl', 'maxTimeoutSeconds') as $opt) {
            if (isset($config[$opt])) {
                $this->{$opt} = $config[$opt];
            }
        }
        if (isset($config['extra']) && is_array($config['extra'])) {
            $this->extra = $config['extra'];
        }
        if (isset($config['extensions']) && is_array($config['extensions'])) {
            $this->extensions = $config['extensions'];
        }
    }

    /**
     * Convert a USD price to USDC atomic units (6 decimals).
     *
     * @param string|float $usd e.g. "$0.001", "0.05", 1
     * @return string atomic units, e.g. "1000"
     */
    public static function amountFromUsd($usd): string
    {
        $numeric = preg_replace('/[^0-9.]/', '', (string) $usd);
        if ($numeric === null || $numeric === '' || !is_numeric($numeric)) {
            throw new \InvalidArgumentException('price must be a USD amount like "$0.001"');
        }
        $atomic = (int) round(((float) $numeric) * 1000000);
        if ($atomic < 1) {
            throw new \InvalidArgumentException('price rounds to 0 atomic units; minimum is $0.000001');
        }

        return (string) $atomic;
    }

    /** @return array<string, mixed> one entry of PaymentRequired.accepts */
    public function paymentRequirement(): array
    {
        $requirement = array(
            'scheme' => $this->scheme,
            'network' => $this->network,
            'amount' => $this->amount,
            'asset' => $this->asset,
            'payTo' => $this->payTo,
            'maxTimeoutSeconds' => $this->maxTimeoutSeconds,
        );
        if ($this->extra !== array()) {
            $requirement['extra'] = $this->extra;
        }

        return $requirement;
    }

    /**
     * Full PaymentRequired v2 object for the PAYMENT-REQUIRED header.
     *
     * @param string|null $error optional error message explaining the 402
     * @return array<string, mixed>
     */
    public function paymentRequired(?string $error = null): array
    {
        $resource = array(
            'url' => $this->resourceUrl !== null && $this->resourceUrl !== ''
                ? $this->resourceUrl
                : $this->path,
            'description' => $this->description,
            'mimeType' => $this->mimeType,
        );

        $object = array(
            'x402Version' => 2,
            'resource' => $resource,
            'accepts' => array($this->paymentRequirement()),
        );
        if ($error !== null && $error !== '') {
            $object['error'] = $error;
        }
        if ($this->extensions !== array()) {
            $object['extensions'] = $this->extensions;
        }

        return $object;
    }
}
