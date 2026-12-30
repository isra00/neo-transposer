<!doctype html>
<html translate="no" lang="{{ app()->getLocale() }}">
<head>

    <meta charset="UTF-8" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>{{ $page_title }}</title>
    <link rel="stylesheet" href="{{ url('/static/style.css') }}?v={{ md5_file(public_path('static/style.css')) }}" type="text/css" />

    <link rel="icon" type="image/svg+xml" sizes="512x512" href="{{ url('/static/img/logo-red.svg') }}">
    <link rel="icon" type="image/png" sizes="512x512" href="{{ url('/static/img/icon-512x512.png') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ url('/static/img/icon-192x192.png') }}">
    <link rel="icon" type="image/png" sizes="180x180" href="{{ url('/static/img/apple-touch-icon.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ url('/static/img/apple-touch-icon.png') }}">
    <link rel="icon" href="{{ url('/favicon.ico') }}">

    <link rel="manifest" href="{{ route('webmanifest', ['locale' => app()->getLocale()]) }}">

    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="{{ $page_title }}">
    <meta property="og:description" content="{{ $meta_description ?? __('Neo-Transposer automatically transposes the songs of the Neocatechumenal Way for you, so they fit your voice perfectly.') }}">
    <meta property="og:site_name" content="{{ config('app.name') }}">
    <meta property="og:type" content="website">
    <meta property="og:image" content="{{ url('/static/img/mkt-' . app()->getLocale() . '-600x315.jpg') }}">
    <meta property="og:locale" content="{{ app()->getLocale() }}">

    <meta name="google" content="notranslate" />
    <meta name="description" content="{{ $meta_description ?? __('Neo-Transposer automatically transposes the songs of the Neocatechumenal Way for you, so they fit your voice perfectly.') }}" />

    @php
        $canonicalUrl = $meta_canonical ?? url()->current();
        $canonicalUrl = preg_replace('#://[^/]+#', '://' . config('nt.canonical_domain'), $canonicalUrl);
    @endphp
    <link rel="canonical" href="{{ $canonicalUrl }}" />

    @if(config('app.debug') || request()->header('dnt'))
    <script>var gtag = function() {}</script>
    @else
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ config('nt.analytics_id') }}"></script>
    <script>
        (function () {
            window.colorSchemePref = 'No Preference';
            if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                window.colorSchemePref = 'Dark';
            } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
                window.colorSchemePref = 'Light';
            }
        })();

        let dimensions = {
            colorSchemePref: window.colorSchemePref,
            external: '{{ request()->get('external') }}'
        };

        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        @if(session('user')->isLoggedIn())
        // From 0 to 1, or null if the user has not given any feedback.
        const performanceScore = {{ session('user')->performance?->reports() ? session('user')->performance->score() : 'null' }};
        const performanceGroup = performanceScore === null ? 'none'
            : ['0-24', '25-49', '50-74', '75-99', '100'][Math.floor(performanceScore * 4)];
        // Before 'config', which sends the page view, so that it carries them.
        gtag('set', 'user_properties', {
            performance: performanceGroup,
            lowestNote: '{{ session('user')->range?->lowest ?? '-' }}',
            highestNote: '{{ session('user')->range?->highest ?? '-' }}'
        });
        @endif
        gtag('config', '{{ config('nt.analytics_id') }}', dimensions);
        gtag('set', 'content_group', '{{ app()->getLocale() }}');
    </script>
    @endif

    @yield('header_extra')
</head>

<body class="lang-{{ app()->getLocale() }} {{ $page_class ?? '' }}{{ app()->isProduction() ? '' : ' not-prod' }}" id="top">

<div class="wrapper">

    @yield('languageSwitchTop')

    @section('header')
    <nav class="header">
        <div class="inside">
            @if(isset($header_link))
            <h2>
                <a href="{{ $header_link }}">{{ config('app.name') }}</a>
            </h2>
            @else
            @if(Route::currentRouteName() == 'login')
            <h1>{{ config('app.name') }}</h1>
            @else
            <h2>{{ config('app.name') }}</h2>
            @endif
            @endif

            @if(session('user')->isLoggedIn() && Route::currentRouteName() != 'login')
            <span class="user">
                    <a href="{{ route('login', ['locale' => app()->getLocale()], false) }}">@lang('Log-out')</a>
                </span>
            @endif
        </div>
    </nav>
    @show

    <section class="main">

        @if (session('error'))
        <div class="notification error">{{ session('error') }}</div>
        @endif

        @if (session('success'))
        <div class="notification success">{{ session('success') }}</div>
        @endif

        @yield('content')
    </section>

    <div class="push"></div>
</div>

@section('footer')
<footer>
    {!! __('This is <a href=":urlCode">free</a> and <a href=":urlCommitment">non-profit</a> software.', ['urlCode' => 'https://github.com/isra00/neo-transposer', 'urlCommitment' => route('commitment', ['locale' => 'es'])]) !!}
    <a href="mailto:neo-transposer@mail.com">@lang('Contact me')</a>.
</footer>
@show

<script>
    // A second tap while a form's POST is in flight only resends it (one phone sent 19 logins in 13s).
    // The button isn't disabled: that would drop its name=value, which some forms rely on.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || form.method !== 'post') return;
        if (form.classList.contains('sending')) {
            e.preventDefault();
            return;
        }
        form.classList.add('sending');
    });
    // Coming back with the Back button restores the page as it was left, still marked as sending.
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form.sending').forEach(function (form) { form.classList.remove('sending'); });
    });
</script>

@hasSection('scripts')
<script src="{{ url('/') }}/static/zepto.min.js"></script>
@yield('scripts')
@endif

</body>
</html>
