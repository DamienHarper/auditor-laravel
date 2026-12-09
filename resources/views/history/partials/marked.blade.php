{{-- One side of an old → new change, marked as deleted or inserted; null stays unmarked. --}}@if (null === $value)
<code class="dh:font-mono dh:text-xs dh:text-dh-muted-foreground">null</code>
@elseif ('deleted' === $side)
<code class="dh:whitespace-pre-wrap dh:break-words dh:font-mono dh:text-xs"><del class="dh:rounded-sm dh:bg-dh-deleted dh:text-dh-deleted-foreground">{{ $auditor->valueText($value) }}</del></code>
@else
<code class="dh:whitespace-pre-wrap dh:break-words dh:font-mono dh:text-xs"><ins class="dh:rounded-sm dh:bg-dh-inserted dh:text-dh-inserted-foreground dh:no-underline">{{ $auditor->valueText($value) }}</ins></code>
@endif
