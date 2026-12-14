@extends('lead-forms.layout')

@section('title', $texts['title'])

@section('content')
    <h1>{{ $texts['title'] }}</h1>
    @if ($texts['intro'])
        <p class="intro">{!! nl2br(e($texts['intro'])) !!}</p>
    @endif

    @if ($errors->any())
        <div class="alert" role="alert" data-testid="form-errors">{{ $errors->first('form') ?: __('leads.page.errors') }}</div>
    @endif

    <form method="post" action="{{ $action }}" accept-charset="UTF-8">
        @foreach ($fields as $field)
            @php
                $name = $field['input'];
                $id = 'f_'.$name;
                $value = $old[$name] ?? '';
                $error = $errors->first($name);
                $describedBy = trim(($field['help'] ? $id.'_help ' : '').($error ? $id.'_error' : ''));
            @endphp
            <div class="field{{ $error ? ' has-error' : '' }}">
                @if ($field['type'] === 'checkbox')
                    <label class="check" for="{{ $id }}">
                        <input type="checkbox" id="{{ $id }}" name="{{ $name }}" value="1" @checked(! empty($value)) @required($field['required'])
                               @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif>
                        <span>{{ $field['label'] }}@if ($field['required'])<span class="req" aria-hidden="true">*</span><span class="sr"> ({{ __('leads.page.required') }})</span>@endif</span>
                    </label>
                @else
                    <label for="{{ $id }}">{{ $field['label'] }}@if ($field['required'])<span class="req" aria-hidden="true">*</span><span class="sr"> ({{ __('leads.page.required') }})</span>@endif</label>
                    @php
                        $common = 'id="'.e($id).'" name="'.e($name).'"'
                            .($field['required'] ? ' required' : '')
                            .($describedBy ? ' aria-describedby="'.e($describedBy).'"' : '')
                            .($error ? ' aria-invalid="true"' : '');
                    @endphp
                    @switch ($field['type'])
                        @case ('textarea')
                            <textarea {!! $common !!} rows="5" maxlength="5000">{{ $value }}</textarea>
                            @break
                        @case ('select')
                            <select {!! $common !!}>
                                <option value="">{{ __('leads.page.choose') }}</option>
                                @foreach ($field['options'] as $option)
                                    <option value="{{ $option['value'] }}" @selected((string) $value === $option['value'])>{{ $option['label'] }}</option>
                                @endforeach
                            </select>
                            @break
                        @case ('integer')
                            <input type="number" step="1" inputmode="numeric" {!! $common !!} value="{{ $value }}">
                            @break
                        @case ('decimal')
                            <input type="number" step="any" inputmode="decimal" {!! $common !!} value="{{ $value }}">
                            @break
                        @case ('date')
                            <input type="date" {!! $common !!} value="{{ $value }}">
                            @break
                        @case ('email')
                            <input type="email" autocomplete="email" maxlength="255" {!! $common !!} value="{{ $value }}">
                            @break
                        @case ('tel')
                            <input type="tel" autocomplete="tel" maxlength="40" {!! $common !!} value="{{ $value }}">
                            @break
                        @default
                            <input type="text" maxlength="255" {!! $common !!} value="{{ $value }}"
                                   @if ($field['key'] === 'name') autocomplete="name" @elseif ($field['key'] === 'organization') autocomplete="organization" @endif>
                    @endswitch
                @endif
                @if ($field['help'])
                    <p class="help" id="{{ $id }}_help">{{ $field['help'] }}</p>
                @endif
                @if ($error)
                    <p class="error" id="{{ $id }}_error">{{ $error }}</p>
                @endif
            </div>
        @endforeach

        @php $consentError = $errors->first('consent'); @endphp
        <div class="field{{ $consentError ? ' has-error' : '' }}">
            <label class="check" for="f_consent">
                <input type="checkbox" id="f_consent" name="consent" value="1" required @checked(! empty($old['consent']))
                       @if ($consentError) aria-invalid="true" aria-describedby="f_consent_error" @endif>
                <span>{{ $texts['consent_label'] }}@if ($texts['privacy_url']) <a href="{{ $texts['privacy_url'] }}" target="_blank" rel="noopener noreferrer">{{ __('leads.page.privacy') }}</a>@endif</span>
            </label>
            @if ($consentError)
                <p class="error" id="f_consent_error">{{ $consentError }}</p>
            @endif
        </div>

        {{-- Left empty by people; a bot that fills it is thanked and ignored. --}}
        <div class="hp" aria-hidden="true">
            <label for="f_{{ $honeypot }}">Website</label>
            <input type="text" id="f_{{ $honeypot }}" name="{{ $honeypot }}" value="" tabindex="-1" autocomplete="off">
        </div>

        <input type="hidden" name="page_url" value="{{ $context['page_url'] ?? '' }}">
        @foreach (($context['utm'] ?? []) as $utmKey => $utmValue)
            <input type="hidden" name="utm_{{ $utmKey }}" value="{{ $utmValue }}">
        @endforeach
        @if ($embed)
            <input type="hidden" name="embed" value="1">
        @endif

        <button type="submit">{{ $texts['submit_label'] }}</button>
    </form>
@endsection

@section('script')
    (function () {
        // After an error, take the person to the first field to fix.
        var first = document.querySelector('[aria-invalid="true"]');
        if (first) first.focus();
    })();
@endsection
