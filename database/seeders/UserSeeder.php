<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        User::create([
            'tenant_id' => 1,
            'name' => 'Admin Vendor A',
            'email' => 'adminA@example.com',
            'password' => Hash::make('password'),
            'role' => 'Admin',
        ]);

        User::create([
            'tenant_id' => 1,
            'name' => 'Staff Vendor A',
            'email' => 'staffA@example.com',
            'password' => Hash::make('password'),
            'role' => 'Staff',
        ]);

        User::create([
            'tenant_id' => 2,
            'name' => 'Admin Vendor B',
            'email' => 'adminB@example.com',
            'password' => Hash::make('password'),
            'role' => 'Admin',
        ]);

        User::create([
            'tenant_id' => 2,
            'name' => 'Staff Vendor B',
            'email' => 'staffB@example.com',
            'password' => Hash::make('password'),
            'role' => 'Staff',
        ]);
    }
}