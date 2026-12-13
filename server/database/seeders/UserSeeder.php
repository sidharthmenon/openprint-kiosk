<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class UserSeeder extends Seeder
{
    /**
     * Create or update the super admin from ADMIN_EMAIL / ADMIN_PASSWORD.
     *
     * @return void
     */
    public function run()
    {
        $email = env('ADMIN_EMAIL') ?: $this->command->ask('Super admin email');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->command->error('Set ADMIN_EMAIL to a valid email.');

            return;
        }

        $password = env('ADMIN_PASSWORD') ?: Str::password(16);

        $super = Role::firstOrCreate(
            ['name' => 'super']
        );

        $user = User::firstOrNew(['email' => $email]);
        $user->name ??= 'Super Admin';
        $user->password = $password;
        $user->save();

        $user->assignRole($super);

        if (! env('ADMIN_PASSWORD')) {
            $this->command->warn("Generated password for {$email}: {$password}");
        }
    }
}
