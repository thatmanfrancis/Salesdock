@once
<script>
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-print-receipt]');
        if (!button) return;
        event.preventDefault();
        if (button.getAttribute('aria-busy') === 'true') return;
        const url = new URL(button.href, location.href);
        if (url.origin !== location.origin || url.hash === '#') return;
        url.searchParams.set('receipt', '1');
        const frame = document.createElement('iframe');
        frame.title = 'Receipt for printing';
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        frame.style.cssText = 'position:fixed;width:1px;height:1px;right:0;bottom:0;opacity:0;border:0';
        button.setAttribute('aria-busy', 'true');
        const fail = () => {
            clearTimeout(timeout);
            frame.remove();
            button.removeAttribute('aria-busy');
            alert('Could not load the paid receipt. Check your connection and payment status, then try printing again.');
        };
        const timeout = setTimeout(fail, 20000);
        frame.onload = async () => {
            try {
                if (!frame.contentDocument?.querySelector('[data-sale-receipt]')) return fail();
                clearTimeout(timeout);
                await frame.contentDocument.fonts?.ready;
                frame.contentWindow.addEventListener('afterprint', () => frame.remove(), {once: true});
                frame.contentWindow.focus();
                frame.contentWindow.print();
                button.removeAttribute('aria-busy');
            } catch { fail(); }
        };
        frame.onerror = fail;
        frame.src = url.href;
        document.body.append(frame);
    });
</script>
@endonce
