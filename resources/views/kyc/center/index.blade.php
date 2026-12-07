@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.title'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    @switch($emailFlash)
        @case('sent')
            <p class="kc-flash kc-flash--ok" role="status">{{ __('kyc_center.flash.email_sent') }}</p>
            @break
        @case('failed')
            <p class="kc-flash kc-flash--bad" role="alert">{{ __('kyc_center.flash.email_failed') }}</p>
            @break
        @case('verified')
        @case('already_verified')
            <p class="kc-flash kc-flash--ok" role="status">{{ __('kyc_center.flash.email_verified') }}</p>
            @break
    @endswitch

    @include('kyc.center.partials.state-headline')

    @php
        $showEmailButton = $email['mode'] === 'verified' && ! $email['verified'] && $email['can_send'];
        $emailCardClass = $showEmailButton ? 'kc-ovc kc-ovc--tall' : 'kc-ovc';
    @endphp

    <div class="kc-grid">
        @foreach (\App\Services\Kyc\Center\KycSlot::cases() as $slot)
            @php($doc = $kyc['docs'][$slot->value])
            <article class="kc-ovc">
                <h2 class="kc-ovc__title">{{ $slot->title() }}</h2>
                @include('kyc.center.partials.badge', ['status' => $doc['status']])
                @if ($doc['status'] !== 'none')
                    <p class="kc-ovc__meta">{{ $doc['type'] }} &middot; {{ $doc['uploaded_at'] }}</p>
                @endif
                @if ($doc['reason'] !== '')
                    <p class="kc-ovc__note">{{ $doc['reason'] }}</p>
                @endif
                <a class="kc-btn kc-btn--ghost" href="{{ route($slot->pageRoute()) }}">
                    {{ $doc['status'] === 'none' ? __('kyc_center.index.upload') : ($doc['status'] === 'rejected' ? __('kyc_center.index.upload_again') : __('kyc_center.index.view')) }}
                </a>
            </article>
        @endforeach

        @if ($email['mode'] === 'verified')
            <article class="{{ $emailCardClass }}">
                <h2 class="kc-ovc__title">{{ __('kyc_center.index.email') }}</h2>
                @if ($email['verified'])
                    <span class="kc-badge kc-badge--approved">{{ __('kyc_center.index.email_verified_badge') }}</span>
                @else
                    <span class="kc-badge kc-badge--none">{{ __('kyc_center.index.email_not_verified_badge') }}</span>
                    @if ($email['email_hint'])
                        <p class="kc-ovc__meta">{{ $email['email_hint'] }}</p>
                    @endif
                @endif
                @if ($showEmailButton)
                    <form method="post" action="{{ route('kyc.email.send') }}">
                        @csrf
                        <button type="submit" class="kc-btn">{{ __('kyc_center.index.send_email') }}</button>
                    </form>
                @endif
            </article>
        @endif
    </div>

    <p class="kc-links">
        <a href="{{ route('kyc.progress') }}">{{ __('kyc_center.index.link_steps') }}</a> &middot;
        <a href="{{ route('kyc.requirements') }}">{{ __('kyc_center.index.link_requirements') }}</a> &middot;
        <a href="{{ route('kyc.access-status') }}">{{ __('kyc_center.index.link_access') }}</a>
    </p>
</div>
@endsection
