@php
    $items = [
        ['kyc.index', 'overview'],
        ['kyc.progress', 'progress'],
        ['kyc.government-id', 'government_id'],
        ['kyc.proof-of-address', 'proof_of_address'],
        ['kyc.selfie', 'selfie'],
        ['kyc.review-status', 'review_status'],
        ['kyc.requirements', 'requirements'],
        ['kyc.activity', 'activity'],
        ['kyc.access-status', 'access'],
        ['kyc.support', 'support'],
    ];
@endphp
<link rel="stylesheet" href="{{ asset('css/kyc-center.css') }}">
<nav class="kc-nav" aria-label="{{ __('kyc_center.nav.label') }}">
    @foreach ($items as [$name, $key])
        <a href="{{ route($name) }}" class="kc-nav__link{{ request()->routeIs($name) ? ' is-active' : '' }}"@if (request()->routeIs($name)) aria-current="page"@endif>{{ __('kyc_center.nav.'.$key) }}</a>
    @endforeach
</nav>
