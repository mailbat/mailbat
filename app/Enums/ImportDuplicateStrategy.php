<?php

namespace App\Enums;

/**
 * What an import does with an address that is already a subscriber. Either way the subscriber is put on the chosen
 * lists, and its status is never changed (an unsubscribed address stays unsubscribed).
 */
enum ImportDuplicateStrategy: string
{
    /**
     * The stored data stays as it is.
     */
    case Skip = 'skip';

    /**
     * The names and attributes filled in the file overwrite the stored ones; empty cells keep the stored values.
     */
    case Update = 'update';

    public function label(): string
    {
        return __('subscriber_imports.duplicates.'.$this->value.'.label');
    }

    public function description(): string
    {
        return __('subscriber_imports.duplicates.'.$this->value.'.description');
    }
}
