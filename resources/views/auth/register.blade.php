@extends('layouts.guest')

@section('title', 'Register | SalesDock')

@section('content')
        <x-auth.shell title="Register" lead="Create your SalesDock account.">
            @if ($errors->any())
                <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $errors->first() }}</div>
            @endif

            <form method="post" action="{{ route('register') }}" id="register-form" class="space-y-5" autocomplete="off" data-gate>
                @csrf
                <x-auth.field label="Business name" name="businessName" :value="old('businessName')" placeholder="Kemi's Fashion" required />
                <x-auth.field label="Email" name="email" type="text" :value="old('email')" placeholder="you@business.com" inputmode="email" required />
                <x-auth.password label="Password" name="password" autocomplete="new-password" minlength="8" required />
                <x-auth.password label="Confirm password" name="password_confirmation" autocomplete="new-password" minlength="8" required />
                @if ($whatsAppCodes)
                    <fieldset class="space-y-3">
                        <legend class="mb-2 text-sm font-semibold">Where should we send your verification code?</legend>
                        <div class="flex gap-6 text-sm">
                            <label class="flex items-center gap-2"><input type="radio" name="channel" value="email" @checked(old('channel', 'email') === 'email')> Email</label>
                            <label class="flex items-center gap-2"><input type="radio" name="channel" value="whatsapp" @checked(old('channel') === 'whatsapp')> WhatsApp</label>
                        </div>
                        <div id="whatsapp-number" class="space-y-2 pt-2">
                            <x-auth.field label="WhatsApp number" name="phone" type="tel" :value="old('phone')" placeholder="0803 000 0000" inputmode="tel" maxlength="40" />
                            <p class="text-xs text-gray-500">By choosing WhatsApp, you agree to receive your code there.</p>
                        </div>
                    </fieldset>
                    <script>
                        (() => {
                            const form = document.getElementById('register-form');
                            const panel = document.getElementById('whatsapp-number');
                            const phone = panel.querySelector('input');
                            const sync = () => {
                                const chosen = form.querySelector('[name="channel"]:checked')?.value === 'whatsapp';
                                panel.hidden = !chosen;
                                phone.disabled = !chosen;
                                phone.required = chosen;
                            };
                            form.querySelectorAll('[name="channel"]').forEach((option) => option.addEventListener('change', sync));
                            sync();
                        })();
                    </script>
                @endif
                <x-turnstile action="signup" />
                <p class="text-xs text-gray-500">By signing up, you agree to our <a href="{{ route('terms') }}" target="_blank" class="font-semibold text-green-600 underline">Terms</a> and <a href="{{ route('privacy') }}" target="_blank" class="font-semibold text-green-600 underline">Privacy Policy</a>.</p>
                <x-auth.submit id="reg-submit" label="Create account" loading="Creating account…" />
            </form>

            <p class="mt-2 text-sm text-gray-500">Already have an account? <a href="{{ route('login') }}" class="font-semibold text-blue-500">Sign in</a></p>
            <p class="text-sm text-gray-500">Still need to verify? <a href="{{ route('register.verification') }}" class="font-semibold text-green-600 underline">Request a new verification message</a></p>
        </x-auth.shell>
@endsection
