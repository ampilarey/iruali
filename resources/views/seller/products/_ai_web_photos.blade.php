{{-- Photos the listing helper found online for a draft (the maker's page, or the page the shop gave a link to): the shop
     ticks the ones to use and that it may use them. For a listing from a link, also why there are none. Needs $aiListing. --}}
@php
    $aiFound = (array) ($aiListing->found ?? []);
    $aiWebPhotos = array_values((array) ($aiFound['maker_photos'] ?? []));
    // From a link the page's photos are the only ones, so they start ticked (the shop still has to tick that it may
    // use them: saving without that says so); maker photos beside the shop's own start unticked
    // (a link with the shop's own photos: the page's photos sit beside those, unticked, like the maker's)
    $aiPageOnly = $aiListing->source_url && (array) $aiListing->photos === [];
    $aiWebKept = array_map('intval', (array) old('ai_web_photos', $aiPageOnly && ! $errors->any() && old('ai_listing') === null ? array_keys($aiWebPhotos) : []));
    $aiMain = (string) old('ai_main', (array) $aiListing->photos !== [] ? 'own:0' : ($aiWebPhotos !== [] ? 'web:0' : ''));
@endphp
@if($aiPageOnly && $aiWebPhotos === [])
    <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-ai-no-photos>{{ ($aiFound['no_photos'] ?? '') === 'refused'
        ? __('The site would not let its page be opened directly, so the product was read another way and no photos could be taken. Upload your own photo as the main image below.')
        : __('No photos could be taken from the page. Upload your own photo as the main image below.') }}
        @php $aiPhotoLog = (array) ($aiFound['photo_log'] ?? []); @endphp
        @if($aiPhotoLog !== [] && (($aiFound['no_photos'] ?? '') !== 'refused' || (int) ($aiPhotoLog['listed'] ?? 0) > 0))
            <span class="mt-1 block text-amber-800" data-ai-photo-log>{{ __('The page showed :listed pictures; :failed could not be downloaded and :small were too small to use.', ['listed' => (int) ($aiPhotoLog['listed'] ?? 0), 'failed' => (int) ($aiPhotoLog['failed'] ?? 0), 'small' => (int) ($aiPhotoLog['small'] ?? 0)]) }}@if(! empty($aiPhotoLog['out_of_time'])) {{ __('The download ran out of time.') }}@endif</span>
        @endif</p>
@endif
@if($aiWebPhotos !== [])
    <fieldset data-ai-web-photos>
        <legend class="font-medium text-gray-900">{{ $aiListing->source_url ? __('Photos from the page you gave') : __('Photos from the maker\'s page') }}</legend>
        <p class="text-xs text-gray-600">{{ $aiPageOnly
            ? __('From :site. Tick the ones to use and confirm below. Choose "Main" on the one shoppers see first, unless you upload your own.', ['site' => parse_url((string) ($aiFound['maker_url'] ?? ''), PHP_URL_HOST)])
            : __('From :site. They are added to your own photos, only if you tick them and confirm below. One of them can be the main photo.', ['site' => parse_url((string) ($aiFound['maker_url'] ?? ''), PHP_URL_HOST)]) }}</p>
        <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-6">
            @foreach($aiWebPhotos as $n => $path)
                <div class="rounded-lg border border-gray-200 bg-white p-1" data-ai-photo>
                    <img src="{{ \Illuminate\Support\Facades\Storage::url($path) }}" alt="" class="aspect-square w-full rounded object-cover">
                    <label class="mt-1 flex min-h-9 cursor-pointer items-center gap-1.5 text-xs text-gray-700"><input type="checkbox" name="ai_web_photos[]" value="{{ $n }}" @checked(in_array($n, $aiWebKept, true)) class="h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" data-ai-keep>{{ __('Use') }}</label>
                    <label class="flex min-h-9 cursor-pointer items-center gap-1.5 text-xs text-gray-700"><input type="radio" name="ai_main" value="web:{{ $n }}" @checked($aiMain === 'web:'.$n) class="h-5 w-5 border-gray-300 text-primary-600 focus:ring-primary-500" data-ai-main>{{ __('Main') }}</label>
                </div>
            @endforeach
        </div>
        @error('ai_photos_allowed')<p class="mt-2 text-sm font-medium text-red-600" data-ai-photos-error>{{ $message }}</p>@enderror
        <label class="mt-2 flex items-start gap-2"><input type="checkbox" name="ai_photos_allowed" value="1" @checked(old('ai_photos_allowed')) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
            <span class="text-xs text-gray-700">{{ __('I am allowed to use these photos (for example, the maker lets its sellers use them).') }}</span></label>
    </fieldset>
@endif
