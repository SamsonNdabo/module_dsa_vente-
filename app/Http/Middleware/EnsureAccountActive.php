<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureAccountActive
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->is('api/*') ? $request->user('sanctum') : $request->user();

        if ($user && ($user->compte_verrouille || $user->statut !== 'ACTIF')) {
            $user->revokeAllTokens();

            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
            }

            return response()->json(['success' => false, 'error' => 'Compte désactivé'], 403);
        }

        return $next($request);
    }
}
