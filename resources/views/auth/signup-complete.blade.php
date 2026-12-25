@extends('layouts.guest')

@section('title', 'Account ready | SalesDock')

@push('head')
    @include('partials.meta-pixel')
    <script>
        fbq('track', 'CompleteRegistration');
    </script>
    <noscript><meta http-equiv="refresh" content="2;url={{ $home }}"></noscript>
@endpush

@section('content')
    <x-auth.shell title="Your account is ready" lead="Taking you to your dashboard…">
        <a href="{{ $home }}" class="text-sm font-semibold text-green-600 underline">Go to dashboard now</a>
    </x-auth.shell>
    <script>
        setTimeout(() => window.location.replace(@js($home)), 2000);
    </script>
@endsection
