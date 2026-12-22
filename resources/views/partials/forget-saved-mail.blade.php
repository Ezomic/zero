{{-- On the pages only a signed-out visitor sees: the service worker keeps the
     pages someone opened, mail included, for use offline. Nobody is signed in
     now, however that came about (signed out here or elsewhere, or expired),
     so nothing but the app's own files may stay. --}}
@guest
    <script>
        if ('caches' in window) {
            caches.keys()
                .then((keys) => Promise.all(keys.filter((key) => key !== 'zero-static-v3').map((key) => caches.delete(key))))
                .catch(() => {});
        }
    </script>
@endguest
