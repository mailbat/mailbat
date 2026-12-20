<?php

namespace Database\Seeders;

use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class MailingListSeeder extends Seeder
{
    /**
     * Demo data must not send double opt-in mails to the fake subscribers.
     */
    use WithoutModelEvents;

    /**
     * Create demo lists and put the existing subscribers on them.
     */
    public function run(): void
    {
        $newsletter = MailingList::factory()->doubleOptIn()->create([
            'name' => 'Hírlevél',
            'description' => 'Havi hírlevél az újdonságokról.',
        ]);

        $customers = MailingList::factory()->create([
            'name' => 'Ügyfelek',
            'description' => 'A meglévő ügyfelek listája.',
        ]);

        MailingList::factory()->archived()->create([
            'name' => 'Karácsonyi akció 2025',
            'description' => 'A tavalyi karácsonyi kampány listája.',
        ]);

        $subscriberIds = Subscriber::query()->pluck('id');

        $newsletter->subscribers()->attach($subscriberIds);
        $customers->subscribers()->attach($subscriberIds->shuffle()->take(intdiv($subscriberIds->count(), 2)));
    }
}
