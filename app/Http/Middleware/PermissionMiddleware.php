<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PermissionMiddleware
{
    // Accepte permission:a|b et permission:a,b (l'une des deux suffit).
    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['success' => false, 'error' => 'Non authentifié'], 401);
        }

        if ($user->role?->code === 'SUPER_ADMIN') {
            return $next($request);
        }

        $requises = array_filter(array_map('trim', explode('|', implode('|', $permissions))));
        $token = $user->currentAccessToken();

        foreach ($requises as $permission) {
            // Le rôle ET le token doivent autoriser l'action.
            if ($user->hasPermission($permission) && (!$token || $user->tokenCan($permission))) {
                return $next($request);
            }
        }

        Log::warning('Permission refusée', [
            'user_id' => $user->id,
            'route' => $request->path(),
            'requises' => $requises,
            'ip' => $request->ip(),
        ]);

        return response()->json(['success' => false, 'error' => 'Accès non autorisé'], 403);
    }
}
