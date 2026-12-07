@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.nav.progress'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    @if ($emailFlash === 'failed')
        <p class="kc-flash kc-flash--bad" role="alert">{{ __('kyc_center.flash.email_failed') }}</p>
    @endif

    @include('kyc.center.partials.state-headline')

    <ol class="kc-steps">
        @foreach ($steps as $step)
            <li class="kc-step kc-step--{{ $step['state'] }}">
                <div class="kc-step__head">
                    <h2 class="kc-step__title">{{ $step['title'] }}</h2>
                    <span class="kc-badge kc-badge--step-{{ $step['state'] }}">{{ __('kyc_center.step_state.'.(in_array($step['state'], ['done', 'current', 'todo'], true) ? $step['state'] : 'todo')) }}</span>
                </div>
                <p class="kc-step__text">{{ $step['description'] }}</p>
                @if ($step['actions'] !== [])
                    <div class="kc-step__actions">
                        @foreach ($step['actions'] as $action)
                            @if ($action['kind'] === 'email')
                                @if ($action['available'] && $step['state'] !== 'done')
                                    <form method="post" action="{{ $action['url'] }}">
                                        @csrf
                                        <button type="submit" class="kc-btn">{{ $action['label'] }}</button>
                                    </form>
                                @endif
                            @elseif ($action['url'])
                                <a class="kc-btn kc-btn--ghost" href="{{ $action['url'] }}">{{ $action['label'] }}</a>
                            @endif
                        @endforeach
                    </div>
                @endif
            </li>
        @endforeach
    </ol>
</div>
@endsection
