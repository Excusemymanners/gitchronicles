{{--
    "Your repository is ready": the HTML side of the published mail (the text side stays mail.plain).
    Same palette as the app's light theme (resources/css/app.css): canvas #f6f8fa, card #ffffff with a #d1d9e0
    border, ink #1f2328, muted #59636e, accent #0969da; the button is GitHub's primary green.
    E-mail clients ignore <style> and SVG, so everything is inline and the logo is the PNG tile.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ __('requests.mail.ready.heading') }}</title>
</head>
<body style="margin:0;padding:0;background:#f6f8fa;">
<div style="display:none;max-height:0;overflow:hidden;">{{ __('requests.mail.ready.preheader', ['repository' => $repository]) }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f6f8fa;">
<tr><td align="center" style="padding:32px 16px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','Noto Sans',Helvetica,Arial,sans-serif;color:#1f2328;">
        <tr><td style="padding:0 0 20px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
                <td style="vertical-align:middle;"><img src="{{ $logo }}" width="32" height="32" alt="" style="display:block;border:0;border-radius:8px;"></td>
                <td style="vertical-align:middle;padding-left:10px;font-size:17px;font-weight:600;letter-spacing:-0.2px;color:#1f2328;">GitChronicle</td>
            </tr></table>
        </td></tr>
        <tr><td style="background:#ffffff;border:1px solid #d1d9e0;border-radius:6px;padding:32px;">
            <p style="margin:0 0 8px 0;font-size:12px;font-weight:600;letter-spacing:0.4px;text-transform:uppercase;color:#1a7f37;">&#10003;&nbsp;{{ __('requests.mail.ready.badge') }}</p>
            <h1 style="margin:0 0 16px 0;font-size:24px;line-height:1.25;font-weight:600;color:#1f2328;">{{ __('requests.mail.ready.heading') }}</h1>
            <p style="margin:0 0 20px 0;font-size:15px;line-height:1.6;color:#1f2328;">{{ __('requests.mail.ready.intro') }}</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px 0;">
                <tr><td style="background:#f6f8fa;border:1px solid #d1d9e0;border-radius:6px;padding:12px 16px;font-family:ui-monospace,SFMono-Regular,'SF Mono',Menlo,Consolas,monospace;font-size:14px;color:#0969da;font-weight:600;">{{ $repository }}</td></tr>
            </table>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px 0;"><tr>
                <td style="background:#1f883d;border:1px solid #1a7f37;border-radius:6px;">
                    <a href="{{ $url }}" style="display:inline-block;padding:10px 20px;font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;">{{ __('requests.mail.ready.button') }}&nbsp;&rarr;</a>
                </td>
            </tr></table>
            <p style="margin:0;font-size:13px;line-height:1.6;color:#59636e;">{{ __('requests.mail.ready.fallback') }}<br><a href="{{ $url }}" style="color:#0969da;text-decoration:none;word-break:break-all;">{{ $url }}</a></p>
        </td></tr>
        <tr><td style="padding:20px 8px 0 8px;font-size:12px;line-height:1.6;color:#59636e;text-align:center;">{{ __('requests.mail.ready.footer') }}</td></tr>
    </table>
</td></tr>
</table>
</body>
</html>
