<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->activo) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = 'Tu cuenta se encuentra desactivada. Contacta al administrador.';
            if ($request->expectsJson()) {
                return response()->json(['mensaje' => $message], 403);
            }

            return redirect()->route('login')->with('cuenta_inactiva', $message);
        }

        return $next($request);
    }
}
