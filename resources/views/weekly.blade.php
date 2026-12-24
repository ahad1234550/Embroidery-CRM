@extends('layouts.app')
@section('title', 'Weekly Bonus Payments')
@php $to = fn (array $over) => route('weekly', array_filter($over + ['date' => $date, 'employee' => $selected?->employeeId])); @endphp
@section('content')
<form method="GET" class="bar filters week">
    <a class="btn" href="{{ $to(['date' => Dates::addDays($date, -7)]) }}">‹ Previous week</a>
    <label>Any date in the week <input type="date" name="date" value="{{ $date }}" data-autosubmit></label>
    <a class="btn" href="{{ $to(['date' => Dates::addDays($date, 7)]) }}">Next week ›</a>
    @if ($selected) <input type="hidden" name="employee" value="{{ $selected->employeeId }}"> @endif
    <noscript><button class="btn">Show</button></noscript>
    <a class="btn" href="{{ route('reports', ['report' => 'weekly', 'to' => $date]) }}">Report / print</a>
</form>
<p><strong>Week: {{ $week }}</strong> &nbsp; Usual payment day: Saturday {{ Dates::show($week->usualPaymentDay()) }} &nbsp; <span class="note">(Earned = finalized daily bonuses only)</span></p>
@if (! $rows)
    <p class="empty">No employees yet.</p>
@else
<div class="scroll tall"><table class="stack">
    <thead><tr><th>Employee</th><th class="num">Present days</th><th class="num">Pieces</th><th class="num">Points</th>@foreach (['Sat', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri'] as $d)<th class="num">{{ $d }}</th>@endforeach<th class="num">Earned</th><th class="num">Paid</th><th class="num">Outstanding</th><th>Status</th><th>Last payment</th><th>Reference</th><th class="num">Draft days</th></tr></thead>
    @foreach ($rows as $r)
        <tr @class(['sel' => $selected?->employeeId === $r->employeeId]) data-href="{{ $to(['employee' => $r->employeeId]) }}">
            <td><a href="{{ $to(['employee' => $r->employeeId]) }}">{{ $r->employeeName }}</a></td><td class="num">{{ Num::whole($r->presentDays) }}</td><td class="num">{{ Num::whole($r->totalPieces) }}</td><td class="num">{{ Num::points($r->totalPointsX100) }}</td>
            @foreach ($r->dailyBonus as $b)<td class="num">{{ $b === null ? '' : Num::points($b) }}</td>@endforeach
            <td class="num">{{ Num::rupees($r->earned) }}</td><td class="num">{{ Num::rupees($r->paid) }}</td><td class="num"><b>{{ Num::rupees($r->outstanding()) }}</b></td>
            <td><span @class(['tag', 'ok' => $r->status() === PaymentRules::PAID, 'due' => in_array($r->status(), [PaymentRules::UNPAID, PaymentRules::PARTIALLY_PAID]), 'no' => $r->status() === PaymentRules::OVERPAID])>{{ $r->status() }}</span></td>
            <td>{{ $r->lastPaymentDate ? Dates::show($r->lastPaymentDate) : '' }}</td><td>{{ $r->lastReference }}</td><td class="num">{{ $r->draftDays ?: '' }}</td>
        </tr>
    @endforeach
    @php
        $all = collect($rows);
        $over = $all->sum(fn ($r) => max(0, -$r->outstanding()));
    @endphp
    <tfoot><tr class="total">
        <td>TOTAL</td><td></td><td class="num">{{ Num::whole($all->sum('totalPieces')) }}</td><td class="num">{{ Num::points($all->sum('totalPointsX100')) }}</td>
        @for ($i = 0; $i < 7; $i++)<td class="num">{{ Num::points($all->sum(fn ($r) => $r->dailyBonus[$i] ?? 0)) }}</td>@endfor
        <td class="num">{{ Num::rupees($all->sum('earned')) }}</td><td class="num">{{ Num::rupees($all->sum('paid')) }}</td>
        {{-- Only amounts still owed: an overpaid employee never reduces what is owed to the others (D18). --}}
        <td class="num">{{ Num::rupees($all->sum(fn ($r) => max(0, $r->outstanding()))) }}</td>
        <td>{{ $over > 0 ? 'Overpaid total '.Num::rupees($over) : '' }}</td><td></td><td></td><td class="num">{{ $all->sum('draftDays') ?: '' }}</td>
    </tr></tfoot>
</table></div>
<div class="split" id="work">
    <section class="panel">
        <h2>Record payment</h2>
        @if (! $selected)
            <p class="empty">Select an employee above.</p>
        @elseif ($selected->outstanding() <= 0)
            <p class="empty">{{ $selected->employeeName }} has nothing outstanding for this week.</p>
        @else
            <p><strong>{{ $selected->employeeName }}</strong><br>Earned {{ Num::rupees($selected->earned) }}, already paid {{ Num::rupees($selected->paid) }}, outstanding {{ Num::rupees($selected->outstanding()) }}
                @if ($selected->draftDays) <br>Note: {{ $selected->draftDays }} draft day(s) are not included until finalized. @endif</p>
            @can('admin')
                <x-form class="form" :action="route('weekly.pay')" data-confirm="Record a payment of Rs. {amount} to {{ $selected->employeeName }} on {payment_date}?&#10;&#10;Payments cannot be edited afterwards.">
                    <input type="hidden" name="week" value="{{ $week->start }}"><input type="hidden" name="employee" value="{{ $selected->employeeId }}">
                    <x-field name="amount" label="Amount paid (Rs.) *" :value="Num::plain($selected->outstanding())" required inputmode="decimal" />
                    <x-field name="payment_date" type="date" label="Payment date *" :value="Dates::today()" required />
                    <x-field name="reference" label="Reference" maxlength="255" />
                    <x-field name="notes" label="Notes" maxlength="5000" />
                    <button class="btn primary">Record payment</button>
                </x-form>
            @else
                <p class="note">Only an administrator can record payments.</p>
            @endcan
        @endif
    </section>
    <section class="panel">
        <h2>Payments recorded</h2>
        <p class="note">For the selected employee and week. Payments cannot be edited or deleted.</p>
        @if ($payments->isEmpty())
            <p class="empty">No payments.</p>
        @else
            <div class="scroll"><table class="stack">
                <thead><tr><th>Date</th><th class="num">Amount</th><th>Reference</th><th>Notes</th><th>Recorded</th></tr></thead>
                @foreach ($payments as $p)
                    <tr><td>{{ Dates::show($p->payment_date) }}</td><td class="num">{{ Num::points((int) $p->amount_paisa) }}</td><td>{{ $p->reference }}</td><td class="wrap">{{ $p->notes }}</td><td>{{ $p->created_at }}</td></tr>
                @endforeach
            </table></div>
        @endif
    </section>
</div>
@endif
@endsection
