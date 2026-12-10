{{-- A Business tools invoice to print or share (the shop's own page, and the signed link that opens
     without signing in). A GST-registered shop's invoice is a tax invoice in its iruali series. --}}
@php
    $money = fn ($v) => \App\Support\Money::format(\App\Business\Support\Num::toInt((string) $v, 2) / 100);
    $qty = fn ($v) => \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $v, 3), 3);
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'dv' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $doc->number }} · {{ $details['shop']['name'] }}</title>
    @include('tax.partials.document-styles')
</head>
<body>
    <div class="actions">
        @if($back)<a href="{{ $back }}" class="btn alt">{{ __('Back') }}</a>@endif
        <button type="button" class="btn" onclick="window.print()">{{ __('Print / save as PDF') }}</button>
    </div>
    <main class="sheet" data-invoice-document>
        <div class="row">
            <div>
                {{-- As kept when it was issued: later changes to the shop's details never alter it --}}
                <p class="strong">{{ $details['shop']['name'] }}</p>
                @if($details['shop']['address'])<p class="muted">{{ $details['shop']['address'] }}</p>@endif
                @if($details['shop']['tin'])<p class="muted" dir="ltr">{{ __('TIN') }} {{ $details['shop']['tin'] }}</p>@endif
                @if($details['shop']['phone'])<p class="muted" dir="ltr">{{ $details['shop']['phone'] }}</p>@endif
            </div>
            <div class="end">
                <h1>{{ $doc->tax_sequence !== null ? __('Tax invoice') : __('Invoice') }}</h1>
                <table class="meta">
                    <tr><th>{{ __('Number') }}</th><td dir="ltr">{{ $doc->number }}</td></tr>
                    <tr><th>{{ __('Date') }}</th><td>{{ $doc->date->format('j M Y') }}</td></tr>
                    @if($doc->due_date)<tr><th>{{ __('Due') }}</th><td>{{ $doc->due_date->format('j M Y') }}</td></tr>@endif
                </table>
            </div>
        </div>
        @if($doc->status === 'void')<p class="note warn">{{ __('This invoice was voided.') }}</p>@endif
        <h2>{{ __('Bill to') }}</h2>
        <p class="strong">{{ $details['buyer']['name'] ?? __('Cash sale') }}</p>
        @if($details['buyer']['address'] ?? null)<p class="muted">{{ $details['buyer']['address'] }}</p>@endif
        @if($doc->tax_sequence !== null && ($details['buyer']['number'] ?? null))<p class="muted" dir="ltr">{{ __('Registration or ID number') }} {{ $details['buyer']['number'] }}</p>@endif
        <h2>{{ __('Items') }}</h2>
        <table class="lines">
            <thead><tr><th>{{ __('Description') }}</th><th class="num">{{ __('Quantity') }}</th><th class="num">{{ __('Price') }}</th>@if((float) $doc->gst > 0)<th class="num">{{ __('GST') }}</th>@endif<th class="num">{{ __('Amount') }}</th></tr></thead>
            <tbody>
                @foreach($doc->lines as $line)
                    <tr>
                        <td data-label="{{ __('Description') }}">{{ $line->description }}</td>
                        <td class="num" data-label="{{ __('Quantity') }}">{{ $qty($line->quantity) }} {{ $line->unit }}</td>
                        <td class="num" data-label="{{ __('Price') }}">{{ $money($line->unit_price) }}</td>
                        @if((float) $doc->gst > 0)<td class="num" data-label="{{ __('GST') }}">{{ $money($line->gst) }}</td>@endif
                        <td class="num" data-label="{{ __('Amount') }}">{{ $money($line->line_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <table class="totals">
            @if((float) $doc->gst > 0)
                <tr><td>{{ __('Before GST') }}</td><td class="num">{{ $money($doc->subtotal) }}</td></tr>
                <tr><td>{{ __('GST') }}</td><td class="num">{{ $money($doc->gst) }}</td></tr>
            @endif
            <tr class="grand"><td>{{ __('Total') }}</td><td class="num">{{ $money($doc->total) }}</td></tr>
            @if((float) $doc->paid > 0)<tr><td>{{ __('Paid') }}</td><td class="num">{{ $money($doc->paid) }}</td></tr>@endif
            @if($doc->openLaari() > 0)<tr><td><strong>{{ __('Still to pay') }}</strong></td><td class="num"><strong>{{ \App\Support\Money::format($doc->openLaari() / 100) }}</strong></td></tr>@endif
        </table>
        @if($doc->note)<p class="note">{{ $doc->note }}</p>@endif
    </main>
</body>
</html>
