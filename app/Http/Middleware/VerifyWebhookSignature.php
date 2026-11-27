<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Verifies X-Signature = hex(HMAC-SHA256(raw request body, PAYMENT_WEBHOOK_SECRET)).
 * Accepts an optional "sha256=" prefix. Uses a constant-time comparison.
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.payment.webhook_secret');

        if ($secret === '') {
            // Fail closed: never accept webhooks without a configured secret.
            Log::critical('PAYMENT_WEBHOOK_SECRET is not configured; rejecting webhook.');
            throw new HttpException(500, 'Webhook endpoint is not configured.');
        }

        $provided = (string) $request->header('X-Signature', '');
        $provided = strtolower(trim(preg_replace('/^sha256=/i', '', $provided)));

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            Log::warning('Rejected payment webhook with invalid signature', ['ip' => $request->ip()]);
            throw new UnauthorizedHttpException('HMAC-SHA256', 'Invalid webhook signature.');
        }

        return $next($request);
    }
}
