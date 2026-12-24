@props(['report', 'class' => ''])
@if ($report->isEmpty())
    <p class="empty">No records for this period.</p>
@else
    <div class="scroll {{ $class }}" tabindex="0" role="region" aria-label="{{ $report->title }}">
        <table>
            <thead><tr>@foreach ($report->columns as $i => $c)<th @class(['num' => in_array($i, $report->numeric, true)])>{{ $c }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach ($report->rows as $row)
                <tr @class(['total' => $report->hasTotal && $loop->last])>@foreach ($row as $i => $cell)<td @class(['num' => in_array($i, $report->numeric, true), 'wrap long' => mb_strlen($cell) > 40])>{{ $cell }}</td>@endforeach</tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
