{{-- The sign of a link added to (+) or removed from (−) a relation. --}}@if ($added)
<span class="dh:inline-flex dh:size-4 dh:items-center dh:justify-center dh:rounded-sm dh:bg-dh-inserted dh:font-sans dh:font-bold dh:text-dh-inserted-foreground">+</span>
@else
<span class="dh:inline-flex dh:size-4 dh:items-center dh:justify-center dh:rounded-sm dh:bg-dh-deleted dh:font-sans dh:font-bold dh:text-dh-deleted-foreground">−</span>
@endif
