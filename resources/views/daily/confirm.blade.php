@extends('layouts.app')
@section('title', 'Confirm corrected finalization')
@section('content')
@php
    $back = route('daily', array_filter(['date' => $rec->work_date, 'employee' => $rec->employee_id, 'inactive' => request('inactive')]));
    $versions = [
        ['PREVIOUS finalized values (v'.$previous->version.', '.$previous->finalizedAt.')', $previous->attendance, $previous->totalPointsX100, Num::rupees($previous->bonusPaisa), App\Services\DailyService::slabText($previous->bonusMinX100, $previous->bonusMaxX100),
            array_map(fn ($w) => [$w->lt_number, (int) $w->pieces, (int) $w->stitch_rate_x100, (bool) $w->puffy_used, (int) $w->puffy_points_x100, (int) $w->row_points_x100], $previous->rows)],
        ['NEW values', $recalculated->attendance, $recalculated->totalPointsX100, $recalculated->canFinalize() ? Num::rupees($recalculated->bonusPaisa) : 'cannot be calculated', App\Services\DailyService::slabText($recalculated->slab?->minX100, $recalculated->slab?->maxX100),
            array_map(fn ($w) => [$w->ltNumber, $w->pieces, $w->stitchRateX100, $w->puffyUsed, $w->puffyX100, $w->rowPointsX100], $recalculated->rows)],
    ];
@endphp
<p><strong>{{ $rec->employee_name }} — {{ Dates::show($rec->work_date) }}.</strong> This day was reopened for correction and will be <strong>recalculated</strong> with the rules for {{ Dates::show($rec->work_date) }} and the <strong>current</strong> Puffy points value.</p>
<div class="split">
    @foreach ($versions as [$heading, $attendance, $points, $bonus, $slab, $rows])
        <section class="panel">
            <h2>{{ $heading }}</h2>
            <p class="totals">{{ $attendance }} Points: <b>{{ Num::points($points) }}</b> Bonus: <b>{{ $bonus }}</b>{{ $slab }}</p>
            @if ($rows)
                <div class="scroll"><table>
                    <thead><tr><th>LT</th><th class="num">Pieces</th><th class="num">Stitch rate</th><th class="num">Puffy</th><th class="num">Row points</th></tr></thead>
                    @foreach ($rows as [$lt, $pieces, $rate, $used, $puffy, $rowPoints])
                        <tr><td>{{ $lt }}</td><td class="num">{{ Num::whole($pieces) }}</td><td class="num">{{ Num::points($rate) }}</td><td class="num">{{ $used ? Num::points($puffy) : 'not used' }}</td><td class="num">{{ Num::points($rowPoints) }}</td></tr>
                    @endforeach
                </table></div>
            @endif
        </section>
    @endforeach
</div>
@if ($recalculated->canFinalize() && $paid > $earnedAfter)
    <div class="msg bad"><p><strong>WARNING:</strong> {{ Num::rupees($paid) }} has already been paid for this week, but the corrected week total would be {{ Num::rupees($earnedAfter) }}. The week would be overpaid by {{ Num::rupees($paid - $earnedAfter) }}.</p></div>
@endif
@if ($recalculated->canFinalize())
    <p>Both versions are kept in the audit trail.</p>
    <x-form class="bar" :action="route('daily.finalize', $rec->id)">
        <input type="hidden" name="confirm_recalculation" value="1"><input type="hidden" name="expected" value="{{ App\Services\DailyService::fingerprint($recalculated) }}">
        @if (request('inactive')) <input type="hidden" name="inactive" value="1"> @endif
        <button class="btn primary">Finalize with the NEW values</button><a class="btn" href="{{ $back }}">Cancel</a>
    </x-form>
@else
    <div class="msg bad">@foreach ($recalculated->errors as $e)<p>{{ $e }}</p>@endforeach</div>
    <a class="btn" href="{{ $back }}">Back</a>
@endif
@endsection
