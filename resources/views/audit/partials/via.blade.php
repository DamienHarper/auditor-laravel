{{-- Blame context of an audit entry (an import, an Artisan command, a queued job…), stored in the "via" key of the
     blame JSON: its type and label, with its data in the tooltip. --}}@php $via = $entry->via; @endphp
@if (null !== $via)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:border dh:border-dh-border dh:text-dh-foreground"@if (!empty($via['data'])) title="{{ json_encode($via['data']) }}"@endif>{{ __('auditor::viewer.audit.entry.via') }} {{ $via['type'] ?? '' }}@if (!empty($via['label'])) · {{ $via['label'] }}@endif{{ 'agent' === ($via['type'] ?? null) && isset($via['data']['tool']) ? ' · '.$via['data']['tool'] : '' }}</span>
@endif
