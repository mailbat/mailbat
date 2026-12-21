<?php

namespace App\Enums;

/**
 * The languages of the interface, which each user can choose in their profile settings. The values are the names of
 * the folders under lang/.
 */
enum Locale: string
{
    case Hungarian = 'hu';
    case English = 'en';

    /**
     * The name of the language in the language itself, so it can be recognized whatever language is open.
     */
    public function label(): string
    {
        return match ($this) {
            self::Hungarian => 'Magyar',
            self::English => 'English',
        };
    }

    /**
     * The values of every locale.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
