@php
    $colours = [
        '#16a34a' => 'Green',
        '#0d9488' => 'Teal',
        '#2563eb' => 'Blue',
        '#4f46e5' => 'Indigo',
        '#9333ea' => 'Purple',
        '#db2777' => 'Pink',
        '#dc2626' => 'Red',
        '#ea580c' => 'Orange',
        '#f59e0b' => 'Amber',
        '#111827' => 'Black',
    ];
    $accent = strtolower((string) $accent);
    $pickedColour = preg_match('/^#[0-9a-f]{6}$/', $accent) ? $accent : '#16a34a';
    $palette = \App\Support\AccentColor::palette($pickedColour);
    $shopName = $store->storeName ?: $tenant->name;
    $isLive = $store->exists && $store->isPublic;
@endphp

<link rel="stylesheet" href="{{ asset('css/storefront-settings.css') }}?v={{ filemtime(public_path('css/storefront-settings.css')) }}">
<script src="{{ asset('js/storefront-settings.js') }}?v={{ filemtime(public_path('js/storefront-settings.js')) }}" defer></script>

<section class="card settings-sheet sfs">
    <form method="post" action="{{ route('settings.update') }}" enctype="multipart/form-data" data-busy>
        @csrf
        <input type="hidden" name="section" value="storefront">

        @if ($storeUrl)
            <div class="sfs-link">
                <div class="sfs-link-head">
                    <strong>Your store link</strong>
                    <span @class(['sfs-status', 'is-live' => $isLive])>{{ $isLive ? 'Live' : 'Hidden' }}</span>
                </div>
                <a class="sfs-url" href="{{ $storeUrl }}" target="_blank" rel="noopener" data-store-url><span>{{ preg_replace('#^https?://#', '', \Illuminate\Support\Str::beforeLast($storeUrl, '/')) }}/</span><b>{{ $tenant->slug }}</b></a>
                <p>{{ $isLive ? 'Share this link with customers so they can shop online.' : 'Customers can’t open this link yet. Turn on “Store is public” below, then save.' }}</p>
                <div class="sfs-link-actions">
                    <button type="button" class="sfs-btn is-main" data-copy-link>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4V4h11v1"/></svg>
                        <span data-copy-label aria-live="polite">Copy link</span>
                    </button>
                    @if ($isLive)
                        <a class="sfs-btn" href="https://wa.me/?text={{ rawurlencode('Shop online with '.$shopName.': '.$storeUrl) }}" target="_blank" rel="noopener" aria-label="Share on WhatsApp">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20l1.2-4A8 8 0 1 1 8.2 19z"/></svg>
                            <span><span class="sfs-wide-only">Share on </span>WhatsApp</span>
                        </a>
                        <a class="sfs-btn" href="{{ $storeUrl }}" target="_blank" rel="noopener">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>
                            Open store
                        </a>
                    @endif
                </div>
            </div>
        @endif

        @if ($onlineBranches !== [])
            <h2>Branch for online orders</h2>
            <label class="sfs-field">
                <span>Which branch packs online orders?</span>
                <select name="branchId">
                    @foreach ($onlineBranches as $branchKey => $branchTitle)
                        <option value="{{ $branchKey }}" @selected(old('branchId', $onlineBranch) === $branchKey)>{{ $branchTitle }}</option>
                    @endforeach
                </select>
            </label>
            <p class="hint">Your online store shows and sells only this branch's stock.</p>
        @endif

        <h2>Look</h2>
        <div class="settings-grid">
            <label class="sfs-field">
                <span>Store name</span>
                <input name="storeName" value="{{ old('storeName', $store->storeName) }}" placeholder="{{ $tenant->name }}" data-store-name data-fallback="{{ $tenant->name }}">
            </label>
            <label class="sfs-field">
                <span>Tagline</span>
                <input name="tagline" value="{{ old('tagline', $store->tagline) }}" placeholder="A short line under the name">
            </label>
        </div>

        <div class="sfs-group" role="group" aria-labelledby="sfs-banner-title" data-banner data-saved="{{ $store->bannerImageUrl }}">
            <div class="sfs-group-head">
                <strong id="sfs-banner-title">Banner image</strong>
                <span>Best at 1600 × 400. JPEG, PNG or WebP, up to 2 MB.</span>
            </div>
            <input type="file" name="banner" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" tabindex="-1" aria-hidden="true" class="sfs-file" data-banner-input>
            <button type="button" class="sfs-drop" data-banner-open data-banner-empty @if ($store->bannerImageUrl) hidden @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.5"/><path d="M4 17l5-4 3 2.5 4-4.5 5 5"/></svg>
                <b>Choose a banner image</b>
                <span class="sfs-drop-hint">or drop one here</span>
            </button>
            <div data-banner-preview @if (! $store->bannerImageUrl) hidden @endif>
                <div class="sfs-shots">
                    <figure class="is-wide">
                        <div><img src="{{ $store->bannerImageUrl }}" alt="Banner as seen on a computer" data-banner-image></div>
                        <figcaption>On a computer</figcaption>
                    </figure>
                    <figure class="is-phone">
                        <div><img src="{{ $store->bannerImageUrl }}" alt="Banner as seen on a phone" data-banner-image></div>
                        <figcaption>On a phone</figcaption>
                    </figure>
                </div>
                <div class="sfs-banner-foot">
                    <p data-banner-note aria-live="polite">This banner is on your store now.</p>
                    <button type="button" class="sfs-btn" data-banner-undo hidden>Undo</button>
                    <button type="button" class="sfs-btn" data-banner-open>Change image</button>
                </div>
            </div>
            <p class="sfs-error" role="alert" data-banner-error @if (! $errors->has('banner')) hidden @endif>{{ $errors->first('banner') }}</p>
        </div>

        <div class="sfs-group" role="group" aria-labelledby="sfs-colour-title" data-accent style="--fill: {{ $palette['fill'] }}; --on-fill: {{ $palette['ink'] }}; --link: {{ $palette['text'] }}">
            <div class="sfs-group-head">
                <strong id="sfs-colour-title">Accent colour</strong>
                <span>Used for the buttons and links in your store.</span>
            </div>
            <div class="sfs-accent">
                <div class="sfs-accent-pick">
                    <div class="sfs-swatches">
                        @foreach ($colours as $hex => $name)
                            <button type="button" class="sfs-swatch" style="--swatch: {{ $hex }}" data-swatch="{{ $hex }}" aria-label="{{ $name }}" title="{{ $name }}" aria-pressed="{{ $pickedColour === $hex ? 'true' : 'false' }}"></button>
                        @endforeach
                        <label @class(['sfs-swatch', 'is-custom', 'is-on' => ! isset($colours[$pickedColour])]) style="--swatch: {{ $pickedColour }}" title="Any other colour" data-custom>
                            <input type="color" value="{{ $pickedColour }}" aria-label="Pick any other colour" data-colour>
                        </label>
                    </div>
                    <label class="sfs-field sfs-hex">
                        <span>Colour code</span>
                        <input name="accentColor" value="{{ $accent }}" maxlength="7" placeholder="#16a34a" pattern="#[0-9a-fA-F]{6}" title="A colour code such as #16a34a" autocomplete="off" spellcheck="false" data-colour-text>
                    </label>
                </div>
                <div class="sfs-sample" aria-hidden="true">
                    <div class="sfs-sample-bar"><b data-sample-name>{{ $shopName }}</b><span>Cart</span></div>
                    <div class="sfs-sample-item">
                        <i></i>
                        <div><b>Sample product</b><span>₦12,500</span></div>
                    </div>
                    <div class="sfs-sample-button">Add to cart</div>
                    <em>Continue shopping</em>
                </div>
            </div>
            <p class="sfs-note" data-accent-note hidden>We use a slightly darker shade in your store so the words stay easy to read.</p>
            @error('accentColor')<p class="sfs-error" role="alert">{{ $message }}</p>@enderror
        </div>

        <h2>Search and address</h2>
        <div class="settings-grid">
            <label class="sfs-field wide">
                <span>Page title</span>
                <input name="metaTitle" value="{{ old('metaTitle', $store->metaTitle) }}" placeholder="Title for search">
            </label>
            <label class="sfs-field wide">
                <span>Page description</span>
                <textarea name="metaDescription" maxlength="500" rows="3" placeholder="A short description for search">{{ old('metaDescription', $store->metaDescription) }}</textarea>
            </label>
            <label class="sfs-field wide">
                <span>Custom domain</span>
                <input name="customDomain" value="{{ old('customDomain', $store->customDomain) }}" placeholder="shop.example.com">
            </label>
        </div>

        <h2>Who can shop</h2>
        <label class="switch">
            <span>Store is public</span>
            <input type="checkbox" name="isPublic" value="1" @checked($public)>
        </label>
        <label class="switch">
            <span>Guests can order without an account</span>
            <input type="checkbox" name="allowGuestOrder" value="1" @checked($guests)>
        </label>

        <h2>Payout account</h2>
        <p class="hint">Online store card payments settle to this account via {{ $gatewayLabel ?? 'the payment gateway' }}. Checkout adds a {{ number_format((float) ($platformSplitPercent ?? 1.5), 1) }}% service fee for SalesDock. The remaining payment is allocated to your account, subject to payment-provider charges. Low-stock WhatsApp alerts use your shop phone and each supplier’s WhatsApp number.</p>
        @if ($payoutConnected ?? false)
            <p class="muted">Payouts are connected.</p>
        @endif
        @if ($canChangePayoutAccount)
            <div class="settings-grid">
                <div class="wide">
                    <x-ui.select name="bankCode" label="Bank" :value="old('bankCode', $store->bankCode)" :options="['' => 'Choose your bank'] + ($banks ?? [])" searchable required />
                </div>
                <label class="sfs-field">
                    <span>Account number <span class="req">*</span></span>
                    <input name="bankAccount" value="{{ old('bankAccount', $store->bankAccount) }}" placeholder="0123456789" inputmode="numeric" required maxlength="10" pattern="[0-9]{10}">
                </label>
                <label class="sfs-field">
                    <span>Account name</span>
                    <input name="accountName" value="{{ $store->accountName }}" placeholder="Confirmed by your bank" readonly>
                </label>
            </div>
            <p class="hint" role="status" aria-live="polite" data-account-status>Account names are confirmed automatically by the payment provider.</p>
        @endif
        <div class="ui-modal-actions">
            <button type="submit" data-loading="Saving…"><span data-label>Save</span></button>
        </div>
    </form>
</section>
