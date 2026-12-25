@php
    $metadata = $invoice->billingMetadata ?? [];
    $bankPage = ($metadata['cardStep'] ?? null) === 'redirect' ? ($metadata['cardRedirect'] ?? null) : null;
@endphp
<div data-card-pay data-charge="{{ route('billing.card', ['invoice' => $invoice->invoiceNumber]) }}" data-otp="{{ route('billing.card.otp', ['invoice' => $invoice->invoiceNumber]) }}" data-token="{{ csrf_token() }}">
    <p class="problem" data-problem role="alert" hidden></p>
    <noscript><p class="problem">Turn on JavaScript in your browser to pay by card.</p></noscript>
    @if ($bankPage)
        <p class="note" style="margin-bottom:.75rem">Your bank is still approving your last card. <a href="{{ $bankPage }}">Continue</a></p>
    @endif
    {{-- The card fields have no name attribute, so a browser can never submit or put them in an address by itself. --}}
    <form data-step="card" autocomplete="on" novalidate>
        <label class="field">Card number
            <input data-card="cardNumber" inputmode="numeric" autocomplete="cc-number" placeholder="0000 0000 0000 0000" maxlength="23" required>
        </label>
        <label class="field half">Expiry
            <input data-card="expiry" inputmode="numeric" autocomplete="cc-exp" placeholder="MM/YY" maxlength="5" required>
        </label>
        <label class="field half">CVV
            <input data-card="cvv" type="password" inputmode="numeric" autocomplete="cc-csc" placeholder="123" maxlength="4" required>
        </label>
        @if ($canAutoRenew ?? false)
            @include('billing.renew-choice', ['attributes' => 'data-renew value="1"'])
        @endif
        <button type="submit" class="go">Pay {{ $money((float) $invoice->amount) }}</button>
    </form>
    <form data-step="pin" autocomplete="off" novalidate hidden>
        <label class="field">Card PIN
            <input data-pin type="password" inputmode="numeric" autocomplete="off" placeholder="4 digits" maxlength="4" required>
        </label>
        <button type="submit" class="go">Continue</button>
    </form>
    <form data-step="address" autocomplete="on" novalidate hidden>
        <p class="note">Your bank needs this card's billing address.</p>
        @foreach (['address' => ['Street address', 'street-address'], 'city' => ['City', 'address-level2'], 'state' => ['State', 'address-level1'], 'zipcode' => ['Postcode', 'postal-code'], 'country' => ['Country code (NG)', 'country']] as $field => [$label, $fill])
            <label @class(['field', 'half' => $field !== 'address']) data-address-field="{{ $field }}">{{ $label }}
                <input data-address="{{ $field }}" autocomplete="{{ $fill }}" maxlength="120">
            </label>
        @endforeach
        <button type="submit" class="go">Continue</button>
    </form>
    <form data-step="otp" autocomplete="off" novalidate hidden>
        <p class="note" data-otp-message></p>
        <label class="field">One-time code
            <input data-otp-code inputmode="numeric" autocomplete="one-time-code" maxlength="12" required>
        </label>
        <button type="submit" class="go">Confirm payment</button>
    </form>
    <p class="again" data-restart hidden><button type="button" class="plain">Use a different card</button></p>
