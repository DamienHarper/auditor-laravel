{{-- Author of an audit entry: links to the user's global timeline when the entry carries a usable blame_id, otherwise
     shows the recorded username (or "anonymous"). --}}@php $userId = null === $entry->userId ? '' : (string) $entry->userId; @endphp
@if ('' !== $userId)
<a href="{{ route('auditor.user', ['id' => $userId]) }}" class="dh:font-medium dh:hover:underline">{{ $entry->username ?? $userId }}</a>
@else
<span class="dh:font-medium">{{ $entry->username ?? __('auditor::viewer.audit.audit_details.anonymous') }}</span>
@endif
