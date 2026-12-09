{{-- Type of an audit entry, in three meanings: creation (inserted), deletion (deleted), anything else (neutral). --}}@if ('insert' === $type && ($snapshot ?? false))
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:border dh:border-dh-border dh:text-dh-foreground">SNAPSHOT</span>
@elseif ('insert' === $type)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:bg-dh-inserted dh:text-dh-inserted-foreground">INSERT</span>
@elseif ('remove' === $type)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:bg-dh-deleted dh:text-dh-deleted-foreground">REMOVE</span>
@elseif ('associate' === $type)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:bg-dh-muted dh:text-dh-foreground">LINK</span>
@elseif ('dissociate' === $type)
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:bg-dh-muted dh:text-dh-foreground">UNLINK</span>
@else
<span class="dh:inline-flex dh:h-5 dh:items-center dh:rounded-full dh:px-2 dh:text-xs dh:font-medium dh:bg-dh-muted dh:text-dh-foreground">{{ mb_strtoupper($type) }}</span>
@endif
