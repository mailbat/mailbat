{{--
    The header of the built-in mail theme: the site logo uploaded in the system settings (the dark mode one in the mail
    clients that ask for it), or without a logo the name in the slot.
--}}
@props(['url'])
@php
    $logoUrl = \App\Models\Setting::logoUrl(\App\Enums\LogoVariant::Light);
    $darkLogoUrl = \App\Models\Setting::hasLogo(\App\Enums\LogoVariant::Dark) ? \App\Models\Setting::logoUrl(\App\Enums\LogoVariant::Dark) : null;
    $siteName = (string) \App\Models\Setting::getValue(\App\Enums\SettingField::SiteName->value, \App\Enums\SettingField::SiteName->default());
@endphp
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if ($logoUrl)
@if ($darkLogoUrl)
<style>
@media (prefers-color-scheme: dark) {
    .site-logo-light { display: none !important; }
    .site-logo-dark { display: inline-block !important; }
}
</style>
@endif
<img src="{{ $logoUrl }}" class="site-logo-light" alt="{{ $siteName }}" height="48" style="height: 48px; width: auto; max-width: 100%; border: 0;">
@if ($darkLogoUrl)
<img src="{{ $darkLogoUrl }}" class="site-logo-dark" alt="{{ $siteName }}" height="48" style="display: none; height: 48px; width: auto; max-width: 100%; border: 0;">
@endif
@else
{!! $slot !!}
@endif
</a>
</td>
</tr>
