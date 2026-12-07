@extends(config('kyc_center.layout'))

@section('title', __('kyc_center.activity.heading'))

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    <h1>{{ __('kyc_center.activity.heading') }}</h1>

    @if ($kyc['activity'] === [])
        <p class="kc-note">{{ __('kyc_center.activity.empty') }}</p>
    @else
        <table class="kc-table">
            <thead>
                <tr><th scope="col">{{ __('kyc_center.activity.when') }}</th><th scope="col">{{ __('kyc_center.activity.action') }}</th><th scope="col">{{ __('kyc_center.activity.status') }}</th><th scope="col">{{ __('kyc_center.activity.details') }}</th></tr>
            </thead>
            <tbody>
                @foreach ($kyc['activity'] as $row)
                    <tr>
                        <td><time datetime="{{ $row['at_iso'] }}">{{ $row['at'] }}</time></td>
                        <td>{{ $row['action'] }}</td>
                        <td><span class="kc-badge kc-badge--act-{{ $row['status'] }}">{{ __('kyc_center.activity_state.'.(in_array($row['status'], ['success', 'pending', 'rejected'], true) ? $row['status'] : 'pending')) }}</span></td>
                        <td>{{ $row['details'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
