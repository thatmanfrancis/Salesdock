{{-- Opens a shop's own pages as a SalesDock admin. Needs $shop (id) and $label; $to is the page to land on. --}}
<form class="open-shop" method="post" action="{{ route('admin.tenants.open', $shop) }}">
    @csrf
    @isset($to)
        <input type="hidden" name="to" value="{{ $to }}">
    @endisset
    <button type="submit" class="{{ $class ?? '' }}">{{ $label }}</button>
</form>
