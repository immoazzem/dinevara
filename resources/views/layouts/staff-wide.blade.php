<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Dinevara Staff' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <style>
        :root { --wash: #faf8f4; --ink: #1c1917; --accent: #14532d; --accent-ink: #ffffff; --line: #e7e2d9; }
        html, body { overflow-x: hidden; }
        .staff-shell { max-width: 1680px; margin: 0 auto; padding: 20px 16px 48px; box-sizing: border-box; width: 100%; }
        @media (min-width: 768px) { .staff-shell { padding: 28px 28px 56px; } }
        .staff-topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
        .staff-brand { font-size: 20px; font-weight: 700; letter-spacing: -0.02em; }
        .staff-nav { display: flex; gap: 8px; flex-wrap: wrap; }
        .staff-nav a { padding: 8px 16px; border-radius: 999px; border: 1px solid #d2d2d7; background: #fff; color: #1d1d1f; font-size: 14px; text-decoration: none; }
        .staff-nav a:hover { border-color: #0071e3; color: #0071e3; }
    </style>
</head>
<body class="min-h-screen bg-neutral-50 text-neutral-900 antialiased">
    <div class="staff-shell">
        <div class="staff-topbar">
            <div class="staff-brand">Dinevara</div>
            <nav class="staff-nav">
                <a href="{{ route('staff.pos.screen') }}">Point of Sale</a>
                <a href="{{ route('staff.floor.plan') }}">Floor plan</a>
                <a href="{{ route('staff.kitchen.display') }}">Kitchen</a>
                <a href="{{ route('staff.online.orders') }}">Online orders</a>
                <a href="{{ route('staff.reservations') }}">Reservations</a>
                <a href="{{ route('staff.reports') }}">Reports</a>
                <a href="/admin">Admin</a>
            </nav>
        </div>
        {{ $slot }}
    </div>
    @livewireScripts
</body>
</html>
