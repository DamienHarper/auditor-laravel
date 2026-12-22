@extends($auditor->layout())

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
<div data-dh-auditor-viewer>
    <div class="dh:mb-6 dh:mt-4">
        <h1 class="dh:text-2xl dh:font-semibold dh:tracking-tight">{{ __('auditor::viewer.audit.home.title') }}</h1>
        <p class="dh:text-sm dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.home.subtitle') }}</p>
    </div>

    <section class="dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:p-4">
        <h2 class="dh:text-sm dh:font-semibold">{{ __('auditor::viewer.audit.home.recent_activity') }}</h2>
        @if ([] === $activity)
            <p class="dh:py-6 dh:text-center dh:text-sm dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.no_actions') }}</p>
        @else
            <ol class="dh:divide-y dh:divide-dh-border">
                @foreach ($activity as $row)
                    @include('auditor::history.row', ['row' => $row, 'root' => null, 'dateFormat' => 'datetime', 'shorten' => 1, 'details' => false, 'showAuthor' => true])
                @endforeach
            </ol>
            <p class="dh:mt-2 dh:text-xs dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.home.bulk_note') }}</p>
        @endif
    </section>

    @if ([] !== ($integrity ?? []))
    <section class="dh:mt-8" data-dh-auditor-integrity-tables>
        <div class="dh:mb-3">
            <h2 class="dh:text-sm dh:font-semibold">{{ __('auditor::viewer.audit.integrity.title') }}</h2>
            <p class="dh:text-xs dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.integrity.subtitle') }} {{ trans_choice('auditor::viewer.audit.integrity.tables', \count($integrity)) }}.</p>
        </div>
        <ul class="dh:divide-y dh:divide-dh-border dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card">
            @foreach ($integrity as $table => $data)
                <li class="dh:flex dh:flex-col dh:gap-2 dh:px-4 dh:py-3" data-dh-auditor-integrity-table="{{ $table }}">
                    <div class="dh:flex dh:flex-wrap dh:items-center dh:gap-2">
                        @include('auditor::audit.partials.integrity.badge', ['status' => $data['status'], 'late' => $data['late']])
                        <span class="dh:font-mono dh:text-xs dh:text-dh-muted-foreground">{{ $table }}</span>
                        @foreach ($data['entities'] as $entity)
                            <a href="{{ $auditor->entityUrl($entity) }}" class="dh:text-sm dh:font-medium dh:hover:underline" title="{{ $entity }}">{{ $auditor->entityName($entity, 2) }}</a>
                        @endforeach
                    </div>
                    @include('auditor::audit.partials.integrity.facts', ['status' => $data['status']])
                </li>
            @endforeach
        </ul>
    </section>
    @endif

    <section class="dh:mt-8">
        <div class="dh:mb-3 dh:flex dh:flex-col dh:gap-3 dh:sm:flex-row dh:sm:items-center dh:sm:justify-between">
            <h2 class="dh:text-sm dh:font-semibold">{{ __('auditor::viewer.audit.home.audited') }}</h2>
            <select id="sort-entities"
                    aria-label="{{ __('auditor::viewer.audit.sort.label') }}"
                    class="dh-auditor-control"
                    data-dh-auditor-sort>
                @foreach ($sortOptions as $option)
                    <option value="{{ $option->value }}" @selected($sort === $option->value)>
                        {{ __('auditor::viewer.audit.sort.'.$option->value) }}
                    </option>
                @endforeach
            </select>
        </div>

        <div class="dh:overflow-x-auto dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card">
            <table class="dh:w-full dh:text-left dh:text-sm">
                <thead class="dh:bg-dh-muted/50 dh:text-xs dh:text-dh-muted-foreground">
                    <tr>
                        <th class="dh:px-4 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.home.entity') }}</th>
                        <th class="dh:px-4 dh:py-2 dh:text-right dh:font-medium">{{ __('auditor::viewer.audit.home.actions') }}</th>
                        @if ($activityGraphEnabled)<th class="dh:hidden dh:px-4 dh:py-2 dh:font-medium dh:sm:table-cell">{{ __('auditor::viewer.audit.activity_graph.title') }}</th>@endif
                        <th class="dh:px-4 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.audit_details.last_activity') }}</th>
                    </tr>
                </thead>
                <tbody class="dh:divide-y dh:divide-dh-border">
                    @forelse ($audited as $entity => $data)
                        <tr class="dh:hover:bg-dh-accent/50" data-dh-auditor-entity="{{ $entity }}">
                            <td class="dh:px-4 dh:py-2">
                                <a href="{{ $auditor->entityUrl($entity) }}" class="dh:font-medium dh:hover:underline" title="{{ $entity }}">{{ $auditor->entityName($entity, 2) }}</a>
                                <div class="dh:font-mono dh:text-xs dh:text-dh-muted-foreground">{{ $entity }}</div>
                            </td>
                            <td class="dh:px-4 dh:py-2 dh:text-right dh:tabular-nums">{{ $auditor->formatNumber($data['count']) }}</td>
                            @if ($activityGraphEnabled)
                                <td class="dh:hidden dh:px-4 dh:py-2 dh:sm:table-cell">
                                    @isset($data['activityGraph'])
                                        @include('auditor::audit.partials.activity-sparkline', ['data' => $data['activityGraph'], 'raw' => $data['activityGraphRaw'] ?? [], 'days' => $activityGraphDays, 'dates' => $data['activityGraphDates'], 'entity' => $entity])
                                    @endisset
                                </td>
                            @endif
                            <td class="dh:whitespace-nowrap dh:px-4 dh:py-2 dh:text-dh-muted-foreground">{{ $auditor->timeAgo($data['latest']->createdAt) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="dh:px-4 dh:py-8 dh:text-center dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.home.no_audits') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
