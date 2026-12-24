@props(['title', 'hint' => 'Item or date'])
{{-- Heading with a search box that filters the table of the same section while typing (app.js). --}}
<div class="bar head">
    <h2>{{ $title }}</h2>
    <label data-search-box hidden>Search <input type="search" data-search placeholder="{{ $hint }}" autocomplete="off" aria-label="Search in {{ $title }}"></label>
</div>
<p class="empty" data-none hidden>Nothing in this list matches the search.</p>
