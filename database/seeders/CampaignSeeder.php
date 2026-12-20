<?php

namespace Database\Seeders;

use App\Enums\DelayUnit;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use Illuminate\Database\Seeder;

class CampaignSeeder extends Seeder
{
    /**
     * Create a demo welcome sequence for the active lists.
     */
    public function run(): void
    {
        $campaign = Campaign::factory()->create(['name' => 'Üdvözlő sorozat']);

        $campaign->mailingLists()->attach(MailingList::query()->where('is_archived', false)->pluck('id'));

        $emails = [
            ['Üdvözlünk a hírlevelünkön!', 0, DelayUnit::Minutes],
            ['Így hozhatod ki a legtöbbet a szolgáltatásból', 2, DelayUnit::Days],
            ['Mit mondanak rólunk az ügyfeleink?', 3, DelayUnit::Days],
            ['Utolsó esély: kedvezmény 24 óráig', 12, DelayUnit::Hours],
        ];

        foreach ($emails as [$subject, $delayValue, $delayUnit]) {
            CampaignEmail::factory()->for($campaign)->after($delayValue, $delayUnit)->create(['subject' => $subject]);
        }
    }
}
