<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Illuminate\Database\Seeder;

class TenantSeeder extends Seeder
{
    public function run(): void
    {
        Tenant::create([
            'name' => 'Vendor A',
            'slug' => 'vendor-a',
            'status' => true,
        ]);

        Tenant::create([
            'name' => 'Vendor B',
            'slug' => 'vendor-b',
            'status' => true,
        ]);
    }
}