@props(['title', 'updated'])
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} &middot; Zero</title>
    @include('partials.pwa-head')
    <script>
        (function () {
            const stored = localStorage.getItem('theme');
            document.documentElement.setAttribute('data-theme', stored === 'light' ? 'light' : 'dark');
        })();
    </script>
    @vite(['resources/css/app.css'])
</head>
<body>
    <main class="legal">
        <a href="{{ url('/') }}" class="legal-brand">
            <span class="brand-mark"><svg class="ic-sm" style="color:#fff" viewBox="0 0 24 24"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M4 12h4l2 3h4l2-3h4M4 12l1.4-6.3A2 2 0 0 1 7.35 4h9.3a2 2 0 0 1 1.95 1.7L20 12M4 12v6a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-6"/></svg></span>
            Zero
        </a>
        <h1>{{ $title }}</h1>
        <p class="legal-updated">Last updated {{ $updated }}</p>
        {{ $slot }}
        <footer class="legal-foot">
            <a href="{{ route('privacy') }}">Privacy policy</a>
            <a href="{{ route('terms') }}">Terms of service</a>
            <a href="{{ url('/') }}">Home</a>
        </footer>
    </main>
</body>
</html>
