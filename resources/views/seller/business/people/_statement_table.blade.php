{{-- A person's statement: brought forward, each line with the balance after it, the balance at the end.
     Balance above zero: they owe the shop; below zero: the shop owes them. --}}
@php
    $money = fn (int $laari) => \App\Support\Money::format(abs($laari) / 100);
    $side = fn (int $laari) => $laari > 0 ? __('they owe') : ($laari < 0 ? __('owed to them') : '');
@endphp
<table class="min-w-full divide-y divide-gray-200 text-sm" data-statement-table>
    <thead class="bg-gray-50"><tr>
        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Date') }}</th>
        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Details') }}</th>
        <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('They owe more') }}</th>
        <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('They owe less') }}</th>
        <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Balance') }}</th>
    </tr></thead>
    <tbody class="divide-y divide-gray-100">
        <tr class="bg-gray-50/50">
            <td class="px-4 py-2">{{ $from->format('j M Y') }}</td>
            <td class="px-4 py-2 font-medium">{{ __('Brought forward') }}</td>
            <td class="px-4 py-2"></td><td class="px-4 py-2"></td>
            <td class="px-4 py-2 text-end">{{ $money($statement['opening']) }} {{ $side($statement['opening']) }}</td>
        </tr>
        @foreach($statement['rows'] as $row)
            <tr>
                <td class="px-4 py-2">{{ $row['date']->format('j M Y') }}</td>
                <td class="px-4 py-2">{{ $row['description'] }}</td>
                <td class="px-4 py-2 text-end">{{ $row['debit'] ? $money($row['debit']) : '' }}</td>
                <td class="px-4 py-2 text-end">{{ $row['credit'] ? $money($row['credit']) : '' }}</td>
                <td class="px-4 py-2 text-end">{{ $money($row['balance']) }} {{ $side($row['balance']) }}</td>
            </tr>
        @endforeach
        <tr class="font-semibold">
            <td class="px-4 py-2"></td>
            <td class="px-4 py-2">{{ __('Balance now') }}</td>
            <td class="px-4 py-2"></td><td class="px-4 py-2"></td>
            <td class="px-4 py-2 text-end" data-statement-closing="{{ $statement['closing'] }}">{{ $money($statement['closing']) }} {{ $side($statement['closing']) }}</td>
        </tr>
    </tbody>
</table>
