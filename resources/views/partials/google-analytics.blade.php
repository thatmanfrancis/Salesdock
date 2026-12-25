@php
    $measurementId = \App\Models\PlatformSetting::googleAnalyticsId();
@endphp
@if ($measurementId)
<script async src="https://www.googletagmanager.com/gtag/js?id={{ $measurementId }}"></script>
<script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());
    // Reset, verification and plan links carry a secret token; never report it to Google.
    const withoutToken = (address) => {
        const url = new URL(address);
        if (url.searchParams.has('token')) url.searchParams.delete('token');
        return url.href;
    };
    gtag('config', '{{ $measurementId }}', {
        page_location: withoutToken(location.href),
        ...(document.referrer && { page_referrer: withoutToken(document.referrer) }),
    });
</script>
@endif
