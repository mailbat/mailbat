<?php

namespace App\Enums;

/**
 * The two logos of the site, uploaded in the system settings: one for light backgrounds and one for dark mode. The
 * emails use them through the {{ logo }} and {{ logo_dark }} merge tags.
 */
enum LogoVariant: string
{
    case Light = 'light';
    case Dark = 'dark';

    /**
     * The name of the setting the path of the file is stored under.
     */
    public function settingName(): string
    {
        return match ($this) {
            self::Light => 'site.logo',
            self::Dark => 'site.logo_dark',
        };
    }

    /**
     * The key of the merge tag that gives the address of the logo, e.g. "logo" for {{ logo }}.
     */
    public function mergeTagKey(): string
    {
        return match ($this) {
            self::Light => 'logo',
            self::Dark => 'logo_dark',
        };
    }

    public function label(): string
    {
        return __('system_settings.logo.variants.'.$this->value.'.label');
    }

    public function description(): string
    {
        return __('system_settings.logo.variants.'.$this->value.'.description');
    }
}
