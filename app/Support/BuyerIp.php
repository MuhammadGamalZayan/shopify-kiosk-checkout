<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The kiosk's own IP, for Shopify's Storefront-Buyer-IP header (bot protection and
 * per-buyer throttling). Requests arrive through Shopify's App Proxy, which passes the
 * visitor's address on in X-Forwarded-For.
 */
final class BuyerIp
{
    public static function of(Request $request): ?string
    {
        $forwarded = trim(explode(',', (string) $request->header('X-Forwarded-For'))[0]);

        foreach ([$forwarded, $request->ip()] as $ip) {
            if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return null;
    }
}
