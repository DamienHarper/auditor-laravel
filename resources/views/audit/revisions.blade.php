@extends($auditor->layout())

@use('DH\AuditorLaravel\Helper\UrlHelper')

@php
    $entityParam = UrlHelper::namespaceToParam($entity);
    $routeParams = ['entity' => $entityParam, 'id' => $id];
    if (null !== $selected) {
        $routeParams['selected'] = $selected->id;
    }
@endphp

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
<div data-dh-auditor-viewer>
    @section('dh_auditor_header')
    <div class="dh:-mx-4 dh:px-4 dh:sm:-mx-6 dh:sm:px-6 dh:sm:sticky dh:sm:top-(--dh-header-height) dh:sm:z-40 dh:py-3 dh:mb-4 dh:bg-dh-background/80 dh:backdrop-blur">
        {{-- Back link --}}
        <a href="{{ route('auditor.entity', ['entity' => $entityParam, 'id' => $id]) }}"
           class="dh:inline-flex dh:items-center dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:mb-3">
            <svg class="dh:w-4 dh:h-4 dh:mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
            </svg>
            {{ class_basename($entity) }} #{{ $id }}
        </a>

        <div>
            <h1 class="dh:text-2xl dh:font-semibold dh:tracking-tight dh:text-dh-foreground" title="{{ $entity }}">
                {{ __('auditor::viewer.audit.revisions.title') }}
            </h1>
            <p class="dh:text-sm dh:text-dh-muted-foreground">
                @if (null === $selected)
                    {{ __('auditor::viewer.audit.revisions.pick_first') }}
                @else
                    {{ __('auditor::viewer.audit.revisions.pick_second') }}
                    <a href="{{ route('auditor.revisions', ['entity' => $entityParam, 'id' => $id]) }}"
                       class="dh:ml-1 dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">
                        {{ __('auditor::viewer.audit.revisions.change_selection') }}
                    </a>
                @endif
            </p>
        </div>
    </div>
    @show

    <ul class="dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:divide-y dh:divide-dh-border">
        @forelse ($paginator['results'] as $entry)
            @php
                $isSelected = null !== $selected && $selected->id === $entry->id;
                $revision = $auditor->historyItem($entry);
            @endphp
            <li>
                @if ($isSelected)
                    <div class="dh:flex dh:items-center dh:justify-between dh:gap-4 dh:border-l-2 dh:border-l-dh-brand dh:py-3 dh:pl-3.5 dh:pr-4 dh:bg-dh-accent" aria-current="true">
                @else
                    <a href="{{ null === $selected
                            ? route('auditor.revisions', ['entity' => $entityParam, 'id' => $id, 'selected' => $entry->id, 'page' => $paginator['currentPage']])
                            : route('auditor.compare', ['entity' => $entityParam, 'id' => $id, 'from' => $selected->id, 'to' => $entry->id]) }}"
                       class="dh:flex dh:items-center dh:justify-between dh:gap-4 dh:px-4 dh:py-3 dh:hover:bg-dh-accent/50 dh:focus:outline-none dh:focus-visible:ring-2 dh:focus-visible:ring-inset dh:focus-visible:ring-dh-ring dh:transition">
                @endif
                    <span class="dh:flex dh:items-center dh:gap-3 dh:min-w-0">
                        <span class="dh:flex dh:min-w-0 dh:flex-col">
                            <span class="dh:truncate dh:text-sm dh:text-dh-foreground">{{ $auditor->author($revision) }} {{ $auditor->phraseText($revision) }}</span>
                            <span class="dh:text-xs dh:text-dh-muted-foreground">{{ $auditor->formatDateTime($entry->createdAt, 'full', 'short') }}</span>
                        </span>
                        @if ($isSelected)
                            <span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:border dh:border-dh-border dh:px-2 dh:text-xs dh:font-medium dh:text-dh-foreground">
                                {{ __('auditor::viewer.audit.revisions.selected') }}
                            </span>
                        @endif
                    </span>
                    <span class="dh:text-xs dh:text-dh-muted-foreground dh:shrink-0">
                        @include('auditor::audit.partials.via', ['entry' => $entry])
                    </span>
                @if ($isSelected)
                    </div>
                @else
                    </a>
                @endif
            </li>
        @empty
            <li class="dh:p-8 dh:text-center dh:text-dh-muted-foreground">
                {{ __('auditor::viewer.audit.stream.no_entries') }}
            </li>
        @endforelse
    </ul>

    @section('dh_auditor_pager')
        @include('auditor::audit.partials.pager', ['paginator' => $paginator, 'route' => 'auditor.revisions', 'routeParams' => $routeParams])
    @show
</div>
@endsection
