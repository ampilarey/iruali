@props(['url'])
{{-- The band at the top of the card: the white logo on iruali's navy (Bake & Grill's emails have the same idea).
     A PNG, since mail apps block SVG; where pictures are off, the alt text shows the name in white. --}}
<tr>
<td class="header" align="center" style="background-color: #0F2A3A; background-image: linear-gradient(150deg, #0F2A3A 0%, #134152 100%); border-radius: 11px 11px 0 0; padding: 26px 24px 22px; text-align: center;">
<a href="{{ $url }}" style="display: inline-block; text-decoration: none;">
<img src="{{ asset('images/brand/iruali-logo-email-reversed.png') }}" width="141" height="36" alt="iruali" style="display: block; border: 0; width: 141px; height: 36px; max-width: 100%; color: #FFFFFF; font-size: 26px; font-weight: 800; letter-spacing: -0.5px;">
</a>
</td>
</tr>
