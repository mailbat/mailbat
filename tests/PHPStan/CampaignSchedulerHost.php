<?php

namespace Tests\PHPStan;

use App\Concerns\SchedulesCampaigns;
use Livewire\Component;

/**
 * Only for static analysis, see EmailContentEditorHost.
 */
final class CampaignSchedulerHost extends Component
{
    use SchedulesCampaigns;
}
