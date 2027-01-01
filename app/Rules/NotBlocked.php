<?php

namespace App\Rules;

use App\Models\BlockedAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The address is not on the blocklist (see BlockedAddress).
 */
class NotBlocked implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && BlockedAddress::isBlocked($value)) {
            $fail('blocklist.validation')->translate();
        }
    }
}
