<?php

namespace App\Enums;

/**
 * The outcome of checking one DNS record of the sender domain (see CheckSenderDomain).
 */
enum DnsCheckStatus: string
{
    /**
     * The record is there and looks right.
     */
    case Ok = 'ok';

    /**
     * The record is there but something is wrong with it, or it could not be found for sure.
     */
    case Warning = 'warning';

    /**
     * There is no such record.
     */
    case Missing = 'missing';

    public function label(): string
    {
        return __('sender_domain.statuses.'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Ok => 'green',
            self::Warning => 'amber',
            self::Missing => 'red',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Ok => 'check-circle',
            self::Warning => 'exclamation-triangle',
            self::Missing => 'x-circle',
        };
    }
}
