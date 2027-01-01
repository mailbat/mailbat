<?php

namespace App\Enums;

/**
 * Why a subscriber unsubscribed, as they answered the question after unsubscribing (see Unsubscription).
 */
enum UnsubscribeReason: string
{
    case TooMany = 'too_many';
    case NotRelevant = 'not_relevant';
    case NoLongerInterested = 'no_longer_interested';
    case NeverSignedUp = 'never_signed_up';
    case Other = 'other';

    public function label(): string
    {
        return __('subscriptions.unsubscribe.reasons.'.$this->value);
    }
}
