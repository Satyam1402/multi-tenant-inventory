<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * This is an API-only project, so every exception - expected or not - is
 * rendered as {success, message, errors} JSON instead of Laravel's default
 * HTML error pages / mixed response shapes.
 */
class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }

    /**
     * Render an exception into an HTTP response.
     */
    public function render($request, Throwable $e)
    {
        if ($e instanceof ValidationException) {
            return $this->jsonError('The given data was invalid.', $e->errors(), 422);
        }

        if ($e instanceof AuthenticationException) {
            return $this->jsonError('Unauthenticated.', null, 401);
        }

        if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
            return $this->jsonError(
                $e->getMessage() ?: 'You do not have permission to perform this action.',
                null,
                403
            );
        }

        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return $this->jsonError('Resource not found.', null, 404);
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            return $this->jsonError('The HTTP method used is not allowed for this endpoint.', null, 405);
        }

        if ($e instanceof HttpException) {
            return $this->jsonError($e->getMessage() ?: 'An error occurred.', null, $e->getStatusCode());
        }

        Log::error('Unhandled exception', [
            'action' => 'Unhandled Exception',
            'tenant_id' => app()->bound('tenant_id') ? app('tenant_id') : null,
            'user_id' => auth()->id(),
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return $this->jsonError(
            config('app.debug') ? $e->getMessage() : 'Server Error.',
            null,
            500
        );
    }

    private function jsonError(string $message, ?array $errors, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $status);
    }
}
