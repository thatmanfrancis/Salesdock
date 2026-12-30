@php
    $picked = old('form') === $form;
    $type = $picked ? old('discountType', 'PERCENTAGE') : 'PERCENTAGE';
    $coverage = $picked ? old('coverage', 'PRODUCTS') : 'PRODUCTS';
    $productIds = $picked ? array_filter((array) old('productIds', []), 'is_string') : [];
    $start = $picked ? (string) old('startDate', '') : '';
    $end = $picked ? (string) old('endDate', '') : '';
@endphp
<div class="ui-modal-grid">
<label class="wide">
    <span>Name <span class="req">*</span></span>
    <input name="name" value="{{ $picked ? old('name') : '' }}" placeholder="Weekend sale" required data-field="name">
</label>
<x-ui.select name="discountType" label="Type" :required="true" :value="$type" :options="['PERCENTAGE' => 'Percentage', 'FIXED' => 'Fixed amount']" />
<label>
    <span>Value <span class="req">*</span></span>
    <input type="number" name="discountValue" min="0.01" step="0.01" value="{{ $picked ? old('discountValue') : '' }}" placeholder="{{ $type === 'FIXED' ? '0.00' : '10' }}" required data-field="value">
</label>
<p class="wide hint" data-fixed-hint @if ($type !== 'FIXED') hidden @endif>The amount comes off each unit sold. Products that cost the same or less keep their normal price.</p>
<x-ui.select name="coverage" label="Applies to" :required="true" :value="$coverage" :options="['PRODUCTS' => 'Chosen products', 'ALL' => 'Every product in the shop']" />
<div class="wide product-pick" data-product-pick @if ($coverage === 'ALL') hidden @endif>
    <span>Products <span class="req">*</span></span>
    <div class="product-chips" data-product-chips data-picked="{{ json_encode(array_values($productIds)) }}"></div>
    <input type="search" data-product-search placeholder="Search product name or SKU to add it" aria-label="Search products to add" autocomplete="off">
    <ul class="product-hits" data-product-hits hidden></ul>
</div>
<div class="wide ui-filter-dates">
    <x-ui.date name="startDate" label="Start" :required="true" :value="$start" placeholder="Choose a day" />
    <x-ui.date name="endDate" label="End" :required="true" :value="$end" placeholder="Choose a day" />
</div>
</div>
