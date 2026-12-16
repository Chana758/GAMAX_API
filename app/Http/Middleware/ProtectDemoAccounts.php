<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Portfolio demo: everyone shares the demo logins, so their email and password can't be changed
 * (one visitor would lock out the next). Does nothing when SHOP_DEMO is off.
 */
class ProtectDemoAccounts
{
    public function handle(Request $request, Closure $next): Response
    {
        $shared = [config('shop.demo.staff_email'), config('shop.demo.customer_email')];

        if (config('shop.demo.enabled') && in_array($request->user()?->email, $shared, true)) {
            return response()->json([
                'success' => false,
                'message' => 'The demo account is shared, so its profile and password stay as they are. Register your own account to try this.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
