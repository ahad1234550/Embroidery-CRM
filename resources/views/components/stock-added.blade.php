@props(['rows'])
{{-- Stock added, one block per date with the grand total of that day. --}}
<div class="scroll"><table class="stack">
    <thead><tr><th>Date</th><th>Item</th><th class="num">Quantity</th><th class="num">Price of one (Rs.)</th><th class="num">Total price (Rs.)</th><th>Entered by</th>@can('admin')<th></th>@endcan</tr></thead>
    @foreach ($rows->groupBy('date') as $day => $list)
        @foreach ($list as $p)
            <tr data-find="{{ $p->item }} {{ Dates::show($day) }}" data-paisa="{{ $p->total }}"><td>{{ Dates::show($day) }}</td><td class="full">{{ $p->item }}</td><td class="num">{{ Num::quantity((int) $p->quantity_x100) }}</td><td class="num">{{ Num::points((int) $p->price_paisa) }}</td><td class="num">{{ Num::points($p->total) }}</td><td>{{ $p->user_name }}</td>
                @can('admin')<td class="acts"><a class="btn small" href="{{ route('stock.purchases.edit', $p->id) }}">Correct</a></td>@endcan</tr>
        @endforeach
        <tr class="total" data-sum><td colspan="4" data-found="TOTAL OF ITEMS FOUND {{ Dates::show($day) }}">GRAND TOTAL {{ Dates::show($day) }}</td><td class="num" data-sum-value>{{ Num::points($list->sum('total')) }}</td><td></td>@can('admin')<td></td>@endcan</tr>
    @endforeach
</table></div>
