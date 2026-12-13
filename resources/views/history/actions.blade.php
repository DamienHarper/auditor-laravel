{{-- Actions grouped by day, then the link to older ones. Also the HTML fragment viewer.js loads in place of that link.
     Variables: rows, root (optional), more (query of the next page, or null), moreRoute, moreRouteParameters,
     continued (day the previous fragment ended on, set on a fragment only), showAuthor (false on the page of the
     author), detailsRoute and detailsRouteParameters (optional: the route that serves the details of an action, loaded
     when they are opened). --}}@php $current = $continued ?? ''; @endphp
@php $opened = false; @endphp
@foreach ($rows as $row)
@php $day = $row['item']->createdAt->format('Y-m-d'); @endphp
@if ($day !== $current)
@if ($opened)
</ol>
@endif
<h3 class="dh:mt-6 dh:text-xs dh:font-semibold dh:uppercase dh:tracking-wide dh:text-dh-muted-foreground">@include('auditor::history.partials.day-label', ['date' => $row['item']->createdAt])</h3>
<ol class="dh:divide-y dh:divide-dh-border">
@php $opened = true; @endphp
@php $current = $day; @endphp
@elseif (!$opened)
<ol class="dh:divide-y dh:divide-dh-border">
@php $opened = true; @endphp
@endif
@php $transaction = $row['item']->entries[0]->transactionId ?? null; @endphp
@include('auditor::history.row', ['row' => $row, 'root' => $root ?? null, 'dateFormat' => 'time', 'showAuthor' => $showAuthor ?? true, 'shorten' => null, 'details' => true, 'detailsUrl' => $transaction && isset($detailsRoute) ? route($detailsRoute, [...($detailsRouteParameters ?? []), 'details' => $transaction]) : null])
@endforeach
@if ($opened)
</ol>
@endif
@if ([] === $rows && !isset($continued))
<p class="dh:py-8 dh:text-center dh:text-sm dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.no_actions') }}</p>
@endif
@if ($more)
<div class="dh:mt-4 dh:text-center" data-dh-auditor-more-container>
    <a href="{{ route($moreRoute, [...$moreRouteParameters, ...$more, 'day' => $current]) }}"
       class="dh-auditor-control dh:inline-flex dh:items-center dh:font-medium"
       data-dh-auditor-more>{{ __('auditor::viewer.audit.history.older') }}</a>
</div>
@endif
