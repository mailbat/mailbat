<?php

namespace App\Mail;

use App\Enums\SettingField;
use App\Models\Setting;

/**
 * The sender's company name, postal address and other company details from the footer settings, shown at the end of
 * every campaign email (CAN-SPAM and GDPR expect a postal address in commercial email).
 */
final class SenderDetails
{
    /**
     * The footer lines in order (name, address, other details), without the empty ones. The address may span several
     * lines of its own.
     *
     * @return list<string>
     */
    public static function lines(): array
    {
        $lines = [];

        foreach ([SettingField::FooterCompanyName, SettingField::FooterAddress, SettingField::FooterDetails] as $field) {
            $value = trim((string) Setting::getValue($field->value));

            foreach (preg_split('/\R/', $value) ?: [] as $line) {
                if (trim($line) !== '') {
                    $lines[] = trim($line);
                }
            }
        }

        return $lines;
    }
}
