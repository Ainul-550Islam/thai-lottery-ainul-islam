@php
    $status = in_array($status, ['none', 'under_review', 'approved', 'rejected'], true) ? $status : 'none';
@endphp
<span class="kc-badge kc-badge--{{ $status }}">{{ __('kyc_center.badge.'.$status) }}</span>
