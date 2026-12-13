<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Permissions and roles, then the super admin from ADMIN_EMAIL / ADMIN_PASSWORD. Safe to run again.
     */
    public function run(): void
    {
        $this->call([PermissionSeeder::class, UserSeeder::class]);
    }
}
