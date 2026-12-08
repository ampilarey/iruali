{{-- A Business tools report for a period, to read, print or download as CSV (part 6). Plain document
     styles, like the invoices. --}}
@php
    $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
    $titles = ['profit' => __('Profit'), 'position' => __('What I own and owe'), 'money' => __('Money in and out'), 'gst' => __('GST'), 'everything' => __('Everything, for the accountant')];
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'dv' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $titles[$report] }} · {{ $shop->shopName() }}</title>
    @include('tax.partials.document-styles')
</head>
<body>
    <div class="actions">
        <a href="{{ route('seller.business.dashboard') }}" class="btn alt">{{ __('Back') }}</a>
        <a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}" class="btn alt">{{ __('CSV') }}</a>
        <button type="button" class="btn" onclick="window.print()">{{ __('Print / save as PDF') }}</button>
    </div>
    <main class="sheet" data-report="{{ $report }}">
        <div class="row">
            <div><p class="strong">{{ $shop->shopName() }}</p></div>
            <div class="end">
                <h1>{{ $titles[$report] }}</h1>
                <p class="muted">{{ $report === 'position' ? __('At the end of :date', ['date' => $to->format('j M Y')]) : $from->format('j M Y').' – '.$to->format('j M Y') }}</p>
            </div>
        </div>
        <form method="GET" class="row" style="margin-top:12px;align-items:flex-end">
            @if($report !== 'position')<label class="muted">{{ __('From') }}<br><input type="date" name="from" value="{{ $from->toDateString() }}" style="min-height:44px"></label>@endif
            <label class="muted">{{ $report === 'position' ? __('At') : __('To') }}<br><input type="date" name="to" value="{{ $to->toDateString() }}" style="min-height:44px"></label>
            <button type="submit" class="btn alt">{{ __('Show') }}</button>
        </form>

        @if($report === 'profit')
            <h2>{{ __('Income') }}</h2>
            <table>@foreach($data['income'] as $row)<tr><td>{{ $row['name'] }}</td><td class="num">{{ $money($row['amount']) }}</td></tr>@endforeach
                <tr><td>{{ __('Cost of goods sold') }}</td><td class="num">−{{ $money($data['cogs']) }}</td></tr>
                <tr class="grand"><td>{{ __('Gross profit') }}</td><td class="num" data-gross="{{ $data['gross'] }}">{{ $money($data['gross']) }}</td></tr></table>
            <h2>{{ __('Expenses') }}</h2>
            <table>@forelse($data['expenses'] as $row)<tr><td>{{ $row['name'] }}</td><td class="num">{{ $money($row['amount']) }}</td></tr>@empty<tr><td class="muted">{{ __('None') }}</td><td></td></tr>@endforelse
                <tr class="grand"><td>{{ __('Net profit') }}</td><td class="num" data-net="{{ $data['net'] }}">{{ $money($data['net']) }}</td></tr></table>
        @elseif($report === 'position')
            @foreach(['assets' => [__('What I own'), 'total_assets'], 'liabilities' => [__('What I owe'), 'total_liabilities']] as $key => [$label, $total])
                <h2>{{ $label }}</h2>
                <table>@foreach($data[$key] as $row)<tr><td>{{ $row['name'] }}</td><td class="num">{{ $money($row['amount']) }}</td></tr>@endforeach
                    <tr class="grand"><td>{{ __('Total') }}</td><td class="num" data-{{ $key }}="{{ $data[$total] }}">{{ $money($data[$total]) }}</td></tr></table>
            @endforeach
            <h2>{{ __('The owner\'s share') }}</h2>
            <table>@foreach($data['equity'] as $row)<tr><td>{{ $row['name'] }}</td><td class="num">{{ $money($row['amount']) }}</td></tr>@endforeach
                <tr><td>{{ __('Profit kept in the business') }}</td><td class="num">{{ $money($data['profit']) }}</td></tr>
                <tr class="grand"><td>{{ __('Total') }}</td><td class="num" data-equity="{{ $data['total_equity'] }}">{{ $money($data['total_equity']) }}</td></tr></table>
        @elseif($report === 'money')
            <table class="lines">
                <thead><tr><th>{{ __('Account') }}</th><th class="num">{{ __('At the start') }}</th><th class="num">{{ __('In') }}</th><th class="num">{{ __('Out') }}</th><th class="num">{{ __('At the end') }}</th></tr></thead>
                <tbody>@foreach($data as $row)<tr><td data-label="{{ __('Account') }}">{{ $row['name'] }}</td><td class="num" data-label="{{ __('At the start') }}">{{ $money($row['opening']) }}</td><td class="num" data-label="{{ __('In') }}">{{ $money($row['in']) }}</td><td class="num" data-label="{{ __('Out') }}">{{ $money($row['out']) }}</td><td class="num" data-label="{{ __('At the end') }}">{{ $money($row['closing']) }}</td></tr>@endforeach</tbody>
            </table>
        @elseif($report === 'gst')
            <table>
                <tr><td>{{ __('GST on sales') }}</td><td class="num">{{ $money($data['sales']) }}</td></tr>
                <tr><td>{{ __('GST on purchases') }}</td><td class="num">−{{ $money($data['purchases']) }}</td></tr>
                <tr class="grand"><td>{{ __('GST due') }}</td><td class="num" data-gst-due="{{ $data['due'] }}">{{ $money($data['due']) }}</td></tr>
            </table>
        @else
            <table class="lines">
                <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Description') }}</th><th>{{ __('Account') }}</th><th class="num">{{ __('Debit') }}</th><th class="num">{{ __('Credit') }}</th></tr></thead>
                <tbody>@forelse($data as $row)<tr><td data-label="{{ __('Date') }}">{{ $row['date'] }}</td><td data-label="{{ __('Description') }}">{{ $row['description'] }}@if($row['person']) · {{ $row['person'] }}@endif</td><td data-label="{{ __('Account') }}">{{ $row['account'] }}</td><td class="num" data-label="{{ __('Debit') }}">{{ (float) $row['debit'] > 0 ? $row['debit'] : '' }}</td><td class="num" data-label="{{ __('Credit') }}">{{ (float) $row['credit'] > 0 ? $row['credit'] : '' }}</td></tr>@empty<tr><td colspan="5" class="muted">{{ __('Nothing in this period.') }}</td></tr>@endforelse</tbody>
            </table>
        @endif
    </main>
</body>
</html>
