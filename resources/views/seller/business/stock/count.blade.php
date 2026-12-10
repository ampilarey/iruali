@extends('layouts.app')

{{-- Business tools → a stock count: enter what is there, review the differences, post them once (part 3) --}}
@section('title', __('Stock count'))

@section('content')
@php
    $qty = fn ($value) => \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $value, 3), 3);
    $review = request()->boolean('review') || in_array($count->status, ['posted', 'void'], true);
    $draft = $count->status === 'draft';
    // Only what the signed-in person's role may do (an accountant sees counts read-only)
    $can = fn (string $route) => \App\Support\CurrentShop::can('seller.business.'.$route);
    $entering = $draft && ! $review && $can('counts.update');
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Stock count').' · '.$count->date->format('j M Y')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('count')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @error('stock')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror{{-- Undo this count refused: why --}}
        <p class="text-sm text-gray-600">{{ $draft ? ($review ? __('Check the differences, then post them. Items left empty are not changed.') : ($entering ? __('Enter what you count. Leave an item empty to leave it as it is.') : __('Not posted yet'))) : ($count->status === 'void' ? __('Posted :date, then undone.', ['date' => $count->posted_at?->format('j M Y H:i')]) : __('Posted :date.', ['date' => $count->posted_at?->format('j M Y H:i')])) }}</p>

        @if($entering)
        <form method="POST" action="{{ route('seller.business.counts.update', $count) }}" class="rounded-lg bg-white shadow" data-count-form>
            @csrf @method('PUT')
        @else
        <div class="rounded-lg bg-white shadow" data-count-form>
        @endif
            @if(session('moved'))
                <div class="mx-4 my-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 sm:mx-6" data-count-moved>
                    <p>{{ __('Stock moved while you were counting. "Books say" now shows today\'s figure: check each count below was made after that.') }}</p>
                    <ul class="mt-1 list-disc ps-5">@foreach(session('moved') as $moved)<li>{{ __(':item: was :was, now :now', $moved) }}</li>@endforeach</ul>
                </div>
            @endif
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Item') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Books say') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Counted') }}</th>
                    @if($review)<th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Difference') }}</th>@endif
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($lines as $line)
                        @php $difference = $line->counted !== null ? \App\Business\Support\Num::toInt((string) $line->counted, 3) - \App\Business\Support\Num::toInt((string) $line->expected, 3) : null; @endphp
                        <tr data-count-line="{{ $line->item_id }}">
                            <td class="px-4 py-2">{{ $line->item?->label() }} <span class="text-xs text-gray-500">{{ $line->item?->unit }}</span></td>
                            <td class="px-4 py-2 text-end">{{ $qty($line->expected) }}</td>
                            <td class="px-4 py-2 text-end">
                                @if($entering)
                                    <label class="sr-only" for="c-{{ $line->id }}">{{ __('Counted') }}</label>
                                    <input id="c-{{ $line->id }}" name="counted[{{ $line->id }}]" type="number" min="0" step="0.001" inputmode="decimal" value="{{ $line->counted !== null ? $qty($line->counted) : '' }}" class="min-h-11 w-28 rounded-lg border border-gray-300 px-2 text-end text-sm">
                                @else
                                    {{ $line->counted !== null ? $qty($line->counted) : '—' }}
                                @endif
                            </td>
                            @if($review)<td class="px-4 py-2 text-end {{ ($difference ?? 0) < 0 ? 'text-red-700' : (($difference ?? 0) > 0 ? 'text-green-700' : 'text-gray-500') }}"><span data-difference="{{ $difference }}">{{ $difference === null ? '—' : (($difference > 0 ? '+' : '').\App\Business\Support\Num::plain($difference, 3)) }}</span></td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if($entering)
                <div class="flex flex-wrap gap-2 px-4 py-3 sm:px-6">
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Save and go on later') }}</button>
                    <button type="submit" name="review" value="1" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Review the differences') }}</button>
                </div>
            @endif
        @if($entering)</form>@else</div>@endif
        @if($draft && $review && $can('counts.post'))
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('seller.business.counts.show', $count) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Back to counting') }}</a>
                <form method="POST" action="{{ route('seller.business.counts.post', $count) }}">@csrf
                    <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700" onclick="return confirm(@js(__('Post the count? Your stock is set to what you counted.')))">{{ __('Post the count') }}</button>
                </form>
            </div>
        @endif
        @if($count->status === 'posted' && $can('counts.undo'))
            <form method="POST" action="{{ route('seller.business.counts.undo', $count) }}" data-undo-count>@csrf
                <button type="submit" class="min-h-11 rounded-lg border border-red-200 px-4 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('Undo this count? Every difference it posted goes back.')))">{{ __('Undo this count') }}</button>
            </form>
        @endif
    </div>
</div>
@endsection
