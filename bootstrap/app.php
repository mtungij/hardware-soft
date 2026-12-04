<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\EnsureCustomerApiAccountIsActive;
use App\Http\Middleware\EnsureCustomerAccountIsActive;
use App\Http\Middleware\EnsureCanUpdateCompanySettings;
use App\Http\Middleware\EnsureWarehouseEnabled;
use App\Http\Middleware\EnsureProductionAccess;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\SetCustomerPortalLocale;
use App\Http\Middleware\SetStaffLocale;
use App\Http\Middleware\EnsureSystemIsInitialized;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('customer/*') ? route('customer.login') : route('login'));
        $middleware->web(append: [
            EnsureSystemIsInitialized::class,
            SetStaffLocale::class,
        ]);

        $middleware->alias([
            'role.any' => EnsureUserHasRole::class,
            'company-settings.update' => EnsureCanUpdateCompanySettings::class,
            'warehouse.enabled' => EnsureWarehouseEnabled::class,
            'production.access' => EnsureProductionAccess::class,
            'customer.active' => EnsureCustomerAccountIsActive::class,
            'customer.api.active' => EnsureCustomerApiAccountIsActive::class,
            'customer.locale' => SetCustomerPortalLocale::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['sms_api_token']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
