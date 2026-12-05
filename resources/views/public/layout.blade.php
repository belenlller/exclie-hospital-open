<!DOCTYPE html>
{{--
    Marco de las páginas PÚBLICAS que abre un externo al escanear un QR (/v/{token}, /impreso/{code}).
    Misma identidad que el sistema y los impresos: banda en azul institucional con el logotipo blanco del
    establecimiento, Figtree y la paleta de app.css (resources/css/public.css). La identidad es DATO
    (ClinicIdentity); el logo es un archivo del despliegue (config/brand.php) y queda tras el interruptor hideBranding:
    sin él, la banda rotula el nombre en texto.
    Secciones: @section('title'), @section('kicker'), @section('content').
--}}
@php
    $hideBranding = config('app.demo_hide_branding');
    $org = \App\Support\ClinicIdentity::current();
    $orgName = $org->name ?: \App\Support\Institution::neutralName();
    $logo = ! $hideBranding ? \App\Support\Brand::url('logo_dark') : null;
@endphp
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#1d4ed8">
    <title>@yield('title', 'Verificación de documento') · {{ $orgName }}</title>
    @if (! $hideBranding && \App\Support\Brand::url('symbol'))
        <link rel="icon" type="image/png" href="{{ \App\Support\Brand::url('symbol') }}">
    @endif
    @php
        // Sin build de Vite (p. ej. una prueba sin assets) la página sigue legible: CSS en línea con fuentes del sistema.
        try {
            $publicCss = (string) app(\Illuminate\Foundation\Vite::class)('resources/css/public.css');
        } catch (\Throwable) {
            $publicCss = '<style>'.preg_replace('/^@import[^;]+;\s*/m', '', (string) @file_get_contents(resource_path('css/public.css'))).'</style>';
        }
    @endphp
    {!! $publicCss !!}
</head>
<body>
    <header class="pub-band">
        <div class="pub-band-inner">
            @if ($logo)
                <img src="{{ $logo }}" alt="{{ $orgName }}">
            @else
                <div class="pub-org">{{ $orgName }}</div>
            @endif
            <div class="pub-kicker">@yield('kicker', 'Verificación de documentos')</div>
        </div>
    </header>

    <main class="pub-main">
        @yield('content')
    </main>

    <footer class="pub-foot">
        <div class="pub-foot-org">{{ $orgName }}</div>
        @foreach ($org->addressLines as $line)<div>{{ $line }}</div>@endforeach
        @if ($org->phone)<div>Tel. {{ $org->phone }}</div>@endif
        <div style="margin-top:6px">Esta página no muestra datos clínicos del paciente.</div>
        @if (config('demo_visits.enabled') && \App\Support\ClinicMode::esDemostracion())
            <div style="margin-top:6px">En esta demostración registramos visitas (hora, dispositivo e IP) para dar seguimiento comercial.</div>
        @endif
    </footer>
</body>
</html>
