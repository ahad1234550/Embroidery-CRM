@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
<form method="GET" class="bar filters">
    <label>Date <input type="date" name="date" value="{{ $date }}" data-autosubmit></label>
    <noscript><button class="btn">Show</button></noscript>
    <a class="btn primary" href="{{ route('daily', ['date' => $date]) }}">Open Daily Entry</a>
    @can('admin') <a class="btn" href="{{ route('backup') }}">Backup now</a> @endcan
</form>

<section class="cards" aria-label="Figures for {{ Dates::show($date) }}">
    @foreach ([
        ['Date', Dates::show($date)], ['Employees active', Num::whole($employeesActive)], ['Present', Num::whole($present)], ['Absent', Num::whole($absent)],
        ['Attendance not entered', Num::whole($notRecorded)], ['Pieces today', Num::whole($pieces)], ['Points today', Num::points($points)],
        ['Bonus today (finalized)', Num::rupees($bonus)], ['Draft days today', Num::whole($draftDays)], ['Week bonus earned', Num::rupees($weekEarned)],
        ['Week paid', Num::rupees($weekPaid)], ['Week outstanding', Num::rupees($weekOutstanding)], ['Active LT jobs', Num::whole($ltActive)],
        ['LTs completed / remaining', Num::whole($ltCompleted).' / '.Num::whole($ltRemaining)],
    ] as [$caption, $value])
        <div class="card"><span>{{ $caption }}</span><strong>{{ $value }}</strong></div>
    @endforeach
</section>
<p class="note">Week: {{ $week }}. Last verified backup: {{ $lastBackup ? $lastBackup->occurred_at.' — '.$lastBackup->file_path : 'none yet — please make a backup.' }}</p>

<section class="panel">
    <h2>Today's employee bonus summary</h2>
    <x-report-table :report="$today" class="short" />
</section>

<div class="split">
    <section class="panel">
        <h2>Weekly bonus by employee (finalized)</h2>
        @if ($weeklyBonus->isEmpty())
            <p class="empty">No finalized bonus this week yet.</p>
        @else
            @php $max = $weeklyBonus->max('earned'); @endphp
            <table class="bars">
                @foreach ($weeklyBonus as $w)
                    <tr title="{{ $w->employeeName }}: {{ Num::rupees($w->earned) }} earned, {{ Num::rupees($w->paid) }} paid">
                        <th>{{ $w->employeeName }}</th>
                        <td><svg width="100%" height="14" aria-hidden="true"><rect width="{{ max(1, intdiv($w->earned * 100, $max)) }}%" height="14" rx="4"/></svg></td>
                        <td class="num">{{ Num::rupees($w->earned) }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    </section>
    <section class="panel">
        <h2>Highest production this week (finalized)</h2>
        @if ($top->isEmpty())
            <p class="empty">No finalized production this week yet.</p>
        @else
            <div class="scroll"><table>
                <thead><tr><th>Employee</th><th class="num">Pieces</th><th class="num">Points</th><th class="num">Bonus</th></tr></thead>
                @foreach ($top as $e)
                    <tr><td>{{ $e->name }}</td><td class="num">{{ Num::whole((int) $e->pieces) }}</td><td class="num">{{ Num::points((int) $e->points) }}</td><td class="num">{{ Num::points((int) $e->bonus) }}</td></tr>
                @endforeach
            </table></div>
        @endif
    </section>
    <section class="panel">
        <h2>LT jobs with most remaining pieces</h2>
        @if ($mostRemaining->isEmpty())
            <p class="empty">No open LT jobs with remaining pieces.</p>
        @else
            <div class="scroll"><table>
                <thead><tr><th>LT number</th><th class="num">Remaining</th><th class="num">Completion %</th></tr></thead>
                @foreach ($mostRemaining as $l)
                    <tr><td>{{ $l->lt_number }}</td><td class="num">{{ Num::whole($l->total_pieces - $l->completed) }}</td><td class="num">{{ Num::points(LtProduction::progressX100((int) $l->total_pieces, (int) $l->completed)) }}%</td></tr>
                @endforeach
            </table></div>
        @endif
    </section>
</div>
@endsection
