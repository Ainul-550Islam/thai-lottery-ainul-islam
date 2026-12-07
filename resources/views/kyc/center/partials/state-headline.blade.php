@php
    $hours = (int) ($kyc['limits']['review_hours'] ?? 0);
    $headline = \App\Services\Kyc\Center\KycCenterContent::reviewHeadline((string) $kyc['state'], $hours);
@endphp
<section class="kc-hero kc-hero--{{ $kyc['state'] }}">
    <h1 class="kc-hero__title">{{ $headline['title'] }}</h1>
    <p class="kc-hero__text">{{ $headline['text'] }}</p>
    <div class="kc-progressbar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $kyc['percent'] }}" aria-label="{{ __('kyc_center.progress_label') }}">
        <span class="kc-progressbar__fill" style="width: {{ (int) $kyc['percent'] }}%"></span>
    </div>
    <p class="kc-hero__percent">{{ __('kyc_center.percent', ['percent' => (int) $kyc['percent']]) }}</p>
</section>
