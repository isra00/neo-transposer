@php
    $page_class = 'error-page';
    // Set by Laravel's throttle: seconds until this visitor's limit resets.
    $minutes = max(1, (int) ceil(($exception->getHeaders()['Retry-After'] ?? 60) / 60));
@endphp
@extends('_base')

@section('content')

    <h1>@lang('Too many attempts')</h1>
    <h2>@lang('You have tried too many times in a short time. Please wait :minutes min and try again.', ['minutes' => $minutes])</h2>
    <p>&rarr; {!! __('Try to go back to the <a href=":url">home page</a>.', ['url' => route('login', ['locale' => app()->getLocale()])]) !!}</p>

@endsection

@section('footer')@endsection
