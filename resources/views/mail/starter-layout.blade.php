{{-- The HTML a new email layout starts from (see EmailLayout::starterHtml()): the {{ content }} and logo tags stay as
     they are. The header shows the site logo when one is uploaded (the dark mode one in mail clients that ask for it). --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
    body { margin: 0; padding: 0; background-color: #f4f4f5; font-family: Arial, Helvetica, sans-serif; color: #27272a; }
    .wrapper { width: 100%; background-color: #f4f4f5; padding: 32px 0; }
    .container { width: 100%; max-width: 600px; margin: 0 auto; }
    .header { padding: 0 24px 24px; text-align: center; font-size: 20px; font-weight: bold; color: #7c3aed; }
    .content { background-color: #ffffff; border-radius: 8px; padding: 32px 24px; font-size: 16px; line-height: 1.6; }
    .content h1 { margin: 0 0 16px; font-size: 24px; line-height: 1.3; color: #18181b; }
    .content h2 { margin: 24px 0 12px; font-size: 20px; line-height: 1.3; color: #18181b; }
    .content p { margin: 0 0 16px; }
    .content a { color: #7c3aed; }
    .content img { max-width: 100%; height: auto; }
    .content .button { display: inline-block; padding: 12px 24px; border-radius: 6px; background-color: #7c3aed; color: #ffffff; text-decoration: none; font-weight: bold; }
    .content .action { margin: 24px 0; }
    .footer { padding: 24px; text-align: center; font-size: 12px; line-height: 1.5; color: #71717a; }
@if ($hasDarkLogo)
    @media (prefers-color-scheme: dark) {
        .logo { display: none !important; }
        .logo-dark { display: inline-block !important; }
    }
@endif
</style>
</head>
<body>
<table class="wrapper" width="100%" cellpadding="0" cellspacing="0" role="presentation">
    <tr>
        <td align="center">
            <table class="container" width="600" cellpadding="0" cellspacing="0" role="presentation">
                <tr>
                    <td class="header">
@if ($hasLogo)
                        <img class="logo" src="@{{ logo }}" alt="{{ $siteName }}" height="48" style="height: 48px; width: auto; border: 0;">
@if ($hasDarkLogo)
                        <img class="logo-dark" src="@{{ logo_dark }}" alt="{{ $siteName }}" height="48" style="display: none; height: 48px; width: auto; border: 0;">
@endif
@else
                        {{ $siteName }}
@endif
                    </td>
                </tr>
                <tr>
                    <td class="content">
                        @{{ content }}
                    </td>
                </tr>
                <tr>
                    <td class="footer">{{ __('content.layouts.starter_footer') }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
