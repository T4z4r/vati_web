<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;

class SuperAdminSeeder extends Seeder
{
    public const DEFAULT_EMAIL = 'super.admin@krismo.co.tz';

    public const DEFAULT_PASSWORD = 'Admin@Krismo2026!';

    public function run(): void
    {
        if (! Role::where('name', 'super_admin')->where('guard_name', 'web')->exists()) {
            $this->call(RolePermissionSeeder::class);
        }

        $email = env('KRISMO_ADMIN_EMAIL') ?: self::DEFAULT_EMAIL;
        $password = env('KRISMO_ADMIN_PASSWORD') ?: self::DEFAULT_PASSWORD;

        if (app()->environment('production') && (! env('KRISMO_ADMIN_EMAIL') || ! env('KRISMO_ADMIN_PASSWORD'))) {
            throw new RuntimeException('Set KRISMO_ADMIN_EMAIL and KRISMO_ADMIN_PASSWORD before seeding a production super administrator.');
        }

        $admin = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => 'Krismo Super Administrator',
                'branch_id' => null,
                'password' => Hash::make($password),
                'status' => true,
            ]
        );

        $admin->syncRoles('super_admin');

        $this->command?->info("Super administrator ready: {$email}");
    }
}
