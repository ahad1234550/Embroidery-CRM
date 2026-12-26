@extends('layouts.app')
@section('title', 'Daily Bonus & Attendance')
@php
    $to = fn (array $over) => route('daily', array_filter($over + ['date' => $date, 'inactive' => $inactive ? 1 : null, 'employee' => $selected?->employeeId]));
@endphp
@section('content')
<form method="GET" class="bar filters">
    <a class="btn" href="{{ $to(['date' => Dates::addDays($date, -1)]) }}" title="Previous day" aria-label="Previous day">‹</a>
    <label>Date <input type="date" name="date" value="{{ $date }}" data-autosubmit></label>
    <a class="btn" href="{{ $to(['date' => Dates::addDays($date, 1)]) }}" title="Next day" aria-label="Next day">›</a>
    <label class="check"><input type="checkbox" name="inactive" value="1" @checked($inactive) data-autosubmit> Include inactive employees</label>
    @if ($selected) <input type="hidden" name="employee" value="{{ $selected->employeeId }}"> @endif
    <noscript><button class="btn">Show</button></noscript>
    <span class="note">Draft totals use the rules for this date and the current Puffy points; finalized days show their saved values.</span>
</form>

@if (! $day)
    <p class="empty">No active employees. <a href="{{ route('employees.create') }}">Add an employee</a> first.</p>
@else
<div class="scroll short" id="people">
    <table class="stack">
        <thead><tr><th>Employee</th><th>Attendance</th><th class="num">LT rows</th><th class="num">Pieces</th><th class="num">Points</th><th class="num">Daily bonus</th><th>Status</th><th>Problems</th></tr></thead>
        @foreach ($day as $s)
            <tr @class(['sel' => $selected?->employeeId === $s->employeeId, 'unrec' => $s->attendance === null, 'dim' => $s->attendance === 'Absent']) data-href="{{ $to(['employee' => $s->employeeId]) }}">
                <td><a href="{{ $to(['employee' => $s->employeeId]) }}" @if ($selected?->employeeId === $s->employeeId) aria-current="true" @endif>{{ $s->employeeName }}</a>{{ $s->employeeActive ? '' : ' [inactive]' }}</td>
                <td class="att">
                    @if ($s->isFinalized)
                        {{ $s->attendanceText() }}
                    @else
                        <x-form :action="route('daily.attendance')" :once="false">
                            <input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="employee" value="{{ $s->employeeId }}">
                            @if ($inactive) <input type="hidden" name="inactive" value="1"> @endif
                            <button name="status" value="Present" @class(['seg', 'on' => $s->attendance === 'Present']) aria-pressed="{{ $s->attendance === 'Present' ? 'true' : 'false' }}" aria-label="Mark {{ $s->employeeName }} Present">Present</button><button name="status" value="Absent" @class(['seg', 'off' => $s->attendance === 'Absent']) aria-pressed="{{ $s->attendance === 'Absent' ? 'true' : 'false' }}" aria-label="Mark {{ $s->employeeName }} Absent">Absent</button>
                        </x-form>
                        @if ($s->attendance === null) <span class="unrec-text">Not recorded</span> @endif
                    @endif
                </td>
                <td class="num">{{ Num::whole($s->rowCount) }}</td><td class="num">{{ Num::whole($s->totalPieces) }}</td><td class="num">{{ Num::points($s->totalPointsX100) }}</td>
                <td class="num">{{ $s->bonusPaisa === null ? '—' : Num::rupees($s->bonusPaisa) }}</td>
                <td><span @class(['tag', 'ok' => $s->isFinalized])>{{ $s->status }}</span></td>
                <td @class(['wrap', 'long' => $s->attendance !== null && $s->problems, 'bad-text' => $s->attendance !== null])>{{ implode(' ', $s->problems) }}</td>
            </tr>
        @endforeach
    </table>
