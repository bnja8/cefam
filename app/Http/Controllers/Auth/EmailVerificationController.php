<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Notifications\EmailContactService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailVerificationController extends Controller
{
    public function show(string $token, EmailContactService $contacts): View
    {
        abort_unless($contacts->hasValidToken($token), 404);

        return view('auth.verify-email', ['token' => $token]);
    }

    public function verify(Request $request, string $token, EmailContactService $contacts): RedirectResponse
    {
        abort_unless($contacts->verify($token), 404);

        return redirect()->route('login')->with('status', 'Correo electrónico confirmado correctamente.');
    }
}
