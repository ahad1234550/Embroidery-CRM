<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Each form carries a one-time value (_once). Submitting the same form twice — a double click, a slow connection,
 * or Refresh after saving — saves only once. If saving failed, the value is released so the user can try again.
 */
class PreventDuplicateSubmit
{
    public function handle(Request $request, Closure $next): Response
    {
        $once = $request->input('_once');
        if ($request->isMethodSafe() || ! is_string($once) || strlen($once) > 64) {
            return $next($request);
        }
        $key = 'once:'.$request->user()->id.':'.hash('sha256', $once);
        if (! Cache::add($key, 1, 7200)) {
            return redirect()->back()->with('warning', 'This form was already submitted, so it was not saved a second time. Check the list below.');
        }
        if (random_int(1, 200) === 1 && config('cache.default') === 'database') {
            DB::table('cache')->where('expiration', '<', time())->delete();   // keep the table of used values small
        }
        $errorsBefore = $request->session()->get('errors');
        $response = $next($request);
        if ($response->isServerError() || $response->isClientError() || ($request->session()->get('errors') !== $errorsBefore)
            || $request->session()->has('similar')) {
            Cache::forget($key);
        }

        return $response;
    }
}
