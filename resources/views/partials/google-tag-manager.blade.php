{{-- Google Tag Manager (ID di config services.google.tag_manager_id). Dipasang di <head> semua layout web publik. --}}
@php $gtmId = config('services.google.tag_manager_id'); @endphp
@if (filled($gtmId))
    {{--
        Urutan mengikuti cuplikan resmi Google: 'gtm.start' + event 'gtm.js' harus sudah ada di
        dataLayer sebelum gtm.js berjalan. Tanpa dorongan itu, pemicu Page View ("All Pages") di
        GTM tidak pernah menyala, sehingga tag seperti Conversion Linker tidak jalan.
    --}}
    <script>
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({'gtm.start': new Date().getTime(), event: 'gtm.js'});
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
    </script>
    <script async src="https://www.googletagmanager.com/gtm.js?id={{ urlencode((string) $gtmId) }}"></script>
@endif
