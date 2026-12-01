<!DOCTYPE html>
<html lang="{{ \App\Support\Locale::current() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Apply theme, text size, contrast and motion preferences before the first paint (no flash). --}}
        <script>
            (function () {
                try {
                    var p = JSON.parse(localStorage.getItem('rc-prefs') || '{}');
                    var theme = p.theme || localStorage.getItem('appearance') || 'system';
                    var dark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
                    var r = document.documentElement;
                    if (dark) r.classList.add('dark');
                    if (p.highContrast) r.classList.add('high-contrast');
                    if (p.reduceMotion) r.classList.add('reduce-motion');
                    r.dataset.textSize = p.textSize || 'standard';
                    r.style.colorScheme = dark ? 'dark' : 'light';
                } catch (e) {}
            })();
        </script>

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600" rel="stylesheet" />

        @routes
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
