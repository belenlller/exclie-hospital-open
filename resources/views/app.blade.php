<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ \App\Support\Institution::displayName() }}</title>

        @if (! config('app.demo_hide_branding') && \App\Support\Brand::url('symbol'))
            <link rel="icon" type="image/png" href="{{ \App\Support\Brand::url('symbol') }}">
        @endif

        <!-- Scripts y estilos (Open Sans / Baloo 2 self-hosted vía @fontsource en app.css) -->
        {{-- El nonce de la CSP (B1) para el script en línea de Ziggy; Vite lo pone solo en los suyos. --}}
        @routes(null, \Illuminate\Support\Facades\Vite::cspNonce())
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
