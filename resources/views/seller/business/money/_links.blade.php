{{-- Business tools → Money: its pages --}}
<div class="flex flex-wrap gap-2 text-sm" data-money-links>
    @foreach(['seller.business.dashboard' => __('Dashboard'), 'seller.business.money.accounts' => __('Cash and bank'), 'seller.business.expenses.index' => __('Expenses')] as $route => $label)
        <a href="{{ route($route) }}" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold {{ request()->routeIs($route) ? 'bg-gray-900 text-white' : 'border border-gray-300 bg-white text-gray-700' }}">{{ $label }}</a>
    @endforeach
    @foreach(['profit' => __('Profit'), 'position' => __('Own and owe'), 'money' => __('Money in and out'), 'everything' => __('For the accountant')] as $report => $label)
        <a href="{{ route('seller.business.reports.show', $report) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-3 font-semibold text-gray-700">{{ $label }}</a>
    @endforeach
    @if(\App\Business\Services\DocService::gstBasis() > 0)
        <a href="{{ route('seller.business.reports.show', 'gst') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-3 font-semibold text-gray-700">{{ __('GST') }}</a>
    @endif
</div>
