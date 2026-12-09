{{-- <x-auditor::history>: the actions of a history and the elements of the application, most recent first. Slots:
     "title", "empty"; an element is rendered by the "element-view" view (as $element), as HTML when it is Htmlable,
     as text otherwise. --}}
<section {{ $attributes->merge(['class' => 'dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card dh:px-4 dh:py-3 dh:text-dh-card-foreground', 'data-dh-auditor-history' => $root ?? '']) }}@if ($firstCursor) data-dh-auditor-first-cursor="{{ $firstCursor }}"@endif>
    <h2 class="dh:text-sm dh:font-semibold">{{ isset($title) && $title->isNotEmpty() ? $title : __('auditor::viewer.audit.component.title') }}</h2>
    @if ([] === $rows)
    <p class="dh:py-4 dh:text-sm dh:text-dh-muted-foreground">{{ isset($empty) && $empty->isNotEmpty() ? $empty : __('auditor::viewer.audit.component.empty') }}</p>
    @else
    <ol class="dh:divide-y dh:divide-dh-border">
        @foreach ($rows as $line)
        @if ($line['row'])
        @include('auditor::history.row', ['row' => $line['row'], 'root' => $root, 'dateFormat' => 'datetime', 'shorten' => null, 'details' => $showDetails, 'showAuthor' => true])
        @else
        @php $element = $line['element']; @endphp
        <li class="dh:py-3" data-dh-auditor-element>@if (null !== $elementView)@include($elementView, ['element' => $element])@elseif ($element instanceof \Illuminate\Contracts\Support\Htmlable){{ $element }}@else{{ $element instanceof \Stringable ? (string) $element : '' }}@endif</li>
        @endif
        @endforeach
    </ol>
    @endif
    @if ($olderUrl || $viewerUrl)
    <div class="dh:mt-2 dh:flex dh:justify-between dh:gap-4 dh:text-sm">
        @if ($olderUrl)
        <a href="{{ $olderUrl }}" class="dh:inline-flex dh:h-8 dh:items-center dh:rounded-lg dh:border dh:border-dh-input dh:bg-dh-card dh:px-2.5 dh:font-medium dh:text-dh-foreground dh:shadow-xs dh:transition-shadow dh:hover:bg-dh-accent dh:focus-visible:outline-none dh:focus-visible:ring-3 dh:focus-visible:ring-dh-ring dh:dark:bg-dh-input/30" data-dh-auditor-older>{{ __('auditor::viewer.audit.component.older') }}</a>
        @else
        <span></span>
        @endif
        @if ($viewerUrl)
        <a href="{{ $viewerUrl }}" class="dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">{{ __('auditor::viewer.audit.component.open_in_viewer') }} →</a>
        @endif
    </div>
    @endif
</section>
