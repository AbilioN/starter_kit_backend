@extends('lead-forms.layout')

@section('title', __('leads.page.unavailable_title'))

@section('content')
    <h1>{{ __('leads.page.unavailable_title') }}</h1>
    <p class="intro" data-testid="form-unavailable">{{ __('leads.page.unavailable_body') }}</p>
@endsection
