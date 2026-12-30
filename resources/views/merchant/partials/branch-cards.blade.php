<div class="branch-cards">
    @foreach ($cards as $card)
        <article>
            <div class="branch-card-head">
                <strong>{{ $card['name'] }}</strong>
                @if ($card['main'])<span class="pill main">Main</span>@endif
                @if ($card['online'])<span class="pill">Online orders</span>@endif
                @unless ($card['selling'])<span class="badge cancelled">{{ $card['open'] ? 'Not on your plan' : 'Closed' }}</span>@endunless
            </div>
            <dl>
                <div><dt>Sales today</dt><dd>₦{{ number_format($card['sales'], 2) }}</dd></div>
                <div><dt>Orders today</dt><dd>{{ $card['orders'] }}</dd></div>
                <div><dt>Low stock</dt><dd>{{ $card['low'] }}</dd></div>
                <div><dt>Active staff</dt><dd>{{ $card['staff'] }}</dd></div>
            </dl>
            @if ($canOpen ?? true)
                <form method="post" action="{{ route('branch.view') }}">
                    @csrf
                    <input type="hidden" name="branch" value="{{ $card['id'] }}">
                    <input type="hidden" name="to" value="dashboard">
                    <button type="submit">View this branch</button>
                </form>
            @endif
        </article>
    @endforeach
</div>
