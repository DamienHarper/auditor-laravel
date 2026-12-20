{{-- One action of a history: icon, author, what it was done on (context), phrase, time, origin, and its technical
     details. Variables: row (item, phrase, context), root (optional "FQCN:id"), dateFormat ("time" in a list grouped
     by day, "datetime" otherwise), shorten (optional: number of fragments kept), details (false to leave them out),
     detailsUrl (optional: where viewer.js loads the details from when they are opened, instead of rendering them),
     showAuthor (false on the page of the author); row.sealed (optional): when the last seal covering it was made. --}}@php $item = $row['item']; @endphp
@php $transaction = $item->entries[0]->transactionId ?? null; @endphp
@php $transactionUrl = $transaction ? $auditor->transactionUrl($transaction, root: $root ?? null) : null; @endphp
@php $showAuthor = $showAuthor ?? true; @endphp
{{-- The whole row leads to the action: the link of its time stretches over the row (::after), the links it names,
     its origin badges and its details sit above that layer. --}}
<li class="dh:relative dh:flex dh:gap-3 dh:rounded-lg dh:py-3{{ $transactionUrl ? ' dh:hover:bg-dh-accent/50' : '' }}" data-dh-auditor-action="{{ $item->key }}" data-dh-auditor-entities="{{ implode(' ', $item->getEntities()) }}">
    @php $tone = match ($row['phrase']->icon) {
        'created' => 'dh:bg-dh-create dh:text-dh-create-foreground',
        'deleted' => 'dh:bg-dh-delete dh:text-dh-delete-foreground',
        'snapshot' => 'dh:bg-dh-muted dh:text-dh-muted-foreground',
        default => 'dh:bg-dh-update dh:text-dh-update-foreground',
    }; @endphp
    <span class="dh:mt-0.5 dh:inline-flex dh:h-6 dh:w-6 dh:shrink-0 dh:items-center dh:justify-center dh:rounded-full {{ $tone }}">@include('auditor::history.partials.icon', ['name' => $row['phrase']->icon])</span>
    <div class="dh:min-w-0 dh:flex-1">
        <p class="dh:text-sm dh:leading-relaxed dh:[&_a]:relative dh:[&_a]:z-10{{ $showAuthor ? '' : ' dh:first-letter:uppercase' }}">
            @if ($showAuthor)
            @php $userUrl = null === $item->userId ? null : $auditor->userUrl($item->userId); @endphp
            @if ($userUrl)
            <a href="{{ $userUrl }}" class="dh:font-semibold dh:hover:underline">{{ $auditor->author($item) }}</a>
            @else
            <span class="dh:font-semibold">{{ $auditor->author($item) }}</span>
            @endif
            @endif
            @if ($row['context'])
            <span>{{ $auditor->phrase($row['context']) }}{{ __('auditor::viewer.audit.history.context_separator') }}</span>
            @endif
            @if ($shorten ?? null)
            <span>{{ $auditor->phrase($auditor->shorten($row['phrase'], $shorten)) }}</span>
            @else
            <span>{{ $auditor->phraseNarrow($row['phrase'], 3) }}</span>
            @endif
        </p>
        {{-- Time, origin and the details toggle on one line, which wraps between them; opened, the details take the
             whole width below. --}}
        <div class="dh:mt-1 dh:flex dh:flex-wrap dh:items-center dh:gap-x-2 dh:gap-y-1 dh:text-xs dh:text-dh-muted-foreground">
            @php $fullDate = $auditor->formatDateTime($item->createdAt, 'full', 'medium'); @endphp
            @php $time = 'time' === ($dateFormat ?? 'time') ? $auditor->formatTime($item->createdAt) : $auditor->formatDateTime($item->createdAt); @endphp
            @if ($transactionUrl)
            <a href="{{ $transactionUrl }}"
               aria-label="{{ __('auditor::viewer.audit.action.title', ['date' => $fullDate]) }}"
               class="dh:whitespace-nowrap dh:text-dh-link dh:underline dh:decoration-dh-link/40 dh:underline-offset-2 dh:hover:decoration-current dh:focus-visible:outline-none dh:after:absolute dh:after:inset-0 dh:after:rounded-lg dh:focus-visible:after:ring-2 dh:focus-visible:after:ring-dh-ring"><time datetime="{{ $item->createdAt->format('c') }}" title="{{ $fullDate }}">{{ $time }}</time></a>
            @else
            <span class="dh:whitespace-nowrap"><time datetime="{{ $item->createdAt->format('c') }}" title="{{ $fullDate }}">{{ $time }}</time></span>
            @endif
            <span class="dh:contents dh:[&>span]:relative dh:[&>span]:z-10">@include('auditor::history.partials.origin', ['item' => $item])</span>
            @if ($row['sealed'] ?? null)
            @include('auditor::history.partials.sealed', ['date' => $row['sealed']])
            @endif
            @if ($details ?? true)
            <details class="dh:group dh:contents dh:[&::details-content]:relative dh:[&::details-content]:z-10 dh:[&::details-content]:basis-full" data-dh-auditor-details>
                <summary class="dh:relative dh:z-10 dh:inline-flex dh:cursor-pointer dh:list-none dh:items-center dh:gap-1 dh:font-medium dh:text-dh-muted-foreground dh:hover:text-dh-foreground dh:[&::-webkit-details-marker]:hidden">
                    <svg class="dh:h-3 dh:w-3 dh:transition-transform dh:group-open:rotate-90" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    <span class="dh:group-open:hidden">{{ __('auditor::viewer.audit.history.details') }}</span>
                    <span class="dh:hidden dh:group-open:inline">{{ __('auditor::viewer.audit.history.hide_details') }}</span>
                </summary>
                @if ($detailsUrl ?? null)
                {{-- loaded by viewer.js when the details are opened; without it, the link leads to the action --}}
                <div class="dh:mt-3" data-dh-auditor-details-src="{{ $detailsUrl }}">
                    <a href="{{ $transactionUrl ?? $detailsUrl }}" class="dh:text-xs dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2">{{ __('auditor::viewer.audit.history.all_details') }}</a>
                </div>
                @else
                @include('auditor::history.details', ['item' => $item, 'root' => $root ?? null])
                @endif
            </details>
            @endif
        </div>
    </div>
</li>
