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
<tr><td align="center" style="padding:28px 12px 20px;">
    <a href="{{ config('app.url') }}" style="display:inline-block; text-decoration:none;">
        <img src="{{ asset('images/brand/iruali-logo-email.png') }}" width="157" height="40" alt="iruali" style="display:block; border:0; width:157px; height:40px; max-width:100%; color:#0F2A3A; font-size:28px; font-weight:800;">
    </a>
</td></tr>
<tr><td align="center" style="padding:0 12px;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width:570px; background-color:#ffffff; border:1px solid #DCE6E3; border-top:4px solid #0B7A70; border-radius:12px;">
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
