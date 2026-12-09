{{-- An object named by a phrase, linked to the URL of $auditor->objectUrl() when the reader may see it, and marked
     when it no longer exists ($auditor->isDeleted(), for the references a page checked), unless the phrase itself
     tells its deletion. --}}@php $url = $auditor->objectUrl($reference); @endphp
<strong class="dh:font-medium">@if ($url?->visible)<a href="{{ $url->url }}" class="dh:text-dh-link dh:underline dh:decoration-dh-link/40 dh:underline-offset-2 dh:hover:decoration-current">{{ $reference->label }}</a>@else{{ $reference->label }}@endif</strong>@if (!$reference->deletedByThePhrase && $auditor->isDeleted($reference)) <span class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.history.deleted') }}</span>@endif
