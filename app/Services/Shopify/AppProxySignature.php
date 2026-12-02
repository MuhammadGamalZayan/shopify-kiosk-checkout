<?php

namespace App\Services\Shopify;

/**
 * Verifies the signature Shopify adds to App Proxy requests.
 *
 * Shopify's rule: take every query parameter except "signature", URL-decode it,
 * join repeated values with ",", build "key=value" strings, sort them and
 * concatenate them with no separator; the hex HMAC-SHA256 of that string with
 * the app's client secret must equal "signature".
 *
 * The raw query string is parsed by hand on purpose: PHP's own parsing keeps only
 * the last value of a repeated key and rewrites "a.b" / "a b" keys to "a_b",
 * which would change the signed message.
 */
class AppProxySignature
{
    public function __construct(private readonly string $secret) {}

    public function isValid(string $rawQueryString): bool
    {
        if ($this->secret === '') {
            return false;
        }

        $parameters = $this->parse($rawQueryString);
        $signatures = $parameters['signature'] ?? [];

        if (count($signatures) !== 1 || $signatures[0] === '') {
            return false;
        }

        unset($parameters['signature']);

        $expected = hash_hmac('sha256', $this->message($parameters), $this->secret);

        return hash_equals($expected, strtolower($signatures[0]));
    }

    /**
     * The exact string Shopify signs.
     *
     * @param  array<string, list<string>>  $parameters
     */
    public function message(array $parameters): string
    {
        $pairs = [];

        foreach ($parameters as $key => $values) {
            $pairs[] = $key.'='.implode(',', $values);
        }

        sort($pairs, SORT_STRING);

        return implode('', $pairs);
    }

    /**
     * Signs parameters the way Shopify does (used by tests and local tooling).
     *
     * @param  array<string, string|list<string>>  $parameters
     */
    public function sign(array $parameters): string
    {
        $normalised = array_map(
            fn (string|array $value): array => array_values((array) $value),
            $parameters,
        );

        return hash_hmac('sha256', $this->message($normalised), $this->secret);
    }

    /**
     * @return array<string, list<string>>
     */
    private function parse(string $rawQueryString): array
    {
        $parameters = [];

        foreach (explode('&', $rawQueryString) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $parameters[urldecode($key)][] = urldecode($value);
        }

        return $parameters;
    }
}
