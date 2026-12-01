<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer: who sent it and where to find them --}}
<x-slot:footer>
<x-mail::footer>
**iruali** · {{ __('The Maldives\' online marketplace') }}

[{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'iruali.mv' }}]({{ config('app.url') }})

© {{ date('Y') }} {{ config('app.name') }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
