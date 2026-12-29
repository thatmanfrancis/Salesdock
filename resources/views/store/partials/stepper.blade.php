@php $label = $product->name; @endphp
<form method="post" action="{{ route('store.cart.update', $tenant->slug) }}" class="sf-stepper" data-sf-stepper data-product="{{ $product->id }}" @if ($qty < 1) hidden @endif>
    @csrf
    @method('PUT')
    <button type="submit" name="qty[{{ $product->id }}]" value="{{ max(0, $qty - 1) }}" data-step="-1" aria-label="Remove one {{ $label }}">−</button>
    <output aria-label="{{ $label }} in cart">{{ $qty }}</output>
    <button type="submit" name="qty[{{ $product->id }}]" value="{{ $qty + 1 }}" data-step="1" data-max="{{ $available }}" @disabled($qty >= $available) aria-label="Add one more {{ $label }}">+</button>
</form>
