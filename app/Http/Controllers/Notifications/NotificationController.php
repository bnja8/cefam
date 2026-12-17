<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Services\Records\RecordAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function index(Request $request, RecordAccessService $recordAccess): JsonResponse
    {
        $userNotifications = DB::table('notificaciones')
            ->where('usuario_rut', Auth::id());

        return response()->json(['data' => [
            'notifications' => (clone $userNotifications)
                ->orderByDesc('created_at')
                ->orderByDesc('notificacion_id')
                ->limit(10)
                ->get([
                    'notificacion_id',
                    'public_id',
                    'tipo',
                    'titulo',
                    'mensaje',
                    'accion_texto',
                    'accion_url',
                    'leida_at',
                    'created_at',
                ])->map(function (object $notification) use ($request, $recordAccess): object {
                    if (! is_string($notification->public_id) || $notification->public_id === '') {
                        $notification->open_url = null;

                        return $notification;
                    }

                    $route = $request->routeIs('api.*') ? 'api.v1.notifications.open' : 'notifications.open';
                    $notification->open_url = $recordAccess->signedRoute(
                        $route,
                        'notificaciones',
                        (string) $notification->public_id,
                        ['notificationPublicId' => $notification->public_id],
                        $request
                    );

                    return $notification;
                }),
            'total' => (clone $userNotifications)->count(),
            'unread' => (clone $userNotifications)->whereNull('leida_at')->count(),
        ]]);
    }

    public function openJson(string $notificationPublicId, Request $request, RecordAccessService $recordAccess): JsonResponse
    {
        $notification = DB::table('notificaciones')
            ->where('public_id', $notificationPublicId)
            ->where('usuario_rut', Auth::id())
            ->first(['notificacion_id', 'public_id', 'leida_at', 'accion_url']);

        abort_unless($notification, 404);

        if ($notification->leida_at === null) {
            DB::table('notificaciones')
                ->where('notificacion_id', $notification->notificacion_id)
                ->where('usuario_rut', Auth::id())
                ->whereNull('leida_at')
                ->update(['leida_at' => now()]);
        }

        $actionUrl = $this->signedActionUrl($notification->accion_url, $request, $recordAccess);
        abort_unless(
            is_string($actionUrl)
                && str_starts_with($actionUrl, '/')
                && ! str_starts_with($actionUrl, '//'),
            404
        );

        return response()->json(['data' => ['action_url' => $actionUrl]]);
    }

    public function open(string $notificationPublicId, Request $request, RecordAccessService $recordAccess): RedirectResponse
    {
        $notification = DB::table('notificaciones')
            ->where('public_id', $notificationPublicId)
            ->where('usuario_rut', Auth::id())
            ->first(['notificacion_id', 'public_id', 'leida_at', 'accion_url']);

        abort_unless($notification, 404);

        if ($notification->leida_at === null) {
            DB::table('notificaciones')
                ->where('notificacion_id', $notification->notificacion_id)
                ->where('usuario_rut', Auth::id())
                ->whereNull('leida_at')
                ->update(['leida_at' => now()]);
        }

        $actionUrl = $this->signedActionUrl($notification->accion_url, $request, $recordAccess);
        abort_unless(
            is_string($actionUrl)
                && str_starts_with($actionUrl, '/')
                && ! str_starts_with($actionUrl, '//'),
            404
        );

        return redirect($actionUrl);
    }

    public function markAllRead(): RedirectResponse|JsonResponse
    {
        DB::table('notificaciones')
            ->where('usuario_rut', Auth::id())
            ->whereNull('leida_at')
            ->update(['leida_at' => now()]);

        return request()->expectsJson()
            ? response()->json(['data' => ['message' => 'Notificaciones marcadas como leídas.']])
            : back()->with('status', 'Notificaciones marcadas como leídas.');
    }

    private function signedActionUrl(?string $actionUrl, Request $request, RecordAccessService $recordAccess): string
    {
        abort_unless(
            is_string($actionUrl)
                && str_starts_with($actionUrl, '/')
                && ! str_starts_with($actionUrl, '//'),
            404
        );

        $path = parse_url($actionUrl, PHP_URL_PATH);
        if (is_string($path) && preg_match('#^/alertas/([^/]+)$#', $path, $matches) === 1) {
            $publicId = $matches[1];
            if (ctype_digit($publicId)) {
                $publicId = (string) DB::table('alertas')->where('alerta_id', (int) $publicId)->value('public_id');
            }
            abort_unless($publicId !== '', 404);

            return $recordAccess->signedRoute(
                'alerts.show',
                'alertas',
                $publicId,
                ['alertPublicId' => $publicId],
                $request
            );
        }

        return $actionUrl;
    }
}
