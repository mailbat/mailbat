<?php

namespace App\Livewire;

/**
 * Shows a notification to the user of the Livewire component that is being handled, with the <x-toast> component in the
 * layout. It survives a "navigate" redirect made right after it.
 */
final class Toast
{
    /**
     * How long a notification stays, in milliseconds, unless told otherwise.
     */
    public const int DEFAULT_DURATION = 5000;

    public static function success(string $text, ?string $heading = null, int $duration = self::DEFAULT_DURATION): void
    {
        self::show('success', $text, $heading, $duration);
    }

    public static function danger(string $text, ?string $heading = null, int $duration = self::DEFAULT_DURATION): void
    {
        self::show('danger', $text, $heading, $duration);
    }

    public static function warning(string $text, ?string $heading = null, int $duration = self::DEFAULT_DURATION): void
    {
        self::show('warning', $text, $heading, $duration);
    }

    public static function info(string $text, ?string $heading = null, int $duration = self::DEFAULT_DURATION): void
    {
        self::show('info', $text, $heading, $duration);
    }

    /**
     * @param  string  $variant  "success", "danger", "warning" or "info"
     * @param  int  $duration  0 keeps the notification until it is closed
     */
    public static function show(string $variant, string $text, ?string $heading = null, int $duration = self::DEFAULT_DURATION): void
    {
        app('livewire')->current()->dispatch('toast', variant: $variant, text: $text, heading: $heading, duration: $duration);
    }
}
