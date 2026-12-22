@extends($auditor->layout())

@use('DH\AuditorLaravel\Helper\UrlHelper')

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
@php $entityParam = UrlHelper::namespaceToParam($entity); @endphp
<div data-dh-auditor-viewer>
    {{-- Sub-header - sticky with back link --}}
    @section('dh_auditor_header')
    <div class="dh:-mx-4 dh:px-4 dh:sm:-mx-6 dh:sm:px-6 dh:sm:sticky dh:sm:top-(--dh-header-height) dh:sm:z-40 dh:py-3 dh:mb-4 dh:bg-dh-background/80 dh:backdrop-blur">
        {{-- Back link --}}
        <a href="{{ route('auditor.index') }}"
           class="dh:inline-flex dh:items-center dh:text-sm dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:mb-3">
            <svg class="dh:w-4 dh:h-4 dh:mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
            </svg>
            {{ __('auditor::viewer.audit.header.back_to_entities') }}
        </a>

        <div class="dh:flex dh:flex-col dh:sm:flex-row dh:sm:items-center dh:sm:justify-between">
            <div>
                <h1 class="dh:text-2xl dh:font-semibold dh:tracking-tight dh:text-dh-foreground" title="{{ $entity }}">
                    {{ $auditor->entityName($entity, 2) }}
                </h1>
                <p class="dh:text-sm dh:text-dh-muted-foreground">
                    {{ trans_choice('auditor::viewer.audit.history.actions_count', $actionCount) }}
                    · {{ __('auditor::viewer.audit.audit_details.most_recent') }}
                </p>
            </div>
            <form method="get" action="{{ route('auditor.entity', ['entity' => $entityParam]) }}"
                  class="dh:mt-3 dh:grid dh:grid-cols-2 dh:gap-2 dh:sm:mt-0 dh:sm:flex dh:sm:flex-wrap dh:sm:items-center">
                {{-- Type filter --}}
                <select id="filter-type" name="type" aria-label="{{ __('auditor::viewer.audit.history.filter.what') }}"
                        class="dh-auditor-control dh:col-span-2"
                        data-dh-auditor-autosubmit>
                    <option value="">{{ __('auditor::viewer.audit.history.filter.option', ['filter' => __('auditor::viewer.audit.history.filter.what'), 'value' => __('auditor::viewer.audit.history.filter.everything')]) }}</option>
                    @foreach ($filterOptions['types'] as $type)
                        <option value="{{ $type }}" @selected($filters['type'] === $type)>
                            {{ __('auditor::viewer.audit.filter.type.'.$type) }}
                        </option>
                    @endforeach
                </select>

                {{-- User filter --}}
                <select id="filter-user" name="user" aria-label="{{ __('auditor::viewer.audit.history.filter.who') }}"
                        class="dh-auditor-control dh:col-span-2"
                        data-dh-auditor-autosubmit>
                    <option value="">{{ __('auditor::viewer.audit.history.filter.option', ['filter' => __('auditor::viewer.audit.history.filter.who'), 'value' => __('auditor::viewer.audit.history.filter.everyone')]) }}</option>
                    @if ($filterOptions['hasAnonymous'])
                        <option value="__anonymous__" @selected('__anonymous__' === $filters['user'])>
                            {{ __('auditor::viewer.audit.filter.anonymous') }}
                        </option>
                    @endif
                    @foreach ($filterOptions['users'] as $user)
                        <option value="{{ $user['id'] }}" @selected($filters['user'] === $user['id'])>
                            {{ $user['name'] }}
                        </option>
                    @endforeach
                </select>

                {{-- Changed field filter --}}
                @if ([] !== $filterOptions['fields'])
                    <select id="filter-field" name="field" aria-label="{{ __('auditor::viewer.audit.history.field') }}"
                            class="dh-auditor-control dh:col-span-2"
                            data-dh-auditor-autosubmit>
                        <option value="">{{ __('auditor::viewer.audit.history.filter.option', ['filter' => __('auditor::viewer.audit.history.field'), 'value' => __('auditor::viewer.audit.history.filter.all_fields')]) }}</option>
                        @foreach ($filterOptions['fields'] as $field)
                            <option value="{{ $field }}" @selected($filters['field'] === $field)>
                                {{ $auditor->fieldLabel($entity, $field) }}
                            </option>
                        @endforeach
                    </select>
                @endif
                @foreach (['date_from' => 'from', 'date_to' => 'to'] as $name => $label)
                    <label class="dh:flex dh:flex-col dh:gap-1 dh:text-xs dh:text-dh-muted-foreground dh:sm:flex-row dh:sm:items-center dh:sm:gap-1.5" for="filter-{{ $name }}">
                        {{ __('auditor::viewer.audit.filter.'.$label) }}
                        <input type="date" id="filter-{{ $name }}" name="{{ $name }}" value="{{ $filters[$name] }}" class="dh-auditor-control dh:w-full dh:sm:w-auto">
                    </label>
                @endforeach
                <button type="submit" class="dh-auditor-control dh-auditor-control-primary dh:col-span-2">
                    {{ __('auditor::viewer.audit.filter.apply') }}
                </button>
                @if ('' !== $filters['date_from'] || '' !== $filters['date_to'])
                    <a href="{{ route('auditor.entity', array_filter(['entity' => $entityParam, 'type' => $filters['type'], 'user' => $filters['user'], 'field' => $filters['field']], static fn (string $value): bool => '' !== $value)) }}"
                       class="dh:col-span-2 dh:inline-flex dh:h-8 dh:items-center dh:px-2 dh:text-sm dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">
                        {{ __('auditor::viewer.audit.filter.clear_period') }}
                    </a>
                @endif
            </form>
        </div>
    </div>
    @show

    {{-- Integrity of the audit table of the model, when it is chained --}}
    @section('dh_auditor_integrity')
    @if ($integrity ?? null)
        <section class="dh:mb-6 dh:flex dh:flex-col dh:gap-2 dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:p-4" data-dh-auditor-integrity-panel>
            <div class="dh:flex dh:flex-wrap dh:items-center dh:gap-2">
                <h2 class="dh:text-sm dh:font-semibold">{{ __('auditor::viewer.audit.integrity.title') }}</h2>
                @include('auditor::audit.partials.integrity.badge', ['status' => $integrity['status'], 'late' => $integrity['late']])
                <span class="dh:font-mono dh:text-xs dh:text-dh-muted-foreground">{{ $integrity['status']->auditTable }}</span>
            </div>
            <p class="dh:text-xs dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.integrity.state_help.'.$integrity['status']->state()->value) }}@if ($integrity['late']) {{ __('auditor::viewer.audit.integrity.late_help') }}@endif</p>
            @include('auditor::audit.partials.integrity.facts', ['status' => $integrity['status']])
        </section>
    @endif
    @show

    {{-- Actions of the page --}}
    <section data-dh-auditor-actions>
        <label class="dh:inline-flex dh:items-center dh:gap-1.5 dh:text-sm dh:text-dh-muted-foreground">
            <input type="checkbox" class="dh:size-4 dh:accent-dh-primary" data-dh-auditor-expand-all>
            {{ __('auditor::viewer.audit.history.expand_all') }}
        </label>
        @include('auditor::history.actions', ['rows' => $rows, 'more' => $more, 'moreRoute' => $moreRoute, 'moreRouteParameters' => $moreRouteParameters, 'detailsRoute' => $detailsRoute, 'detailsRouteParameters' => $detailsRouteParameters, 'root' => null, 'showAuthor' => true])
    </section>

    {{-- Older actions load below the list ("more" link): the section stays for the views that override it --}}
    @section('dh_auditor_pager')
    @show
</div>
@endsection
