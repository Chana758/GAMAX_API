<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolePermissionSeeder::class,  
            AdminUserSeeder::class,
            BannerSeeder::class,     // demo home page slides (skipped when banners exist)
        ]);
    }
}