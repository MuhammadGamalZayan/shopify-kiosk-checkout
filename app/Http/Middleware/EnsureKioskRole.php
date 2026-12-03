<?php

namespace App\Http\Middleware;

use App\Enums\KioskRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only when the account VerifyShopifyAppProxy matched has
 * the route's role: role:kiosk, role:cashier, role:kitchen. So a kiosk screen can't
 * settle orders and a kitchen screen can't place them.
 */
class EnsureKioskRole
{
    public function handle(Request $request, Closure $next, string $role): Response
    {
        $account = VerifyShopifyAppProxy::kiosk($request);

        if (! $account->hasRole(KioskRole::from($role))) {
            Log::warning('Kiosk API request rejected', [
                'reason' => 'wrong_role',
                'path' => $request->path(),
                'account' => $account->id,
                'role' => $account->role->value,
                'needed' => $role,
            ]);

            return response()->json(['message' => 'This account can’t open this screen.'], 403);
        }

        return $next($request);
    }
}
