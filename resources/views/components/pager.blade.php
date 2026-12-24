@props(['items'])
@if ($items->hasPages())
    <nav class="bar pager" aria-label="Pages">
        @if ($items->onFirstPage()) <span class="btn off">‹ Previous</span> @else <a class="btn" href="{{ $items->previousPageUrl() }}">‹ Previous</a> @endif
        <span>Page {{ $items->currentPage() }} of {{ $items->lastPage() }} — {{ Num::whole($items->total()) }} records</span>
        @if ($items->hasMorePages()) <a class="btn" href="{{ $items->nextPageUrl() }}">Next ›</a> @else <span class="btn off">Next ›</span> @endif
    </nav>
@endif
