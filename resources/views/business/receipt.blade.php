@php
    use App\Support\Company;
    use App\Support\InvoiceText as T;
    use App\Support\Money;

    // Built as the commission invoice is: the shop's name, TIN and address and iruali's TIN as they were
    // when the receipt was issued (GstService::numberBusinessReceipt); read now only for an older receipt
    $tax = (float) $charge->gst_amount > 0;
    $details = $charge->receipt_details ?? [];
    if ($details === []) {
        $profile = \App\Models\ShopTaxProfile::forUser($charge->shop_id);
        $details = ['name' => $profile?->registered_name ?: $charge->shop?->shopName(), 'tin' => $profile !== null && $profile->isRegistered() ? $profile->tin : null, 'address' => $profile?->business_address, 'platform_tin' => app(\App\Services\GstService::class)->platformTin()];
    }
    $platformTin = $tax ? ($details['platform_tin'] ?? null) : null;
    $title = $tax ? 'Tax invoice' : 'Receipt';
@endphp
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __($title, [], 'en') }} {{ $charge->receipt_number }} · {{ Company::tradingName() }}</title>
    @include('tax.partials.document-styles')
</head>
<body>
    {{-- No buttons in the copy saved in "Download everything" (back is null there) --}}
    @if($back !== null)
    <div class="actions">
        <a href="{{ $back }}" class="btn alt">{{ T::label('Back') }}</a>
        <button type="button" class="btn" onclick="window.print()">{{ T::label('Print / save as PDF') }}</button>
    </div>
    @endif
    <main class="sheet" data-business-receipt>
        <div class="row">
            <div>
                <img src="/images/brand/iruali-logo.svg" alt="{{ Company::tradingName() }}" height="32">
                <p class="strong" style="margin-top:8px">{{ Company::legalName() ?? Company::tradingName() }}</p>
                @if(Company::address())<p class="muted">{{ Company::address() }}</p>@endif
                @if(Company::registrationNo())<p class="muted">{{ T::label('Registration no.') }} {{ Company::registrationNo() }}</p>@endif
                @if($platformTin)<p class="muted" style="margin-top:4px">{{ T::label('GST TIN') }} <strong dir="ltr" style="color:#0F2A3A">{{ $platformTin }}</strong></p>@endif
            </div>
            <div class="end">
                <h1>{{ T::label($title) }}</h1>
                <p class="muted">{{ T::label('Business tools') }}</p>
                <table class="meta">
                    <tr><th>{{ T::label('Invoice no.') }}</th><td dir="ltr">{{ $charge->receipt_number ?? '—' }}</td></tr>
                    <tr><th>{{ T::label('Date') }}</th><td>{{ $charge->paid_on?->format('j M Y') ?? '—' }}</td></tr>
                </table>
            </div>
        </div>

        <h2>{{ T::label('Invoice to') }}</h2>
        <p class="strong">{{ $details['name'] ?? '' }}</p>
        @if(! empty($details['address']))<p class="muted">{{ $details['address'] }}</p>@endif
        @if(! empty($details['tin']))<p class="muted">{{ T::label('GST TIN') }} <strong dir="ltr" style="color:#0F2A3A">{{ $details['tin'] }}</strong></p>@endif

        <table class="lines">
            <thead><tr>
                <th>{{ T::label('Description') }}</th>
                <th>{{ T::label('Period') }}</th>
                <th class="num">{{ T::label($tax ? 'Amount incl. GST' : 'Amount') }}</th>
            </tr></thead>
            <tbody>
                <tr>
                    <td data-label="{{ __('Description', [], 'en') }}">{{ T::label('Business tools') }}: {{ $charge->name() }}</td>
                    <td data-label="{{ __('Period', [], 'en') }}">{{ $charge->periodLabel() }}</td>
                    <td class="num" data-label="{{ __('Amount', [], 'en') }}">{{ Money::format((float) $charge->amount) }}</td>
                </tr>
            </tbody>
        </table>

        <table class="totals">
            <tr class="grand"><td>{{ T::label('Total') }} (MVR)</td><td class="num">{{ Money::format((float) $charge->amount) }}</td></tr>
            @if($tax)
                <tr><td>{{ T::label('Value excl. GST') }}</td><td class="num">{{ Money::format((float) $charge->amount - (float) $charge->gst_amount) }}</td></tr>
                <tr><td>{{ T::label('GST') }}</td><td class="num">{{ Money::format((float) $charge->gst_amount) }}</td></tr>
            @endif
        </table>

        <div class="note">{{ $charge->paid_by === 'payout' ? T::label('Paid: taken from your payout.') : T::label('Paid by bank transfer.') }}@if($charge->reference) <span dir="ltr">({{ $charge->reference }})</span>@endif</div>
    </main>
</body>
</html>
