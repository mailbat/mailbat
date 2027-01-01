<?php

namespace App\Enums;

/**
 * Where a subscriber's consent to a list came from, kept on the membership as the record of consent.
 */
enum ConsentSource: string
{
    /**
     * The subscriber signed up on a subscription form.
     */
    case Form = 'form';

    /**
     * The subscriber was in an imported file.
     */
    case Import = 'import';

    /**
     * A user of the application put the subscriber on the list.
     */
    case Admin = 'admin';

    /**
     * An external system put the subscriber on the list through the API.
     */
    case Api = 'api';

    /**
     * The subscriber chose the list again on their own preferences page, reached from their mailbox.
     */
    case Preferences = 'preferences';

    public function label(): string
    {
        return __('consent.sources.'.$this->value);
    }

    /**
     * The values of the membership's consent columns, to attach the subscriber to a list with.
     *
     * @param  string|null  $sourceName  the form, file or user the consent came through
     * @param  string|null  $ipAddress  the address the consent was given from: the visitor's, or of the user who recorded it
     * @return array{source: string, source_name: string|null, ip_address: string|null}
     */
    public function membership(?string $sourceName = null, ?string $ipAddress = null): array
    {
        return [
            'source' => $this->value,
            'source_name' => is_null($sourceName) ? null : mb_substr($sourceName, 0, 255),
            'ip_address' => $ipAddress,
        ];
    }
}
