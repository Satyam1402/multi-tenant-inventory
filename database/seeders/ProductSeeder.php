<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        Product::insert([

            [
                'tenant_id' => 1,
                'name' => 'Laptop',
                'sku' => 'LAP-001',
                'description' => 'Dell Laptop',
                'price' => 55000,
                'stock' => 20,
                'status' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],

            [
                'tenant_id' => 1,
                'name' => 'Mouse',
                'sku' => 'MOU-001',
                'description' => 'Wireless Mouse',
                'price' => 800,
                'stock' => 100,
                'status' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],

            [
                'tenant_id' => 2,
                'name' => 'Samsung TV',
                'sku' => 'TV-001',
                'description' => '55 Inch Smart TV',
                'price' => 45000,
                'stock' => 15,
                'status' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],

        ]);
    }
}