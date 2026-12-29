@extends($auditor->layout())

@php
    $name = ($latest ? $auditor->user($auditor->historyItem($latest)) : null) ?? $id;
    $userClass = $latest ? $auditor->userClass($latest->userFqdn) : null;
    $option = static fn (string $filter, string $value): string => __('auditor::viewer.audit.history.filter.option', ['filter' => __('auditor::viewer.'.$filter), 'value' => __('auditor::viewer.'.$value)]);
@endphp

@section('title', $name.' · auditor')

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
<div data-dh-auditor-viewer>
    <nav class="dh:mb-3 dh:text-sm dh:text-dh-muted-foreground" aria-label="breadcrumb">
        <a href="{{ route('auditor.index') }}" class="dh:hover:underline">{{ __('auditor::viewer.audit.header.home') }}</a>
        <span class="dh:mx-1">/</span>
        <span>{{ $name }}</span>
    </nav>

    <div class="dh:flex dh:items-start dh:gap-3">
        <span class="dh:inline-flex dh:h-10 dh:w-10 dh:shrink-0 dh:items-center dh:justify-center dh:rounded-full dh:bg-dh-primary dh:text-lg dh:font-semibold dh:text-dh-primary-foreground">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
        <div class="dh:min-w-0">
            <h1 class="dh:text-2xl dh:font-semibold dh:tracking-tight">{{ __('auditor::viewer.audit.user.title', ['name' => $name]) }}</h1>
            <p class="dh:mt-1 dh:text-sm dh:text-dh-muted-foreground">
                {{ trans_choice('auditor::viewer.audit.history.actions_count', $actionCount) }}
                @if ([] !== $entities)· {{ trans_choice('auditor::viewer.audit.user.entities', count($entities)) }}@endif
                · <span class="dh:font-mono">blame_id {{ $id }}</span>
                @if ($userClass)· <span class="dh:font-mono">{{ $userClass }}</span>@endif
                @if ($latest?->userFirewall)· {{ __('auditor::viewer.audit.history.firewall') }} {{ $latest->userFirewall }}@endif
            </p>
        </div>
    </div>

    <form method="get" class="dh:mt-6 dh:flex dh:flex-wrap dh:items-center dh:gap-2 dh:text-sm">
        <select name="on" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.user.on') }}"
                class="dh-auditor-control">
            <option value="">{{ $option('audit.user.on', 'audit.history.filter.everything') }}</option>
            @foreach ($entities as $entity)
                <option value="{{ $entity }}" @selected($filters->entity === $entity)>{{ $auditor->entityName($entity, 2) }}</option>
            @endforeach
        </select>
        <select name="what" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.filter.what') }}"
                class="dh-auditor-control">
            <option value="">{{ $option('audit.history.filter.what', 'audit.history.filter.everything') }}</option>
            @foreach ($types as $type)
                <option value="{{ $type->value }}" @selected($filters->what === $type->value)>{{ __('auditor::viewer.audit.filter.type.'.$type->value) }}</option>
            @endforeach
        </select>
        <select name="when" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.filter.when') }}"
                class="dh-auditor-control">
            <option value="">{{ $option('audit.history.filter.when', 'audit.history.filter.all_time') }}</option>
            @foreach ($periods as $days)
                <option value="{{ $days }}" @selected($filters->days === $days)>{{ trans_choice('auditor::viewer.audit.history.filter.days', $days) }}</option>
            @endforeach
        </select>
        <noscript><button type="submit" class="dh-auditor-control dh-auditor-control-primary">{{ __('auditor::viewer.audit.filter.apply') }}</button></noscript>
    </form>

    <section class="dh:mt-2" data-dh-auditor-actions>
        <div data-dh-auditor-list>
            @include('auditor::history.actions', ['rows' => $rows, 'root' => null, 'more' => $more, 'moreRoute' => $moreRoute, 'moreRouteParameters' => $moreRouteParameters, 'detailsRoute' => $detailsRoute, 'detailsRouteParameters' => $detailsRouteParameters, 'showAuthor' => false])
        </div>
    </section>
</div>
@endsection
