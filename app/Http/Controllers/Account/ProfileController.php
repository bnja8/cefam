<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UpdatePasswordRequest;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);

        return view('profile.show', [
            'user' => $user,
            'roles' => $user->roles()->orderBy('roles.rol_id')->pluck('nombre'),
        ]);
    }

    public function updatePassword(UpdatePasswordRequest $request, AuditLogger $audit): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $data = $request->validated();

        DB::transaction(function () use ($user, $data, $audit): void {
            $user->password_hash = Hash::make($data['password']);
            $user->save();

            $audit->record('CAMBIO_CONTRASENA', 'usuarios', null, 'EXITOSO');
        });

        $request->session()->regenerate();

        return redirect()->route('profile.show')->with('status', 'Tu contraseña se actualizó correctamente.');
    }
}
