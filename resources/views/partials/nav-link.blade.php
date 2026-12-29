<a href="{{ !empty($paywallLocked) ? route('billing') : $item['href'] }}" @class(['active' => $item['active'] && empty($paywallLocked)]) title="{{ $item['label'] }}">
    @include('partials.icon', ['name' => $item['icon']])
    <span>{{ $item['label'] }}</span>
</a>
