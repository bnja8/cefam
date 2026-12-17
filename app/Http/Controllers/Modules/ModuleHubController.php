<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Modules\ModuleNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ModuleHubController extends Controller
{
    public function show(string $module, Request $request, ModuleNavigation $navigation): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);

        return redirect()->to($navigation->firstUrlForModule($module, $user));
    }
}
