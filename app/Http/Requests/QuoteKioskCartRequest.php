<?php

namespace App\Http\Requests;

use App\Support\CouponCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Asking for prices before placing the order: the cart lines and, optionally, a coupon.
 * Same line rules as StoreKioskCheckoutRequest.
 */
class QuoteKioskCartRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Already proven by VerifyShopifyAppProxy (signature + active kiosk).
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['discount_code' => CouponCode::normalize($this->input('discount_code'))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $limits = config('kiosk.limits');

        return [
            'lines' => ['required', 'array', 'min:1', 'max:'.$limits['lines']],
            'lines.*' => ['required', 'array:variant_id,quantity,properties,note'],
            'lines.*.variant_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$limits['quantity_per_line']],
            'lines.*.properties' => ['nullable', 'array', 'max:10'],
            'lines.*.properties.*' => ['nullable', 'string', 'max:255'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'discount_code' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Your cart is empty.',
            'lines.max' => 'Your order has too many items.',
            'lines.*.quantity.max' => 'One of the quantities is too large.',
            'discount_code.max' => 'This coupon code is too long.',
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
            },
        ];
    }
}
