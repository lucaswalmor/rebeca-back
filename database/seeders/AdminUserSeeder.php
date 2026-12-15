<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') && ! config('services.admin_seed.enabled', false)) {
            $this->command?->warn('AdminUserSeeder ignorado em produção. Defina RUN_ADMIN_USER_SEEDER=true para execução explícita.');
            return;
        }

        $email = (string) config('services.admin_seed.email', '');
        $password = (string) config('services.admin_seed.password', '');

        if ($email === '' || $password === '') {
            throw new RuntimeException('Defina ADMIN_SEED_EMAIL e ADMIN_SEED_PASSWORD para criar o administrador.');
        }

        $user = User::firstOrNew(['email' => $email]);
        $user->nome = $user->nome ?: 'Administrador';
        $user->sobrenome = $user->sobrenome ?: 'Rebeca';
        $user->apelido = $user->apelido ?: 'admin';
        $user->telefone = $user->telefone ?: '00000000000';
        $user->data_nascimento = $user->data_nascimento ?: '1990-01-01';
        $user->password = Hash::make($password);
        $user->is_admin = true;
        $user->is_blocked = false;
        $user->save();

        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        $this->command?->info("Administrador {$email} provisionado.");
    }
}
