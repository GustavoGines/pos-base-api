<?php

namespace Database\Seeders;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $hasPinLookup = SchemaSafeSoftDeletes::usersHasPinLookup();

        // Usuario Administrador por defecto
        // PIN: 1234  |  Password: admin1234
        // ⚠️ El cliente DEBE cambiar el PIN desde Ajustes > Usuarios al primer inicio.
        $this->seedDefaultAdmin(
            email: 'admin@pos.com',
            name: 'Administrador',
            plainPin: '1234',
            plainPassword: 'admin1234',
            hasPinLookup: $hasPinLookup
        );

        // Administrador Móvil para App (solicitado por cliente)
        // PIN: 5678 | Password: adminmovil5678
        $this->seedDefaultAdmin(
            email: 'adminmovil@pos.com',
            name: 'Admin Movil',
            plainPin: '5678',
            plainPassword: 'adminmovil5678',
            hasPinLookup: $hasPinLookup
        );
    }

    private function seedDefaultAdmin(
        string $email,
        string $name,
        string $plainPin,
        string $plainPassword,
        bool $hasPinLookup
    ): void {
        $defaults = [
            'name' => $name,
            'role' => 'admin',
            'pin' => Hash::make($plainPin),
            'password' => Hash::make($plainPassword),
            'permissions' => ['void_sales', 'manage_catalog', 'adjust_stock', 'view_global_history'],
        ];

        if ($hasPinLookup) {
            $defaults['pin_lookup'] = User::computePinLookup($plainPin);
        }

        $user = User::withTrashed()->firstOrCreate(
            ['email' => $email],
            $defaults
        );

        if ($hasPinLookup && empty($user->pin_lookup) && ! empty($user->pin) && Hash::check($plainPin, (string) $user->pin)) {
            $user->forceFill(['pin_lookup' => User::computePinLookup($plainPin)])->saveQuietly();
        }
    }
}
