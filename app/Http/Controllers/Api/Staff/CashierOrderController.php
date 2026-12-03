<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyShopifyAppProxy;
use App\Http\Resources\StaffOrderResource;
use App\Models\KioskCheckout;
use App\Services\Staff\CashierDesk;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * The cashier screen: new cash orders of the cashier's branch, orders the kitchen sent
 * back, and the history of closed orders.
 */
class CashierOrderController extends Controller
{
    /** Polled every few seconds; a long queue is never expected at one cashier. */
    private const MAX_ORDERS = 100;

    private const MAX_HISTORY = 300;

    private const RANGES = ['last_hour', 'today', 'yesterday', 'last_30_days'];

    /**
     * GET /apps/kiosk/cashier/orders — oldest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $cashier = VerifyShopifyAppProxy::kiosk($request);

        $orders = KioskCheckout::query()
            ->with('kiosk')
            ->ofBranch($cashier->branch)
            ->atCashier()
            ->oldest()
            ->limit(self::MAX_ORDERS)
            ->get();

        return StaffOrderResource::collection($orders);
    }

    /**
     * POST /apps/kiosk/cashier/orders/{uuid}/paid — money taken, sent to the kitchen
     * (Shopify is marked paid when the kitchen completes it).
     */
    public function paid(Request $request, KioskCheckout $checkout, CashierDesk $desk): StaffOrderResource
    {
        $cashier = VerifyShopifyAppProxy::kiosk($request);
        $this->ensureOfBranch($checkout, $cashier->branch);

        return StaffOrderResource::make($desk->markPaid($checkout, $cashier)->load('kiosk'));
    }

    /**
     * POST /apps/kiosk/cashier/orders/{uuid}/return — an order the kitchen sent back
     * goes to the kitchen again.
     */
    public function return(Request $request, KioskCheckout $checkout, CashierDesk $desk): StaffOrderResource
    {
        $cashier = VerifyShopifyAppProxy::kiosk($request);
        $this->ensureOfBranch($checkout, $cashier->branch);

        return StaffOrderResource::make($desk->returnToKitchen($checkout, $cashier)->load('kiosk'));
    }

    /**
     * POST /apps/kiosk/cashier/orders/{uuid}/cancel — cancelled and restocked in Shopify;
     * a card order the kitchen sent back is refunded there too.
     */
    public function cancel(Request $request, KioskCheckout $checkout, CashierDesk $desk): StaffOrderResource
    {
        $cashier = VerifyShopifyAppProxy::kiosk($request);
        $this->ensureOfBranch($checkout, $cashier->branch);

        return StaffOrderResource::make($desk->cancel($checkout, $cashier)->load('kiosk'));
    }

    /**
     * GET /apps/kiosk/cashier/history — closed orders of the branch (completed, cancelled,
     * refunded), most recently closed first.
     *
     *   ?number=1036                 that order, whatever the other filters say
     *   ?range=today                 last_hour | today | yesterday | last_30_days (branch's local days)
     *   &payment=cash,card           comma-separated; default both
     *   &status=completed,cancelled  comma-separated; default both (cancelled includes refunded)
     *
     * Lists are comma-separated, not payment[]=…, so the App Proxy signature stays simple.
     */
    public function history(Request $request): AnonymousResourceCollection
    {
        $cashier = VerifyShopifyAppProxy::kiosk($request);

        $validated = $request->validate([
            'number' => ['nullable', 'string', 'max:20'],
            'range' => ['nullable', Rule::in(self::RANGES)],
            'payment' => ['nullable', 'string', 'regex:/^(cash|card)(,(cash|card))*$/'],
            'status' => ['nullable', 'string', 'regex:/^(completed|cancelled)(,(completed|cancelled))*$/'],
        ]);

        $query = KioskCheckout::query()
            ->with('kiosk')
            ->ofBranch($cashier->branch)
            ->whereNotNull('shopify_order_id')
            ->limit(self::MAX_HISTORY)
            ->orderByRaw('COALESCE(cancelled_at, fulfilled_at) DESC');

        $number = preg_replace('/\D/', '', (string) ($validated['number'] ?? ''));

        if ($number !== '') {
            $query->where('shopify_order_name', 'like', "%{$number}%")
                ->where(fn (Builder $closed) => $closed->whereNotNull('cancelled_at')->orWhere('kitchen_status', 'completed'));

            return StaffOrderResource::collection($query->get());
        }

        [$from, $to] = $this->rangeBounds($validated['range'] ?? 'today');
        $payments = explode(',', $validated['payment'] ?? 'cash,card');
        $statuses = explode(',', $validated['status'] ?? 'completed,cancelled');

        $query->whereIn('payment_method', $payments)
            ->where(function (Builder $closed) use ($statuses, $from, $to): void {
                if (in_array('completed', $statuses, true)) {
                    $closed->orWhere(fn (Builder $done) => $done->where('kitchen_status', 'completed')
                        ->whereNull('cancelled_at')
                        ->whereBetween('fulfilled_at', [$from, $to]));
                }
                if (in_array('cancelled', $statuses, true)) {
                    $closed->orWhereBetween('cancelled_at', [$from, $to]);
                }
            });

        return StaffOrderResource::collection($query->get());
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} in UTC
     */
    private function rangeBounds(string $range): array
    {
        $now = CarbonImmutable::now((string) config('kiosk.timezone'));

        [$from, $to] = match ($range) {
            'last_hour' => [$now->subHour(), $now],
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'last_30_days' => [$now->subDays(30), $now],
            default => [$now->startOfDay(), $now],
        };

        return [$from->utc(), $to->utc()];
    }

    private function ensureOfBranch(KioskCheckout $checkout, string $branch): void
    {
        $visible = KioskCheckout::query()
            ->whereKey($checkout->id)
            ->ofBranch($branch)
            ->whereNotNull('shopify_order_id')
            ->exists();

        abort_unless($visible, 404);
    }
}
