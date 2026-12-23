<?php

use App\Domain\Ledger\LedgerConflict;
use App\Http\Middleware\RequestContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestContext::class);
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
        $exceptions->respond(function (Response $response, Throwable $error, Request $request): Response {
            if (! $request->is('api', 'api/*')) {
                return $response;
            }

            $status = $response->getStatusCode();
            $original = json_decode((string) $response->getContent(), true);
            [$code, $message] = match ($status) {
                401 => ['unauthenticated', 'Sign in to continue.'],
                403 => ['forbidden', 'You do not have access.'],
                404 => ['not_found', 'The resource was not found.'],
                405 => ['method_not_allowed', 'This method is not allowed.'],
                409 => ['conflict', 'The request conflicts with current data.'],
                419 => ['csrf_mismatch', 'Refresh and try again.'],
                422 => ['validation_failed', 'Check the submitted fields.'],
                429 => ['rate_limited', 'Too many requests. Try again later.'],
                default => ['request_failed', 'The request could not be completed.'],
            };
            if ($status === 409 && $error instanceof LedgerConflict) {
                $message = $error->getMessage();
            }
            $id = $request->attributes->get('request_id') ?? (string) Str::uuid();
            $headers = $response->headers->all();
            unset($headers['content-type'], $headers['content-length']);
            $headers['x-request-id'] = $id;
            $body = ['message' => $message, 'code' => $code, 'request_id' => $id];
            if ($status === 422 && isset($original['errors'])) {
                $body['errors'] = $original['errors'];
            }

            return response()->json($body, $status, $headers);
        });
    })->create();
