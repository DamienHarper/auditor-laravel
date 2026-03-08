@extends('auditor::layout')

@section('title', 'Audit History — ' . $shortName)

@section('content')
<p class="breadcrumb">
    <a href="{{ route('auditor.index') }}">Entities</a> /
    {{ $shortName }}
</p>

<h1>Audit History — {{ $shortName }}</h1>
<p style="color:#64748b;font-size:.875rem;margin-bottom:1rem;">
    {{ $pagination['numResults'] }} entr{{ $pagination['numResults'] !== 1 ? 'ies' : 'y' }} total
</p>

@if($pagination['numResults'] === 0)
    <p class="empty">No audit entries found for this entity.</p>
@else
    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Type</th>
                <th>Object ID</th>
                <th>User</th>
                <th>IP</th>
                <th>Changes</th>
                <th>Date</th>
            </tr>
        </thead>
        <tbody>
            @foreach($pagination['results'] as $entry)
            <tr>
                <td>{{ $entry->id }}</td>
                <td>
                    <span class="badge badge-{{ $entry->type }}">{{ strtoupper($entry->type) }}</span>
                </td>
                <td><code>{{ $entry->objectId }}</code></td>
                <td>
                    @if($entry->username)
                        {{ $entry->username }}
                        @if($entry->userId)
                            <small style="color:#64748b">(#{{ $entry->userId }})</small>
                        @endif
                    @else
                        <span style="color:#94a3b8">—</span>
                    @endif
                </td>
                <td>{{ $entry->ip ?? '—' }}</td>
                <td>
                    @php $diffs = $entry->getDiffs(); @endphp
                    @if(!empty($diffs))
                        <details>
                            <summary style="cursor:pointer;font-size:.8rem">{{ count($diffs) }} field(s)</summary>
                            <pre style="margin-top:.5rem">{{ json_encode($diffs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                        </details>
                    @else
                        <span style="color:#94a3b8">—</span>
                    @endif
                </td>
                <td style="white-space:nowrap">
                    {{ $entry->createdAt?->format('Y-m-d H:i:s') ?? '—' }}
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>

    @if($pagination['haveToPaginate'])
    <div class="pagination">
        @if($pagination['hasPreviousPage'])
            <a href="{{ request()->fullUrlWithQuery(['page' => $pagination['previousPage']]) }}">&laquo; Previous</a>
        @endif

        <span class="current">Page {{ $pagination['currentPage'] }} of {{ $pagination['numPages'] }}</span>

        @if($pagination['hasNextPage'])
            <a href="{{ request()->fullUrlWithQuery(['page' => $pagination['nextPage']]) }}">Next &raquo;</a>
        @endif
    </div>
    @endif
@endif
@endsection
