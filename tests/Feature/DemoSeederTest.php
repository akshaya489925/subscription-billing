<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\AuthDatabaseTestCase;

class DemoSeederTest extends AuthDatabaseTestCase
{
    public function test_demo_seeding_is_repeatable_without_changing_existing_passwords(): void
    {
        $this->app->instance('env', 'local');
        $password = Str::random(20);
        config(['demo.password' => $password]);
        $this->seed(DemoSeeder::class);
        config(['demo.password' => Str::random(20)]);
        $this->seed(DemoSeeder::class);

        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('merchants', 2);
        $this->assertDatabaseCount('plans', 2);
        $this->assertDatabaseCount('customers', 2);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin)->sole();
        $merchantAdmins = User::query()->where('role', UserRole::MerchantAdmin)->get();
        $this->assertNull($superAdmin->merchant_id);
        $this->assertCount(2, $merchantAdmins->pluck('merchant_id')->unique());

        foreach ($merchantAdmins->push($superAdmin) as $user) {
            $this->assertTrue($user->is_active);
            $this->assertTrue(Hash::check($password, $user->password));
        }
    }

    public function test_demo_seeding_rejects_nonlocal_environments(): void
    {
        $this->app->instance('env', 'production');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only be seeded in the local environment');

        app(DemoSeeder::class)->run();
    }
}
