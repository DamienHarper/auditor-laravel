{{-- A phrase whose last fragments give way to their summary ("and 4 other changes") below the sm breakpoint: rendered
     by $auditor->phraseNarrow(), once for every width. Variables: head, rest, summary (lists of parts). The parts are
     rendered here, as in auditor::history.phrase, rather than through @include: Laravel trims the leading white space
     of a rendered view, which would join " and 4 other changes" to the word before it. --}}@include('auditor::history.phrase', ['parts' => $head])<span class="dh:hidden dh:sm:inline">@foreach ($rest as $part)
@if ('value' === $part->kind)<strong>{{ $part->value }}</strong>@elseif ('object' === $part->kind)@include('auditor::history.object-reference', ['reference' => $part])@else{{ $part }}@endif
@endforeach
</span><span class="dh:sm:hidden">@foreach ($summary as $part)
@if ('value' === $part->kind)<strong>{{ $part->value }}</strong>@elseif ('object' === $part->kind)@include('auditor::history.object-reference', ['reference' => $part])@else{{ $part }}@endif
@endforeach
</span>
