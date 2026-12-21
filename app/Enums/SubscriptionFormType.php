<?php

namespace App\Enums;

/**
 * Where a subscription form is shown.
 */
enum SubscriptionFormType: string
{
    /**
     * A page of its own in the application, shared by its link.
     */
    case Hosted = 'hosted';

    /**
     * An HTML form pasted into another website; it posts to the application, which then sends the visitor back
     * to the redirect address (or to a thank-you page).
     */
    case Embedded = 'embedded';

    public function label(): string
    {
        return __('subscription_forms.types.'.$this->value.'.label');
    }

    public function description(): string
    {
        return __('subscription_forms.types.'.$this->value.'.description');
    }

    /**
     * The badge color the type is shown with.
     */
    public function color(): string
    {
        return match ($this) {
            self::Hosted => 'accent',
            self::Embedded => 'neutral',
        };
    }
}
