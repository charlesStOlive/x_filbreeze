<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Une route est fermée tant qu'on n'a pas décidé de l'ouvrir : sans contrôle à elle (connexion, jeton, lien signé) et
 * absente de config/public-routes.php, elle demande un compte qui entre dans l'administration. Un compte de l'espace
 * EXT n'y suffit pas. Placé dans les groupes `web` et `api` (bootstrap/app.php).
 */
class ClosedByDefault
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $route instanceof Route || self::hasOwnCheck($route) || self::isPublic($route)) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException(redirectTo: $request->expectsJson() ? null : route('filament.admin.auth.login'));
        }

        abort_unless($user->canAccessPanel(Filament::getPanel('admin')), 403);

        return $next($request);
    }

    public static function isPublic(Route $route): bool
    {
        return Str::is(array_keys(config('public-routes')), $route->uri());
    }

    public static function hasOwnCheck(Route $route): bool
    {
        foreach (app('router')->gatherRouteMiddleware($route) as $middleware) {
            $class = is_string($middleware) ? Str::before($middleware, ':') : null;

            if ($class !== null && (is_a($class, Authenticate::class, true) || is_a($class, ValidateSignature::class, true))) {
                return true;
            }
        }

        return false;
    }
}
