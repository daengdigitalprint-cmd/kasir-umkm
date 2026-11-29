{{-- Google Tag Manager (ID di config services.google.tag_manager_id). Dipasang di <head> semua layout web publik. --}}
@php $gtmId = config('services.google.tag_manager_id'); @endphp
@if (filled($gtmId))
    <script async src="https://www.googletagmanager.com/gtm.js?id={{ urlencode((string) $gtmId) }}"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
    </script>
@endif
