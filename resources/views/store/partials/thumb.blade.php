@if ($product->imageUrl)
    <img src="{{ $product->imageUrl }}" alt="{{ $alt ?? '' }}" loading="{{ $loading ?? 'lazy' }}">
@else
    <span class="sf-placeholder" aria-hidden="true">{{ mb_strtoupper(mb_substr($product->name, 0, 1)) }}</span>
@endif
