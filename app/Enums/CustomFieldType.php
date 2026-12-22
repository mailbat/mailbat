<?php

namespace App\Enums;

/**
 * What kind of value a custom subscriber field holds. It decides the input the field is edited with.
 */
enum CustomFieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';

    public function label(): string
    {
        return __('custom_fields.types.'.$this->value);
    }

    /**
     * The validation rules of a value of this type.
     *
     * @return list<string>
     */
    public function valueRules(): array
    {
        return match ($this) {
            self::Text => ['string', 'max:1000'],
            self::Number => ['numeric'],
            self::Date => ['date_format:Y-m-d'],
        };
    }

    /**
     * The type of the HTML input the field is edited with.
     */
    public function inputType(): string
    {
        return match ($this) {
            self::Text => 'text',
            self::Number => 'number',
            self::Date => 'date',
        };
    }
}
