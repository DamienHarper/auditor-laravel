@extends($auditor->layout())

@use('DH\AuditorLaravel\Helper\UrlHelper')

@php
    $item = $row['item'];
    $first = $item->entries[0];
    $actionTitle = __('auditor::viewer.audit.action.title', ['date' => $auditor->formatDateTime($item->createdAt)]);
@endphp

@section('title', $actionTitle.' · auditor')

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
<div data-dh-auditor-viewer>
    <nav class="dh:mb-3 dh:text-sm dh:text-dh-muted-foreground" aria-label="breadcrumb">
        <a href="{{ route('auditor.index') }}" class="dh:hover:underline">{{ __('auditor::viewer.audit.header.home') }}</a>
        @if ($root)
            <span class="dh:mx-1">/</span>
            <a href="{{ route('auditor.entity', ['entity' => UrlHelper::namespaceToParam($root['class']), 'id' => $root['id']]) }}" class="dh:hover:underline">{{ $auditor->entityName($root['class']) }} #{{ $root['id'] }}</a>
        @endif
        <span class="dh:mx-1">/</span>
        <span>{{ $actionTitle }}</span>
    </nav>

    @if ($canRevert && session()->has('dh_auditor_revert'))
        <p role="status" class="dh:mb-4 dh:rounded-lg dh:border dh:border-dh-border dh:bg-dh-create dh:px-4 dh:py-3 dh:text-sm dh:text-dh-create-foreground">{{ session('dh_auditor_revert') }}</p>
    @endif

    <div class="dh:flex dh:flex-wrap dh:items-start dh:justify-between dh:gap-4">
        <div class="dh:min-w-0">
            <h1 class="dh:text-xl dh:font-semibold dh:leading-snug">
                {{ $auditor->author($item) }}
                @if ($row['context']){{ $auditor->phrase($row['context']) }}{{ __('auditor::viewer.audit.history.context_separator') }}@endif
                {{ $auditor->phrase($auditor->shorten($row['phrase'], 1)) }}
            </h1>
            <p class="dh:mt-1 dh:flex dh:flex-wrap dh:items-center dh:gap-2 dh:text-sm dh:text-dh-muted-foreground">
                <time datetime="{{ $item->createdAt->format('c') }}">{{ mb_ucfirst($auditor->formatDateTime($item->createdAt, 'full', 'short')) }}</time>
                @include('auditor::history.partials.origin', ['item' => $item])
                <span>· {{ trans_choice('auditor::viewer.audit.action.objects', $objects) }}</span>
            </p>
        </div>
        @if ($root || $canRevert)
            <div class="dh:flex dh:gap-2 dh:text-sm">
                @if ($canRevert)
                    <a href="{{ route('auditor.revert', ['hash' => $hash]) }}" class="dh-auditor-control dh:inline-flex dh:items-center dh:font-medium">{{ __('auditor::viewer.audit.revert.open') }}</a>
                @endif
                @if ($neighbours['older'])
                    <a href="{{ route('auditor.transaction', ['hash' => $neighbours['older'], 'root' => $root['param']]) }}" class="dh-auditor-control dh:inline-flex dh:items-center dh:font-medium" rel="prev">{{ __('auditor::viewer.audit.action.previous') }}</a>
                @endif
                @if ($neighbours['newer'])
                    <a href="{{ route('auditor.transaction', ['hash' => $neighbours['newer'], 'root' => $root['param']]) }}" class="dh-auditor-control dh:inline-flex dh:items-center dh:font-medium" rel="next">{{ __('auditor::viewer.audit.action.next') }}</a>
                @endif
            </div>
        @endif
    </div>

    <ul class="dh:mt-6 dh:space-y-2">
        @foreach ($row['phrase']->fragments as $fragment)
            @php $tone = match ($fragment->icon) {
                'created' => 'dh:bg-dh-create dh:text-dh-create-foreground',
                'deleted' => 'dh:bg-dh-delete dh:text-dh-delete-foreground',
                'snapshot' => 'dh:bg-dh-muted dh:text-dh-muted-foreground',
                default => 'dh:bg-dh-update dh:text-dh-update-foreground',
            }; @endphp
            <li class="dh:flex dh:gap-3 dh:text-sm">
                <span class="dh:mt-0.5 dh:inline-flex dh:h-6 dh:w-6 dh:shrink-0 dh:items-center dh:justify-center dh:rounded-full {{ $tone }}">@include('auditor::history.partials.icon', ['name' => $fragment->icon])</span>
                <span class="dh:pt-0.5">{{ $auditor->phrase($fragment) }}</span>
            </li>
        @endforeach
    </ul>

    <section class="dh:mt-8">
        <h2 class="dh:text-sm dh:font-semibold">{{ __('auditor::viewer.audit.action.technical') }}</h2>
        <div class="dh:mt-2 dh:overflow-x-auto dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card">
            {{-- Fixed column widths: the old and new values get the same room, whatever their length --}}
            <table class="dh:w-full dh:min-w-[48rem] dh:table-fixed dh:text-left dh:text-xs dh:text-dh-foreground">
                <colgroup>
                    <col class="dh:w-[14%]">
                    <col class="dh:w-[9%]">
                    <col class="dh:w-[13%]">
                    <col class="dh:w-[14%]">
                    <col class="dh:w-1/4">
                    <col class="dh:w-1/4">
                </colgroup>
                <thead class="dh:bg-dh-muted/50 dh:text-dh-muted-foreground">
                    <tr>
                        <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.action.table') }}</th>
                        <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.action.type') }}</th>
                        <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.object') }}</th>
                        <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.action.raw_field') }}</th>
                        <th class="dh:px-3 dh:py-2 dh:font-medium">old</th>
                        <th class="dh:px-3 dh:py-2 dh:font-medium">new</th>
                    </tr>
                </thead>
                <tbody class="dh:divide-y dh:divide-dh-border dh:align-top">
                    @foreach ($entries as $written)
                        @php
                            $entry = $written['entry'];
                            $diffs = $entry->getDiffs();
                            $object = class_basename($written['entity']).' #'.$entry->objectId;
                        @endphp
                        @if (in_array($entry->type, ['associate', 'dissociate'], true))
                            <tr>
                                <td class="dh:break-words dh:px-3 dh:py-2 dh:font-mono">{{ $tables[$written['entity']] }} · {{ $entry->id }}</td>
                                <td class="dh:px-3 dh:py-2 dh:font-mono">{{ $entry->type }}</td>
                                <td class="dh:break-words dh:px-3 dh:py-2" title="{{ $written['entity'] }}">{{ $object }}</td>
                                <td class="dh:break-words dh:px-3 dh:py-2 dh:font-mono">{{ $diffs['source']['field'] ?? '' }}</td>
                                {{-- a link has no old and new values: its target was added (under new) or removed (under old) --}}
                                @if ('associate' === $entry->type)
                                    <td class="dh:px-3 dh:py-2 dh:text-dh-muted-foreground">—</td>
                                    <td class="dh:px-3 dh:py-2">@include('auditor::history.partials.raw', ['value' => $diffs['target'] ?? null])</td>
                                @else
                                    <td class="dh:px-3 dh:py-2">@include('auditor::history.partials.raw', ['value' => $diffs['target'] ?? null])</td>
                                    <td class="dh:px-3 dh:py-2 dh:text-dh-muted-foreground">—</td>
                                @endif
                            </tr>
                        @else
                            @forelse ($diffs as $field => $diff)
                                <tr>
                                    <td class="dh:break-words dh:px-3 dh:py-2 dh:font-mono">@if ($loop->first){{ $tables[$written['entity']] }} · {{ $entry->id }}@endif</td>
                                    <td class="dh:px-3 dh:py-2 dh:font-mono">@if ($loop->first){{ $entry->type }}@endif</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2" title="{{ $written['entity'] }}">@if ($loop->first){{ $object }}@endif</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2 dh:font-mono">{{ $field }}@if ($entry->isDeepDiff((string) $field)) <span class="dh:text-dh-muted-foreground">(deep diff)</span>@endif</td>
                                    @if ($entry->isDeepDiff((string) $field))
                                        <td class="dh:px-3 dh:py-2" colspan="2">@include('auditor::history.partials.raw', ['value' => $diff])</td>
                                    @else
                                        <td class="dh:px-3 dh:py-2">@include('auditor::history.partials.raw', ['value' => is_array($diff) ? ($diff['old'] ?? null) : null])</td>
                                        <td class="dh:px-3 dh:py-2">@include('auditor::history.partials.raw', ['value' => is_array($diff) ? ($diff['new'] ?? null) : null])</td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td class="dh:break-words dh:px-3 dh:py-2 dh:font-mono">{{ $tables[$written['entity']] }} · {{ $entry->id }}</td>
                                    <td class="dh:px-3 dh:py-2 dh:font-mono">{{ $entry->type }}</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2" title="{{ $written['entity'] }}">{{ $object }}</td>
                                    <td class="dh:px-3 dh:py-2 dh:text-dh-muted-foreground" colspan="3">—</td>
                                </tr>
                            @endforelse
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($entryCount > count($entries))
            <p class="dh:mt-2 dh:text-xs dh:text-dh-muted-foreground">{{ trans_choice('auditor::viewer.audit.action.more_entries', $entryCount - count($entries)) }}</p>
        @endif

        <dl class="dh:mt-4 dh:grid dh:grid-cols-[auto_1fr] dh:gap-x-4 dh:gap-y-1 dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:p-4 dh:text-xs">
            <dt class="dh:text-dh-muted-foreground">transaction_id</dt><dd class="dh:break-all dh:font-mono">{{ $hash }}</dd>
            @if ($ulidDate)<dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.action.ulid_date') }}</dt><dd class="dh:font-mono">{{ $auditor->formatDateTime($ulidDate, 'medium', 'medium') }}</dd>@endif
            <dt class="dh:text-dh-muted-foreground">blame_id</dt><dd class="dh:font-mono">{{ $first->userId ?? '—' }}</dd>
            <dt class="dh:text-dh-muted-foreground">user_fqdn</dt><dd class="dh:break-all dh:font-mono">{{ $auditor->userClass($first->userFqdn) ?? '—' }}</dd>
            @if (null !== $first->impersonator)<dt class="dh:text-dh-muted-foreground">impersonator</dt><dd class="dh:break-all">@include('auditor::history.partials.raw', ['value' => $first->impersonator])</dd>@endif
            <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.firewall') }}</dt><dd class="dh:font-mono">{{ $first->userFirewall ?? '—' }}</dd>
            <dt class="dh:text-dh-muted-foreground">IP</dt><dd class="dh:font-mono">{{ $first->ip ?? '—' }}</dd>
            <dt class="dh:text-dh-muted-foreground">via</dt><dd class="dh:font-mono">@if ('revert' === ($first->via['type'] ?? null) && !empty($first->via['label'])) revert · <a href="{{ route('auditor.transaction', ['hash' => $first->via['label']]) }}" class="dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">{{ $first->via['label'] }}</a> @else {{ null !== $first->via ? ($first->via['type'] ?? '').(isset($first->via['label']) ? ' · '.$first->via['label'] : '') : __('auditor::viewer.audit.action.no_via') }} @endif</dd>
            <dt class="dh:text-dh-muted-foreground">schema_version</dt><dd class="dh:font-mono">{{ $first->schemaVersion }}</dd>
            @if (!empty($first->extraData))<dt class="dh:text-dh-muted-foreground">extra_data</dt><dd>@include('auditor::history.partials.raw', ['value' => $first->extraData])</dd>@endif
            <dt class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.entries') }}</dt><dd>{{ trans_choice('auditor::viewer.audit.history.entries_count', $entryCount) }} · {{ trans_choice('auditor::viewer.audit.action.tables', count($tables)) }}</dd>
        </dl>

        <div class="dh:mt-4 dh:space-y-2">
            @foreach ($entries as $written)
                @php $entry = $written['entry']; @endphp
                <details class="dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card">
                    <summary class="dh:flex dh:cursor-pointer dh:items-center dh:justify-between dh:gap-2 dh:px-4 dh:py-2 dh:font-mono dh:text-xs">
                        <span>{{ $tables[$written['entity']] }} · {{ $entry->id }} · diffs</span>
                        <button type="button" class="dh:font-sans dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2" data-dh-auditor-copy="dh-auditor-json-{{ $loop->iteration }}" data-dh-auditor-copied="{{ __('auditor::viewer.audit.history.copied') }}" data-dh-auditor-copy-failed="{{ __('auditor::viewer.audit.history.copy_failed') }}">{{ __('auditor::viewer.audit.history.copy') }}</button>
                    </summary>
                    <pre id="dh-auditor-json-{{ $loop->iteration }}" class="dh:overflow-x-auto dh:rounded-b-xl dh:bg-dh-muted dh:p-4 dh:text-xs dh:leading-relaxed dh:text-dh-foreground">{{ json_encode(['diffs' => $entry->getDiffs(), 'blame' => $entry->blame], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                </details>
            @endforeach
        </div>
    </section>
</div>
@endsection
