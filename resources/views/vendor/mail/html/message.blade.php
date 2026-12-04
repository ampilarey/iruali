@props(['help' => true, 'preheader' => null])
@php
    // Contact details from Admin → Settings, so a change there reaches every email
    $whatsapp = preg_replace('/\D+/', '', (string) \App\Models\Setting::get('whatsapp_number'));
    $phone = trim((string) \App\Models\Setting::get('contact_phone'));
    $company = trim((string) \App\Models\Setting::get('company_trading_name')) ?: 'iruali';
    $address = trim((string) \App\Models\Setting::get('company_address'));
    $link = 'color: #0B7A70; font-weight: 600; text-decoration: none;';
@endphp
<x-mail::layout>
{{-- Inbox preview line --}}
<x-slot:preheader>{{ $preheader }}</x-slot:preheader>

{{-- Header: the band with the logo --}}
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

{{-- The help strip at the bottom of the card (not on sign-in codes, where it does not belong) --}}
@if ($help)
<x-slot:help>
<tr>
<td class="help" align="center" style="background-color: #EEF6F4; border-top: 1px solid #DCE6E3; border-radius: 0 0 11px 11px; padding: 16px 24px; font-size: 13px; line-height: 20px; color: #4A6270; text-align: center;">
{{ __('Questions? We\'re happy to help.') }}<br>
<a href="{{ route('messages.support') }}" style="{{ $link }}">{{ __('Message us') }}</a>@if ($whatsapp !== '') &nbsp;·&nbsp; <a href="https://wa.me/{{ $whatsapp }}" style="{{ $link }}">WhatsApp</a>@endif @if ($phone !== '') &nbsp;·&nbsp; <a href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}" style="{{ $link }} white-space: nowrap;" dir="ltr">{{ $phone }}</a>@endif
<br><span style="display: inline-block; margin-top: 6px;">{{ __('Something not right?') }} <a href="{{ route('complaints.create') }}" style="color: #0B7A70; font-weight: 600; text-decoration: underline;">{{ __('Tell us in the complaint form') }}</a>.</span>
</td>
</tr>
</x-slot:help>
@endif

{{-- Footer: who sent it and where to find them --}}
<x-slot:footer>
<x-mail::footer>
**{{ $company }}** · {{ __('The Maldives\' online marketplace') }}
@if ($address !== '')

{{ $address }}
@endif

[{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'iruali.mv' }}]({{ config('app.url') }}) · © {{ date('Y') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
