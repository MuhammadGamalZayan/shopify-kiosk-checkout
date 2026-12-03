<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutProblem;
use App\Services\Shopify\ShopifyException;
use App\Services\Shopify\ShopifyStorefront;
use App\Support\Money;
use Illuminate\Support\Facades\Log;

/**
 * Lets Shopify itself work out the discounts of a kiosk cart.
 *
 * A throwaway Storefront API cart is created with the same lines (and their properties,
 * which apps such as free-gift apps may look at) and the coupon. Shopify applies the
 * code, the automatic discounts and the app (Function) discounts exactly as at the online
 * checkout, and says per line how much each one took off. Nothing about discounts is
 * decided here, and nothing is taken from the browser.
 */
class DiscountPricer
{
    private const LINE_KEY = '_kiosk_line';

    private const ALLOCATIONS = <<<'GRAPHQL'
        discountAllocations(lineLevelOnly: false) {
          discountedAmount { amount }
          ... on CartCodeDiscountAllocation { code }
          ... on CartAutomaticDiscountAllocation { title }
          ... on CartCustomDiscountAllocation { title }
        }
        GRAPHQL;

    private const CART_CREATE = <<<'GRAPHQL'
        mutation KioskPriceCart($input: CartInput!) {
          cartCreate(input: $input) {
            cart {
              discountCodes { code applicable }
              cost { totalAmount { amount currencyCode } }
              lines(first: 100) {
                nodes {
                  quantity
                  attribute(key: "_kiosk_line") { value }
                  ... on CartLine { %1$s }
                  ... on ComponentizableCartLine { %1$s }
                }
              }
            }
            userErrors { field message code }
            warnings { code message target }
          }
        }
        GRAPHQL;

    /**
     * Why Shopify didn't take the code (CartWarningCode), in the customer's words.
     */
    private const REASONS = [
        'DISCOUNT_NOT_FOUND' => 'Coupon %s doesn’t exist. Please check the code.',
        'DISCOUNT_CURRENTLY_INACTIVE' => 'Coupon %s isn’t active right now.',
        'DISCOUNT_USAGE_LIMIT_REACHED' => 'Coupon %s has already been used.',
        'DISCOUNT_CUSTOMER_USAGE_LIMIT_REACHED' => 'Coupon %s has already been used.',
        'DISCOUNT_NO_ENTITLED_LINE_ITEMS' => 'Coupon %s doesn’t apply to the items in your order.',
        'DISCOUNT_PURCHASE_NOT_IN_RANGE' => 'Your order doesn’t reach the amount needed for coupon %s.',
        'DISCOUNT_QUANTITY_NOT_IN_RANGE' => 'Your order doesn’t have the number of items needed for coupon %s.',
        'DISCOUNT_CUSTOMER_NOT_ELIGIBLE' => 'Coupon %s is for specific customers only.',
        'DISCOUNT_ELIGIBLE_CUSTOMER_MISSING' => 'Coupon %s is for specific customers only.',
    ];

    public function __construct(private readonly ShopifyStorefront $storefront) {}

