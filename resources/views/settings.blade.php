@extends('layouts.app')
@section('title', 'Settings / About')
@section('content')
<section class="panel">
    <h2>Puffy Points</h2>
    <p>@if ($puffy === null) <strong class="bad-text">Puffy points are NOT SET.</strong> Rows with “Puffy Used” ticked cannot be finalized until a value is saved. @else <strong>Current Puffy points: {{ Num::points($puffy) }} per piece</strong> @endif</p>
    @can('admin')
        <x-form class="bar" :action="route('settings.puffy')" data-confirm="Set Puffy points to {puffy} per piece?&#10;&#10;Draft days will use the new value. Finalized days keep the value saved when they were finalized.">
            <label>New Puffy points per piece <input name="puffy" value="{{ old('puffy') }}" required inputmode="decimal" class="narrow" autocomplete="off"></label>
            <label>Notes <input name="notes" value="{{ old('notes') }}" maxlength="1000" autocomplete="off"></label>
            <button class="btn primary">Save Puffy points</button>
        </x-form>
    @endcan
    <p class="note">Final rate = stitch rate + Puffy points (only on rows with “Puffy Used” ticked). Row points = final rate × pieces.</p>
    @if ($history->isNotEmpty())
        <h2>Puffy points history</h2>
        <div class="scroll short"><table>
            <thead><tr><th>Changed at</th><th class="num">Puffy points</th><th>Notes</th><th>User</th></tr></thead>
            @foreach ($history as $h)<tr><td>{{ $h->changed_at }}</td><td class="num">{{ Num::points((int) $h->puffy_points_x100) }}</td><td class="wrap">{{ $h->notes }}</td><td>{{ $h->user_name }}</td></tr>@endforeach
        </table></div>
    @endif
</section>
<section class="panel">
    <h2>About</h2>
    @if ($guards[0] < $guards[1]) <div class="msg warn"><p>Only {{ $guards[0] }} of {{ $guards[1] }} database guards are installed. The application still enforces every rule, but the second safety net is missing. Run <code>php artisan embroidery:guards</code> on the server.</p></div> @endif
    <dl>
        <dt>Application</dt><dd>Embroidery Bonus Management System (web), version {{ config('embroidery.version') }}</dd>
        <dt>Backup file format</dt><dd>Windows program schema version 1</dd>
        <dt>Database guards</dt><dd>{{ $guards[0] }} of {{ $guards[1] }} installed</dd>
        @can('admin') <dt>Server</dt><dd>PHP {{ PHP_VERSION }}, database {{ $mysql }}, time zone {{ config('app.timezone') }}</dd> @endcan
        <dt>Stitch rate matching</dt><dd>{{ $settings['StitchRateMatchMethod'] ?? '' }}</dd>
        <dt>Rate lookup basis</dt><dd>{{ $settings['StitchRateLookupBasis'] ?? '' }}</dd>
        <dt>Bonus slab method</dt><dd>{{ $settings['BonusSlabMethod'] ?? '' }}</dd>
        <dt>Row formula</dt><dd>{{ $settings['RowFormula'] ?? '' }} (formula version {{ DailyCalculator::FORMULA_VERSION }})</dd>
    </dl>
    <p class="note">Weeks run Saturday to Friday; the bonus is normally paid the following Saturday. Points and money use exact arithmetic with two decimal places.</p>
</section>
@endsection
