<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Connect">
    <meta name="app-version" content="{{ \App\Http\Controllers\Api\V1\MeController::appVersion() }}">
    {{-- Versioned so a CDN can never serve an outdated service worker. --}}
    <meta name="service-worker" content="/sw.js?v={{ substr(md5_file(public_path('sw.js')), 0, 10) }}">
    <title>Connect</title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" href="/app-icons/favicon-64.png">
    <link rel="apple-touch-icon" href="/app-icons/apple-touch-icon.png">
    @fonts
    @viteReactRefresh
    @vite(['resources/css/inbox.css', 'resources/js/inbox/main.jsx'])
</head>
<body>
    <div id="root"></div>
</body>
</html>
