<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutProblem;
use App\Services\Shopify\ShopifyAdmin;
use App\Support\Money;

/**
 * Prices the kiosk cart from Shopify itself. Nothing price-related from the browser
 * is trusted: the browser's total is only compared, to tell the customer when
 * something changed since the page was loaded.
 */
class CartPricer
{
    private const VARIANTS_QUERY = <<<'GRAPHQL'
        query KioskVariants($ids: [ID!]!) {
          nodes(ids: $ids) {
            ... on ProductVariant {
              id
              legacyResourceId
              title
              price
              availableForSale
              inventoryPolicy
              inventoryQuantity
              inventoryItem { tracked }
              product { title status }
            }
          }
        }
        GRAPHQL;

    public function __construct(private readonly ShopifyAdmin $shopify) {}

    /**
     * @param  list<array{variant_id: int, quantity: int, properties?: array<string, string>|null, note?: string|null}>  $requestedLines
     * @return array{lines: list<array<string, mixed>>, total: int}
     *
     * @throws CheckoutProblem
     */
    public function price(array $requestedLines, int $expectedTotal): array
    {
        $variantIds = array_values(array_unique(array_map(fn (array $line): int => $line['variant_id'], $requestedLines)));
        $variants = $this->fetchVariants($variantIds);

        $this->assertAvailable($requestedLines, $variants);

        $lines = [];
        $total = 0;

        foreach ($requestedLines as $line) {
            $variant = $variants[$line['variant_id']];
            $unitPrice = Money::fromDecimal((string) $variant['price']);
            $lineTotal = $unitPrice * $line['quantity'];
            $total += $lineTotal;

            $lines[] = [
                'variant_id' => $line['variant_id'],
                'quantity' => $line['quantity'],
                'title' => (string) data_get($variant, 'product.title'),
                'variant_title' => $variant['title'] === 'Default Title' ? null : (string) $variant['title'],
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'properties' => $this->cleanProperties($line['properties'] ?? []),
                'note' => $this->cleanText($line['note'] ?? null),
            ];
        }

        if ($total !== $expectedTotal) {
            throw new CheckoutProblem(
                'price_changed',
                'Some prices have changed since you opened this page. Please check your order and try again.',
            );
        }

        return ['lines' => $lines, 'total' => $total];
    }

    /**
     * @param  list<int>  $variantIds
     * @return array<int, array<string, mixed>> keyed by variant id
     */
    private function fetchVariants(array $variantIds): array
    {
        $data = $this->shopify->query(self::VARIANTS_QUERY, [
            'ids' => array_map(fn (int $id): string => "gid://shopify/ProductVariant/{$id}", $variantIds),
        ]);

        $variants = [];
        foreach ($data['nodes'] ?? [] as $node) {
            if (is_array($node) && isset($node['legacyResourceId'])) {
                $variants[(int) $node['legacyResourceId']] = $node;
            }
        }

        return $variants;
    }

    /**
     * @param  list<array<string, mixed>>  $requestedLines
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function assertAvailable(array $requestedLines, array $variants): void
    {
        $wanted = [];
        foreach ($requestedLines as $line) {
            $wanted[$line['variant_id']] = ($wanted[$line['variant_id']] ?? 0) + $line['quantity'];
        }

        $problems = [];
        $code = 'out_of_stock';

        foreach ($wanted as $variantId => $quantity) {
            $variant = $variants[$variantId] ?? null;

            if ($variant === null || data_get($variant, 'product.status') !== 'ACTIVE') {
                $code = 'variant_unavailable';
                $problems[] = ['variant_id' => $variantId, 'message' => 'An item in your order is no longer available. Please remove it.'];

                continue;
            }

            $name = (string) data_get($variant, 'product.title');

            if (! $variant['availableForSale']) {
                $problems[] = ['variant_id' => $variantId, 'message' => "{$name} is sold out."];

                continue;
            }

            $tracked = (bool) data_get($variant, 'inventoryItem.tracked');
            $available = (int) ($variant['inventoryQuantity'] ?? 0);

            if ($tracked && $variant['inventoryPolicy'] === 'DENY' && $available < $quantity) {
                $problems[] = ['variant_id' => $variantId, 'message' => "Only {$available} left of {$name}."];
            }
        }

        if ($problems !== []) {
            throw new CheckoutProblem($code, 'Some items in your order are no longer available.', $problems);
        }
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<string, string>
     */
    private function cleanProperties(array $properties): array
    {
        $clean = [];
        foreach ($properties as $name => $value) {
            $name = $this->cleanText((string) $name);
            $value = $this->cleanText(is_scalar($value) ? (string) $value : null);

            if ($name !== null && $value !== null && mb_strlen($name) <= 100) {
                $clean[$name] = $value;
            }
        }

        return $clean;
    }

    private function cleanText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));

        return $text === '' ? null : $text;
    }
}
