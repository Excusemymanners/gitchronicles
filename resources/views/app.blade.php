<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {{-- Pagina are ambele teme; browserul își alege de aici culorile proprii (bare de derulare, câmpuri). --}}
    <meta name="color-scheme" content="dark light">
    {{--
        Tema se alege aici, înainte ca browserul să deseneze ceva, ca pagina să nu clipească în alb:
        întunecată, dacă utilizatorul nu a ales „luminoasă” (cheia e aceeași în resources/js/lib/theme.ts).
    --}}
    <script nonce="{{ Vite::cspNonce() }}">
        (function () {
            var theme = null;
            try {
                theme = localStorage.getItem('gitchronicle-theme');
            } catch (e) {}
            document.documentElement.classList.toggle('dark', theme !== 'light');
        })();
    </script>
    @isset($staticSite)
        {{--
            The static copy of the site (App\StaticSite\SiteExporter): the flag the client reads (resources/js/lib/static-site.ts)
            and the interface language chosen in this browser, set before the scripts start, like the theme above.
            The Romanian differences of this page's props follow as JSON, so the language switch needs no server.
        --}}
        <script>
            window.__GITCHRONICLE_STATIC__ = {!! json_encode($staticSite['config'], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) !!};
            (function () {
                var locale = null;
                try {
                    locale = localStorage.getItem('gitchronicle-locale');
                } catch (e) {}
                if (locale && window.__GITCHRONICLE_STATIC__.locales.indexOf(locale) !== -1) {
                    document.documentElement.lang = locale;
                }
            })();
        </script>
        <script type="application/json" id="gitchronicle-static-locales">{!! json_encode($staticSite['locales'], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) !!}</script>
    @endisset
    <title inertia>{{ config('app.name') }}</title>
    <link rel="icon" href="/brand/favicon.ico" sizes="32x32">
    <link rel="icon" href="/brand/favicon-16.png" type="image/png" sizes="16x16">
    <link rel="icon" href="/brand/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="/brand/gitchronicle-mark.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/brand/apple-touch-icon.png">
    @fonts
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
