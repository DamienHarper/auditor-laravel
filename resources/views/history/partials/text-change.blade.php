{{-- A change of a value, in a form that depends on the values ($auditor->textChange()): the changed words in place,
     the old text above the new one, or old → new. Shared by the action details and the comparison of two revisions. --}}@php $text = $auditor->textChange($old, $new); @endphp
@if (null !== $text && 'inline' === $text['mode'])
{{-- between quotes only when one of the texts needs them to be read --}}@php $quote = $auditor->isAmbiguousText($old) || $auditor->isAmbiguousText($new) ? '"' : ''; @endphp
<code class="dh:whitespace-pre-wrap dh:break-words dh:font-mono dh:text-xs">{{ $quote }}@foreach ($text['runs'] as [$kind, $run])
@if ('delete' === $kind)<del class="dh:rounded-sm dh:bg-dh-deleted dh:text-dh-deleted-foreground">{{ $run }}</del>@elseif ('insert' === $kind)<ins class="dh:rounded-sm dh:bg-dh-inserted dh:text-dh-inserted-foreground dh:no-underline">{{ $run }}</ins>@else{{ $run }}@endif
@endforeach
{{ $quote }}</code>
@elseif (null !== $text && 'stack' === $text['mode'])
<div class="dh:flex dh:flex-col dh:gap-1">
    <code class="dh:whitespace-pre-wrap dh:break-words dh:font-mono dh:text-xs"><del class="dh:rounded-sm dh:bg-dh-deleted dh:text-dh-deleted-foreground">{{ $auditor->valueText($old) }}</del></code>
    <code class="dh:whitespace-pre-wrap dh:break-words dh:font-mono dh:text-xs"><ins class="dh:rounded-sm dh:bg-dh-inserted dh:text-dh-inserted-foreground dh:no-underline">{{ $auditor->valueText($new) }}</ins></code>
</div>
@else
@include('auditor::history.partials.marked', ['value' => $old, 'side' => 'deleted']) <span class="dh:text-dh-muted-foreground">→</span> @include('auditor::history.partials.marked', ['value' => $new, 'side' => 'inserted'])
@endif
