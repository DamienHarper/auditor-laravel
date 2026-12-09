{{-- Technical details of an action: every change with its raw field and values, then the transaction and the blame.
     Variables: item (HistoryItem), root (optional, "FQCN:id" of the history the action is shown in). --}}@php $first = $item->entries[0]; @endphp
<div class="dh:mt-3 dh:overflow-x-auto dh:rounded-lg dh:border dh:border-dh-border dh:bg-dh-card">
    {{-- On a narrow screen, each change is stacked (object, field, then the change) instead of three squeezed columns.
         From the sm breakpoint, a table whose column widths never change, so that the columns line up from one
         action to the next. A change shows in one column, in a form that depends on its values: the changed words in
         place, old → new, or the old text above the new one. --}}
    <table class="dh:block dh:w-full dh:text-left dh:text-xs dh:text-dh-foreground dh:sm:table dh:sm:min-w-[40rem] dh:sm:table-fixed">
        <colgroup>
            <col class="dh:w-1/5">
            <col class="dh:w-1/5">
            <col class="dh:w-3/5">
        </colgroup>
        <thead class="dh:hidden dh:bg-dh-muted/50 dh:text-dh-muted-foreground dh:sm:table-header-group">
            <tr>
                <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.object') }}</th>
                <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.field') }}</th>
                <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.change') }}</th>
            </tr>
        </thead>
        <tbody class="dh:block dh:divide-y dh:divide-dh-border dh:sm:table-row-group">
        @php $previous = null; @endphp
        @foreach ($item->getChanges() as $change)
            @php $object = class_basename($change->entity).' #'.$change->objectId; @endphp
            <tr class="dh:block dh:py-1.5 dh:align-top dh:sm:table-row dh:sm:py-0">
                <td class="dh:block dh:break-words dh:px-3 dh:py-0.5 dh:text-dh-muted-foreground dh:empty:hidden dh:sm:table-cell dh:sm:py-2 dh:sm:empty:table-cell">@if ($object !== $previous)<span class="dh:font-medium dh:text-dh-foreground" title="{{ $change->entity }}">{{ $object }}</span>@endif</td>
                @if ($change->kind->isEntityLevel())
                    @php $values = 'deleted' === $change->kind->value ? $change->old : $change->new; @endphp
                    @if (is_iterable($values) && count($values) > 0)
                        {{-- One row per field, the value as it was written: the type of the entry tells whether it was
                             created or removed. <details> cannot wrap table rows, so the rows sit in a nested table whose
                             columns have the widths of the Field and Change columns (20 % and 60 % of the row). --}}
                        <td class="dh:block dh:p-0 dh:sm:table-cell" colspan="2">
                            <details>
                                <summary class="dh:cursor-pointer dh:px-3 dh:py-0.5 dh:sm:py-2 dh:text-dh-muted-foreground">{{ trans_choice('auditor::viewer.audit.history.fields_count', count($values)) }}</summary>
                                <table class="dh:block dh:w-full dh:sm:table dh:sm:table-fixed">
                                    <colgroup>
                                        <col class="dh:w-1/4">
                                        <col class="dh:w-3/4">
                                    </colgroup>
                                    <tbody class="dh:block dh:sm:table-row-group">
                                    @foreach ($values as $field => $value)
                                        <tr class="dh:block dh:py-1 dh:align-top dh:sm:table-row dh:sm:py-0" data-field="{{ $field }}">
                                            <td class="dh:block dh:break-words dh:px-3 dh:text-dh-muted-foreground dh:sm:table-cell dh:sm:py-1">{{ $auditor->fieldLabel($change->entity, (string) $field) }} <span class="dh:block dh:break-all dh:font-mono dh:text-[11px] dh:text-dh-muted-foreground">{{ $field }}</span></td>
                                            <td class="dh:block dh:px-3 dh:sm:table-cell dh:sm:py-1">@include('auditor::history.partials.value', ['value' => isset($change->labels[$field]) && is_iterable($value) ? $change->labels[$field] : $value])</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </details>
                        </td>
                    @else
                        <td class="dh:block dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2" colspan="2"><span class="dh:text-dh-muted-foreground">—</span></td>
                    @endif
                @else
                    <td class="dh:block dh:break-words dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2">
                        {{ $auditor->fieldLabel($change->entity, (string) $change->field) }}
                        <span class="dh:block dh:break-all dh:font-mono dh:text-[11px] dh:text-dh-muted-foreground">{{ $change->field }}</span>
                    </td>
                    @if (in_array($change->kind->value, ['added', 'removed'], true))
                        <td class="dh:block dh:break-words dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2">
                            @include('auditor::history.partials.sign', ['added' => 'added' === $change->kind->value]) {{ class_basename($change->getTargetClass() ?? '') }} #{{ $change->getTargetId() }}
                            @if (null !== ($change->newLabel ?? $change->oldLabel))“{{ $change->newLabel ?? $change->oldLabel }}”@endif
                        </td>
                    @elseif ('json' === $change->kind->value)
                        <td class="dh:block dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2">@include('auditor::history.partials.raw', ['value' => $change->new])</td>
                    @else
                        <td class="dh:block dh:px-3 dh:py-0.5 dh:sm:table-cell dh:sm:py-2">@include('auditor::history.partials.text-change', [
                            'old' => null !== $change->oldLabel && is_iterable($change->old) ? $change->oldLabel : $change->old,
                            'new' => null !== $change->newLabel && is_iterable($change->new) ? $change->newLabel : $change->new,
                        ])</td>
                    @endif
                @endif
            </tr>
            @php $previous = $object; @endphp
        @endforeach
        </tbody>
    </table>
</div>
<div class="dh:mt-2 dh:flex dh:flex-wrap dh:items-center dh:gap-x-4 dh:gap-y-1 dh:font-mono dh:text-[11px] dh:text-dh-muted-foreground">
    @if ($first->transactionId)<span>transaction {{ $first->transactionId }}</span>@endif
    @if (null !== $first->userId)<span>blame_id {{ $first->userId }}</span>@endif
    @if ($first->ip)<span>{{ $first->ip }}</span>@endif
    @if ($first->userFirewall)<span>{{ __('auditor::viewer.audit.history.firewall') }} {{ $first->userFirewall }}</span>@endif
    @if (isset($first->extraData['route']))<span>route {{ $first->extraData['route'] }}</span>@endif
    <span>{{ __('auditor::viewer.audit.history.schema') }} v{{ $first->schemaVersion }}</span>
    @php $detailsUrl = $first->transactionId ? $auditor->transactionUrl($first->transactionId, root: $root ?? null) : null; @endphp
    @if ($detailsUrl)
        <a class="dh:ml-auto dh:font-sans dh:text-xs dh:font-medium dh:text-dh-link dh:underline dh:underline-offset-4 dh:hover:decoration-2"
           href="{{ $detailsUrl }}">{{ __('auditor::viewer.audit.history.all_details') }}</a>
    @endif
</div>
