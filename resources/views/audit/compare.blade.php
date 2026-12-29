@extends($auditor->layout())

@use('DH\AuditorLaravel\Helper\UrlHelper')

@php $entityParam = UrlHelper::namespaceToParam($entity); @endphp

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

        <div class="dh:flex dh:flex-col dh:sm:flex-row dh:sm:items-center dh:sm:justify-between dh:gap-2">
            <h1 class="dh:text-2xl dh:font-semibold dh:tracking-tight dh:text-dh-foreground" title="{{ $entity }}">
                {{ __('auditor::viewer.audit.compare.title') }}
            </h1>
            <a href="{{ route('auditor.revisions', ['entity' => $entityParam, 'id' => $id, 'selected' => $from->id]) }}"
               class="dh:text-sm dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">
                {{ __('auditor::viewer.audit.compare.change_revisions') }}
            </a>
        </div>
    </div>
    @show

    {{-- The two compared revisions --}}
    <div class="dh:grid dh:grid-cols-1 dh:sm:grid-cols-2 dh:gap-4 dh:mb-4 dh:text-sm">
        @foreach ([['revision' => $from, 'title' => 'before', 'step' => $previous, 'stepTitle' => 'previous'], ['revision' => $to, 'title' => 'after', 'step' => $next, 'stepTitle' => 'next']] as $side)
            <section class="dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:px-4 dh:py-3" aria-labelledby="revision-{{ $loop->iteration }}">
                <h2 id="revision-{{ $loop->iteration }}" class="dh:text-xs dh:font-medium dh:uppercase dh:tracking-wide dh:text-dh-muted-foreground dh:mb-2">
                    {{ __('auditor::viewer.audit.compare.'.$side['title']) }}
                </h2>
                <div class="dh:flex dh:items-center dh:gap-2">
                    @include('auditor::audit.partials.type-badge', ['type' => $side['revision']->type, 'snapshot' => $side['revision']->isSnapshot()])
                    <span class="dh:font-medium dh:text-dh-foreground">{{ $auditor->formatDateTime($side['revision']->createdAt, 'full', 'short') }}</span>
                </div>
                <div class="dh:mt-1 dh:text-xs dh:text-dh-muted-foreground">
                    {{ $auditor->timeAgo($side['revision']->createdAt) }} · {{ __('auditor::viewer.audit.entry.by') }} @include('auditor::audit.partials.blame', ['entry' => $side['revision']]) @include('auditor::audit.partials.via', ['entry' => $side['revision']])
                    @if ($side['revision']->isDirect())
                        @include('auditor::history.partials.direct')
                    @endif
                </div>
                @if (null !== $side['step'])
                    <a href="{{ route('auditor.compare', ['entity' => $entityParam, 'id' => $id, 'from' => $side['step']['from'], 'to' => $side['step']['to']]) }}"
                       class="dh:inline-flex dh:items-center dh:gap-1 dh:mt-2 dh:text-xs dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">
                        {{ __('auditor::viewer.audit.compare.'.$side['stepTitle']) }}
                    </a>
                @endif
            </section>
        @endforeach
    </div>

    {{-- Facts that a field-by-field comparison cannot show on its own --}}
    @php
        $notices = [];
        if ($comparison->removed) {
            $notices[] = __($comparison->recreated ? 'auditor::viewer.audit.compare.recreated' : 'auditor::viewer.audit.compare.removed');
        }
        if ([] !== $comparison->inconsistent) {
            $notices[] = __('auditor::viewer.audit.compare.inconsistent', ['fields' => implode(', ', $comparison->inconsistent)]);
        }
        if ([] !== $comparison->unreadable) {
            $notices[] = __('auditor::viewer.audit.compare.unreadable', ['fields' => implode(', ', $comparison->unreadable)]);
        }
    @endphp
    @foreach ($notices as $notice)
        <p class="dh:flex dh:items-start dh:gap-2 dh:mb-4 dh:rounded-lg dh:border dh:border-dh-warning-border dh:bg-dh-warning dh:px-4 dh:py-3 dh:text-sm dh:text-dh-warning-foreground">
            <svg class="dh:w-4 dh:h-4 dh:mt-0.5 dh:shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            <span>{{ $notice }}</span>
        </p>
    @endforeach

    {{-- One way to read a change in the whole viewer: the Change column renders like the action details
         (history/partials/text-change). On a narrow screen, each field is stacked above its change. --}}
    <div class="dh:overflow-hidden dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card">
        @if ([] !== $comparison->fields)
            <table class="dh:block dh:w-full dh:text-left dh:text-xs dh:text-dh-foreground dh:sm:table dh:sm:table-fixed">
                <colgroup>
                    <col class="dh:w-1/4">
                    <col class="dh:w-3/4">
                </colgroup>
                <thead class="dh:block dh:bg-dh-muted/50 dh:text-dh-muted-foreground dh:sm:table-header-group">
                    <tr class="dh:flex dh:sm:table-row">
                        <th scope="col" class="dh:hidden dh:px-3 dh:py-2 dh:font-medium dh:sm:table-cell">{{ __('auditor::viewer.audit.history.field') }}</th>
                        <th scope="col" class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.change') }}</th>
                    </tr>
                </thead>
                <tbody class="dh:block dh:divide-y dh:divide-dh-border dh:sm:table-row-group">
                    @foreach ($comparison->fields as $field => $change)
                        <tr class="dh:block dh:py-1.5 dh:align-top dh:sm:table-row dh:sm:py-0" data-field="{{ $field }}">
                            <td class="dh:block dh:break-words dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2">
                                {{ str_contains((string) $field, '.') ? $field : $auditor->fieldLabel($entity, (string) $field) }}
                                <span class="dh:block dh:break-all dh:font-mono dh:text-[11px] dh:text-dh-muted-foreground">{{ $field }}</span>
                            </td>
                            {{-- a to-one relation is stored as a summary of the related object: show its label, as the action details do --}}
                            <td class="dh:block dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2">@include('auditor::history.partials.text-change', [
                                'old' => is_array($change['old']) && array_key_exists('label', $change['old']) ? $change['old']['label'] : $change['old'],
                                'new' => is_array($change['new']) && array_key_exists('label', $change['new']) ? $change['new']['label'] : $change['new'],
                            ])</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if ([] !== $comparison->associations)
            <div class="dh:px-3 dh:py-3 dh:text-xs{{ [] !== $comparison->fields ? ' dh:border-t dh:border-dh-border' : '' }}">
                <h2 class="dh:font-medium dh:uppercase dh:tracking-wide dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.compare.associations') }}</h2>
                <ul class="dh:mt-1.5 dh:space-y-1" data-dh-auditor-relations>
                    @foreach ($comparison->associations as $field => $links)
                        @foreach ([['added' => true, 'targets' => $links['added']], ['added' => false, 'targets' => $links['removed']]] as $relation)
                            @foreach ($relation['targets'] as $target)
                                <li class="dh:break-words">
                                    <span class="dh:font-mono dh:text-dh-muted-foreground">{{ $field }}</span>
                                    @include('auditor::history.partials.sign', ['added' => $relation['added']])
                                    @include('auditor::history.partials.related', ['summary' => $target])
                                    @if (!empty($target['label']))
                                        <span class="dh:text-dh-muted-foreground">· {{ is_iterable($target['label']) ? implode(', ', [...$target['label']]) : $target['label'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        @endforeach
                    @endforeach
                </ul>
            </div>
        @endif

        @if ([] === $comparison->fields && [] === $comparison->associations)
            <p class="dh:p-8 dh:text-center dh:text-sm dh:text-dh-muted-foreground">
                {{ __('auditor::viewer.audit.compare.no_changes') }}
            </p>
        @endif
    </div>
</div>
@endsection
