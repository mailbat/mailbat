<?php

namespace Tests\PHPStan;

use App\Concerns\EditsEmailContent;
use App\Models\CampaignEmail;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Only for static analysis. The traits of the Livewire pages are used by single-file components written in Blade,
 * which PHPStan does not read, so it would take them for unused and leave them unchecked. These classes use them the
 * way the pages do, so PHPStan analyses the traits; they are never run.
 */
final class EmailContentEditorHost extends Component
{
    use EditsEmailContent, WithFileUploads;

    #[Computed]
    public function isEditable(): bool
    {
        return true;
    }

    protected function draftEmail(): CampaignEmail
    {
        return new CampaignEmail;
    }
}
