@extends(config('kyc_center.layout'))

@section('title', $slot->title())

@section('content')
<div class="kc">
    @include('kyc.center.partials.nav')

    <header class="kc-pagehead">
        <h1>{{ $slot->title() }}</h1>
        @include('kyc.center.partials.badge', ['status' => $doc['status']])
    </header>

    @if (session('kyc_upload') === 'submitted')
        <p class="kc-flash kc-flash--ok" role="status">{{ __('kyc_center.flash.upload_submitted') }}</p>
    @endif

    @if ($errors->any())
        <div class="kc-flash kc-flash--bad" role="alert">
            @foreach ($errors->all() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif

    @if ($doc['status'] !== 'none')
        <dl class="kc-facts">
            <dt>{{ __('kyc_center.slot.document') }}</dt><dd>{{ $doc['type'] }}</dd>
            <dt>{{ __('kyc_center.slot.file') }}</dt><dd>{{ $doc['filename'] }}</dd>
            <dt>{{ __('kyc_center.slot.uploaded') }}</dt><dd>{{ $doc['uploaded_at'] }}</dd>
        </dl>
        @if ($doc['reason'] !== '')
            <p class="kc-flash kc-flash--bad">{{ $doc['reason'] }}</p>
        @endif
        @if ($doc['status'] === 'under_review')
            <p class="kc-note">{{ __('kyc_center.slot.under_review_note') }}</p>
        @elseif ($doc['status'] === 'approved')
            <p class="kc-note">{{ __('kyc_center.slot.approved_note') }}</p>
        @elseif ($doc['status'] === 'rejected' && $doc['reason'] === '')
            <p class="kc-note">{{ __('kyc_center.slot.rejected_note') }}</p>
        @endif
    @else
        <p class="kc-note">{{ __('kyc_center.slot.empty_note') }}</p>
    @endif

    @if (! $uploadsEnabled)
        <p class="kc-flash kc-flash--bad">{{ __('kyc_center.slot.uploads_off') }}</p>
    @elseif ($uploadUrl && $doc['can_upload'])
        <form class="kc-form" method="post" action="{{ route('kyc.upload', ['slot' => $slot->value]) }}" enctype="multipart/form-data" data-kc-upload>
            @csrf

            <label class="kc-field">
                <span>{{ __('kyc_center.slot.document_type') }}</span>
                <select name="document_type" required data-kc-type>
                    @foreach ($types as $type)
                        <option value="{{ $type['value'] }}" data-needs-back="{{ $type['needs_back'] ? '1' : '0' }}" @selected(old('document_type') === $type['value'])>{{ $type['label'] }}</option>
                    @endforeach
                </select>
            </label>

            <label class="kc-field">
                <span>{{ $slot->imagesOnly() ? __('kyc_center.slot.photo') : __('kyc_center.slot.file') }}</span>
                <input type="file" name="document" accept="{{ $accept }}" required>
            </label>

            @if (collect($types)->contains(fn ($t) => $t['needs_back']))
                <label class="kc-field" data-kc-back>
                    <span>{{ __('kyc_center.slot.back_of_card') }} <small>{{ __('kyc_center.slot.back_of_card_hint') }}</small></span>
                    <input type="file" name="document_back" accept="{{ $accept }}">
                </label>
            @endif

            <p class="kc-hint">
                @if (! empty($kyc['limits']['max_mb'])) {{ __('kyc_center.slot.max_size', ['mb' => (int) $kyc['limits']['max_mb']]) }} @endif
                @if ($slot->imagesOnly())
                    {{ __('kyc_center.slot.photo_formats') }}
                @elseif (! empty($kyc['limits']['formats']))
                    {{ implode(', ', $kyc['limits']['formats']) }}.
                @endif
                {!! __('kyc_center.slot.see_requirements', ['link' => '<a href="'.e(route('kyc.requirements')).'">'.e(__('kyc_center.slot.requirements_link')).'</a>']) !!}
            </p>

            <button type="submit" class="kc-btn">{{ $doc['status'] === 'rejected' ? __('kyc_center.index.upload_again') : __('kyc_center.index.upload') }}</button>
        </form>

        <script>
            (function () {
                var form = document.querySelector('[data-kc-upload]');
                if (!form) { return; }
                var select = form.querySelector('[data-kc-type]');
                var back = form.querySelector('[data-kc-back]');
                if (!select || !back) { return; }
                function sync() {
                    var option = select.options[select.selectedIndex];
                    var needs = option && option.getAttribute('data-needs-back') === '1';
                    back.hidden = !needs;
                    var input = back.querySelector('input');
                    if (input) { input.required = needs; if (!needs) { input.value = ''; } }
                }
                select.addEventListener('change', sync);
                sync();
            })();
        </script>
    @endif
</div>
@endsection
