@extends('mail.ops._layout')

@section('title', 'Listing helper: monthly limit reached')

@section('content')
<h2 style="margin:0 0 12px; font-size:20px; color:#b45309;">Listing helper: monthly limit reached</h2>
<p>The listing helper is estimated to have cost USD {{ number_format($spent, 2) }} this month, the limit of USD {{ number_format($limit, 2) }} set in Admin → Listing helper.</p>
<p>Other shops cannot start new listings with it until the 1st of next month. iruali's own shop can still use it.</p>
<p>The figure is an estimate from the tokens used, not Anthropic's or Google's bill.</p>
<p><a href="{{ route('admin.listing-helper') }}">Raise or remove the limit in Admin → Listing helper</a></p>
@endsection
