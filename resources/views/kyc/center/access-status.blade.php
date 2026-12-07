@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.access.heading'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    <h1>{{ __('kyc_center.access.heading') }}</h1>
    <p class="kc-note">{{ __('kyc_center.access.intro') }}</p>

    @if ($kyc['access'] === [])
        <p class="kc-note">{{ __('kyc_center.access.empty') }}</p>
    @else
        <ul class="kc-access">
            @foreach ($kyc['access'] as $row)
                <li class="kc-access__row kc-access__row--{{ $row['state'] }}">
                    <div>
                        <h2 class="kc-access__label">{{ $row['label'] }}</h2>
                        <p class="kc-access__note">{{ $row['note'] }}</p>
                    </div>
                    <span class="kc-badge kc-badge--access-{{ $row['state'] }}">{{ __('kyc_center.access_state.'.(in_array($row['state'], ['unlocked', 'pending', 'locked', 'unavailable'], true) ? $row['state'] : 'locked')) }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
@endsection
