<?php

use App\Http\Middleware\VerifyShopifyAppProxy;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\ThrottleRequests;

/*
| This application only serves the kiosk checkout API (routes/api.php), reached
| through the Shopify App Proxy. There are no web pages, sessions or user logins:
| every other URL answers with a JSON 404.
*/
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel runs ThrottleRequests early by priority; the per-kiosk limiters need
        // the kiosk that VerifyShopifyAppProxy resolves, so verification goes first.
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: VerifyShopifyAppProxy::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (): bool => true);
    })->create();
