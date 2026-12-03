{{-- How an eSIM is doing: installed or not, data left, when it ends. Needs $esim (a "new" EsimOrder that is ready). --}}
@php
    $stage = $esim->stage();
    $label = [
        'not_installed' => __('Not installed yet'), 'installed' => __('Installed, not used yet'), 'in_use' => __('In use'),
        'used_up' => __('Data used up'), 'expired' => __('Ended'), 'cancelled' => __('Cancelled'),
    ][$stage];
    $tone = ['in_use' => 'bg-green-100 text-green-800', 'used_up' => 'bg-red-100 text-red-800', 'expired' => 'bg-gray-100 text-gray-600', 'cancelled' => 'bg-gray-100 text-gray-600'][$stage] ?? 'bg-sky-100 text-sky-800';
    $total = $esim->totalBytes();
    $used = min($total, (int) $esim->data_used);
    $percent = $total > 0 ? (int) round($used / $total * 100) : 0;
    $daysLeft = $esim->daysLeft();
    $showData = in_array($stage, ['in_use', 'used_up', 'expired'], true) || $used > 0;
@endphp
<div class="space-y-3 text-sm" data-esim-stage="{{ $stage }}">
    <p><span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $tone }}">{{ $label }}</span></p>
    @if($showData)
        <div class="rounded-xl bg-gray-50 p-3">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                <p class="text-gray-700"><bdi class="text-2xl font-bold text-dark" dir="ltr">{{ \App\Models\EsimOrder::bytesLabel($esim->remainingBytes()) }}</bdi> <span class="sr-only">{{ __(':left left of :total', ['left' => \App\Models\EsimOrder::bytesLabel($esim->remainingBytes()), 'total' => \App\Models\EsimOrder::bytesLabel($total)]) }}</span><span aria-hidden="true">{{ __('left of :total', ['total' => \App\Models\EsimOrder::bytesLabel($total)]) }}</span></p>
                @if($daysLeft !== null && $stage !== 'cancelled')<p class="font-semibold text-dark">{{ $daysLeft === 0 ? __('Last day') : trans_choice(':count day left|:count days left', $daysLeft, ['count' => $daysLeft]) }}</p>@endif
            </div>
            <div class="mt-2 h-2.5 w-full overflow-hidden rounded-full bg-gray-200" role="img" aria-label="{{ __(':used of :total used', ['used' => \App\Models\EsimOrder::bytesLabel($used), 'total' => \App\Models\EsimOrder::bytesLabel($total)]) }}">
                {{-- The bar is what is LEFT, like the figure above it: full when new, emptying as data is used, red for the last tenth --}}
                <div class="h-2.5 rounded-full {{ $percent >= 90 ? 'bg-red-500' : 'bg-primary' }}" data-esim-left-bar style="width: {{ $percent >= 100 ? 0 : max(2, 100 - $percent) }}%"></div>
            </div>
        </div>
    @endif
    @if($esim->plan_expires_at && $stage !== 'cancelled')
        <p class="text-gray-700">{{ $esim->plan_expires_at->isPast() ? __('Ended on :date.', ['date' => $esim->plan_expires_at->translatedFormat('j M Y')]) : __('Ends on :date.', ['date' => $esim->plan_expires_at->translatedFormat('j M Y, H:i')]) }}</p>
    @elseif($stage === 'not_installed' && $esim->expires_at)
        <p class="text-gray-700">{{ __('Install it before :date.', ['date' => $esim->expires_at->translatedFormat('j M Y')]) }}</p>
    @endif
    @if($esim->usage_checked_at && in_array($stage, ['in_use', 'used_up'], true))
        <p class="text-xs text-gray-500">{{ __('Data figures come from the network and can be a few hours behind.') }}</p>
    @endif
</div>
