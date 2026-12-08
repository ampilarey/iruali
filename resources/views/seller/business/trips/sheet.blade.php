{{-- A trip's settlement sheet to print or share with the crew (part 8). Plain document styles. --}}
@php $money = fn (int $laari) => \App\Support\Money::format($laari / 100); @endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'dv' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $trip->name }} · {{ $shop->shopName() }}</title>
    @include('tax.partials.document-styles')
</head>
<body>
    <div class="actions">
        @if($back)<a href="{{ $back }}" class="btn alt">{{ __('Back') }}</a>@endif
        <button type="button" class="btn" onclick="window.print()">{{ __('Print / save as PDF') }}</button>
    </div>
    <main class="sheet" data-trip-sheet>
        <div class="row">
            <div><p class="strong">{{ $shop->shopName() }}</p><p class="muted">{{ $trip->asset?->name }}</p></div>
            <div class="end"><h1>{{ __($word) }}: {{ $trip->name }}</h1><p class="muted">{{ $trip->started_on->format('j M Y') }}@if($trip->ended_on) – {{ $trip->ended_on->format('j M Y') }}@endif</p>
                <p class="muted">{{ match ($trip->status) { 'settled' => __('Settled :date', ['date' => $trip->settled_at?->format('j M Y')]), 'void' => __('Voided'), default => __('Not settled yet: these figures can still change.') } }}</p></div>
        </div>
        <h2>{{ __('What came back') }}</h2>
        <table>@foreach($trip->countedOutputs as $out)<tr><td>{{ $out->description }}</td><td class="num">{{ \App\Support\Money::format((float) $out->total) }}</td></tr>@endforeach
            <tr class="grand"><td>{{ __('Income') }}</td><td class="num">{{ $money($figures['income']) }}</td></tr></table>
        <h2>{{ __('Expenses') }}</h2>
        <table>@foreach($trip->expenseRows as $expense)<tr><td>{{ $expense->account?->label() }}@if($expense->note) · {{ $expense->note }}@endif</td><td class="num">{{ \App\Support\Money::format((float) $expense->amount) }}</td></tr>@endforeach
            @if($figures['carried_in'] > 0)<tr><td>{{ __('Loss carried in') }}</td><td class="num">{{ $money($figures['carried_in']) }}</td></tr>@endif
            <tr class="grand"><td>{{ __('Profit') }}</td><td class="num">{{ $money($figures['profit']) }}</td></tr></table>
        @if($figures['owner_cut'] > 0)<p class="note">{{ __('Owner\'s cut before shares: :amount', ['amount' => $money($figures['owner_cut'])]) }}</p>@endif
        <h2>{{ __('Shares') }}</h2>
        <table>
            <thead><tr><th>{{ __('Who') }}</th><th class="num">{{ __('Units') }}</th><th class="num">{{ __('Share') }}</th></tr></thead>
            @foreach($trip->members as $member)
                <tr><td>{{ $member->party?->name ?? $trip->asset?->name }}</td><td class="num">{{ (float) $member->units }}</td><td class="num" data-share="{{ $figures['shares'][$member->id] ?? 0 }}">{{ $money($figures['shares'][$member->id] ?? 0) }}</td></tr>
            @endforeach
        </table>
        @if($figures['profit'] < 0)<p class="note">{{ $trip->loss_rule === 'carry' ? __('No shares. The loss goes into the next one as an expense.') : __('No shares. The owner carries the loss.') }}</p>@endif
    </main>
</body>
</html>