    /**
     * @param  list<array<string, mixed>>  $lines  priced lines from CartPricer (line_total = before discounts)
     * @return array{lines: list<array<string, mixed>>, subtotal: int, discounts: list<array{label: string, code: string|null, amount: int}>, discount_total: int, total: int, coupon: array{code: string, applied: bool, message: string|null}|null}
     *
     * @throws CheckoutProblem when Shopify can't be asked
     */
    public function apply(array $lines, ?string $code, ?string $buyerIp = null): array
    {
        $subtotal = array_sum(array_column($lines, 'line_total'));

        if (! $this->storefront->isConfigured()) {
            if ($code !== null) {
                throw new CheckoutProblem('coupons_unavailable', 'Coupons can’t be used on this kiosk yet.');
            }

            return $this->result($lines, $subtotal, [], null);
        }

        try {
            $data = $this->storefront->send(sprintf(self::CART_CREATE, self::ALLOCATIONS), [
                'input' => $this->cartInput($lines, $code),
            ], $buyerIp);
        } catch (ShopifyException $exception) {
            Log::error('Kiosk could not price the cart with Shopify discounts', [
                'error' => $exception->getMessage(),
                'details' => $exception->details,
            ]);

            throw new CheckoutProblem('pricing_unavailable', 'We couldn’t check the prices right now. Please try again in a moment.');
        }

        $payload = (array) data_get($data, 'cartCreate', []);
        $cart = data_get($payload, 'cart');

        if (! is_array($cart)) {
            Log::error('Shopify refused the kiosk pricing cart', ['errors' => data_get($payload, 'userErrors')]);

            throw new CheckoutProblem('pricing_unavailable', 'We couldn’t check the prices right now. Please try again in a moment.');
        }

        $allocations = $this->allocationsByLine($cart);
        $priced = [];
        foreach ($lines as $index => $line) {
            $lineDiscounts = $allocations[$index] ?? [];
            // Never more than the line itself costs.
            $discount = min($line['line_total'], array_sum(array_column($lineDiscounts, 'amount')));
            $priced[] = [...$line, 'discount' => $discount, 'discounts' => $lineDiscounts];
        }

        $result = $this->result($priced, $subtotal, $this->summary($allocations), $this->coupon($cart, (array) ($payload['warnings'] ?? []), $code));

        $shopifyTotal = data_get($cart, 'cost.totalAmount.amount');
        if (is_string($shopifyTotal) && $this->minor($shopifyTotal) !== $result['total']) {
            // Seen only if Shopify kept a discount off the lines (should not happen).
            Log::warning('Kiosk discount total differs from Shopify’s cart total', [
                'ours' => $result['total'],
                'shopify' => $this->minor($shopifyTotal),
            ]);
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function cartInput(array $lines, ?string $code): array
    {
        $input = [
            'lines' => array_map(function (array $line, int $index): array {
                $attributes = [['key' => self::LINE_KEY, 'value' => (string) $index]];
                foreach ($line['properties'] ?? [] as $name => $value) {
                    $attributes[] = ['key' => (string) $name, 'value' => (string) $value];
                }

                return [
                    'merchandiseId' => "gid://shopify/ProductVariant/{$line['variant_id']}",
                    'quantity' => $line['quantity'],
                    'attributes' => $attributes,
                ];
            }, $lines, array_keys($lines)),
            'buyerIdentity' => ['countryCode' => (string) config('kiosk.discounts.country')],
        ];

        if ($code !== null) {
            $input['discountCodes'] = [$code];
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $cart
     * @return array<int, list<array{label: string, code: string|null, amount: int}>> keyed by our line index
     */
    private function allocationsByLine(array $cart): array
    {
        $byLine = [];
        foreach ((array) data_get($cart, 'lines.nodes', []) as $node) {
            $index = data_get($node, 'attribute.value');
            if (! is_numeric($index)) {
                continue;
            }

            foreach ((array) ($node['discountAllocations'] ?? []) as $allocation) {
                $amount = $this->minor((string) data_get($allocation, 'discountedAmount.amount', '0'));
                if ($amount <= 0) {
                    continue;
                }

                $code = isset($allocation['code']) ? strtoupper((string) $allocation['code']) : null;
                $byLine[(int) $index][] = [
                    'label' => $code !== null ? "Coupon {$code}" : (string) ($allocation['title'] ?? 'Discount'),
                    'code' => $code,
                    'amount' => $amount,
                ];
            }
        }

        return $byLine;
    }

    /**
     * One entry per discount, added up over the lines, the coupon last.
     *
     * @param  array<int, list<array{label: string, code: string|null, amount: int}>>  $allocations
     * @return list<array{label: string, code: string|null, amount: int}>
     */
    private function summary(array $allocations): array
    {
        $summary = [];
        foreach ($allocations as $lineAllocations) {
            foreach ($lineAllocations as $allocation) {
                $key = $allocation['label'];
                $summary[$key] ??= [...$allocation, 'amount' => 0];
                $summary[$key]['amount'] += $allocation['amount'];
            }
        }

        usort($summary, fn (array $a, array $b): int => ($a['code'] !== null) <=> ($b['code'] !== null));

        return array_values($summary);
    }

    /**
     * @param  array<string, mixed>  $cart
     * @param  list<array<string, mixed>>  $warnings
     * @return array{code: string, applied: bool, message: string|null}|null
     */
    private function coupon(array $cart, array $warnings, ?string $code): ?array
    {
        if ($code === null) {
            return null;
        }

        $applied = collect((array) ($cart['discountCodes'] ?? []))
            ->contains(fn ($entry): bool => strcasecmp((string) data_get($entry, 'code'), $code) === 0 && data_get($entry, 'applicable') === true);

        if ($applied) {
            return ['code' => $code, 'applied' => true, 'message' => null];
        }

        $reason = collect($warnings)
            ->map(fn ($warning): string => (string) data_get($warning, 'code'))
            ->first(fn (string $warning): bool => isset(self::REASONS[$warning]));

        return [
            'code' => $code,
            'applied' => false,
            'message' => sprintf(self::REASONS[$reason] ?? 'Coupon %s can’t be used for this order.', $code),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array{label: string, code: string|null, amount: int}>  $discounts
     * @param  array{code: string, applied: bool, message: string|null}|null  $coupon
     * @return array{lines: list<array<string, mixed>>, subtotal: int, discounts: list<array{label: string, code: string|null, amount: int}>, discount_total: int, total: int, coupon: array{code: string, applied: bool, message: string|null}|null}
     */
    private function result(array $lines, int $subtotal, array $discounts, ?array $coupon): array
    {
        $lines = array_map(fn (array $line): array => $line + ['discount' => 0, 'discounts' => []], $lines);
        $discountTotal = array_sum(array_column($lines, 'discount'));

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discounts' => $discounts,
            'discount_total' => $discountTotal,
            'total' => $subtotal - $discountTotal,
            'coupon' => $coupon,
        ];
    }

    /**
     * Storefront amounts look like "150.0" or "42.75".
     */
    private function minor(string $amount): int
    {
        return Money::fromDecimal(number_format((float) $amount, 2, '.', ''));
    }
}
