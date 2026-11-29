<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de l'assistant : un seul jeton, posé dans AGENT_API_TOKEN.
 * Sans jeton configuré, l'API n'existe pas (404).
 */
class AgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.agent.token');
        abort_if($expected === '', 404);

        $given = (string) $request->bearerToken();
        abort_unless($given !== '' && hash_equals($expected, $given), 401, 'Jeton invalide.');

        return $next($request);
    }
}
