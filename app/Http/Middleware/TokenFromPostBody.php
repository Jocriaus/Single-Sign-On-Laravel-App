<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets /userinfo take the access token in a POST form field (RFC 6750 section 2.2) when there is no header. */
class TokenFromPostBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->post('access_token');

        if ($request->isMethod('POST') && ! $request->headers->has('Authorization') && is_string($token) && $token !== '') {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return $next($request);
    }
}
