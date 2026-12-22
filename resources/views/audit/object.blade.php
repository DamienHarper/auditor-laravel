@extends($auditor->layout())

@use('DH\AuditorLaravel\Helper\UrlHelper')
@use('DH\AuditorLaravel\Viewer\HistoryFilters')
@use('Illuminate\Support\Facades\Route')

@php
    $entityParam = UrlHelper::namespaceToParam($entity);
    $shortName = $auditor->entityName($entity);
    $title = $label ?? $shortName.' #'.$id;
    // the label of a filter option: "Who: everyone"
    $option = static fn (string $filter, string $value): string => __('auditor::viewer.audit.history.filter.option', ['filter' => __('auditor::viewer.'.$filter), 'value' => __('auditor::viewer.'.$value)]);
@endphp

@section('title', $title.' · auditor')

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
<div data-dh-auditor-viewer>
    <nav class="dh:mb-3 dh:text-sm dh:text-dh-muted-foreground" aria-label="breadcrumb">
        <a href="{{ route('auditor.index') }}" class="dh:hover:underline">{{ __('auditor::viewer.audit.header.home') }}</a>
        <span class="dh:mx-1">/</span>
        <a href="{{ route('auditor.entity', ['entity' => $entityParam]) }}" class="dh:hover:underline">{{ $auditor->entityName($entity, 2) }}</a>
        <span class="dh:mx-1">/</span>
        <span>#{{ $id }}</span>
    </nav>

    <div class="dh:flex dh:flex-wrap dh:items-start dh:justify-between dh:gap-4">
        <div class="dh:min-w-0">
            <h1 class="dh:text-2xl dh:font-semibold dh:tracking-tight">{{ $title }}</h1>
            <p class="dh:mt-1 dh:text-sm dh:text-dh-muted-foreground">
                {{ $shortName }} #{{ $id }}
                @if ($creation)
                    · {{ __('auditor::viewer.audit.history.created_by', ['author' => $auditor->author($creationItem), 'date' => $auditor->formatDate($creation->createdAt)]) }}
                @endif
                · {{ trans_choice('auditor::viewer.audit.history.actions_count', $actionCount) }}
            </p>
            <p class="dh:mt-1 dh:break-all dh:font-mono dh:text-xs dh:text-dh-muted-foreground">{{ $entity }} · {{ $tables[0] ?? '' }}</p>
        </div>
        <div class="dh:flex dh:gap-2">
            <a href="{{ route('auditor.revisions', ['entity' => $entityParam, 'id' => $id]) }}"
               class="dh-auditor-control dh:inline-flex dh:items-center dh:font-medium">{{ __('auditor::viewer.audit.history.compare') }}</a>
            <a href="{{ route('auditor.export', ['entity' => $entityParam, 'id' => $id]) }}"
               class="dh-auditor-control dh:inline-flex dh:items-center dh:font-medium">{{ __('auditor::viewer.audit.history.export') }}</a>
        </div>
    </div>

    <div class="dh:mt-6 dh:grid dh:gap-8 dh:lg:grid-cols-[minmax(0,1fr)_18rem]">
        <section data-dh-auditor-actions>
            <form method="get" class="dh:flex dh:flex-wrap dh:items-center dh:gap-2 dh:text-sm">
                <select name="who" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.filter.who') }}"
                        class="dh-auditor-control">
                    <option value="">{{ $option('audit.history.filter.who', 'audit.history.filter.everyone') }}</option>
                    @foreach ($authors['users'] as $user)
                        <option value="{{ $user['id'] }}" @selected($filters->who === $user['id'])>{{ $user['name'] }}</option>
                    @endforeach
                    {{-- an author left out of the list (older entries, list cached) stays selected --}}
                    @if (null !== $filters->who && HistoryFilters::ANONYMOUS !== $filters->who && !in_array($filters->who, array_column($authors['users'], 'id'), true))
                        <option value="{{ $filters->who }}" selected>{{ $filters->who }}</option>
                    @endif
                    @if ($authors['anonymous'] || HistoryFilters::ANONYMOUS === $filters->who)
                        <option value="{{ HistoryFilters::ANONYMOUS }}" @selected(HistoryFilters::ANONYMOUS === $filters->who)>{{ __('auditor::viewer.audit.filter.anonymous') }}</option>
                    @endif
                </select>
                <select name="what" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.filter.what') }}"
                        class="dh-auditor-control">
                    <option value="">{{ $option('audit.history.filter.what', 'audit.history.filter.everything') }}</option>
                    @foreach ($types as $type)
                        <option value="{{ $type->value }}" @selected($filters->what === $type->value)>{{ __('auditor::viewer.audit.filter.type.'.$type->value) }}</option>
                    @endforeach
                </select>
                @if ([] !== $fields)
                    <select name="field" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.field') }}"
                            class="dh-auditor-control">
                        <option value="">{{ $option('audit.history.field', 'audit.history.filter.all_fields') }}</option>
                        @foreach ($fields as $field)
                            <option value="{{ $field }}" @selected($filters->field === $field)>{{ $auditor->fieldLabel($entity, $field) }}</option>
                        @endforeach
                    </select>
                @endif
                <select name="origin" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.filter.origin') }}"
                        class="dh-auditor-control">
                    <option value="">{{ $option('audit.history.filter.origin', 'audit.history.filter.all_origins') }}</option>
                    @foreach ($origins as $origin)
                        <option value="{{ $origin->value }}" @selected($filters->origin === $origin->value)>{{ __('auditor::viewer.audit.history.origin.'.$origin->value) }}</option>
                    @endforeach
                </select>
                <select name="when" data-dh-auditor-autosubmit aria-label="{{ __('auditor::viewer.audit.history.filter.when') }}"
                        class="dh-auditor-control">
                    <option value="">{{ $option('audit.history.filter.when', 'audit.history.filter.all_time') }}</option>
                    @foreach ($periods as $days)
                        <option value="{{ $days }}" @selected($filters->days === $days)>{{ trans_choice('auditor::viewer.audit.history.filter.days', $days) }}</option>
                    @endforeach
                </select>
                @if ($hasAttached)
                    <label class="dh:ml-1 dh:inline-flex dh:items-center dh:gap-1.5">
                        <input type="hidden" name="attached" value="0">
                        <input type="checkbox" class="dh:size-4 dh:accent-dh-primary" name="attached" value="1" data-dh-auditor-autosubmit @checked($filters->attached)>
                        {{ __('auditor::viewer.audit.history.with_attached') }}
                    </label>
                @endif
                <noscript><button type="submit" class="dh-auditor-control dh-auditor-control-primary">{{ __('auditor::viewer.audit.filter.apply') }}</button></noscript>
            </form>
            <label class="dh:mt-2 dh:inline-flex dh:items-center dh:gap-1.5 dh:text-sm dh:text-dh-muted-foreground">
                <input type="checkbox" class="dh:size-4 dh:accent-dh-primary" data-dh-auditor-expand-all>
                {{ __('auditor::viewer.audit.history.expand_all') }}
            </label>

            <div data-dh-auditor-list>
                @include('auditor::history.actions', ['rows' => $rows, 'root' => $root, 'more' => $more, 'moreRoute' => $moreRoute, 'moreRouteParameters' => $moreRouteParameters, 'detailsRoute' => $detailsRoute, 'detailsRouteParameters' => $detailsRouteParameters, 'showAuthor' => true])
            </div>
        </section>

        <aside class="dh:space-y-6">
            @if ([] !== $lastChanges)
                <section class="dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:p-4">
                    <h2 class="dh:text-sm dh:font-semibold">{{ __('auditor::viewer.audit.history.last_changes') }}</h2>
                    <ul class="dh:mt-2 dh:space-y-1.5 dh:text-sm">
                        @foreach ($lastChanges as $field => $change)
                            <li>
                                <span class="dh:font-medium">{{ $auditor->fieldLabel($entity, (string) $field) }}</span>
                                <span class="dh:text-dh-muted-foreground">·
                                    {{ $auditor->author($auditor->historyItem($change->entry)) }},
                                    <span class="dh:whitespace-nowrap">{{ $change->kind->isEntityLevel() ? __('auditor::viewer.audit.history.at_creation') : $auditor->timeAgo($change->entry->createdAt) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
            <section class="dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:p-4 dh:text-sm">
                <h2 class="dh:font-semibold">{{ __('auditor::viewer.audit.history.technical') }}</h2>
                <dl class="dh:mt-2 dh:grid dh:grid-cols-[auto_1fr] dh:gap-x-3 dh:gap-y-1 dh:text-xs">
                    <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.class') }}</dt>
                    <dd class="dh:break-all dh:font-mono">{{ $entity }}</dd>
                    <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.identifier') }}</dt>
                    <dd class="dh:font-mono">{{ $id }}</dd>
                    <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.tables') }}</dt>
                    <dd class="dh:break-all dh:font-mono">{{ implode(', ', $tables) }}</dd>
                    <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.reading') }}</dt>
                    <dd class="dh:break-all dh:font-mono">createRootQuery({{ class_basename($entity) }}, {{ $id }})</dd>
                    <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.entries') }}</dt>
                    <dd>{{ trans_choice('auditor::viewer.audit.history.entries_count', $entryCount) }}</dd>
                </dl>
            </section>
        </aside>
    </div>
</div>
@endsection