</div>
<div class="bar">
    @if ($unrecorded)
        <x-form :action="route('daily.mark-present')" data-confirm="Mark all {{ $unrecorded }} employee(s) whose attendance is not recorded as Present for {{ Dates::show($date) }}?">
            <input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="employee" value="{{ $selected?->employeeId }}">@if ($inactive) <input type="hidden" name="inactive" value="1"> @endif
            <button class="btn">Mark the {{ $unrecorded }} not recorded as Present</button>
        </x-form>
    @endif
    <x-form :action="route('daily.finalize-day')" data-confirm="Finalize every draft employee day for {{ Dates::show($date) }}?&#10;&#10;Days with problems (missing attendance, missing rates, no matching slab, absent with rows) will be left as Draft and listed.&#10;&#10;Days reopened for correction are not included: finalize each of them with 'Finalize selected' to confirm the recalculation.">
        <input type="hidden" name="expected" value="{{ App\Services\DailyService::dayFingerprint($day) }}"><input type="hidden" name="date" value="{{ $date }}"><input type="hidden" name="employee" value="{{ $selected?->employeeId }}">@if ($inactive) <input type="hidden" name="inactive" value="1"> @endif
        <button class="btn">Finalize whole day</button>
    </x-form>
</div>

<section class="panel" id="work">
@if (! $selected)
    <p class="empty">Select an employee above.</p>
@elseif ($selected->recordId === null)
    <h2>{{ $selected->employeeName }} — attendance not recorded</h2>
    <p class="empty">Mark Present to enter work.</p>
