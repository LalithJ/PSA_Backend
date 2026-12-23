<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            SubscriptionPlanSeeder::class,
            TopupPackageSeeder::class,
        ]);

        // Sample people are demo data: local/testing only, never production.
        if (app()->environment(['local', 'testing'])) {
            $this->call(PeopleSeeder::class);
        }
    }
}
