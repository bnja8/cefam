<?php
// Propósito: Participa en el arranque de la aplicación y registra componentes necesarios.

// Configura el inicio de la aplicación.

use App\Http\Middleware\AuthorizeRoutePermission;
use App\Http\Middleware\EnsureAccountSessionCurrent;
use App\Http\Middleware\NormalizeRutInput;
use App\Http\Middleware\NormalizePaginationUrl;
use App\Http\Middleware\ReturnPaginationFragment;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\ValidateRecordContext;
use App\Http\Middleware\ValidateSiteScopeContext;
use App\Services\Authentication\LoginAttemptCooldown;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: [
            __DIR__.'/../routes/Auth/auth.php',
            __DIR__.'/../routes/Alerts/alerts.php',
            __DIR__.'/../routes/AuthorizedPeople/authorized-people.php',
            __DIR__.'/../routes/Carts/carts.php',
            __DIR__.'/../routes/ControlledLedger/controlled-ledger.php',
            __DIR__.'/../routes/Dashboard/dashboard.php',
            __DIR__.'/../routes/DeliveryOrders/delivery-orders.php',
            __DIR__.'/../routes/Dispensations/dispensations.php',
            __DIR__.'/../routes/Inventory/inventory.php',
            __DIR__.'/../routes/Modules/users.php',
            __DIR__.'/../routes/Notifications/notifications.php',
            __DIR__.'/../routes/Patients/patients.php',
            __DIR__.'/../routes/Prescriptions/prescriptions.php',
            __DIR__.'/../routes/Professionals/professionals.php',
            __DIR__.'/../routes/Programs/programs.php',
            __DIR__.'/../routes/Reports/reports.php',
            __DIR__.'/../routes/Search/search.php',
            __DIR__.'/../routes/Supplies/supplies.php',
        ],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo('/login');
        // En web, normaliza el RUT antes de autorizar; la bitácora registra las acciones que ya pasaron el control de permisos.
        $middleware->web(append: [
            NormalizeRutInput::class,
            EnsureAccountSessionCurrent::class,
            RequirePasswordChange::class,
            AuthorizeRoutePermission::class,
            NormalizePaginationUrl::class,
            ReturnPaginationFragment::class,
        ]);
        $middleware->api(append: [
            NormalizeRutInput::class,
            EnsureAccountSessionCurrent::class,
            RequirePasswordChange::class,
        ]);
        $middleware->alias([
            'record.context' => ValidateRecordContext::class,
            'record.site-scope' => ValidateSiteScopeContext::class,
        ]);
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_AWS_ELB,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Las rutas API responden en JSON aunque el cliente no envíe Accept; las credenciales no se conservan al redirigir formularios web con errores.
        $exceptions->dontFlash(['autorizador_rut', 'autorizador_password']);
        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if (! $request->routeIs('login.store', 'api.v1.login')) {
                return null;
            }

            // Convert the framework's raw login 429 into the same server-timed wait shown by the login form.
            $retryAfter = max(1, (int) ($exception->getHeaders()['Retry-After'] ?? 60));
            app(LoginAttemptCooldown::class)->holdFor($request, $retryAfter);

            if ($request->routeIs('api.v1.login')) {
                return response()->json([
                    'message' => 'Espera antes de volver a intentar iniciar sesión.',
                    'retry_after' => $retryAfter,
                ], 423);
            }

            return redirect()->route('login')
                ->withErrors(['rut' => 'Espera antes de volver a intentar iniciar sesión.'])
                ->with('login_cooldown_until', now()->addSeconds($retryAfter)->timestamp)
                ->withInput($request->only('rut'));
        });
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, Throwable $exception): bool => $request->expectsJson()
                || $request->is('api/*'),
        );
    })->create();
