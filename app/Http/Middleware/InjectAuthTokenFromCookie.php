
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class InjectAuthTokenFromCookie
{
    /**
     * Cookie contenant le token Sanctum.
     */
    private const COOKIE_NAME = 'auth_token';

    /**
     * Origines autorisées de l'application Web.
     */
    private const WEB_ORIGINS = [
        'https://dsa.stareheholding.com',
        'https://stareheholding.com',
        'https://www.stareheholding.com',
    ];

    /**
     * Traite la requête.
     */
    public function handle(Request $request, Closure $next): Response
    {
        /*
         * 1. IDENTIFICATION DU CLIENT WEB
         *
         * On vérifie Origin, puis Referer si Origin est absent.
         */
        $origin = $request->headers->get('Origin');

        if (!$origin) {
            $referer = $request->headers->get('Referer');

            if ($referer) {
                $scheme = parse_url($referer, PHP_URL_SCHEME);
                $host = parse_url($referer, PHP_URL_HOST);
                $port = parse_url($referer, PHP_URL_PORT);

                if ($scheme && $host) {
                    $origin = $scheme . '://' . $host;

                    if ($port) {
                        $origin .= ':' . $port;
                    }
                }
            }
        }

        /*
         * 2. REQUÊTE WEB
         *
         * Ne jamais injecter auth_token.
         * Sanctum conserve son fonctionnement SPA :
         * session Laravel + vérification CSRF.
         */
        if (
            $origin &&
            in_array(rtrim($origin, '/'), self::WEB_ORIGINS, true)
        ) {
            return $next($request);
        }

        /*
         * 3. SESSION WEB DÉJÀ AUTHENTIFIÉE
         *
         * Ne pas modifier une session existante.
         */
        if (Auth::guard('web')->check()) {
            return $next($request);
        }

        /*
         * 4. TOKEN MOBILE DÉJÀ PRÉSENT
         *
         * Si Authorization existe, on le conserve.
         */
        if ($request->headers->has('Authorization')) {
            return $next($request);
        }

        /*
         * 5. RÉCUPÉRATION DU TOKEN MOBILE
         *
         * En l'absence de Bearer, on vérifie
         * si le cookie auth_token existe.
         */
        $token = $request->cookie(self::COOKIE_NAME);

        if (is_string($token) && trim($token) !== '') {
            $request->headers->set(
                'Authorization',
                'Bearer ' . trim($token)
            );
        }

        return $next($request);
    }
}
