<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** No form in this application sends lists, so "field[]=…" is never legitimate: such values are dropped. */
class PlainInputOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach ([$request->query, $request->request] as $bag) {
            $bag->replace(array_filter($bag->all(), fn ($v) => ! is_array($v)));
        }

        return $next($request);
    }
}
