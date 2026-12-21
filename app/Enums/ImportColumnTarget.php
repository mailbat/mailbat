<?php

namespace App\Enums;

/**
 * Where the values of a column of an imported file go.
 */
enum ImportColumnTarget: string
{
    case Ignore = 'ignore';

    case Email = 'email';

    case FirstName = 'first_name';

    case LastName = 'last_name';

    /**
     * A custom attribute of the subscriber, named after the column's header.
     */
    case Attribute = 'attribute';

    public function label(): string
    {
        return __('subscriber_imports.targets.'.$this->value);
    }

    /**
     * Whether at most one column may go to the target.
     */
    public function isUnique(): bool
    {
        return in_array($this, [self::Email, self::FirstName, self::LastName], true);
    }

    /**
     * The target a column is likely meant for, judged by its header; columns not recognised are ignored.
     */
    public static function guessFor(string $header): self
    {
        $normalizedHeader = str_replace(['_', '-', '.'], ' ', mb_strtolower(trim($header)));
        $normalizedHeader = (string) preg_replace('/\s+/', ' ', $normalizedHeader);

        return match ($normalizedHeader) {
            'email', 'e mail', 'mail', 'email address', 'e mail address', 'email cím', 'e mail cím', 'emailcím', 'e mailcím' => self::Email,
            'first name', 'firstname', 'given name', 'keresztnév', 'utónév' => self::FirstName,
            'last name', 'lastname', 'surname', 'family name', 'vezetéknév', 'családnév' => self::LastName,
            default => self::Ignore,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_combine(
            array_column(self::cases(), 'value'),
            array_map(fn (self $target): string => $target->label(), self::cases()),
        );
    }
}
