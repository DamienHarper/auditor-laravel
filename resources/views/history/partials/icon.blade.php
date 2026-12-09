{{-- Icon of a change: created, snapshot, deleted, edited, status, toggle, text, added, removed, json (any other name
     gets the edit icon). --}}@php $paths = [
    'created' => 'M12 5v14M5 12h14',
    'snapshot' => 'M4 7h3l2-3h6l2 3h3v12H4z M12 16a3 3 0 100-6 3 3 0 000 6z',
    'deleted' => 'M5 7h14M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3',
    'status' => 'M4 12l5 5L20 6',
    'toggle' => 'M7 7h10a5 5 0 010 10H7A5 5 0 017 7z M7 12a2 2 0 104 0 2 2 0 00-4 0',
    'text' => 'M4 6h16M4 10h16M4 14h10M4 18h7',
    'added' => 'M12 5v14M5 12h14',
    'removed' => 'M5 12h14',
    'json' => 'M8 4c-2 0-2 2-2 4s-2 4-2 4 2 2 2 4 0 4 2 4M16 4c2 0 2 2 2 4s2 4 2 4-2 2-2 4 0 4-2 4',
    'edited' => 'M4 20h4L19 9l-4-4L4 16z',
]; @endphp
<svg class="dh:h-3.5 dh:w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $paths[$name] ?? $paths['edited'] }}"/></svg>
