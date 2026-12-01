@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block; text-decoration: none;">
{{-- A PNG of the logo (mail apps block SVG). Where pictures are switched off, the alt text shows as the wordmark. --}}
<img src="{{ asset('images/brand/iruali-logo-email.png') }}" width="157" height="40" alt="iruali" style="display: block; border: 0; width: 157px; height: 40px; max-width: 100%; color: #0F2A3A; font-size: 28px; font-weight: 800; letter-spacing: -0.5px;">
</a>
</td>
</tr>
