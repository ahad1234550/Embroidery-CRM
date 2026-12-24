@extends('layouts.app')
@section('title', 'Reports')
@section('content')
<form method="GET" class="bar filters noprint" id="report-form">
    <label>Report <select name="report" data-uses>@foreach ($kinds as $key => [$label, $uses])<option value="{{ $key }}" data-uses="{{ implode(' ', $uses) }}" @selected($report === $key)>{{ $label }}</option>@endforeach</select></label>
    <label data-use="from">From <input type="date" name="from" value="{{ $from }}"></label>
    <label data-use="to">To <input type="date" name="to" value="{{ $to }}"></label>
    <label data-use="group">Group by <select name="group">@foreach (['Day', 'Week', 'Month'] as $g)<option @selected($group === $g)>{{ $g }}</option>@endforeach</select></label>
    <label data-use="employee">Employee <select name="employee"><option value="">(all)</option>@foreach ($employees as $e)<option value="{{ $e->id }}" @selected($employee === (int) $e->id)>{{ $e->name }}{{ $e->code ? " ($e->code)" : '' }}</option>@endforeach</select></label>
    <button class="btn primary">Generate</button>
    <span class="quick" data-use="from">@foreach ($ranges as $label => [$f, $t])<a href="{{ route('reports', ['report' => $report, 'from' => $f, 'to' => $t, 'group' => $group, 'employee' => $employee]) }}">{{ $label }}</a>@endforeach</span>
</form>
@if ($error)
    <div class="msg bad" role="alert"><p>{{ $error }}</p></div>
@elseif (! $built)
    <p class="empty">Choose a report and press Generate.</p>
@else
    <div class="bar">
        <div class="grow">
            <h2>{{ $built->title }}</h2>
            <p>Period: {{ $built->period }} &nbsp;|&nbsp; Generated: {{ $built->generatedAt }}</p>
        </div>
        <a class="btn noprint" href="{{ route('reports.export', compact('report', 'from', 'to', 'group', 'employee')) }}">Export CSV</a>
        <button type="button" class="btn noprint" data-print>Print</button>
    </div>
    @if ($built->note) <p class="note">{{ $built->note }}</p> @endif
    @if (in_array($report, ['daily', 'weekly', 'stock'])) <p class="note noprint">(Daily, weekly and stock reports use the “To” date.)</p> @endif
    <x-report-table :report="$built" class="tall" />
    @foreach ($built->sections as $section)
        <section class="section">
            <h2>{{ $section->title }}</h2>
            <p>Period: {{ $section->period }}</p>
            @if ($section->note) <p class="note">{{ $section->note }}</p> @endif
            <x-report-table :report="$section" class="tall" />
        </section>
    @endforeach
@endif
@endsection
