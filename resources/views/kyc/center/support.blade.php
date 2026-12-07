@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.support.heading'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    <h1>{{ __('kyc_center.support.heading') }}</h1>

    @if ($kyc['support']['always_available'])
        <p class="kc-note">{{ __('kyc_center.support.always') }}</p>
    @endif

    <section class="kc-grid">
        @foreach ($channels as $channel)
            <article class="kc-card">
                <h2>{{ $channel['title'] }}</h2>
                <p>{{ $channel['description'] }}</p>
                @if ($channel['url'])
                    <a class="kc-btn kc-btn--ghost" href="{{ $channel['url'] }}">{{ $channel['label'] }}</a>
                @endif
            </article>
        @endforeach
    </section>

    <section class="kc-card">
        <h2>{{ __('kyc_center.support.faq') }}</h2>
        @foreach ($faq as $item)
            <details class="kc-faq">
                <summary>{{ $item['question'] }}</summary>
                <p>{{ $item['answer'] }}</p>
            </details>
        @endforeach
    </section>
</div>
@endsection
