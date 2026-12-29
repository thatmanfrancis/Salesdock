(() => {
    const banner = document.querySelector('[data-banner]');
    if (banner) {
        const input = banner.querySelector('[data-banner-input]');
        const empty = banner.querySelector('[data-banner-empty]');
        const preview = banner.querySelector('[data-banner-preview]');
        const images = banner.querySelectorAll('[data-banner-image]');
        const note = banner.querySelector('[data-banner-note]');
        const undo = banner.querySelector('[data-banner-undo]');
        const error = banner.querySelector('[data-banner-error]');
        const saved = banner.dataset.saved;
        const types = ['image/jpeg', 'image/png', 'image/webp'];
        let chosen = null;
        let address = null;

        const keepChosen = () => {
            const files = new DataTransfer();
            if (chosen) files.items.add(chosen);
            input.files = files.files;
        };
        const fail = (message) => {
            error.textContent = message;
            error.hidden = false;
            keepChosen();
        };
        const show = (source) => {
            images.forEach((image) => {
                if (source) image.src = source;
                else image.removeAttribute('src');
            });
            preview.hidden = !source;
            empty.hidden = !!source;
        };
        const choose = (file) => {
            if (!types.includes(file.type)) return fail('Choose a JPEG, PNG or WebP image.');
            if (file.size > 2 * 1024 * 1024) return fail('That image is ' + (file.size / 1024 / 1024).toFixed(1) + ' MB. Choose one up to 2 MB.');
            const next = URL.createObjectURL(file);
            const probe = new Image();
            probe.onload = () => {
                if (address) URL.revokeObjectURL(address);
                address = next;
                chosen = file;
                keepChosen();
                error.hidden = true;
                show(next);
                note.textContent = file.name + ' (' + probe.naturalWidth + ' × ' + probe.naturalHeight + '). Save to put it on your store.';
                undo.hidden = false;
            };
            probe.onerror = () => {
                URL.revokeObjectURL(next);
                fail('That image could not be opened. Try another one.');
            };
            probe.src = next;
        };

        banner.querySelectorAll('[data-banner-open]').forEach((button) => button.addEventListener('click', () => input.click()));
        input.addEventListener('change', () => {
            // Some browsers empty the field when the file window is cancelled.
            if (input.files[0]) choose(input.files[0]);
            else keepChosen();
        });
        // Picking the same image again, or none, leaves the chosen one in place.
        input.addEventListener('cancel', () => { error.hidden = true; });
        undo.addEventListener('click', () => {
            if (address) URL.revokeObjectURL(address);
            address = null;
            chosen = null;
            keepChosen();
            show(saved);
            note.textContent = 'This banner is on your store now.';
            undo.hidden = true;
            error.hidden = true;
            banner.querySelector('[data-banner-open]:not([hidden])')?.focus();
        });
        banner.addEventListener('dragover', (event) => {
            event.preventDefault();
            banner.classList.add('is-over');
        });
        banner.addEventListener('dragleave', (event) => {
            if (!banner.contains(event.relatedTarget)) banner.classList.remove('is-over');
        });
        banner.addEventListener('drop', (event) => {
            event.preventDefault();
            banner.classList.remove('is-over');
            if (event.dataTransfer.files[0]) choose(event.dataTransfer.files[0]);
        });
    }

    const accent = document.querySelector('[data-accent]');
    if (accent) {
        const picker = accent.querySelector('[data-colour]');
        const text = accent.querySelector('[data-colour-text]');
        const custom = accent.querySelector('[data-custom]');
        const swatches = [...accent.querySelectorAll('[data-swatch]')];

        // Same sums as App\Support\AccentColor, so the sample matches the real store.
        const channels = (hex) => [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16));
        const contrast = (hex) => {
            const [r, g, b] = channels(hex).map((value) => {
                const channel = value / 255;
                return channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
            });
            return 1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05);
        };
        const readable = (hex) => {
            while (contrast(hex) < 4.5) {
                hex = '#' + channels(hex).map((value) => Math.floor(value * 0.95).toString(16).padStart(2, '0')).join('');
            }
            return hex;
        };
        const paint = (hex) => {
            const dark = readable(hex);
            const light = contrast(hex) < 2.5;
            accent.style.setProperty('--fill', light ? hex : dark);
            accent.style.setProperty('--on-fill', light ? '#111827' : '#ffffff');
            accent.style.setProperty('--link', dark);
            accent.querySelector('[data-accent-note]').hidden = dark === hex;
            swatches.forEach((swatch) => swatch.setAttribute('aria-pressed', String(swatch.dataset.swatch === hex)));
            custom.classList.toggle('is-on', !swatches.some((swatch) => swatch.dataset.swatch === hex));
            custom.style.setProperty('--swatch', hex);
            picker.value = hex;
        };
        const set = (hex) => {
            text.value = hex;
            paint(hex);
        };

        swatches.forEach((swatch) => swatch.addEventListener('click', () => set(swatch.dataset.swatch)));
        picker.addEventListener('input', () => set(picker.value.toLowerCase()));
        text.addEventListener('input', () => {
            const typed = text.value.trim().replace(/^#?/, '#').toLowerCase();
            if (/^#[0-9a-f]{6}$/.test(typed)) set(typed);
        });
        paint(picker.value.toLowerCase());

        const name = document.querySelector('[data-store-name]');
        name?.addEventListener('input', () => {
            accent.querySelector('[data-sample-name]').textContent = name.value.trim() || name.dataset.fallback;
        });
    }

    const copy = document.querySelector('[data-copy-link]');
    copy?.addEventListener('click', async () => {
        const link = document.querySelector('[data-store-url]');
        const label = copy.querySelector('[data-copy-label]');
        try {
            await navigator.clipboard.writeText(link.href);
            label.textContent = 'Copied';
            copy.classList.add('is-done');
        } catch (error) {
            window.getSelection().selectAllChildren(link);
            label.textContent = 'Link selected, now copy it';
        }
        setTimeout(() => {
            label.textContent = 'Copy link';
            copy.classList.remove('is-done');
        }, 2000);
    });
})();
