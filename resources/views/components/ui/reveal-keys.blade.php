{{-- Shows saved keys for one minute after the admin re-enters their password. The route must check the password and return JSON keyed like $fields. --}}
@props(['action', 'fields'])

<form method="post" action="{{ $action }}" class="contact-form" style="margin-top:1rem" data-reveal-keys>
    @csrf
    <label class="ui-field">
        <span>Enter your password to view the saved keys</span>
        <input type="password" name="password" maxlength="72" autocomplete="current-password" required>
    </label>
    <div class="wide">
        <button type="submit" class="ghost">View saved keys</button>
        <p class="muted" role="status" data-reveal-message style="margin:0.5rem 0 0"></p>
    </div>
    <div class="wide" data-reveal-values hidden>
        @foreach ($fields as $key => $label)
            <p style="overflow-wrap:anywhere"><strong>{{ $label }}:</strong> <code data-reveal-key="{{ $key }}"></code></p>
        @endforeach
    </div>
</form>

@once
    <script>
        document.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-reveal-keys]');
            if (!form) return;
            event.preventDefault();
            const button = form.querySelector('button');
            const message = form.querySelector('[data-reveal-message]');
            const values = form.querySelector('[data-reveal-values]');
            const hide = () => {
                values.hidden = true;
                values.querySelectorAll('[data-reveal-key]').forEach((field) => { field.textContent = ''; });
                message.textContent = '';
            };
            clearTimeout(form.revealTimer);
            hide();
            button.disabled = true;
            try {
                const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
                const body = await response.json().catch(() => ({}));
                if (!response.ok) {
                    message.textContent = response.status === 429 ? 'Too many attempts. Try again in a minute.' : (body.message || 'Could not show the keys. Reload the page and try again.');
                    return;
                }
                values.querySelectorAll('[data-reveal-key]').forEach((field) => { field.textContent = body[field.dataset.revealKey] || 'Not saved'; });
                values.hidden = false;
                message.textContent = 'The keys will be hidden again in one minute.';
                form.revealTimer = setTimeout(hide, 60000);
            } catch {
                message.textContent = 'Could not reach SalesDock. Check your connection and try again.';
            } finally {
                form.reset();
                button.disabled = false;
            }
        });
    </script>
@endonce
