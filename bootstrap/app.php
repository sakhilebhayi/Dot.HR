<?php

use App\Http\Middleware\CaptureAuditContext;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // Sent by the browser, not by a form: it carries no session and changes nothing.
        $middleware->validateCsrfTokens(except: ['csp-report']);
        // R-50: after the session has started, so the signed-in person and their current company are known.
        // R-81: between the two, a signed-in person's companies follow InfoDot during the session (off unless
        // DOTCONNECT_ENABLED; it does nothing for a guest). After the audit context, so a membership change it makes is
        // logged like any other made during a request; before the company check, so that check reads a workspace the
        // person still has, and never runs at all for a company held closed because InfoDot could not be asked.
        $middleware->web(append: [CaptureAuditContext::class, FollowBusinessContext::class, EnsureCompanyEntitled::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
