@extends('lead-forms.layout')

@section('title', __('leads.page.sent_title'))

@section('content')
    <h1>{{ __('leads.page.sent_title') }}</h1>
    <p class="done" role="status" data-testid="form-sent">{!! nl2br(e($texts['success_message'])) !!}</p>
@endsection

@section('script')
    (function () {
        // The embed script takes the visitor on to the tenant's own thank-you
        // page, when there is one; a plain iframe shows this message.
        if (window.parent === window) return;
        window.parent.postMessage({ type: 'lead-form:submitted', redirect: @json($redirect) }, '*');
    })();
@endsection
