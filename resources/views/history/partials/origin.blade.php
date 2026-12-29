{{-- Where an action came from (BlameOrigin), in which context (via), whether a direct query made it and who impersonated its author, as badges. --}}@php $via = $item->via; @endphp
@php $impersonator = $item->impersonator; @endphp
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:border dh:border-dh-border dh:px-2 dh:text-[11px] dh:font-medium dh:text-dh-foreground"
      title="{{ __('auditor::viewer.audit.history.origin_help.'.$item->origin->value) }}">{{ __('auditor::viewer.audit.history.origin.'.$item->origin->value) }}</span>
@if (null !== $via)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:border dh:border-dashed dh:border-dh-border dh:px-2 dh:text-[11px] dh:text-dh-muted-foreground"@if (!empty($via['data'])) title="{{ json_encode($via['data']) }}"@endif>{{ __('auditor::viewer.audit.entry.via') }} {{ $via['type'] ?? '' }}@if (!empty($via['label'])) · {{ $via['label'] }}@endif{{ null !== $item->agent && isset($via['data']['tool']) ? ' · '.$via['data']['tool'] : '' }}</span>
@endif
@if (array_any($item->entries, static fn ($entry): bool => $entry->isDirect()))
@include('auditor::history.partials.direct')
@endif
@if (null !== $impersonator)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:border dh:border-dashed dh:border-dh-border dh:px-2 dh:text-[11px] dh:text-dh-muted-foreground"@if (isset($impersonator['fqdn'])) title="{{ $impersonator['fqdn'] }}"@endif>{{ __('auditor::viewer.audit.entry.impersonated_by', ['name' => $impersonator['username'] ?? '#'.($impersonator['id'] ?? '?')]) }}</span>
@endif
