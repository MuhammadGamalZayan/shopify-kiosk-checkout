<?php

namespace App\Support;

/**
 * A coupon as typed or scanned. The scanner may read a QR that holds a shop link
 * (https://shop/discount/CODE?redirect=...) instead of the bare code.
 */
final class CouponCode
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if (preg_match('~/discount/([^/?#]+)~i', $value, $match)) {
            $value = rawurldecode($match[1]);
        }

        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $value));

        return $value === '' ? null : mb_strtoupper($value);
    }
}
