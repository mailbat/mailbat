<?php

namespace App\Enums;

/**
 * The unit of the wait before an email of a campaign is sent.
 */
enum DelayUnit: string
{
    case Minutes = 'minutes';
    case Hours = 'hours';
    case Days = 'days';

    /**
     * The length of one unit in minutes.
     */
    public function minutes(): int
    {
        return match ($this) {
            self::Minutes => 1,
            self::Hours => 60,
            self::Days => 1440,
        };
    }

    /**
     * The translated name of the unit, e.g. "nap".
     */
    public function label(): string
    {
        return __('campaigns.delay_units.'.$this->value);
    }

    /**
     * The given amount of the unit in words, e.g. "3 nap".
     */
    public function describe(int $amount): string
    {
        return $amount.' '.$this->label();
    }

    /**
     * A number of minutes in words, from the largest unit down, e.g. "1 nap 2 óra 30 perc".
     */
    public static function describeMinutes(int $minutes): string
    {
        $parts = [];

        foreach ([self::Days, self::Hours, self::Minutes] as $unit) {
            $amount = intdiv($minutes, $unit->minutes());

            if ($amount > 0) {
                $parts[] = $unit->describe($amount);
                $minutes -= $amount * $unit->minutes();
            }
        }

        return $parts === [] ? self::Minutes->describe(0) : implode(' ', $parts);
    }

    /**
     * Every unit with its translated name, for select options.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_combine(
            array_column(self::cases(), 'value'),
            array_map(fn (self $unit): string => $unit->label(), self::cases()),
        );
    }
}
