<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders every API error in one shape:
 *
 * {
 *   "message": "Human readable message",
 *   "errors":  { "field": ["..."] }   // only for validation-style errors
 * }
 */
class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null; // let Laravel handle non-API requests
        }

        return match (true) {
            $e instanceof ValidationException => $this->json(
                $e->getMessage(), $e->status, $e->errors()
            ),
            $e instanceof AuthenticationException => $this->json('Unauthenticated.', 401),
            $e instanceof AuthorizationException,
            $e instanceof AccessDeniedHttpException => $this->json(
                $e->getMessage() ?: 'This action is unauthorized.', 403
            ),
            $e instanceof ModelNotFoundException => $this->json('Resource not found.', 404),
            $e instanceof NotFoundHttpException => $this->json(
                $e->getPrevious() instanceof ModelNotFoundException ? 'Resource not found.' : 'Endpoint not found.', 404
            ),
            $e instanceof HttpExceptionInterface => $this->json(
                $e->getMessage() ?: 'HTTP error.', $e->getStatusCode()
            ),
            default => $this->json(
                config('app.debug') ? $e->getMessage() : 'Server error.', 500
            ),
        };
    }

    /**
     * @param  array<string, mixed>|null  $errors
     */
    private function json(string $message, int $status, ?array $errors = null): JsonResponse
    {
        $body = ['message' => $message];

        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
