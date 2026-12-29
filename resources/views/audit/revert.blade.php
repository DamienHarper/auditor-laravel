@extends($auditor->layout())

@section('title', __('auditor::viewer.audit.revert.title').' · auditor')

@section('dh_auditor_content')
{{-- Root of the viewer content: bounds the reset of viewer.css, for a layout that extends the one of the application --}}
<div data-dh-auditor-viewer>
    <nav class="dh:mb-3 dh:text-sm dh:text-dh-muted-foreground" aria-label="breadcrumb">
        <a href="{{ route('auditor.index') }}" class="dh:hover:underline">{{ __('auditor::viewer.audit.header.home') }}</a>
        <span class="dh:mx-1">/</span>
        <a href="{{ route('auditor.transaction', ['hash' => $hash]) }}" class="dh:break-all dh:hover:underline">{{ $hash }}</a>
        <span class="dh:mx-1">/</span>
        <span>{{ __('auditor::viewer.audit.revert.title') }}</span>
    </nav>

    <h1 class="dh:text-xl dh:font-semibold dh:leading-snug">{{ __('auditor::viewer.audit.revert.title') }}</h1>
    <p class="dh:mt-1 dh:text-sm dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.revert.help') }}</p>

    @if ($isChanged)
        <p role="alert" class="dh:mt-4 dh:rounded-lg dh:border dh:border-dh-warning-border dh:bg-dh-warning dh:px-4 dh:py-3 dh:text-sm dh:text-dh-warning-foreground">{{ __('auditor::viewer.audit.revert.changed') }}</p>
    @endif

    @if (null !== $error)
        <p role="alert" class="dh:mt-4 dh:rounded-lg dh:border dh:border-dh-warning-border dh:bg-dh-warning dh:px-4 dh:py-3 dh:text-sm dh:text-dh-warning-foreground">{{ __('auditor::viewer.audit.revert.impossible') }} <code class="dh:break-words dh:font-mono dh:text-xs">{{ $error }}</code></p>
    @else
        @if ([] !== $obstacles)
            <section class="dh:mt-4 dh:rounded-lg dh:border dh:border-dh-warning-border dh:bg-dh-warning dh:px-4 dh:py-3 dh:text-sm dh:text-dh-warning-foreground">
                <h2 class="dh:font-semibold">{{ __('auditor::viewer.audit.revert.obstacles') }}</h2>
                @include('auditor::audit.partials.revert-obstacles', ['obstacles' => $obstacles])
            </section>
        @endif

        @if ([] !== $obstacles || 'refuse' !== $strategy)
            <nav class="dh:mt-4 dh:text-sm" aria-label="{{ __('auditor::viewer.audit.revert.strategy.label') }}">
                <span class="dh:text-dh-muted-foreground">{{ __('auditor::viewer.audit.revert.strategy.label') }}</span>
                <span class="dh:mt-2 dh:flex dh:flex-wrap dh:gap-2">
                    @foreach ($strategies as $name)
                        <a href="{{ route('auditor.revert', ['hash' => $hash, 'conflict' => $name]) }}" class="dh-auditor-control dh:inline-flex dh:items-center{{ $name === $strategy ? ' dh:font-semibold dh:ring-2 dh:ring-dh-ring' : '' }}" @if ($name === $strategy) aria-current="true" @endif>{{ __('auditor::viewer.audit.revert.strategy.'.$name) }}</a>
                    @endforeach
                </span>
            </nav>
        @endif

        @if ([] === $operations)
            @if ([] === $obstacles)
                <p class="dh:mt-6 dh:text-sm">{{ __('auditor::viewer.audit.revert.nothing') }}</p>
            @endif
        @else
            <div class="dh:mt-6 dh:overflow-x-auto dh:rounded-xl dh:border dh:border-dh-border dh:bg-dh-card">
                <table class="dh:w-full dh:min-w-[48rem] dh:table-fixed dh:text-left dh:text-sm dh:text-dh-foreground">
                    <colgroup>
                        <col class="dh:w-[14%]">
                        <col class="dh:w-1/4">
                    </colgroup>
                    <thead class="dh:bg-dh-muted/50 dh:text-xs dh:text-dh-muted-foreground">
                        <tr>
                            <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.revert.operation.label') }}</th>
                            <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.object') }}</th>
                            <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.history.field') }}</th>
                            <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.revert.current') }}</th>
                            <th class="dh:px-3 dh:py-2 dh:font-medium">{{ __('auditor::viewer.audit.revert.put_back') }}</th>
                        </tr>
                    </thead>
                    <tbody class="dh:divide-y dh:divide-dh-border dh:align-top">
                        @foreach ($operations as $operation)
                            @forelse ($operation['changes'] as $change)
                                <tr>
                                    <td class="dh:px-3 dh:py-2">@if ($loop->first){{ __('auditor::viewer.audit.revert.operation.'.$operation['kind']) }}@endif</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2">@if ($loop->first) @include('auditor::history.object-reference', ['reference' => $operation['object']]) @endif</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2" title="{{ $change['field'] }}">{{ $auditor->fieldLabel($operation['object']->class, $change['field']) }}</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2">@if (!in_array($operation['kind'], ['create', 'link'], true)) @include('auditor::audit.partials.revert-value', ['value' => $change['old']]) @endif</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2">@if ('unlink' !== $operation['kind']) @include('auditor::audit.partials.revert-value', ['value' => $change['new']]) @endif</td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="dh:px-3 dh:py-2">{{ __('auditor::viewer.audit.revert.operation.'.$operation['kind']) }}</td>
                                    <td class="dh:break-words dh:px-3 dh:py-2">@include('auditor::history.object-reference', ['reference' => $operation['object']])</td>
                                    <td class="dh:px-3 dh:py-2 dh:text-dh-muted-foreground" colspan="3">—</td>
                                </tr>
                            @endforelse
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ([] !== $overwritten)
            <section class="dh:mt-6 dh:text-sm">
                <h2 class="dh:font-semibold">{{ __('auditor::viewer.audit.revert.overwritten') }}</h2>
                @include('auditor::audit.partials.revert-obstacles', ['obstacles' => $overwritten])
            </section>
        @endif

        @if ([] !== $notices)
            <section class="dh:mt-6 dh:text-sm">
                <h2 class="dh:font-semibold">{{ __('auditor::viewer.audit.revert.notices') }}</h2>
                @include('auditor::audit.partials.revert-obstacles', ['obstacles' => $notices])
            </section>
        @endif
    @endif

    <form method="post" action="{{ route('auditor.revert', ['hash' => $hash]) }}" class="dh:mt-6 dh:flex dh:gap-2">
        @if (null !== $fingerprint)
            <input type="hidden" name="_token" value="{{ $token }}">
            <input type="hidden" name="conflict" value="{{ $strategy }}">
            <input type="hidden" name="plan" value="{{ $fingerprint }}">
            <button type="submit" class="dh-auditor-control dh-auditor-control-primary">{{ __('auditor::viewer.audit.revert.confirm') }}</button>
        @endif
        <a href="{{ route('auditor.transaction', ['hash' => $hash]) }}" class="dh-auditor-control dh:inline-flex dh:items-center">{{ __('auditor::viewer.audit.revert.cancel') }}</a>
    </form>
</div>
@endsection
