<?php

use App\Core\BusinessRuleException;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\PlainInputOnly;
use App\Http\Middleware\PreventDuplicateSubmit;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ShareSiteState;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([SecurityHeaders::class, PlainInputOnly::class]);
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');
        // Everything behind the sign-in: AuthenticateSession ends other sessions when a password changes.
        $middleware->group('app', ['auth', AuthenticateSession::class, EnsureAccountReady::class, ShareSiteState::class, 'throttle:writes', PreventDuplicateSubmit::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(BusinessRuleException::class);
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation']);

        $explain = fn (Request $request, array $messages) => redirect()->back()
            ->withInput($request->except(['current_password', 'password', 'password_confirmation', '_once', '_token']))->withErrors($messages);

        $exceptions->render(fn (BusinessRuleException $e, Request $request) => $explain($request, $e->messages));
        // A database guard refused the change (error 1644): its message is already written for the user.
        $exceptions->render(fn (QueryException $e, Request $request) => ($e->errorInfo[1] ?? null) === 1644 ? $explain($request, [$e->errorInfo[2]]) : null);
        $exceptions->render(fn (QueryException $e, Request $request) => in_array($e->errorInfo[1] ?? null, [1205, 1213], true)
            ? $explain($request, ['The system is busy (for example, a backup is being restored). Nothing was saved. Please try again in a minute.']) : null);
        $exceptions->render(fn (HttpException $e, Request $request) => $e->getStatusCode() === 419 && ! $request->expectsJson()
            ? ($request->user() ? redirect()->back() : redirect()->route('login'))->withErrors('The page was open too long and expired. Nothing was saved. Please try again.') : null);
    })->create();
