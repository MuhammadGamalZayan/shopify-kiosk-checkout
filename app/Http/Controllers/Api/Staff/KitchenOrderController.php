<?php

namespace App\Http\Controllers\Api\Staff;

use App\Enums\KitchenStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyShopifyAppProxy;
use App\Http\Resources\StaffOrderResource;
use App\Models\KioskCheckout;
use App\Services\Staff\KitchenBoard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * The kitchen board: paid orders of the kitchen's branch.
 */
class KitchenOrderController extends Controller
{
    private const MAX_DAYS = 31;

    private const MAX_ORDERS = 500;

    /**
     * GET /apps/kiosk/kitchen/orders?from=2026-12-02&to=2026-12-02
     * Days are the branch's local days (config kiosk.timezone); both default to today.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $kitchen = VerifyShopifyAppProxy::kiosk($request);
        $timezone = (string) config('kiosk.timezone');

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $today = CarbonImmutable::now($timezone)->toDateString();
        $from = CarbonImmutable::createFromFormat('Y-m-d', $validated['from'] ?? $today, $timezone)->startOfDay();
        $to = CarbonImmutable::createFromFormat('Y-m-d', $validated['to'] ?? $validated['from'] ?? $today, $timezone)->endOfDay();

        abort_if($from->diffInDays($to) >= self::MAX_DAYS, 422, 'Pick at most '.self::MAX_DAYS.' days.');

        $orders = KioskCheckout::query()
            ->with('kiosk')
            ->ofBranch($kitchen->branch)
            ->whereNotNull('kitchen_status')
            ->whereBetween('created_at', [$from->utc(), $to->utc()])
            ->oldest()
            ->limit(self::MAX_ORDERS)
            ->get();

        return StaffOrderResource::collection($orders);
    }

    /**
     * POST /apps/kiosk/kitchen/orders/{uuid}/status {"status": "in_progress"}
     * (POST like the rest of the kiosk API, which goes through the App Proxy.)
     * Completed fulfils the order in Shopify and is final.
     */
    public function update(Request $request, KioskCheckout $checkout, KitchenBoard $board): StaffOrderResource
    {
        $kitchen = VerifyShopifyAppProxy::kiosk($request);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(KitchenStatus::class)],
        ]);

        $this->ensureOfBranch($checkout, $kitchen->branch);

        return StaffOrderResource::make(
            $board->move($checkout, KitchenStatus::from($validated['status']))->load('kiosk'),
        );
    }

    /**
     * POST /apps/kiosk/kitchen/orders/{uuid}/send-to-cashier — the order leaves the board
     * and waits at the cashier (Return to kitchen / Cancel / Refund). Not once completed.
     */
    public function sendToCashier(Request $request, KioskCheckout $checkout, KitchenBoard $board): StaffOrderResource
    {
        $kitchen = VerifyShopifyAppProxy::kiosk($request);
        $this->ensureOfBranch($checkout, $kitchen->branch);

        return StaffOrderResource::make($board->sendToCashier($checkout)->load('kiosk'));
    }

    private function ensureOfBranch(KioskCheckout $checkout, string $branch): void
    {
        abort_unless(KioskCheckout::query()->whereKey($checkout->id)->ofBranch($branch)->exists(), 404);
    }
}
