@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.requirements.heading'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    <h1>{{ __('kyc_center.requirements.heading') }}</h1>

    <section class="kc-card">
        <h2>{{ __('kyc_center.requirements.general') }}</h2>
        <ul class="kc-list">
            @foreach ($general as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    </section>

    <section class="kc-grid">
        @foreach ($accepted as $group)
            <article class="kc-card">
                <h2>{{ $group['title'] }}</h2>
                <ul class="kc-list">
                    @foreach ($group['documents'] as $name)
                        <li>{{ $name }}</li>
                    @endforeach
                </ul>
            </article>
        @endforeach
    </section>

    <section class="kc-card">
        <h2>{{ __('kyc_center.requirements.guidelines') }}</h2>
        <ul class="kc-list kc-list--marks">
            @foreach ($guidelines as $tip)
                <li class="kc-tip kc-tip--{{ $tip['kind'] }}"><span class="kc-tip__mark" aria-hidden="true">{{ $tip['kind'] === 'ok' ? '✓' : '✕' }}</span> {{ $tip['text'] }}</li>
            @endforeach
        </ul>
    </section>

    <p class="kc-note">{{ $privacy }}</p>
</div>
@endsection
