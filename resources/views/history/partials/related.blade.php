{{-- One side of a relation (an association diff summary), linked to the history of the object when it is viewable.
     The provider stores the identifier under the primary key name, and adds "pkName" when that name is not "id". --}}@php $id = isset($summary['pkName']) ? ($summary[$summary['pkName']] ?? null) : ($summary['id'] ?? null); @endphp
@if ($auditor->isViewable($summary['class']))
<a href="{{ $auditor->entityUrl($summary['class'], $id) }}" class="dh:text-dh-link dh:underline dh:decoration-dh-link/40 dh:underline-offset-2 dh:hover:decoration-current" title="{{ $summary['class'] }}">{{ class_basename($summary['class']) }} #{{ $id }}</a>
@else
<span title="{{ $summary['class'] }}">{{ class_basename($summary['class']) }} #{{ $id }}</span>
@endif
