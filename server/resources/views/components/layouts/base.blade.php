@use('App\Support\PusherClientConfig')
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8" />

        <meta name="application-name" content="{{ config('app.name') }}" />
        <meta name="csrf-token" content="{{ csrf_token() }}" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        {{-- Read by resources/js/echo.js at runtime, so one build works with any server's .env. --}}
        <meta name="pusher-config" content="{{ json_encode(PusherClientConfig::toArray()) }}" />
        <link rel="icon" type="image/svg+xml" href="/img/logo.svg">

        <title>{{ config('app.name') }}</title>

        <style>
            [x-cloak] {
                display: none !important;
            }
        </style>

        <script>
            // Follow the OS colour scheme unless localStorage.theme is 'light' or 'dark'.
            (() => {
                let theme = null;
                try { theme = localStorage.getItem('theme'); } catch (e) {}
                const dark = theme ? theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
                document.documentElement.classList.toggle('dark', dark);
            })();
        </script>

        @fonts
        @filamentStyles
        @vite('resources/css/app.css')
    </head>

    <body class="antialiased overflow-x-hidden">

        {{ $slot }}

        @livewire('notifications')

        @filamentScripts
        @vite('resources/js/app.js')
    </body>
</html>
