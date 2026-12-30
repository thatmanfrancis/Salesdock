@extends('layouts.app')

@section('title', 'POS | SalesDock')

@section('content')
    <div class="page">
        <section class="card">
            @if (! empty($closed))
                <h2>This branch cannot sell right now</h2>
                <p class="muted">{{ $closed }}</p>
            @else
                <h2>Which branch are you selling from?</h2>
                <p class="muted">The sale and its stock are recorded in the branch you choose.</p>
                <div class="pos-branches">
                    @foreach ($branches as $branch)
                        <form method="post" action="{{ route('branch.view') }}">
                            @csrf
                            <input type="hidden" name="branch" value="{{ $branch->id }}">
                            <button type="submit">{{ $branch->name }}</button>
                        </form>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
@endsection
