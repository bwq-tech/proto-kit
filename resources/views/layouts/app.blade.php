<!DOCTYPE html>
<html lang="zh-CN" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'ProtoKit · 现代多端代理协议转换工坊')</title>
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('pk_theme');
                document.documentElement.setAttribute('data-theme', saved === 'light' ? 'light' : 'dark');
            } catch (e) {}
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="pk-canvas min-h-screen text-zinc-900 dark:text-zinc-100 antialiased selection:bg-sky-500/25 selection:text-sky-600 dark:selection:text-sky-200">
    @yield('content')
</body>
</html>
