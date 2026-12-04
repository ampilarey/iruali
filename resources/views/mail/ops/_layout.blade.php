{{-- The team emails (errors, refunds, complaints, SMS limit, locked staff, backups): the same look as the customer
     emails (resources/views/vendor/mail/html), with inline styles because these are plain view emails and are not
     run through the CSS inliner. Each template fills @section('content'); headings and tables keep their own styles. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>@yield('title', config('app.name'))</title>
</head>
<body style="margin:0; padding:0; background-color:#F5F8F7; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color:#1f2937; line-height:1.5; -webkit-text-size-adjust:none;">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color:#F5F8F7;">
<tr><td align="center" style="padding:28px 12px 0;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width:570px; background-color:#ffffff; border:1px solid #DCE6E3; border-radius:12px;">
        <tr><td align="center" style="background-color:#0F2A3A; background-image:linear-gradient(150deg, #0F2A3A 0%, #134152 100%); border-radius:11px 11px 0 0; padding:24px 24px 20px;">
            <a href="{{ config('app.url') }}" style="display:inline-block; text-decoration:none;">
                <img src="{{ asset('images/brand/iruali-logo-email-reversed.png') }}" width="141" height="36" alt="iruali" style="display:block; border:0; width:141px; height:36px; max-width:100%; color:#FFFFFF; font-size:26px; font-weight:800;">
            </a>
            <p style="margin:8px 0 0; font-size:12px; line-height:16px; letter-spacing:1.5px; text-transform:uppercase; color:rgba(255,255,255,0.75);">Team email</p>
        </td></tr>
        <tr><td style="padding:28px 24px; font-size:15px; overflow-wrap:break-word;">
            @yield('content')
        </td></tr>
    </table>
</td></tr>
<tr><td align="center" style="padding:20px 12px 32px; color:#6B7F88; font-size:12px;">
    <strong>iruali</strong> · team email, sent to {{ config('app.name') }} staff<br>
    <a href="{{ config('app.url') }}/admin" style="color:#0B7A70;">{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'iruali.mv' }}/admin</a>
</td></tr>
</table>
</body>
</html>
