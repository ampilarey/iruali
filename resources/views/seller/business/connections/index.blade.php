@extends('layouts.app')

{{-- Business tools → trade connections (part 12): businesses linked on iruali, both balances, invitations --}}
@section('title', __('Trade connections'))

@section('content')
@php $money = fn (?int $laari) => $laari === null ? '—' : \App\Support\Money::format($laari / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Trade connections')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('link')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        <a href="{{ route('seller.business.inbox.index') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Inbox: bills and payments to confirm') }}</a>
        @if($inviteUrl)
            <div class="rounded-lg border border-primary-200 bg-primary-50 p-4 text-sm" data-invite-url>
                <p class="font-semibold text-gray-900">{{ __('Invitation link') }}</p>
                <p class="mt-1 break-all" dir="ltr">{{ $inviteUrl }}</p>
                <button type="button" data-copy="{{ $inviteUrl }}" class="mt-2 min-h-11 rounded-lg border border-gray-300 bg-white px-4 font-semibold text-gray-700">{{ __('Copy link') }}</button>
            </div>
        @endif
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($links as $row)
                    @php $b = $row['balances']; @endphp
                    <li class="space-y-1 px-4 py-3 sm:px-6" data-connection="{{ $row['link']->id }}">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-medium text-gray-900">{{ $row['link']->party?->name }}</span>
                            <span class="text-xs {{ $row['link']->status === 'linked' ? 'text-green-700' : 'text-gray-500' }}">{{ $row['link']->status === 'linked' ? __('Linked since :date', ['date' => $row['link']->linked_at?->format('j M Y')]) : __('Ended') }}</span>
                        </div>
                        <dl class="grid grid-cols-3 gap-2 text-sm">
                            <div><dt class="text-xs text-gray-500">{{ __('By my records') }}</dt><dd data-mine="{{ $b['mine'] }}">{{ $money($b['mine']) }}</dd></div>
                            <div><dt class="text-xs text-gray-500">{{ __('By theirs') }}</dt><dd data-theirs="{{ $b['theirs'] }}">{{ $money($b['theirs']) }}</dd></div>
                            <div><dt class="text-xs text-gray-500">{{ __('Difference') }}</dt><dd class="{{ ($b['difference'] ?? 0) !== 0 ? 'font-semibold text-red-700' : 'text-gray-700' }}" data-difference="{{ $b['difference'] }}">{{ $money($b['difference']) }}</dd></div>
                        </dl>
                        <p class="text-xs text-gray-500">{{ __('Above zero: they owe you. Below zero: you owe them.') }}</p>
                        @php $differs = $row['differs']; @endphp
                        @if($differs['rows'] !== [] || ($differs['rest'] ?? 0) !== 0)
                            <div class="rounded-lg bg-gray-50 p-3 text-sm" data-differs>
                                <p class="text-xs font-semibold text-gray-700">{{ __('What differs') }}</p>
                                <ul class="mt-1 space-y-1">
                                    @foreach($differs['rows'] as $line)
                                        <li class="flex flex-wrap items-baseline justify-between gap-x-2" data-differs-row>
                                            <span class="min-w-0">{{ $line['label'] }} · <span class="text-gray-600">{{ $line['status'] }}</span></span>
                                            <span class="whitespace-nowrap">{{ $money($line['amount']) }}</span>
                                        </li>
                                    @endforeach
                                    @if(($differs['rest'] ?? 0) !== 0)
                                        <li class="flex flex-wrap items-baseline justify-between gap-x-2 text-gray-600">
                                            <span class="min-w-0">{{ __('The rest: something only one of you typed in') }}</span>
                                            <span class="whitespace-nowrap">{{ $money($differs['rest']) }}</span>
                                        </li>
                                    @endif
                                </ul>
                            </div>
                        @endif
                        <span hidden data-differs-rest="{{ $differs['rest'] }}"></span>
                        @if($row['link']->status === 'linked' && \App\Support\CurrentShop::can('seller.business.connections.end'))
                            <form method="POST" action="{{ route('seller.business.connections.end', $row['link']) }}">@csrf<button type="submit" class="min-h-11 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('End this connection? Both of you keep your own records.')))">{{ __('End the connection') }}</button></form>
                        @endif
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('No connections yet. Invite a supplier or customer that has its own iruali shop.') }}</li>
                @endforelse
            </ul>
        </section>
        @if($people->isNotEmpty() && \App\Support\CurrentShop::can('seller.business.connections.invite'))
            <form method="POST" action="{{ route('seller.business.connections.invite') }}" class="flex flex-wrap items-end gap-2 rounded-lg bg-white p-4 shadow sm:p-6" data-invite-form>@csrf
                <div class="min-w-0 flex-1"><label for="party_id" class="block text-sm font-medium text-gray-700">{{ __('Invite') }}</label>
                    <select id="party_id" name="party_id" class="mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 text-sm">@foreach($people as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach</select></div>
                <div class="min-w-0 flex-1"><label for="phone" class="block text-sm font-medium text-gray-700">{{ __('Their mobile (optional: we send it by SMS)') }}</label>
                    <input id="phone" name="phone" type="tel" inputmode="tel" maxlength="20" class="mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 text-sm" dir="ltr"></div>
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Invite') }}</button>
            </form>
        @endif
        @if($invited->isNotEmpty())<p class="text-sm text-gray-600">{{ __('Waiting for: :names', ['names' => $invited->map(fn ($l) => $l->party?->name)->implode(', ')]) }}</p>@endif
    </div>
</div>
<script @nonce>
    document.querySelectorAll('[data-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            if (navigator.clipboard) { navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = @json(__('Copied')); }); }
        });
    });
</script>
@endsection
