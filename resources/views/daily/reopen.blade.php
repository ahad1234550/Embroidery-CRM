@extends('layouts.app')
@section('title', 'Reopen finalized day')
@section('content')
<x-form class="panel form wide-form" :action="route('daily.reopen', $rec->id)">
    <h2>{{ $rec->employee_name }} — {{ Dates::show($rec->work_date) }}</h2>
    <p class="totals">Finalized {{ $snapshot->finalizedAt }} Points: <b>{{ Num::points($snapshot->totalPointsX100) }}</b> Bonus: <b>{{ Num::rupees($snapshot->bonusPaisa) }}</b></p>
    <p>This is a <strong>correction</strong>. The current finalized values are kept in the audit history. When finalized again, the day will be recalculated with the rules for its date and the <strong>current</strong> Puffy points value, and you will be asked to confirm the new values against the previous ones.</p>
    @if ($paid > 0)
        <div class="msg warn">
            <p><strong>Week already paid:</strong> {{ Num::rupees($paid) }} has already been paid to {{ $rec->employee_name }} for this week. While the day is reopened its bonus is not counted as earned, and a lower corrected bonus can leave the week OVERPAID (there is no refund workflow).</p>
            <label class="check"><input type="checkbox" name="accept_paid" value="1" required> I understand. Reopen anyway.</label>
        </div>
    @endif
    <x-field name="reason" type="textarea" label="Reason for correction *" required autofocus maxlength="2000" hint="Why is this finalized day being reopened? This is recorded in the audit log with your name." />
    @if (request('inactive')) <input type="hidden" name="inactive" value="1"> @endif
    <div class="bar"><button class="btn danger">Reopen this day</button><a class="btn" href="{{ route('daily', array_filter(['date' => $rec->work_date, 'employee' => $rec->employee_id, 'inactive' => request('inactive')])) }}">Cancel</a></div>
</x-form>
@endsection
