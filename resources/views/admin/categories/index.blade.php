@extends('layouts.admin')

@section('title', 'Categories')

@section('content')
@php $field = 'block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500'; @endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Categories'])

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-600">Each department can have sub-categories, one level deep: Food &amp; Groceries → Oils &amp; vinegar. Shops pick either on the product form, the shop lists a department's sub-categories at the top of its page, and the listing helper picks the closest one. A sub-category that is switched off stays out of the product form and the shop; deleting one moves its products up to the department.</p>

        @foreach($departments as $department)
            <section id="dept-{{ $department->id }}" class="rounded-lg bg-white shadow" data-department="{{ $department->slug }}">
                <details class="group">
                    <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 sm:px-6">
                        <div class="min-w-0">
                            <h2 class="font-semibold text-gray-900">{{ $department->getTranslation('name', 'en', false) }}
                                @if($department->getTranslation('name', 'dv', false))<span class="ms-1 text-sm font-normal text-gray-600" lang="dv" dir="rtl">{{ $department->getTranslation('name', 'dv', false) }}</span>@endif
                                @if($department->status !== 'active')<span class="ms-2 rounded-full bg-gray-200 px-2 py-0.5 text-xs font-semibold text-gray-700">Off</span>@endif
                            </h2>
                            <p class="text-xs text-gray-500">{{ $department->children->count() }} {{ Str::plural('sub-category', $department->children->count()) }} · {{ $department->products_count + $department->children->sum('products_count') }} {{ Str::plural('product', $department->products_count + $department->children->sum('products_count')) }}@if($department->children->isNotEmpty()) ({{ $department->products_count }} on the department itself)@endif</p>
                        </div>
                        <x-icon name="chevron-down" class="h-5 w-5 shrink-0 text-gray-400 transition group-open:rotate-180" />
                    </summary>

                    <div class="border-t border-gray-100 px-4 py-4 sm:px-6 space-y-4">
                        {{-- The department's own name --}}
                        <details class="rounded-lg border border-gray-200">
                            <summary class="min-h-11 cursor-pointer list-none px-3 py-2 text-sm font-medium text-gray-700">Rename the department</summary>
                            <form method="POST" action="{{ route('admin.categories.update', $department) }}" class="grid grid-cols-1 gap-3 border-t border-gray-100 p-3 sm:grid-cols-2">
                                @csrf @method('PUT')
                                <input type="hidden" name="active" value="{{ $department->status === 'active' ? 1 : 0 }}">
                                <label class="block text-sm text-gray-700">Name (English)<input name="name_en" required maxlength="80" value="{{ $department->getTranslation('name', 'en', false) }}" class="{{ $field }} mt-1"></label>
                                <label class="block text-sm text-gray-700">Name (Dhivehi)<input name="name_dv" maxlength="80" dir="rtl" lang="dv" value="{{ $department->getTranslation('name', 'dv', false) }}" class="{{ $field }} mt-1"></label>
                                <label class="block text-sm text-gray-700">Description (English)<input name="description_en" maxlength="300" value="{{ $department->getTranslation('description', 'en', false) }}" class="{{ $field }} mt-1"></label>
                                <label class="block text-sm text-gray-700">Description (Dhivehi)<input name="description_dv" maxlength="300" dir="rtl" lang="dv" value="{{ $department->getTranslation('description', 'dv', false) }}" class="{{ $field }} mt-1"></label>
                                <div class="sm:col-span-2"><button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Save</button></div>
                            </form>
                        </details>

                        {{-- Its sub-categories --}}
                        @if($department->children->isNotEmpty())
                            <ul class="divide-y divide-gray-100 rounded-lg border border-gray-200" data-subcategories>
                                @foreach($department->children as $sub)
                                    <li class="{{ $sub->status === 'active' ? '' : 'bg-gray-50' }}" data-subcategory="{{ $sub->slug }}">
                                        <details>
                                            <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-3 py-2">
                                                <span class="min-w-0 text-sm">
                                                    <span class="font-medium text-gray-900">{{ $sub->getTranslation('name', 'en', false) }}</span>
                                                    @if($sub->getTranslation('name', 'dv', false))<span class="ms-1 text-gray-600" lang="dv" dir="rtl">{{ $sub->getTranslation('name', 'dv', false) }}</span>@endif
                                                    @if($sub->status !== 'active')<span class="ms-2 rounded-full bg-gray-200 px-2 py-0.5 text-xs font-semibold text-gray-700">Off</span>@endif
                                                    <span class="block text-xs text-gray-500">{{ $sub->products_count }} {{ Str::plural('product', $sub->products_count) }} · /categories/{{ $sub->slug }}</span>
                                                </span>
                                                <span class="shrink-0 text-xs font-medium text-primary-700">Edit</span>
                                            </summary>
                                            <div class="border-t border-gray-100 p-3">
                                                <form method="POST" action="{{ route('admin.categories.update', $sub) }}" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                    @csrf @method('PUT')
                                                    <label class="block text-sm text-gray-700">Name (English)<input name="name_en" required maxlength="80" value="{{ $sub->getTranslation('name', 'en', false) }}" class="{{ $field }} mt-1"></label>
                                                    <label class="block text-sm text-gray-700">Name (Dhivehi)<input name="name_dv" maxlength="80" dir="rtl" lang="dv" value="{{ $sub->getTranslation('name', 'dv', false) }}" class="{{ $field }} mt-1"></label>
                                                    <label class="block text-sm text-gray-700">Description (English)<input name="description_en" maxlength="300" value="{{ $sub->getTranslation('description', 'en', false) }}" class="{{ $field }} mt-1"></label>
                                                    <label class="block text-sm text-gray-700">Description (Dhivehi)<input name="description_dv" maxlength="300" dir="rtl" lang="dv" value="{{ $sub->getTranslation('description', 'dv', false) }}" class="{{ $field }} mt-1"></label>
                                                    <label class="flex items-center gap-2 text-sm text-gray-700 sm:col-span-2">
                                                        <input type="hidden" name="active" value="0">
                                                        <input type="checkbox" name="active" value="1" @checked($sub->status === 'active') class="h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500">
                                                        On: shops can pick it and shoppers see it
                                                    </label>
                                                    <div class="sm:col-span-2"><button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Save</button></div>
                                                </form>
                                                <form method="POST" action="{{ route('admin.categories.destroy', $sub) }}" class="mt-3 border-t border-gray-100 pt-3" onsubmit="return confirm('Delete this sub-category? Its products move to {{ addslashes($department->getTranslation('name', 'en', false)) }}.')">
                                                    @csrf @method('DELETE')
                                                    <button class="min-h-11 rounded-lg border border-red-200 bg-white px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">Delete @if($sub->products_count)(moves {{ $sub->products_count }} {{ Str::plural('product', $sub->products_count) }} to the department)@endif</button>
                                                </form>
                                            </div>
                                        </details>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="text-sm text-gray-500">No sub-categories yet. Products sit on the department itself.</p>
                        @endif

                        {{-- Add one --}}
                        <form method="POST" action="{{ route('admin.categories.store') }}" class="rounded-lg border border-dashed border-gray-300 p-3" data-add-subcategory>
                            @csrf
                            <input type="hidden" name="parent_id" value="{{ $department->id }}">
                            <p class="text-sm font-medium text-gray-800">Add a sub-category</p>
                            <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-[1fr_1fr_auto]">
                                <label class="block text-sm text-gray-700"><span class="sr-only">Name (English)</span><input name="name_en" required maxlength="80" placeholder="Name (English)" class="{{ $field }}" value="{{ (int) old('parent_id') === $department->id ? old('name_en') : '' }}"></label>
                                <label class="block text-sm text-gray-700"><span class="sr-only">Name (Dhivehi)</span><input name="name_dv" maxlength="80" dir="rtl" lang="dv" placeholder="ދިވެހި ނަން" class="{{ $field }}" value="{{ (int) old('parent_id') === $department->id ? old('name_dv') : '' }}"></label>
                                <button class="min-h-11 rounded-lg bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-900">Add</button>
                            </div>
                            @if((int) old('parent_id') === $department->id)@error('name_en')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror @endif
                        </form>
                    </div>
                </details>
            </section>
        @endforeach
    </div>
</div>
@endsection
