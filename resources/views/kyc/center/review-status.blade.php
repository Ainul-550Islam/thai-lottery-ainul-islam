@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.nav.review_status'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    <section class="kc-hero kc-hero--{{ $kyc['state'] }}">
        <h1 class="kc-hero__title">{{ $headline['title'] }}</h1>
        <p class="kc-hero__text">{{ $headline['text'] }}</p>
    </section>

    @foreach ($documents as $row)
        <section class="kc-card">
            <header class="kc-card__head">
                <h2>{{ $row['slot']->title() }}</h2>
                @include('kyc.center.partials.badge', ['status' => $row['doc']['status']])
            </header>
            @if ($row['doc']['type'] !== '')
                <p class="kc-card__meta">{{ $row['doc']['type'] }}</p>
            @endif
            @if ($row['doc']['reason'] !== '')
                <p class="kc-flash kc-flash--bad">{{ $row['doc']['reason'] }}</p>
            @endif
            <ol class="kc-timeline">
                @foreach ($row['timeline'] as $step)
                    <li class="kc-timeline__item kc-timeline__item--{{ $step['kind'] }}">
                        <strong>{{ $step['label'] }}</strong>
                        <span>{{ $step['detail'] }}</span>
                    </li>
                @endforeach
            </ol>
        </section>
    @endforeach

    @if ($next)
        <p class="kc-links">
            <a class="kc-btn" href="{{ route($next['slot']->pageRoute()) }}">
                {{ __($next['reupload'] ? 'kyc_center.review.upload_slot_again' : 'kyc_center.review.upload_slot', ['slot' => $next['slot']->title()]) }}
            </a>
        </p>
    @endif
</div>
@endsection