</div>
<script>
    (function () {
        const root = document.querySelector('[data-card-pay]');
        const problem = root.querySelector('[data-problem]');
        const restart = root.querySelector('[data-restart]');
        const input = (name) => root.querySelector('[data-card="' + name + '"]');
        let attempt = null;

        const say = (text) => {
            problem.textContent = text || '';
            problem.hidden = !text;
        };
        const clear = (selector) => root.querySelectorAll(selector).forEach((field) => { field.value = ''; });
        const show = (step) => {
            root.querySelectorAll('[data-step]').forEach((form) => { form.hidden = form.dataset.step !== step; });
            restart.hidden = step === 'card';
            root.querySelector('[data-step="' + step + '"] input')?.focus();
        };
        const startOver = () => {
            attempt = null;
            clear('[data-card], [data-pin], [data-otp-code]');
            show('card');
        };
        const card = () => ({ cardNumber: input('cardNumber').value, expiry: input('expiry').value, cvv: input('cvv').value });

        async function send(form, url, body) {
            const button = form.querySelector('.go');
            const label = button.textContent;
            button.disabled = true;
            button.textContent = 'Please wait…';
            say('');
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': root.dataset.token },
                    body: JSON.stringify(body),
                });
                const result = await response.json().catch(() => ({}));
                if (response.ok) {
                    follow(result);
                    if (['done', 'redirect'].includes(result.next)) return;
                } else {
                    const known = { 419: 'This page has expired. Reload it and try again.', 429: 'Too many attempts. Wait a minute and try again.' };
                    say(known[response.status] || Object.values(result.errors || {})[0]?.[0] || 'We could not confirm the result. Reload this page before paying again.');
                    if (form.dataset.step === 'card' && result.errors?.payment) clear('[data-card]');
                    if (form.dataset.step === 'otp') clear('[data-otp-code]');
                    else if (form.dataset.step !== 'card') startOver();
                }
            } catch {
                say('The connection dropped before we got a result. Reload this page before paying again.');
            }
            button.disabled = false;
            button.textContent = label;
        }

        function follow(result) {
            attempt = result.attempt || attempt;
            if (result.next === 'done' || result.next === 'redirect') {
                clear('[data-card], [data-pin], [data-otp-code]');
                window.location.assign(result.url);
                return;
            }
            clear('[data-pin]');
            if (result.next === 'address') {
                root.querySelectorAll('[data-address-field]').forEach((field) => {
                    field.hidden = result.fields.length > 0 && !result.fields.includes(field.dataset.addressField);
                });
            }
            if (result.next === 'otp') {
                clear('[data-card]');
                root.querySelector('[data-otp-message]').textContent = result.message || 'Enter the code your bank sent you.';
            }
            show(result.next);
        }

        input('cardNumber').addEventListener('input', (event) => {
            event.target.value = event.target.value.replace(/\D/g, '').slice(0, 19).replace(/(.{4})(?=.)/g, '$1 ');
        });
        input('expiry').addEventListener('input', (event) => {
            let digits = event.target.value.replace(/\D/g, '');
            if (digits.length === 1 && digits > '1') digits = '0' + digits;
            const deleting = event.inputType && event.inputType.startsWith('delete');
            if (digits.length === 6) digits = digits.slice(0, 2) + digits.slice(4);
            digits = digits.slice(0, 4);
            event.target.value = digits.length > 2 || (digits.length === 2 && !deleting) ? digits.slice(0, 2) + '/' + digits.slice(2) : digits;
        });
        restart.querySelector('button').addEventListener('click', () => { say(''); startOver(); });

        root.addEventListener('submit', (event) => {
            event.preventDefault();
            const form = event.target;
            const step = form.dataset.step;
            if (step === 'card') {
                const renew = root.querySelector('[data-renew]')?.checked;
                send(form, root.dataset.charge, { ...card(), ...(renew ? { autoRenew: 1, authorizationVersion: @json(\App\Services\RecurringBilling::TERMS_VERSION) } : {}) });
            } else if (step === 'pin') {
                send(form, root.dataset.charge, { ...card(), attempt, pin: root.querySelector('[data-pin]').value });
            } else if (step === 'address') {
                const address = {};
                root.querySelectorAll('[data-address-field]:not([hidden]) [data-address]').forEach((field) => { address[field.dataset.address] = field.value; });
                send(form, root.dataset.charge, { ...card(), attempt, address });
            } else {
                send(form, root.dataset.otp, { otp: root.querySelector('[data-otp-code]').value.trim(), attempt });
            }
        });
        window.addEventListener('pageshow', (event) => { if (event.persisted) startOver(); });
    })();
</script>
