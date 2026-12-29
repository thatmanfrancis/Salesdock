<dialog class="sf-search" id="sf-search" aria-label="Search products" data-url="{{ route('store.show', $tenant->slug) }}">
    <form method="get" action="{{ route('store.show', $tenant->slug) }}" role="search">
        <div class="sf-search-bar">
            <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <circle cx="11" cy="11" r="7"/>
                <path d="m20 20-3.5-3.5"/>
            </svg>
            <input type="search" name="q" value="{{ $search ?? '' }}" placeholder="Search {{ $config->storeName }}" aria-label="Search products" autocomplete="off" enterkeyhint="search" maxlength="100">
            <button type="button" data-search-close>Close</button>
        </div>
        <div class="sf-search-body">
            <p class="sf-note" data-search-note role="status" hidden></p>
            <ul class="sf-search-results" data-search-results></ul>
            <button type="submit" class="sf-btn soft" data-search-all hidden></button>
            @if ($categories->isNotEmpty())
                <div class="sf-search-cats" data-search-cats>
                    <h2>Browse by category</h2>
                    <nav class="sf-cats" aria-label="Categories in search">
                        @foreach ($categories as $cat)
                            <a href="{{ route('store.show', ['slug' => $tenant->slug, 'category' => $cat]) }}">{{ $cat }}</a>
                        @endforeach
                    </nav>
                </div>
            @endif
        </div>
    </form>
</dialog>

<script>
    (function () {
        const dialog = document.getElementById('sf-search');
        const input = dialog.querySelector('input');
        const list = dialog.querySelector('[data-search-results]');
        const note = dialog.querySelector('[data-search-note]');
        const all = dialog.querySelector('[data-search-all]');
        const cats = dialog.querySelector('[data-search-cats]');
        let timer;
        let latest = 0;

        function show(products, total, message) {
            list.replaceChildren(...products.map(function (product) {
                const item = document.createElement('li');
                const link = document.createElement('a');
                const thumb = document.createElement('span');
                const name = document.createElement('strong');
                const price = document.createElement('span');
                link.href = product.url;
                thumb.className = 'sf-search-thumb';
                if (product.image) {
                    const image = document.createElement('img');
                    image.src = product.image;
                    image.alt = '';
                    thumb.append(image);
                } else {
                    const letter = document.createElement('span');
                    letter.className = 'sf-placeholder';
                    letter.textContent = product.name.slice(0, 1).toUpperCase();
                    thumb.append(letter);
                }
                name.textContent = product.name;
                price.textContent = product.available ? window.sfNaira(product.price) : 'Sold out';
                link.append(thumb, name, price);
                item.append(link);
                return item;
            }));
            note.textContent = message;
            note.hidden = message === '';
            all.textContent = 'See all ' + total + ' results';
            all.hidden = total <= products.length;
        }

        async function search() {
            const term = input.value.trim();
            const request = ++latest;
            if (cats) cats.hidden = term !== '';
            if (term === '') {
                show([], 0, '');
                return;
            }
            try {
                const response = await fetch(dialog.dataset.url + '?q=' + encodeURIComponent(term), { headers: { 'Accept': 'application/json' } });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (request === latest) show(data.products, data.total, data.total === 0 ? 'Nothing matches “' + term + '”. Try a shorter word.' : '');
            } catch (error) {
                if (request === latest) show([], 0, 'Search is not responding. Check your connection and try again.');
            }
        }

        document.querySelector('[data-search-open]').addEventListener('click', function () {
            dialog.showModal();
            input.focus();
            input.select();
            search();
        });
        dialog.querySelector('[data-search-close]').addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
        /* Escape in a search box only clears the text, so close the overlay here. */
        input.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;
            event.preventDefault();
            dialog.close();
        });
        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(search, 250);
        });
    })();
</script>
