{{-- A person's statement to print or share (the shop's own page, and the signed link that opens without
     signing in). Plain document styles, like the invoices. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'dv' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('Statement') }} · {{ $party->name }} · {{ $shop->shopName() }}</title>
    @include('tax.partials.document-styles')
</head>
<body>
    <div class="actions">
        @if($back)<a href="{{ $back }}" class="btn alt">{{ __('Back') }}</a>@endif
        <button type="button" class="btn" onclick="window.print()">{{ __('Print / save as PDF') }}</button>
    </div>
    <main class="sheet" data-statement-document>
        <div class="row">
            <div>
                <p class="strong">{{ $shop->shopName() }}</p>
                @if($shop->phone)<p class="muted" dir="ltr">{{ $shop->phone }}</p>@endif
            </div>
            <div class="end">
                <h1>{{ __('Statement') }}</h1>
                <p class="muted">{{ $from->format('j M Y') }} – {{ $to->format('j M Y') }}</p>
            </div>
        </div>
        <h2>{{ __('For') }}</h2>
        <p class="strong">{{ $party->name }}</p>
        @if($party->address)<p class="muted">{{ $party->address }}</p>@endif
        @include('seller.business.people._statement_table', ['statement' => $statement, 'from' => $from])
    </main>
</body>
</html>
