<?php

namespace Database\Seeders;

use App\Models\Subscriber;
use Illuminate\Database\Seeder;

class SubscriberSeeder extends Seeder
{
    /**
     * Create demo subscribers in every status.
     */
    public function run(): void
    {
        Subscriber::factory()->count(40)->create();
        Subscriber::factory()->count(10)->withoutDetails()->create();
        Subscriber::factory()->count(5)->unconfirmed()->create();
        Subscriber::factory()->count(5)->unsubscribed()->create();
        Subscriber::factory()->count(3)->bounced()->create();
    }
}
