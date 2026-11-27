<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::factory()->admin()->create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
        ]);

        User::factory()->customer()->create([
            'name' => 'Customer One',
            'email' => 'customer@example.com',
        ]);

        User::factory()->customer()->count(3)->create();

        $this->call([ProductSeeder::class, OrderSeeder::class]);
    }
}
