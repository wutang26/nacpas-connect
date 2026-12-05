<?php

namespace Database\Seeders;

use App\Models\SaasPlan;
use Illuminate\Database\Seeder;

class CustomSaasPlanSeeder extends Seeder
{
    public function run(): void
    {
        SaasPlan::updateOrCreate(
            ['code' => 'custom'],
            [
                'name' => 'Custom Plan',
                'description' => 'A tailored solution designed around your business requirements.',
                'price_monthly' => 0,
                'price_annual' => 0,
                'currency' => 'TZS',
                'max_sites' => 999999,
                'max_users' => 999999,
                'max_devices' => 999999,
                'features' => [
                    'Custom subscription pricing',
                    'Flexible site and device limits',
                    'Tailored platform configuration',
                    'Dedicated onboarding and support',
                    'Business-specific requirements',
                ],
                'is_active' => true,
            ]
        );

        $this->command->info('Custom SaaS plan created successfully.');
    }
}
