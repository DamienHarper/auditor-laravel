{{-- The state of a chained audit table (IntegrityState value) as a badge, its explanation as title; "late" appended
     when the verification is overdue. Variables: status (IntegrityStatus), late. --}}@php
$state = $status->state()->value;
$tone = match (true) {
    'failed' === $state => 'dh:bg-dh-delete dh:text-dh-delete-foreground',
    'untrusted' === $state || $late => 'dh:border dh:border-dh-warning-border dh:bg-dh-warning dh:text-dh-warning-foreground',
    'verified' === $state => 'dh:bg-dh-create dh:text-dh-create-foreground',
    default => 'dh:bg-dh-muted dh:text-dh-muted-foreground',
};
$help = __('auditor::viewer.audit.integrity.state_help.'.$state).($late ? ' '.__('auditor::viewer.audit.integrity.late_help') : '');
@endphp
<span class="dh:inline-flex dh:h-5 dh:items-center dh:gap-1 dh:whitespace-nowrap dh:rounded-full dh:px-2 dh:text-[11px] dh:font-medium {{ $tone }}" title="{{ $help }}" data-dh-auditor-integrity="{{ $state }}{{ $late ? ' late' : '' }}">
    @if ('verified' === $state)
    <svg class="dh:size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
    @elseif ('failed' === $state || 'untrusted' === $state)
    <svg class="dh:size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/></svg>
    @endif
    {{ __('auditor::viewer.audit.integrity.state.'.$state) }}@if ($late) · {{ __('auditor::viewer.audit.integrity.late') }}@endif
</span>
