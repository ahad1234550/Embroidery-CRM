<?php

namespace App\Http\Middleware;

use App\Support\DataVersion;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/** Makes the demo marker and the data version available to every page with one query. */
class ShareSiteState
{
    public function handle(Request $request, Closure $next): Response
    {
        $settings = DB::table('app_settings')->whereIn('key', ['IsDemo', DataVersion::KEY])->pluck('value', 'key');
        View::share(['isDemo' => ($settings['IsDemo'] ?? null) === '1', 'dataVersion' => $settings[DataVersion::KEY] ?? '']);

        return $next($request);
    }
}
