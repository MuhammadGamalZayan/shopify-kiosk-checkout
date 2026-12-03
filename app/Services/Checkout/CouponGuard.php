<?php

namespace App\Services\Checkout;

use App\Enums\CheckoutStatus;
use App\Exceptions\CheckoutProblem;
use App\Models\KioskCheckout;
use App\Services\Shopify\ShopifyAdmin;
use App\Services\Shopify\ShopifyException;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a coupon's usage limits on the kiosks.
 *
 * Shopify checks a code's limits when it prices the cart, but orders made through the
 * Admin API (orderCreate) only count towards the code's usage after a while. Without
 * this, a one-time coupon could be used twice in a row on the kiosks. So the kiosk
 * orders that used the code are counted here too:
 *
 * - "Limit number of times this discount can be used in total": refused once the larger
 *   of Shopify's count and the kiosks' count reaches the limit;
 * - "Limit to one use per customer": refused when the same mobile number already
 *   used it on a kiosk (every kiosk order belongs to the kiosk's own Shopify account).
 *
 * Callers hold the coupon's lock (PlaceCheckout) so two kiosks can't pass together.
 * If Shopify can't tell us the limits, Shopify's own check still applies.
 */
class CouponGuard
{
    private const LIMITS_QUERY = <<<'GRAPHQL'
        query KioskCouponLimits($code: String!) {
          codeDiscountNodeByCode(code: $code) {
            codeDiscount {
              ... on DiscountCodeBasic { usageLimit appliesOncePerCustomer asyncUsageCount }
              ... on DiscountCodeBxgy { usageLimit appliesOncePerCustomer asyncUsageCount }
              ... on DiscountCodeFreeShipping { usageLimit appliesOncePerCustomer asyncUsageCount }
              ... on DiscountCodeApp { usageLimit appliesOncePerCustomer asyncUsageCount }
            }
          }
        }
        GRAPHQL;

    public function __construct(private readonly ShopifyAdmin $shopify) {}

    /**
     * @throws CheckoutProblem
     */
    public function check(string $code, string $phone): void
    {
        $limits = $this->limits($code);
        if ($limits === null) {
            return;
        }

        $kioskUses = KioskCheckout::query()
            ->whereRaw('UPPER(discount_code) = ?', [$code])
            ->whereNotIn('status', [CheckoutStatus::Failed, CheckoutStatus::Expired]);

        $usageLimit = $limits['usageLimit'] ?? null;
        if (is_int($usageLimit) && max((int) ($limits['asyncUsageCount'] ?? 0), (clone $kioskUses)->count()) >= $usageLimit) {
            throw new CheckoutProblem('coupon_used_up', "Coupon {$code} has already been used.");
        }

        if (($limits['appliesOncePerCustomer'] ?? false) === true && (clone $kioskUses)->where('customer_phone', $phone)->exists()) {
            throw new CheckoutProblem('coupon_already_used', "You have already used coupon {$code}.");
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function limits(string $code): ?array
    {
        try {
            $data = $this->shopify->query(self::LIMITS_QUERY, ['code' => $code]);
        } catch (ShopifyException $exception) {
            Log::warning('Kiosk could not read the coupon’s usage limits (needs the read_discounts scope)', [
                'code' => $code,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $discount = data_get($data, 'codeDiscountNodeByCode.codeDiscount');

        return is_array($discount) && $discount !== [] ? $discount : null;
    }
}