@else
    <div class="bar head">
        <h2>{{ $selected->employeeName }} — {{ Dates::show($date) }} — {{ $selected->status }}@if ($snapshot) <small>(locked; saved {{ $snapshot->finalizedAt }})</small>@else — {{ $selected->attendance }}@endif</h2>
        @if ($selected->isFinalized)
            @can('admin') <a class="btn" href="{{ route('daily.reopen', ['record' => $selected->recordId, 'inactive' => $inactive ? 1 : null]) }}">Reopen for correction…</a> @endcan
        @else
            @if ($selected->wasReopened)
                @if ($selected->result->canFinalize()) <a class="btn primary" href="{{ route('daily.confirm', ['record' => $selected->recordId, 'inactive' => $inactive ? 1 : null]) }}">Finalize selected…</a> @endif
            @elseif ($selected->result->canFinalize())
                <x-form :action="route('daily.finalize', $selected->recordId)" data-confirm="Finalize {{ $selected->employeeName }} for {{ Dates::show($date) }}?&#10;&#10;Daily points: {{ Num::points($selected->totalPointsX100) }}&#10;Daily bonus: {{ Num::rupees($selected->bonusPaisa) }}&#10;&#10;Finalized days are locked and keep these values even if rules change later.">
                    <input type="hidden" name="expected" value="{{ App\Services\DailyService::fingerprint($selected->result) }}">@if ($inactive) <input type="hidden" name="inactive" value="1"> @endif
                    <button class="btn primary">Finalize selected</button>
                </x-form>
            @endif
            @if (! $selected->wasReopened && $selected->rowCount === 0)
                <x-form :action="route('daily.clear', $selected->recordId)" method="DELETE" data-confirm="Set {{ $selected->employeeName }} back to 'Not recorded' for this date?">
                    @if ($inactive) <input type="hidden" name="inactive" value="1"> @endif
                    <button class="btn">Clear attendance</button>
                </x-form>
            @endif
        @endif
        @if ($selected->isFinalized || $selected->wasReopened) <a class="btn" href="{{ route('daily.history', $selected->recordId) }}">Snapshot history</a> @endif
    </div>

    @if ($editable)
        <x-form class="bar entry" :action="$editRow ? route('daily.entries.update', [$selected->recordId, $editRow->entryId]) : route('daily.entries.store', $selected->recordId)" :method="$editRow ? 'PUT' : 'POST'">
            <div class="pick"><label>LT number <input name="lt" list="lts" data-pick value="{{ old('lt', $editRow?->ltNumber) }}" required maxlength="100" autocomplete="off" @if (! $editRow) data-focus @endif></label>
            <datalist id="lts">@foreach ($lts as $l)<option value="{{ $l->lt_number }}" data-about="{{ $l->description }}">{{ $l->description ? $l->description.' · ' : '' }}{{ Num::whole($l->remaining) }} left · {{ Num::whole($l->stitches_per_piece) }} stitches</option>@endforeach</datalist></div>
            <label>Pieces completed <input name="pieces" value="{{ old('pieces', $editRow?->pieces) }}" required inputmode="numeric" class="narrow" autocomplete="off" @if ($editRow) data-focus @endif></label>
            <label class="check"><input type="checkbox" name="puffy" value="1" @checked(old('lt') !== null ? old('puffy') : $editRow?->puffyUsed)> Puffy Used</label>
            @if ($inactive) <input type="hidden" name="inactive" value="1"> @endif
            <button class="btn primary">{{ $editRow ? 'Update selected row' : 'Add row' }}</button>
            @if ($editRow) <a class="btn" href="{{ $to([]) }}">Cancel</a> @endif
        </x-form>
    @elseif ($selected->attendance === 'Absent')
        <p class="note">Absent: no work rows allowed.</p>
    @endif

    @php
        $rows = $snapshot ? array_map(fn ($w) => (object) ['id' => null, 'lt' => $w->lt_number, 'desc' => '', 'stitches' => (int) $w->stitches_per_piece, 'pieces' => (int) $w->pieces, 'puffy' => (bool) $w->puffy_used,
                'rate' => (int) $w->stitch_rate_x100, 'extra' => (int) $w->puffy_points_x100, 'final' => (int) $w->final_rate_x100, 'points' => (int) $w->row_points_x100, 'ok' => true, 'text' => 'Finalized'], $snapshot->rows)
            : array_map(fn ($w) => (object) ['id' => $w->entryId, 'lt' => $w->ltNumber, 'desc' => $w->ltDescription, 'stitches' => $w->stitchesPerPiece, 'pieces' => $w->pieces, 'puffy' => $w->puffyUsed,
                'rate' => $w->stitchRateX100, 'extra' => $w->puffyX100, 'final' => $w->finalRateX100, 'points' => $w->rowPointsX100, 'ok' => $w->isValid(), 'text' => $w->error ?? 'OK'], $selected->result->rows);
    @endphp
    @if ($rows)
        <div class="scroll"><table class="stack">
            <thead><tr><th>LT</th><th>Description</th><th class="num">Stitches per piece</th><th class="num">Pieces</th><th>Puffy Used</th><th class="num">Stitch rate</th><th class="num">Puffy points</th><th class="num">Final rate</th><th class="num">Row points</th><th>Validation</th>@if ($editable)<th></th>@endif</tr></thead>
            @foreach ($rows as $w)
                <tr @class(['sel' => $editRow && $editRow->entryId === $w->id])>
                    <td>{{ $w->lt }}</td><td class="wrap">{{ $w->desc }}</td><td class="num">{{ Num::whole($w->stitches) }}</td><td class="num">{{ Num::whole($w->pieces) }}</td><td>{{ $w->puffy ? 'Yes' : 'No' }}</td>
                    <td class="num">{{ $w->ok ? Num::points($w->rate) : '—' }}</td><td class="num">{{ $w->ok ? Num::points($w->extra) : '—' }}</td><td class="num">{{ $w->ok ? Num::points($w->final) : '—' }}</td><td class="num">{{ $w->ok ? Num::points($w->points) : '—' }}</td>
                    <td @class(['wrap', 'long bad-text' => ! $w->ok])>{{ $w->text }}</td>
                    @if ($editable)
                        <td class="acts"><a class="btn small" href="{{ $to(['row' => $w->id]) }}">Edit</a>
                            <x-form :action="route('daily.entries.destroy', [$selected->recordId, $w->id])" method="DELETE" :once="false" data-confirm="Remove this work row?&#10;&#10;LT {{ $w->lt }}, {{ Num::whole($w->pieces) }} pieces">@if ($inactive) <input type="hidden" name="inactive" value="1"> @endif<button class="btn small">Remove</button></x-form></td>
                    @endif
                </tr>
            @endforeach
        </table></div>
    @endif

    @if ($snapshot)
        <p class="totals">Attendance: <b>{{ $snapshot->attendance }}</b> Pieces: <b>{{ Num::whole($snapshot->totalPieces) }}</b> Daily points: <b>{{ Num::points($snapshot->totalPointsX100) }}</b> Daily bonus: <b>{{ Num::rupees($snapshot->bonusPaisa) }}</b>{{ App\Services\DailyService::slabText($snapshot->bonusMinX100, $snapshot->bonusMaxX100) }}</p>
    @else
        @php $r = $selected->result; @endphp
        <p class="totals">Pieces: <b>{{ Num::whole($r->totalPieces) }}</b> Daily points: <b>{{ Num::points($r->totalPointsX100) }}</b> Daily bonus: <b>{{ $r->canFinalize() ? Num::rupees($r->bonusPaisa) : 'cannot be calculated' }}</b></p>
        @foreach ($r->errors as $e) <p class="bad-text">{{ $e }}</p> @endforeach
    @endif
@endif
</section>
@endif
@endsection
