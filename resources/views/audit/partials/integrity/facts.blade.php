{{-- What the last verification and the last seal say of a chained audit table, in short facts. Variables: status
     (IntegrityStatus). --}}@php
$record = $status->lastVerification;
$seal = $status->lastSeal;
$counts = static fn (array $kinds): string => implode(' · ', array_map(static fn (string $kind, int $count): string => $kind.' × '.$count, array_keys($kinds), $kinds));
@endphp
<dl class="dh:grid dh:grid-cols-1 dh:gap-x-6 dh:gap-y-1 dh:text-xs dh:text-dh-muted-foreground dh:sm:grid-cols-2">
    <div>
        <dt class="dh:inline dh:font-medium dh:text-dh-foreground">{{ __('auditor::viewer.audit.integrity.last_verification') }}</dt>
        <dd class="dh:inline">
            @if ($record)
            @php $verifiedAt = $auditor->inAuditorTimezone($record->verifiedAt); @endphp
            <time datetime="{{ $verifiedAt->format('c') }}" title="{{ $auditor->formatDateTime($verifiedAt, 'full', 'medium') }}">{{ $auditor->timeAgo($verifiedAt) }}</time>
            · {{ trans_choice('auditor::viewer.audit.integrity.violations', $record->violationCount, ['count' => $auditor->formatNumber($record->violationCount)]) }}
            · {{ trans_choice('auditor::viewer.audit.integrity.entries', $record->entries, ['count' => $auditor->formatNumber($record->entries)]) }}@if ($record->fromLastSeal) ({{ __('auditor::viewer.audit.integrity.from_last_seal') }})@endif
            @if ($record->anchored)· {{ __('auditor::viewer.audit.integrity.anchored') }}@endif
            @else
            {{ __('auditor::viewer.audit.integrity.never_verified') }}
            @endif
        </dd>
    </div>
    <div>
        <dt class="dh:inline dh:font-medium dh:text-dh-foreground">{{ __('auditor::viewer.audit.integrity.last_seal') }}</dt>
        <dd class="dh:inline">
            @if ($seal)
            @php $sealedAt = $auditor->inAuditorTimezone($seal->createdAt); @endphp
            <time datetime="{{ $sealedAt->format('c') }}" title="{{ $auditor->formatDateTime($sealedAt, 'full', 'medium') }}">{{ $auditor->timeAgo($sealedAt) }}</time>@if ([] !== $seal->timestamps) ({{ __('auditor::viewer.audit.integrity.timestamped') }})@endif
            @else
            {{ __('auditor::viewer.audit.integrity.never_sealed') }}
            @endif
            · @if ($status->hasMoreUnsealedEntries()){{ __('auditor::viewer.audit.integrity.unsealed_more', ['count' => $auditor->formatNumber(\DH\Auditor\Integrity\IntegrityStatus::UNSEALED_COUNT_LIMIT)]) }}@else{{ trans_choice('auditor::viewer.audit.integrity.unsealed', $status->unsealedEntries, ['count' => $auditor->formatNumber($status->unsealedEntries)]) }}@endif
        </dd>
    </div>
    @if ($record && [] !== $record->violations)
    <div class="dh:sm:col-span-2 dh:font-mono">{{ $counts($record->violations) }}</div>
    @endif
    @if ($record && [] !== $record->notices)
    <div class="dh:sm:col-span-2"><span class="dh:font-medium dh:text-dh-foreground">{{ __('auditor::viewer.audit.integrity.notices') }}</span> <span class="dh:font-mono">{{ $counts($record->notices) }}</span></div>
    @endif
    @if ($status->adoptionInProgress)
    <div class="dh:sm:col-span-2 dh:text-dh-warning-foreground">{{ __('auditor::viewer.audit.integrity.adoption') }}</div>
    @endif
</dl>
