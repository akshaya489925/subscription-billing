<?php

namespace Database\Seeders;

use App\Enums\BillingCycle;
use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('Demo accounts may only be seeded in the local environment.');
        }

        $password = config('demo.password');
        if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72) {
            throw new RuntimeException('Set DEMO_PASSWORD to a local password of 12 to 72 bytes.');
        }

        DB::transaction(function () use ($password): void {
            $this->createUser('Demo Super Admin', 'super-admin@example.test', $password, UserRole::SuperAdmin);

            foreach (['orchard' => 'Orchard Systems', 'harbor' => 'Harbor Labs'] as $key => $name) {
                $merchant = Merchant::firstOrCreate(
                    ['email' => $key.'@example.test'],
                    ['name' => $name],
                );

                $this->createUser($name.' Admin', $key.'-admin@example.test', $password, UserRole::MerchantAdmin, $merchant);

                $merchant->plans()->firstOrCreate(['name' => 'Starter'], [
                    'base_price' => '500.00',
                    'billing_cycle' => BillingCycle::Monthly,
                    'included_units' => 1000,
                    'overage_rate' => '1.000000',
                ]);
                $merchant->customers()->firstOrCreate(
                    ['email' => $key.'-customer@example.test'],
                    ['name' => $name.' Sample Customer'],
                );
            }
        });
    }

    private function createUser(string $name, string $email, string $password, UserRole $role, ?Merchant $merchant = null): void
    {
        $existing = User::query()->where('email', $email)->first();
        if ($existing !== null) {
            if ($existing->role !== $role || $existing->merchant_id !== $merchant?->id) {
                throw new RuntimeException('An existing account already uses a reserved demo email.');
            }

            return;
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->forceFill(['role' => $role, 'is_active' => true]);
        $user->merchant()->associate($merchant);
        $user->save();
    }
}
