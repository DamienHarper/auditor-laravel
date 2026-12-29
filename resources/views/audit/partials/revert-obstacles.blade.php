{{-- What prevents a revert, or what it leaves as it is. --}}
<ul class="dh:mt-2 dh:list-disc dh:space-y-1 dh:pl-5">
    @foreach ($obstacles as $obstacle)
        <li>
            @if ($obstacle['object'])
                @include('auditor::history.object-reference', ['reference' => $obstacle['object']])
                @if (null !== $obstacle['field'])
                    · <span title="{{ $obstacle['field'] }}">{{ $auditor->fieldLabel($obstacle['object']->class, $obstacle['field']) }}</span>
                @endif
                —
            @endif
            {{ __('auditor::viewer.audit.revert.obstacle.'.$obstacle['kind']) }}
            @if (null !== $obstacle['reason'])
                <code class="dh:break-words dh:font-mono dh:text-xs">{{ $obstacle['reason'] }}</code>
            @endif
        </li>
    @endforeach
</ul>
