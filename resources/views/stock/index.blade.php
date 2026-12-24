@extends('layouts.app')
@section('title', 'Embroidery Stock')
@section('content')
<div class="bar">
    <a class="btn primary" href="{{ route('stock.add') }}">Add stock</a>
    <a class="btn primary" href="{{ route('stock.give') }}">Give stock</a>
    <a class="btn" href="{{ route('stock.items') }}">Manage items</a>
    <a class="btn" href="{{ route('reports', ['report' => 'stock', 'to' => $date]) }}">Weekly stock report</a>
</div>
<section class="panel">
    <x-stock-search title="Pending stock" hint="Item name" />
    @if ($pending->isEmpty())
        <p class="empty">No items yet. Start with “Manage items”.</p>
    @else
        <div class="scroll short"><table class="stack">
            <thead><tr><th>Item</th><th class="num">Added</th><th class="num">Given</th><th class="num">Pending</th><th>Status</th></tr></thead>
            @foreach ($pending as $i)
                <tr @class(['dim' => ! $i->is_active]) data-find="{{ $i->name }}"><td>{{ $i->name }}</td><td class="num">{{ Num::quantity($i->added) }}</td><td class="num">{{ Num::quantity($i->given) }}</td><td class="num"><b>{{ Num::quantity($i->pending) }}</b></td>
                    <td>@if (! $i->is_active)<span class="tag">Inactive</span>@elseif ($i->pending === 0)<span class="tag no">Out of stock</span>@else<span class="tag ok">In stock</span>@endif</td></tr>
            @endforeach
        </table></div>
    @endif
</section>
<form method="GET" class="bar filters week">
    <a class="btn" href="{{ route('stock.index', ['date' => Dates::addDays($date, -7)]) }}">‹ Previous week</a>
    <label>Any date in the week <input type="date" name="date" value="{{ $date }}" data-autosubmit></label>
    <a class="btn" href="{{ route('stock.index', ['date' => Dates::addDays($date, 7)]) }}">Next week ›</a>
    <noscript><button class="btn">Show</button></noscript>
    <strong>{{ $week }}</strong>
</form>
<section class="panel">
    <x-stock-search title="Stock given this week" />
    @if ($issues->isEmpty())
        <p class="empty">Nothing given in this week.</p>
    @else
        <div class="scroll"><table class="stack">
            <thead><tr><th>Date</th><th>Item</th><th class="num">Quantity</th><th class="num">Price (Rs.)</th><th class="num">Total price (Rs.)</th><th>Entered by</th>@can('admin')<th></th>@endcan</tr></thead>
            @foreach ($issues as $g)
                <tr data-find="{{ $g->item }} {{ Dates::show($g->date) }}" data-paisa="{{ $g->total }}"><td>{{ Dates::show($g->date) }}</td><td class="full">{{ $g->item }}</td><td class="num">{{ Num::quantity((int) $g->quantity_x100) }}</td><td class="num">{{ App\Services\StockService::priceText($g->parts) }}</td><td class="num">{{ Num::points($g->total) }}</td><td>{{ $g->user_name }}</td>
                    @can('admin')<td class="acts"><a class="btn small" href="{{ route('stock.issues.edit', $g->id) }}">Correct</a></td>@endcan</tr>
            @endforeach
            <tr class="total" data-sum><td colspan="4" data-found="TOTAL OF ITEMS FOUND">TOTAL</td><td class="num" data-sum-value>{{ Num::points($issues->sum('total')) }}</td><td></td>@can('admin')<td></td>@endcan</tr>
        </table></div>
    @endif
</section>
<section class="panel">
    <x-stock-search title="Stock added this week" />
    @if ($purchases->isEmpty()) <p class="empty">Nothing added in this week.</p> @else <x-stock-added :rows="$purchases" /> @endif
</section>
@cannot('admin') <p class="note">Only an administrator can correct or delete an entry.</p> @endcannot
@endsection
