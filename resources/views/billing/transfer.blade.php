<div data-transfer data-url="{{ route('billing.transfer', ['invoice' => $invoice->invoiceNumber]) }}" data-token="{{ csrf_token() }}">
    <p class="problem" data-transfer-problem role="alert" hidden></p>
    <form data-transfer-start @if ($transferAccount) hidden @endif>
        <p class="note">Get an account number for this payment. We confirm it automatically. Transfers don't renew on their own.</p>
        <button type="submit" class="go">Get account number</button>
    </form>
    <div data-transfer-account @unless ($transferAccount) hidden @endunless>
        <dl>
            <div><dt>Bank</dt><dd data-field="bankName">{{ $transferAccount['bankName'] ?? '' }}</dd></div>
            <div><dt>Account number</dt><dd class="number"><span data-field="accountNumber">{{ $transferAccount['accountNumber'] ?? '' }}</span><button type="button" class="plain" data-copy>Copy</button></dd></div>
            <div data-name-row @if (empty($transferAccount['accountName'])) hidden @endif><dt>Name</dt><dd data-field="accountName">{{ $transferAccount['accountName'] ?? '' }}</dd></div>
            <div><dt>Send exactly</dt><dd>₦{{ number_format((float) $invoice->amount, 2) }}</dd></div>
        </dl>
        <p class="waiting" role="status"><span>Waiting for your transfer <span data-left></span></span></p>
    </div>
</div>
<script>
    (function () {
        const root = document.querySelector('[data-transfer]');
        const problem = root.querySelector('[data-transfer-problem]');
        const start = root.querySelector('[data-transfer-start]');
        const panel = root.querySelector('[data-transfer-account]');
        const left = root.querySelector('[data-left]');
        let expiresAt = @json($transferAccount['expiresAt'] ?? null);
        let checking = false;

        const say = (text) => {
            problem.textContent = text || '';
            problem.hidden = !text;
        };
        const reset = (text) => {
            expiresAt = null;
            panel.hidden = true;
            start.hidden = false;
            say(text);
        };
        const ask = (method) => fetch(root.dataset.url, {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': root.dataset.token },
        });

        function follow(result) {
            if (result.next === 'done') {
                expiresAt = null;
                window.location.assign(result.url);
            } else if (result.next === 'review') {
                expiresAt = null;
                panel.hidden = true;
                start.hidden = true;
                say(result.message);
            } else if (result.next === 'expired') {
                reset('That account number has expired. If you already sent the money, wait a few minutes and reload this page.');
            } else {
                panel.querySelectorAll('[data-field]').forEach((field) => { field.textContent = result.account[field.dataset.field] || ''; });
                panel.querySelector('[data-name-row]').hidden = !result.account.accountName;
                expiresAt = result.account.expiresAt;
                start.hidden = true;
                panel.hidden = false;
                tick();
            }
        }

        async function check() {
            if (!expiresAt || checking) return;
            checking = true;
            try {
                const response = await ask('GET');
                if (response.ok) follow(await response.json());
            } catch {
                // A dropped connection only delays the next check.
            }
            checking = false;
        }

        function tick() {
            if (!expiresAt) return;
            const seconds = Math.max(0, Math.round((new Date(expiresAt) - Date.now()) / 1000));
            left.textContent = '· ' + Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
        }

        start.addEventListener('submit', async (event) => {
            event.preventDefault();
            const button = start.querySelector('.go');
            button.disabled = true;
            say('');
            try {
                const response = await ask('POST');
                const result = await response.json().catch(() => ({}));
                if (response.ok) follow(result);
                else say({ 419: 'This page has expired. Reload it and try again.', 429: 'Too many attempts. Wait a minute and try again.' }[response.status] || Object.values(result.errors || {})[0]?.[0] || 'We could not get an account number. Try again.');
            } catch {
                say('The connection dropped. Try again.');
            }
            button.disabled = false;
        });
        root.querySelector('[data-copy]').addEventListener('click', async (event) => {
            try {
                await navigator.clipboard.writeText(root.querySelector('[data-field=accountNumber]').textContent);
                event.target.textContent = 'Copied';
                setTimeout(() => { event.target.textContent = 'Copy'; }, 2000);
            } catch {
                getSelection().selectAllChildren(root.querySelector('[data-field=accountNumber]'));
            }
        });
        setInterval(tick, 1000);
        setInterval(check, 8000);
        tick();
        check();
    })();
</script>
