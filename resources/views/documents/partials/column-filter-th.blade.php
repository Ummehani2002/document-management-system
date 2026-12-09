@php
    $filterKey = $filterKey ?? null;
    $sortKey = $sortKey ?? null;
    $colClass = trim((string) ($colClass ?? ''));
    $filterValue = $filterKey ? trim((string) request($filterKey, '')) : '';
    $currentSort = trim((string) request('sort', ''));
    $currentDir = strtolower(trim((string) request('dir', 'asc'))) === 'desc' ? 'desc' : 'asc';
    $isSorted = $sortKey && $currentSort === $sortKey;
    $isFiltered = $filterValue !== '';
    $isActive = $isSorted || $isFiltered;
    $menuId = 'dms-col-menu-'.($sortKey ?: $filterKey ?: uniqid('col'));
@endphp
<th class="dms-col-filterable{{ $isActive ? ' is-active' : '' }}{{ $colClass !== '' ? ' '.$colClass : '' }}">
    <button
        type="button"
        class="dms-col-menu-trigger{{ $isActive ? ' is-active' : '' }}"
        data-col-menu-toggle="{{ $menuId }}"
        aria-label="{{ $label }} options"
        aria-expanded="false"
        aria-haspopup="true"
    >
        <span class="dms-col-menu-label">{{ $label }}</span>
        @if($isSorted)
            <span class="dms-col-sort-badge" aria-hidden="true">{{ $currentDir === 'desc' ? '↓' : '↑' }}</span>
        @endif
        <svg class="dms-col-chevron" viewBox="0 0 12 12" aria-hidden="true" focusable="false">
            <path fill="currentColor" d="M2.5 4.2 6 7.8l3.5-3.6-.9-.9L6 6l-2.6-2.7z"/>
        </svg>
    </button>
    <div class="dms-col-filter-menu" data-col-menu="{{ $menuId }}" role="menu" aria-label="{{ $label }} options">
        @if($sortKey)
            <button type="button" class="dms-col-menu-item" role="menuitem" data-sort-set="{{ $sortKey }}" data-sort-dir="asc">
                A to Z
            </button>
            <button type="button" class="dms-col-menu-item" role="menuitem" data-sort-set="{{ $sortKey }}" data-sort-dir="desc">
                Z to A
            </button>
            @if($isSorted)
                <button type="button" class="dms-col-menu-item" role="menuitem" data-sort-clear>
                    Clear sort
                </button>
            @endif
        @endif

        @if($sortKey && $filterKey)
            <div class="dms-col-menu-divider" role="separator"></div>
        @endif

        @if($filterKey)
            <div class="dms-col-menu-section-label">Filter by</div>
            <label class="dms-col-filter-label" for="dms-filter-input-{{ $filterKey }}">Contains</label>
            <input
                id="dms-filter-input-{{ $filterKey }}"
                type="search"
                name="{{ $filterKey }}"
                value="{{ $filterValue }}"
                placeholder="Enter text"
                autocomplete="off"
            >
            <div class="dms-col-filter-actions">
                <button type="button" class="dms-filter-clear" data-filter-clear="{{ $filterKey }}">Clear</button>
                <button type="button" class="dms-filter-apply" data-filter-apply="{{ $filterKey }}">Apply</button>
            </div>
        @endif
    </div>
</th>
