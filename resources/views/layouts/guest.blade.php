<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Dinevara' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <style>
        :root { --wash: #faf8f4; --ink: #1c1917; --accent: #14532d; --line: #e7e2d9; }
        html, body { overflow-x: hidden; background: var(--wash); color: var(--ink); }
        .guest-shell { max-width: 560px; margin: 0 auto; padding: 16px 16px 120px; box-sizing: border-box; width: 100%; }
    </style>
</head>
<body class="min-h-screen antialiased">
    <div class="guest-shell">
        {{ $slot }}
    </div>
    @livewireScripts
</body>
</html>
