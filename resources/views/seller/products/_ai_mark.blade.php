{{-- Beside a product form box the listing helper filled (docs/AI_LISTING_BUILD.md): where the value came from.
     Needs $field; reads $aiMarks (field => label | unsure | web) and $aiListing from the form. --}}
@php $aiMark = ($aiMarks ?? [])[$field] ?? null; @endphp
@if($aiMark === 'unsure')
    <span class="ms-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900" data-ai-mark="unsure">{{ __('Not sure: check this') }}</span>
@elseif($aiMark === 'web')
    <span class="ms-1 inline-block rounded bg-sky-100 px-1.5 py-0.5 text-xs font-medium text-sky-900" data-ai-mark="web"><a href="#ai-sources" class="underline">{{ __('From the web') }}</a></span>
@elseif($aiMark === 'dv')
    <span class="ms-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900" data-ai-mark="dv">{{ __('Draft: have a Dhivehi speaker check') }}</span>
@elseif($aiMark === 'written')
    <span class="ms-1 inline-block rounded bg-violet-100 px-1.5 py-0.5 text-xs font-medium text-violet-900" data-ai-mark="written">{{ __('Written by the helper') }}</span>
@elseif($aiMark === 'label')
    <span class="ms-1 inline-block rounded bg-green-100 px-1.5 py-0.5 text-xs font-medium text-green-900" data-ai-mark="label">{{ __('From the label') }}</span>
@endif
