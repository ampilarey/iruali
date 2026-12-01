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
@endphp
<div class="space-y-2 text-sm" data-esim-stage="{{ $stage }}">
    <p><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $tone }}">{{ $label }}</span></p>
    @if(in_array($stage, ['in_use', 'used_up', 'expired'], true) || $used > 0)
        <div>
            <div class="h-2 w-full overflow-hidden rounded-full bg-gray-200" role="img" aria-label="{{ __(':used of :total used', ['used' => \App\Models\EsimOrder::bytesLabel($used), 'total' => \App\Models\EsimOrder::bytesLabel($total)]) }}">
                <div class="h-2 {{ $percent >= 90 ? 'bg-red-500' : 'bg-primary' }}" style="width: {{ max(2, $percent) }}%"></div>
            </div>
            <p class="mt-1 text-gray-700">{{ __(':left left of :total', ['left' => \App\Models\EsimOrder::bytesLabel($esim->remainingBytes()), 'total' => \App\Models\EsimOrder::bytesLabel($total)]) }}</p>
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
