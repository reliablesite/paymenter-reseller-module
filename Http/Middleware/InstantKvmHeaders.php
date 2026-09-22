<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class InstantKvmHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (AuthenticationException $e) {
            $response = new JsonResponse(['error' => 'Please sign in again.'], 401);
        } catch (TokenMismatchException $e) {
            $response = new JsonResponse(['error' => 'Session expired. Reopen the console from your service.'], 419);
        } catch (HttpExceptionInterface $e) {
            $response = new JsonResponse(['error' => 'Instant KVM request denied or unavailable.'], $e->getStatusCode(), $e->getHeaders());
        }
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
