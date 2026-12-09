{{-- Pager: links to route with routeParams plus the target page number. Variables: paginator (as Reader::paginate()
     returns it), route, routeParams. --}}@if ($paginator['haveToPaginate'])
    <div class="dh:flex dh:items-center dh:justify-center dh:gap-1 dh:mt-4 dh:pt-4 dh:border-t dh:border-dh-border">
        {{-- First page --}}
        @if ($paginator['currentPage'] > 1)
            <a href="{{ route($route, [...$routeParams, 'page' => 1]) }}"
               class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:hover:bg-dh-accent dh:rounded-lg dh:transition-colors"
               title="{{ __('auditor::viewer.audit.pager.first') }}">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"/>
                </svg>
            </a>
        @else
            <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-dh-muted-foreground dh:opacity-50 dh:cursor-not-allowed">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"/>
                </svg>
            </span>
        @endif

        {{-- Previous --}}
        @if ($paginator['hasPreviousPage'])
            <a href="{{ route($route, [...$routeParams, 'page' => $paginator['previousPage']]) }}"
               class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:hover:bg-dh-accent dh:rounded-lg dh:transition-colors"
               title="{{ __('auditor::viewer.audit.pager.previous') }}">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                </svg>
            </a>
        @else
            <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-dh-muted-foreground dh:opacity-50 dh:cursor-not-allowed">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                </svg>
            </span>
        @endif

        {{-- Page numbers --}}
        @php
            $startPage = max(1, $paginator['currentPage'] - 2);
            $endPage = min($paginator['numPages'], $paginator['currentPage'] + 2);

            // Adjust range to always show 5 pages when possible
            if ($endPage - $startPage < 4) {
                if (1 === $startPage) {
                    $endPage = min($paginator['numPages'], $startPage + 4);
                } elseif ($endPage === $paginator['numPages']) {
                    $startPage = max(1, $endPage - 4);
                }
            }
        @endphp

        {{-- Show ellipsis before if needed --}}
        @if ($startPage > 1)
            <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground">…</span>
        @endif

        @foreach (range($startPage, $endPage) as $page)
            @if ($page === $paginator['currentPage'])
                <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:rounded-lg dh:bg-dh-link dh:text-sm dh:font-medium dh:text-dh-link-foreground">
                    {{ $page }}
                </span>
            @else
                <a href="{{ route($route, [...$routeParams, 'page' => $page]) }}"
                   class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:hover:bg-dh-accent dh:rounded-lg dh:transition-colors">
                    {{ $page }}
                </a>
            @endif
        @endforeach

        {{-- Show ellipsis after if needed --}}
        @if ($endPage < $paginator['numPages'])
            <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground">…</span>
        @endif

        {{-- Next --}}
        @if ($paginator['hasNextPage'])
            <a href="{{ route($route, [...$routeParams, 'page' => $paginator['nextPage']]) }}"
               class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:hover:bg-dh-accent dh:rounded-lg dh:transition-colors"
               title="{{ __('auditor::viewer.audit.pager.next') }}">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                </svg>
            </a>
        @else
            <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-dh-muted-foreground dh:opacity-50 dh:cursor-not-allowed">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                </svg>
            </span>
        @endif

        {{-- Last page --}}
        @if ($paginator['currentPage'] < $paginator['numPages'])
            <a href="{{ route($route, [...$routeParams, 'page' => $paginator['numPages']]) }}"
               class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:hover:bg-dh-accent dh:rounded-lg dh:transition-colors"
               title="{{ __('auditor::viewer.audit.pager.last') }}">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7"/>
                </svg>
            </a>
        @else
            <span class="dh:inline-flex dh:items-center dh:justify-center dh:size-8 dh:text-dh-muted-foreground dh:opacity-50 dh:cursor-not-allowed">
                <svg class="dh:size-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7"/>
                </svg>
            </span>
        @endif
    </div>

    {{-- Page info text --}}
    <div class="dh:text-center dh:mt-2 dh:text-xs dh:text-dh-muted-foreground">
        {{ __('auditor::viewer.audit.pager.page_info', ['current' => $paginator['currentPage'], 'total' => $paginator['numPages']]) }}
    </div>
@endif
