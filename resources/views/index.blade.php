@extends('auditor::layout')

@section('title', 'Auditable Entities')

@section('content')
<h1>Auditable Entities</h1>

@if(empty($entities))
    <p class="empty">No auditable entities are configured.</p>
@else
    <table>
        <thead>
            <tr>
                <th>Entity</th>
                <th>Audit Table</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach($entities as $entity)
            <tr>
                <td>
                    <strong>{{ $entity['short_name'] }}</strong><br>
                    <small style="color:#64748b">{{ $entity['fqcn'] }}</small>
                </td>
                <td><code>{{ $entity['audit_table'] }}</code></td>
                <td>
                    <a href="{{ route('auditor.show', ['entity' => str_replace('\\', '-', $entity['fqcn'])]) }}">
                        View history →
                    </a>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
@endif
@endsection
