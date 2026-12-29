<x-guest-layout :title="'Log in'">
    <h1>Welcome back</h1>
    <p class="sub">One inbox. Every account.</p>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <label class="keep-signed-in">
        <input type="checkbox" id="keep-signed-in" aria-describedby="keep-signed-in-hint">
        {{ __('Keep me logged in') }}
    </label>
    <p id="keep-signed-in-hint" class="keep-signed-in-hint">
        Leave this off on a shared computer: you're logged out after {{ $signedOutAfter }} without activity.
        Use a login code there, because Thijssensoftware itself stays logged in.
    </p>

    <a id="sso-login" href="{{ route('sso.redirect') }}" class="btn primary" style="display:block; width:100%; text-align:center; text-decoration:none; box-sizing:border-box;">
        {{ __('Log in with Thijssensoftware') }}
    </a>

    <div class="login-divider">or</div>

    <div id="passkey-error" class="field-error" style="display:none; margin-bottom:14px;"></div>

    <button type="button" id="passkey-login-btn" class="btn primary" style="width:100%;">
        {{ __('Log in with passkey') }}
    </button>
    <p id="passkey-unsupported" style="display:none; text-align:center; font-size:12px; color:var(--text-faint); margin-top:10px;">
        Your browser doesn't support passkeys — use a login code instead.
    </p>

    <div class="login-divider">or</div>

    <form method="POST" action="{{ route('login.code.send') }}">
        @csrf
        <input type="hidden" name="keep" id="keep-with-code" value="0">
        <div class="field">
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" type="email" name="email" :value="old('email')" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" />
        </div>

        <x-primary-button style="background:transparent; border:1px solid var(--border); color:var(--text-dim);">
            {{ __('Email me a login code') }}
        </x-primary-button>
    </form>

    @if (app()->environment('local') && Route::has('dev-login'))
        <div class="login-divider">DEVELOPMENT</div>
        <form method="POST" action="{{ route('dev-login') }}">
            @csrf
            <button type="submit" class="login-dev" style="width:100%; border:none; background:none;">
                Continue as <strong style="color:var(--text-dim)">test@example.com</strong>
            </button>
        </form>
    @endif

    <script>
        (function () {
            const keep = document.getElementById('keep-signed-in');
            const ssoUrl = '{{ route('sso.redirect') }}';

            const apply = () => {
                document.getElementById('sso-login').href = ssoUrl + (keep.checked ? '?keep=1' : '');
                document.getElementById('keep-with-code').value = keep.checked ? '1' : '0';
            };

            keep.addEventListener('change', apply);
            // The browser may put the tick back after this has run.
            window.addEventListener('pageshow', apply);
        })();
    </script>

    <script>
        (function () {
            const btn = document.getElementById('passkey-login-btn');
            const errorEl = document.getElementById('passkey-error');
            const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

            const supported = typeof window.PublicKeyCredential !== 'undefined'
                && typeof PublicKeyCredential.parseRequestOptionsFromJSON === 'function';

            if (! supported) {
                btn.style.display = 'none';
                document.getElementById('passkey-unsupported').style.display = 'block';
                return;
            }

            btn.addEventListener('click', async () => {
                errorEl.style.display = 'none';

                try {
                    const optionsRes = await fetch('{{ route('passkey.login-options') }}', {
                        headers: { Accept: 'application/json' },
                    });
                    if (! optionsRes.ok) throw new Error();
                    const { options } = await optionsRes.json();

                    const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(options);
                    const credential = await navigator.credentials.get({ publicKey });

                    const loginRes = await fetch('{{ route('passkey.login') }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({ credential: credential.toJSON(), remember: document.getElementById('keep-signed-in').checked }),
                    });
                    if (! loginRes.ok) throw new Error();

                    const { redirect } = await loginRes.json();
                    window.location = redirect || '{{ route('inbox.index') }}';
                } catch (error) {
                    errorEl.textContent = 'Logging in with your passkey failed. Please try again or use a login code.';
                    errorEl.style.display = 'block';
                }
            });
        })();
    </script>
</x-guest-layout>
