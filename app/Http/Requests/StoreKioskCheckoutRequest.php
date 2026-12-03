<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Http\Middleware\VerifyShopifyAppProxy;
use App\Support\CouponCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The only data the kiosk page sends. Prices are not accepted at all; the
 * expected total is just compared with Shopify's real total (after discounts), and
 * the coupon is only a code: Shopify decides what it is worth.
 */
class StoreKioskCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Already proven by VerifyShopifyAppProxy (signature + active kiosk).
        return true;
    }

    protected function prepareForValidation(): void
    {
        $customer = (array) $this->input('customer', []);

        $this->merge([
            'customer' => [
                'name' => $this->cleanName($customer['name'] ?? null),
                'phone' => $this->cleanPhone($customer['phone'] ?? null),
            ],
            'discount_code' => CouponCode::normalize($this->input('discount_code')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $limits = config('kiosk.limits');

        return [
            'idempotency_key' => ['required', 'uuid'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'customer' => ['required', 'array:name,phone'],
            'customer.name' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[\pL\pM][\pL\pM .\'\-]*$/u'],
            'customer.phone' => ['required', 'string', 'regex:/^01[0125]\d{8}$/'],
            'lines' => ['required', 'array', 'min:1', 'max:'.$limits['lines']],
            'lines.*' => ['required', 'array:variant_id,quantity,properties,note'],
            'lines.*.variant_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$limits['quantity_per_line']],
            'lines.*.properties' => ['nullable', 'array', 'max:10'],
            'lines.*.properties.*' => ['nullable', 'string', 'max:255'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'expected_total' => ['required', 'integer', 'min:0'],
            'currency' => ['required', 'string', Rule::in([config('kiosk.currency')])],
            'discount_code' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer.name.required' => 'Please enter your name.',
            'customer.name.min' => 'Please enter your name.',
            'customer.name.regex' => 'Please use letters only in your name.',
            'customer.phone.required' => 'Please enter your mobile number.',
            'customer.phone.regex' => 'Please enter a valid Egyptian mobile number (01XXXXXXXXX).',
            'lines.required' => 'Your cart is empty.',
            'lines.max' => 'Your order has too many items.',
            'lines.*.quantity.max' => 'One of the quantities is too large.',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $total = collect((array) $this->input('lines'))->sum(fn ($line) => (int) data_get($line, 'quantity'));
                if ($total > config('kiosk.limits.total_quantity')) {
                    $validator->errors()->add('lines', 'Your order has too many items.');
                }

                $wantsCard = $this->input('payment_method') === PaymentMethod::Card->value;
                if ($wantsCard && VerifyShopifyAppProxy::kiosk($this)->paymob_terminal_id === null) {
                    $validator->errors()->add('payment_method', 'Card payments aren’t available on this kiosk. Please pay at the cashier.');
                }
            },
        ];
    }

    private function cleanName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * Arabic-Indic / Persian digits → 0-9, then digits only.
     */
    private function cleanPhone(mixed $phone): ?string
    {
        if (! is_string($phone) && ! is_int($phone)) {
            return null;
        }

        $latin = strtr((string) $phone, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        return (string) preg_replace('/\D+/', '', $latin);
    }
}
