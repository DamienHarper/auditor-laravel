{{-- Activity of a model over the last days, as bars linking to its stream on that day. Variables: data (0-100 per
     day), raw (actions per day), days, dates, entity. --}}@php $hasActivity = [] !== array_filter($data, static fn (int $value): bool => $value > 0); @endphp
<div class="dh:relative dh:z-10 dh:flex dh:items-end dh:gap-px dh:h-4 dh:w-full dh:max-w-[40%] dh:shrink-0" title="{{ __('auditor::viewer.audit.activity_graph.period', ['days' => $days]) }}">
    @foreach ($data as $index => $value)
        @php $rawValue = $raw[$index] ?? 0; @endphp
        @php $date = $dates[$index] ?? null; @endphp
        @php $label = (null !== $date ? $date.' · ' : '').trans_choice('auditor::viewer.audit.history.actions_count', $rawValue); @endphp
        {{-- Bar height in 5 % steps, rendered by the dh-auditor-bar-h-* classes of app.css (no style attribute: CSP) --}}
        @php $height = $hasActivity ? ($value > 0 ? (int) round(max(15, $value) / 5) * 5 : 5) : 20; @endphp
        @php $color = $hasActivity ? 'dh:bg-dh-brand' : 'dh:bg-dh-muted'; @endphp
        @if (null !== $date)
            <a href="{{ $auditor->entityUrl($entity, null, ['date_from' => $date, 'date_to' => $date]) }}"
               class="dh:group dh:flex dh:flex-1 dh:items-end dh:h-full dh:rounded-sm" title="{{ $label }}" aria-label="{{ $label }}"
               data-audit-date="{{ $date }}" data-audit-count="{{ $rawValue }}">
                <span class="dh:w-full dh:rounded-sm dh:group-hover:bg-dh-brand-to dh:group-focus-visible:bg-dh-brand-to {{ $color }} dh-auditor-bar-h-{{ $height }}"></span>
            </a>
        @else
            <div class="dh:flex-1 dh:rounded-sm {{ $color }} dh-auditor-bar-h-{{ $height }}" title="{{ $label }}"></div>
        @endif
    @endforeach
</div>
