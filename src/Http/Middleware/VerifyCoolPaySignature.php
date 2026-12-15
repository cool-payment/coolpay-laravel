<?php

declare(strict_types=1);

namespace CoolPay\Laravel\Http\Middleware;

use Closure;
use CoolPay\Laravel\Http\CallbackVerifier;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `coolpay.signature`: lets a request through only when it is a CoolPay callback with a valid
 * signature (401 otherwise, 400 for a malformed body). The verified payload is in
 * `$request->attributes->get('coolpay_callback')`. For your own callback route; the package route
 * verifies by itself.
 */
final class VerifyCoolPaySignature
{
    public function __construct(private readonly CallbackVerifier $verifier)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->verifier->verify($request);

        return $next($request);
    }
}
