<?php

namespace Tests\PHPStan;

use App\Concerns\ProfileValidationRules;
use Livewire\Component;

/**
 * Only for static analysis, see EmailContentEditorHost.
 */
final class ProfileSettingsHost extends Component
{
    use ProfileValidationRules;
}
