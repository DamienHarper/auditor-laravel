{{-- A history phrase: text escaped, values in <strong>, object references through their own view. No white space
     around the parts: the phrase is rendered inside a sentence. Variables: phrase, or parts (a slice of its parts). --}}@foreach ($parts ?? $phrase->getParts() as $part)
@if ('value' === $part->kind)<strong>{{ $part->value }}</strong>@elseif ('object' === $part->kind)@include('auditor::history.object-reference', ['reference' => $part])@else{{ $part }}@endif
@endforeach
